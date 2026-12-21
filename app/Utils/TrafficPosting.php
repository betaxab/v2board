<?php

namespace App\Utils;

use App\Models\Giftcard;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;

final class TrafficPosting
{
    /** 锁住实际变化的用户再核对，等到原事务提交或回滚后才能看见最终值。 */
    public static function recover(): void
    {
        $active = TrafficBatch::active();
        if (!$active) {
            return;
        }

        DB::transaction(function () use ($active) {
            $user = User::lockForUpdate()->find($active['user']);
            if ((TrafficBatch::active()['token'] ?? null) !== $active['token']) {
                return;
            }
            if (!$user) {
                throw new RuntimeException('Missing traffic confirmation user.');
            }
            self::resolve($user, $active);
        });
    }

    /** 所有会修改或删除判定行的入口都必须先在该行锁内完成上次判定。 */
    private static function resolve(User $user, array $active): void
    {
        $usage = [(int) $user->u, (int) $user->d];
        $committed = match ($usage) {
            $active['after'] => true,
            $active['before'] => false,
            default => throw new RuntimeException('Unexpected traffic confirmation value.'),
        };
        TrafficBatch::resolve($active, $committed);
    }

    /** 在已锁定的用户记录上处理旧入账、重置及删除之间的竞争。 */
    public static function guard(User $user): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Traffic changes require a transaction.');
        }
        $active = TrafficBatch::active();
        if ($active && $active['user'] === (int) $user->id) {
            self::resolve($user, $active);
        }
        $cycle = TrafficBatch::cycles([$user->id]);
        self::boundary($user, ...$cycle[$user->id]);
    }

    /** 锁定并重新读取用户，避免用事务外的旧模型修改流量。 */
    public static function lock(int $userId): User
    {
        $user = User::lockForUpdate()->findOrFail($userId);
        self::guard($user);
        return $user;
    }

    /** 管理端仅更新主动提交的方向，双向用量真正清空时才推进周期。 */
    public static function edit(User $user, array $params): void
    {
        if (!isset($params['u']) && !isset($params['d'])) {
            $user->update($params);
            return;
        }

        DB::transaction(function () use ($user, $params) {
            $current = self::lock($user->id);
            $current->fill($params);
            if ((int) $current->u === 0 && (int) $current->d === 0) {
                self::reset($current);
            }
            if (!$current->save()) {
                throw new RuntimeException('Unable to update traffic.');
            }
        });
    }

    /** 在原业务事务内登记清零，保留清零前的值供提交结果判定。 */
    public static function reset(User $user, ?Order $order = null, ?Giftcard $card = null): void
    {
        $before = [(int) $user->getRawOriginal('u'), (int) $user->getRawOriginal('d')];
        if ($before === [0, 0] && !$order && !$card) {
            return;
        }
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Traffic reset requires a transaction.');
        }

        TrafficBatch::prepareReset($user->id, [
            'seq' => TrafficBatch::nextSequence(),
            'before' => $before,
            'order' => $order?->trade_no,
            'card' => $card?->id,
        ]);
        $user->u = 0;
        $user->d = 0;
    }

    /** 仅在获取用户行锁后解析此前事务的候选边界，原用量为零时读取同事务业务记录。 */
    private static function boundary(User $user, int $previous, ?array $reset): int
    {
        if (!$reset) {
            return $previous;
        }

        if ($reset['before'] !== [0, 0]) {
            $committed = match ([(int) $user->u, (int) $user->d]) {
                [0, 0] => true,
                $reset['before'] => false,
                default => throw new RuntimeException('Unexpected traffic reset value.'),
            };
        } elseif ($reset['order'] !== null) {
            $order = Order::where('user_id', $user->id)->where('trade_no', $reset['order'])
                ->lockForUpdate()->first();
            $committed = $order && (int) $order->status === 3;
        } else {
            $card = Giftcard::lockForUpdate()->findOrFail($reset['card']);
            $committed = in_array($user->id, self::redemptions($card));
        }
        if ($reset['seq'] < $previous) {
            throw new RuntimeException('Traffic reset sequence went backwards.');
        }

        TrafficBatch::resolveReset($user->id, $reset['seq'], $committed);
        return $committed ? $reset['seq'] : $previous;
    }

    /** 读取模型数组转换后的兑换列表，同时兼容历史重复编码的 JSON。 */
    public static function redemptions(Giftcard $card): array
    {
        $ids = $card->used_user_ids ?? [];
        return is_string($ids) ? json_decode($ids, true, 512, JSON_THROW_ON_ERROR) : $ids;
    }

    /** 即使没有新流量也主动收尾清零，分块锁定用户以限制事务大小。 */
    public static function recoverResets(): void
    {
        $ids = array_keys(TrafficBatch::resets());
        sort($ids, SORT_NUMERIC);
        foreach (array_chunk($ids, 200) as $chunk) {
            DB::transaction(function () use ($chunk) {
                $users = User::whereIn('id', $chunk)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                foreach (TrafficBatch::cycles($chunk) as $id => [$previous, $reset]) {
                    if ($reset) {
                        self::boundary($users->get($id), $previous, $reset);
                    }
                }
            });
        }
    }

    /** 同一落库组共享外层事务。应答丢失时保留登记，交由下一次锁定读判断。 */
    public static function post(array $batches): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Traffic posting requires an outer transaction.');
        }

        self::recover();
        DB::transaction(function () use ($batches) {
            $ids = [];
            foreach ($batches as $batch) {
                $ids += $batch['users'];
            }
            ksort($ids, SORT_NUMERIC);
            $users = [];
            $boundaries = [];
            foreach (array_chunk(array_keys($ids), 500) as $chunk) {
                $rows = User::whereIn('id', $chunk)->orderBy('id')->lockForUpdate()->get(['id', 'u', 'd']);
                $cycles = TrafficBatch::cycles($chunk);
                foreach ($rows as $row) {
                    $users[$row->id] = $row;
                    $boundaries[$row->id] = self::boundary($row, ...$cycles[$row->id]);
                }
            }
            if (TrafficBatch::active()) {
                throw new RuntimeException('Traffic confirmation in progress.');
            }

            $members = [];
            $increments = [];
            $sequence = TrafficBatch::sequence();
            foreach ($batches as $id => $batch) {
                $seq = $batch['seq'];
                if ($seq > $sequence || in_array($seq, $members, true)) {
                    throw new RuntimeException('Invalid traffic sequence.');
                }
                $members[$id] = $seq;
                if (TrafficBatch::completed($seq)) {
                    continue;
                }
                foreach ($batch['users'] as $uid => [$up, $down]) {
                    if (!isset($users[$uid])) {
                        throw new \UnexpectedValueException('Missing traffic user.');
                    }
                    if ($seq <= $boundaries[$uid] || (!$up && !$down)) {
                        continue;
                    }
                    $increments[$uid] ??= [0, 0];
                    $increments[$uid][0] += $up;
                    $increments[$uid][1] += $down;
                }
            }
            if (!$increments) {
                TrafficBatch::complete($members);
                return;
            }

            foreach ($increments as $id => [$up, $down]) {
                if (!is_int($users[$id]->u + $up) || !is_int($users[$id]->d + $down)) {
                    throw new \OverflowException('Traffic counter overflow.');
                }
            }
            foreach (array_chunk($increments, 200, true) as $chunk) {
                self::increment($chunk);
            }
            $id = array_key_first($increments);
            $before = [(int) $users[$id]->u, (int) $users[$id]->d];
            $row = User::lockForUpdate()->findOrFail($id, ['u', 'd']);
            $after = [(int) $row->u, (int) $row->d];
            if ($after !== [$before[0] + $increments[$id][0], $before[1] + $increments[$id][1]]) {
                throw new RuntimeException('Traffic update mismatch.');
            }
            TrafficBatch::prepare($members, $id, $before, $after);
        });
        self::recover();
    }

    /** 以参数绑定的标准 CASE 表达式批量增加流量，避免覆盖并发更新。 */
    private static function increment(array $chunk): void
    {
        $cases = str_repeat(' WHEN ? THEN CAST(? AS DECIMAL(20,0))', count($chunk));
        $params = [];
        foreach ([0, 1] as $direction) {
            foreach ($chunk as $id => $bytes) {
                $params[] = $id;
                $params[] = $bytes[$direction];
            }
        }
        $ids = implode(',', array_fill(0, count($chunk), '?'));
        $time = time();
        $affected = DB::update(
            "UPDATE v2_user SET u = u + CASE id{$cases} END, d = d + CASE id{$cases} END,
                t = ?, updated_at = ? WHERE id IN ({$ids})",
            [...$params, $time, $time, ...array_keys($chunk)]
        );
        if ($affected !== count($chunk)) {
            throw new RuntimeException('Incomplete traffic update.');
        }
    }
}
