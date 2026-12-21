<?php

namespace App\Services;

use App\Models\User;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Generator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LengthException;
use LogicException;
use RuntimeException;

final class TrafficService
{
    private const SEGMENT_SIZE = 65536;

    /** 使用预先初始化的顺序键，避免键丢失后从头编号。 */
    public function sequence(): int
    {
        $current = Redis::get(CacheKey::TRAFFIC_SEQUENCE);
        if (!is_string($current) || !ctype_digit($current) || (string) (int) $current !== $current) {
            throw new RuntimeException('Traffic sequence is not initialized.');
        }

        return (int) $current;
    }

    /** 接收和重置共用顺序，队列执行时间不影响归属。 */
    public function nextSequence(): int
    {
        $current = $this->sequence();
        $sequence = Redis::incr(CacheKey::TRAFFIC_SEQUENCE);
        if (!is_int($sequence) || $sequence <= $current) {
            throw new RuntimeException('Invalid traffic sequence.');
        }
        return $sequence;
    }

    /** 在已锁定的用户上同时清零并推进周期，由调用方在原事务中保存。 */
    public function reset(User $user): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Traffic reset requires a transaction.');
        }

        $sequence = $this->nextSequence();
        if ($sequence <= $user->traffic_reset_seq) {
            throw new RuntimeException('Traffic reset sequence went backwards.');
        }

        $user->traffic_reset_seq = $sequence;
        $user->u = 0;
        $user->d = 0;
    }

    /** 一次发布整份增量，重试时只接受与首次写入完全相同的内容。 */
    public function publish(string $id, int $sequence, array $users): void
    {
        if (!Str::isUuid($id) || $sequence <= 0 || !$users) {
            throw new InvalidArgumentException('Invalid traffic batch.');
        }

        ksort($users, SORT_NUMERIC);
        $payload = json_encode(['v' => 1, 'seq' => $sequence, 'users' => $users], JSON_THROW_ON_ERROR);
        if (Redis::hsetnx(CacheKey::TRAFFIC_PENDING, $id, $payload) === 1) {
            return;
        }
        if (Redis::hget(CacheKey::TRAFFIC_PENDING, $id) !== $payload) {
            throw new RuntimeException('Unable to confirm traffic batch.');
        }
    }

    /** 逐份读取待确认记录，同一次扫描可能多次返回同一个字段。 */
    public function pending(int $limit = 10000, int $seconds = 30, ?callable $invalid = null): Generator
    {
        $deadline = hrtime(true) + $seconds * 1_000_000_000;
        $seen = [];
        $resume = $invalid ? Redis::get(CacheKey::TRAFFIC_CURSOR) : null;
        $cursor = $resume;
        do {
            if ($invalid && (count($seen) >= $limit || hrtime(true) >= $deadline)) {
                Redis::set(CacheKey::TRAFFIC_CURSOR, (string) ($cursor ?? 0));
                return;
            }
            if (hrtime(true) >= $deadline) {
                throw new LengthException('Traffic scan timed out.');
            }
            $page = Redis::hscan(CacheKey::TRAFFIC_PENDING, $cursor, ['count' => 2]);
            if ($page === false) {
                break;
            }
            [$cursor, $rows] = $page;
            if ($cursor === null || !is_array($rows)) {
                throw new RuntimeException('Unable to scan traffic batches.');
            }
            foreach ($rows as $id => $payload) {
                if (isset($seen[$id])) {
                    continue;
                }
                if (!$invalid && (count($seen) >= $limit || hrtime(true) >= $deadline)) {
                    throw new LengthException('Traffic scan limit reached.');
                }
                $seen[$id] = true;
                try {
                    $batch = $this->decode((string) $id, $payload);
                } catch (\JsonException|InvalidArgumentException $error) {
                    if (!$invalid) {
                        throw $error;
                    }
                    $invalid(Str::isUuid((string) $id) ? $id : 'invalid');
                    continue;
                }
                yield $id => $batch;
            }
        } while ((string) $cursor !== '0');
        if ($resume !== null) {
            Redis::del(CacheKey::TRAFFIC_CURSOR);
        }
    }

    /** 校验批次版本、接收顺序和双向增量，拒绝将损坏的记录当作空批。 */
    private function decode(string $id, string $payload): array
    {
        $batch = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        if (!Str::isUuid($id) || ($batch['v'] ?? null) !== 1
            || !is_int($batch['seq'] ?? null) || $batch['seq'] <= 0
            || !is_array($batch['users'] ?? null) || !$batch['users']) {
            throw new InvalidArgumentException('Invalid pending traffic batch.');
        }

        foreach ($batch['users'] as $userId => $bytes) {
            $batch['users'][$userId] = Helper::trafficDirections($userId, $bytes);
        }
        return $batch;
    }

    /** 扫描结束后再次核实待处理数量，不能用空页判断已排空。 */
    public function pendingCount(): int
    {
        $count = Redis::hlen(CacheKey::TRAFFIC_PENDING);
        if (!is_int($count) || $count < 0) {
            throw new RuntimeException('Unable to count traffic batches.');
        }
        return $count;
    }

    /** 为每份原始上报记录独立尝试次数。 */
    public function attempt(string $id): int
    {
        $count = Redis::hincrby(CacheKey::TRAFFIC_ATTEMPTS, $id, 1);
        if (!is_int($count) || $count < 1) {
            throw new RuntimeException('Unable to record traffic attempt.');
        }
        return $count;
    }

    /** 只读检查不增加批次的落库尝试次数。 */
    public function attemptCount(string $id): int
    {
        return (int) Redis::hget(CacheKey::TRAFFIC_ATTEMPTS, $id);
    }

    /** 同一落库组共享外层事务。应答丢失时保留登记，交由下一次锁定读判断。 */
    public function post(array $batches): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Traffic posting requires an outer transaction.');
        }

        $this->recover();
        DB::transaction(function () use ($batches) {
            $ids = [];
            foreach ($batches as $batch) {
                $ids += $batch['users'];
            }
            ksort($ids, SORT_NUMERIC);
            $users = [];
            foreach (array_chunk(array_keys($ids), 500) as $chunk) {
                $rows = User::whereIn('id', $chunk)->orderBy('id')->lockForUpdate()
                    ->get(['id', 'u', 'd', 'traffic_reset_seq']);
                $users += $rows->keyBy('id')->all();
            }
            if ($this->active()) {
                throw new RuntimeException('Traffic confirmation in progress.');
            }

            [$members, $increments] = $this->aggregate($batches, $users);
            if (!$increments) {
                $this->complete($members);
                return;
            }

            $this->apply($members, $increments, $users);
        });
        $this->recover();
    }

    /** 仅汇总现存用户当前周期尚未入账的字节，保留整组序号用于确认。 */
    private function aggregate(array $batches, array $users): array
    {
        $unposted = $this->unposted($batches);
        $members = [];
        $increments = [];
        $sequence = $this->sequence();
        foreach ($batches as $id => $batch) {
            $seq = $batch['seq'];
            if ($seq > $sequence || in_array($seq, $members, true)) {
                throw new RuntimeException('Invalid traffic sequence.');
            }
            $members[$id] = $seq;
            if (!isset($unposted[$id])) {
                continue;
            }
            foreach ($batch['users'] as $uid => [$up, $down]) {
                if (!isset($users[$uid]) || (!$up && !$down)) {
                    continue;
                }
                $boundary = $users[$uid]->traffic_reset_seq;
                if ($boundary > $sequence) {
                    throw new RuntimeException('Traffic sequence is behind the user reset.');
                }
                if ($seq <= $boundary) {
                    continue;
                }
                $increments[$uid] ??= [0, 0];
                $increments[$uid][0] += $up;
                $increments[$uid][1] += $down;
            }
        }
        return [$members, $increments];
    }

    /** 锁内复读本组正文，避免对已消失或被替换的记录执行增量。 */
    private function unposted(array $batches): array
    {
        $ids = array_keys($batches);
        $values = Redis::hmget(CacheKey::TRAFFIC_PENDING, $ids);
        foreach ($ids as $i => $id) {
            if ($this->completed($batches[$id]['seq'])) {
                unset($batches[$id]);
                continue;
            }
            if (!is_string($values[$i]) || $this->decode($id, $values[$i]) !== $batches[$id]) {
                throw new RuntimeException('Traffic batch changed during posting.');
            }
        }
        return $batches;
    }

    /** 校验溢出后批量写入，并登记一名实际发生变化的用户用于确认事务。 */
    private function apply(array $members, array $increments, array $users): void
    {
        foreach ($increments as $id => [$up, $down]) {
            if (!is_int($users[$id]->u + $up) || !is_int($users[$id]->d + $down)) {
                throw new \OverflowException('Traffic counter overflow.');
            }
        }
        foreach (array_chunk($increments, 200, true) as $chunk) {
            $this->increment($chunk);
        }
        $id = array_key_first($increments);
        $before = [(int) $users[$id]->u, (int) $users[$id]->d];
        $row = User::lockForUpdate()->findOrFail($id, ['u', 'd']);
        $after = [(int) $row->u, (int) $row->d];
        if ($after !== [$before[0] + $increments[$id][0], $before[1] + $increments[$id][1]]) {
            throw new RuntimeException('Traffic update mismatch.');
        }
        $this->prepare($members, $id, $before, $after);
    }

    /** 以参数绑定的标准 CASE 表达式批量增加流量，避免覆盖并发更新。 */
    private function increment(array $chunk): void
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

    /** 锁住实际变化的用户再核对，等到原事务提交或回滚后才能看见最终值。 */
    public function recover(): ?array
    {
        $active = $this->active();
        if (!$active) {
            return null;
        }

        return DB::transaction(function () use ($active) {
            $user = User::lockForUpdate()->find($active['user']);
            if (($this->active()['token'] ?? null) !== $active['token']) {
                return null;
            }
            if (!$user) {
                throw new RuntimeException('Missing traffic confirmation user.');
            }
            $committed = $this->confirm($user, $active);
            return ['members' => $active['members'], 'committed' => $committed];
        });
    }

    /** 在已锁定的用户记录上处理旧入账、重置及删除之间的竞争。 */
    public function guard(User $user): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Traffic changes require a transaction.');
        }
        $active = $this->active();
        if ($active && $active['user'] === (int) $user->id) {
            // 其他写入口先完成判定时，下一轮调度已看不到这次恢复。
            $result = $this->confirm($user, $active) ? 'confirmed' : 'retry';
            foreach ($active['members'] as $id => $sequence) {
                Log::channel('daily')->info("Recovered batch {$id} seq={$sequence} result={$result}");
            }
        }
    }

    /** 锁定并重新读取用户，避免用事务外的旧模型修改流量。 */
    public function lock(int $userId): User
    {
        $user = User::lockForUpdate()->findOrFail($userId);
        $this->guard($user);
        return $user;
    }

    /** 所有会修改或删除判定行的入口都必须先在该行锁内完成上次判定。 */
    private function confirm(User $user, array $active): bool
    {
        $usage = [(int) $user->u, (int) $user->d];
        $committed = match ($usage) {
            $active['after'] => true,
            $active['before'] => false,
            default => throw new RuntimeException('Unexpected traffic confirmation value.'),
        };
        $this->resolve($active, $committed);
        return $committed;
    }

    /** 提交前以单条命令登记整组，只允许一个未决的入账事务。 */
    public function prepare(array $members, int $user, array $before, array $after): void
    {
        $token = (string) Str::uuid();
        $value = json_encode(compact('token', 'members', 'user', 'before', 'after'), JSON_THROW_ON_ERROR);
        if (!Redis::setnx(CacheKey::TRAFFIC_ACTIVE, $value)) {
            throw new RuntimeException('Another traffic transaction is pending.');
        }
    }

    /** 读取待判定的整组和实际发生变动的用户。 */
    public function active(): ?array
    {
        $value = Redis::get(CacheKey::TRAFFIC_ACTIVE);
        if ($value === null) {
            return null;
        }
        $active = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        if (!isset($active['user'], $active['token'], $active['members'], $active['before'], $active['after'])
            || $active['before'] === $active['after']) {
            throw new RuntimeException('Invalid traffic transaction.');
        }
        foreach ($active['members'] as $id => $sequence) {
            if (!Str::isUuid((string) $id) || !is_int($sequence) || $sequence < 1) {
                throw new RuntimeException('Invalid traffic transaction member.');
            }
        }
        return $active;
    }

    /** 仅在持有判定用户行锁且复核本次身份后解除保护。 */
    public function resolve(array $active, bool $committed): void
    {
        if (($this->active()['token'] ?? null) !== $active['token']) {
            return;
        }
        if ($committed) {
            $this->complete($active['members']);
        }
        if (Redis::del(CacheKey::TRAFFIC_ACTIVE) !== 1) {
            throw new RuntimeException('Unable to release traffic transaction.');
        }
    }

    /** 整组先标记完成再清理正文，任何一步中断都可在行锁内重复执行。 */
    public function complete(array $members): void
    {
        foreach ($members as $sequence) {
            $bit = Redis::setbit($this->segment($sequence), $sequence % self::SEGMENT_SIZE, 1);
            if ($bit !== 0 && $bit !== 1) {
                throw new RuntimeException('Unable to mark traffic completion.');
            }
        }
        $ids = array_keys($members);
        if (!is_int(Redis::hdel(CacheKey::TRAFFIC_ATTEMPTS, ...$ids)) || !is_int(Redis::hdel(CacheKey::TRAFFIC_PENDING, ...$ids))) {
            throw new RuntimeException('Unable to clean up posted traffic.');
        }
    }

    /** 在用户行锁内复核，删除正文后旧任务仍可能再次发布。 */
    public function completed(int $sequence): bool
    {
        $bit = Redis::getbit($this->segment($sequence), $sequence % self::SEGMENT_SIZE);
        if ($bit !== 0 && $bit !== 1) {
            throw new RuntimeException('Unable to read traffic completion.');
        }
        return $bit === 1;
    }

    /** 分段保存完成位，保留乱序消费留下的空位。 */
    private function segment(int $sequence): string
    {
        return CacheKey::TRAFFIC_DONE_PREFIX . intdiv($sequence, self::SEGMENT_SIZE);
    }

    /** 停写后核对旧哈希的用户并集，保留没有接收顺序的旧量。 */
    public function legacy(): Generator
    {
        $uploads = Redis::hgetall(CacheKey::TRAFFIC_LEGACY_UPLOAD);
        $downloads = Redis::hgetall(CacheKey::TRAFFIC_LEGACY_DOWNLOAD);
        if (!is_array($uploads) || !is_array($downloads)) {
            throw new RuntimeException('Unable to read legacy traffic.');
        }
        foreach ($uploads + $downloads as $userId => $_) {
            yield $userId => Helper::trafficDirections($userId, [$uploads[$userId] ?? 0, $downloads[$userId] ?? 0]);
        }
    }
}
