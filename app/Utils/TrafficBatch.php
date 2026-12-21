<?php

namespace App\Utils;

use Generator;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LengthException;
use RuntimeException;

final class TrafficBatch
{
    public const SEQUENCE = 'v2board_traffic_sequence';
    public const PENDING = 'v2board_traffic_pending';

    private const ACTIVE = 'v2board_traffic_posting';
    private const ATTEMPTS = 'v2board_traffic_attempts';
    private const RESETS = 'v2board_traffic_resets';
    private const BOUNDARIES = 'v2board_traffic_boundaries';
    private const SEGMENT_SIZE = 65536;

    /** 使用预先初始化的顺序键，避免键丢失后从头编号。 */
    public static function sequence(): int
    {
        $current = Redis::get(self::SEQUENCE);
        if (!is_string($current) || !ctype_digit($current)) {
            throw new RuntimeException('Traffic sequence is not initialized.');
        }

        return (int) $current;
    }

    /** 接收和重置共用顺序，队列执行时间不影响归属。 */
    public static function nextSequence(): int
    {
        $current = self::sequence();
        $sequence = Redis::incr(self::SEQUENCE);
        if (!is_int($sequence) || $sequence <= 0 || $sequence <= (int) $current) {
            throw new RuntimeException('Invalid traffic sequence.');
        }
        return $sequence;
    }

    /** 校验用户和双向字节数，单向上报只补齐缺失的方向。 */
    public static function directions(int|string $userId, mixed $bytes): array
    {
        if (!is_int($userId) || $userId <= 0 || !is_array($bytes) || !$bytes) {
            throw new InvalidArgumentException('Invalid traffic entry.');
        }

        $pair = [0, 0];
        foreach ($bytes as $direction => $value) {
            if (is_string($value) && (string) (int) $value === $value) {
                $value = (int) $value;
            }
            if (!isset($pair[$direction]) || !is_int($value) || $value < 0) {
                throw new InvalidArgumentException('Invalid traffic bytes.');
            }
            $pair[$direction] = $value;
        }
        return $pair;
    }

    /** 一次发布整份增量，重试时只接受与首次写入完全相同的内容。 */
    public static function publish(string $id, int $sequence, array $users): void
    {
        if (!Str::isUuid($id) || $sequence <= 0 || !$users) {
            throw new InvalidArgumentException('Invalid traffic batch.');
        }

        ksort($users, SORT_NUMERIC);
        $payload = json_encode(['v' => 1, 'seq' => $sequence, 'users' => $users], JSON_THROW_ON_ERROR);
        if (Redis::hsetnx(self::PENDING, $id, $payload) === 1) {
            return;
        }
        if (Redis::hget(self::PENDING, $id) !== $payload) {
            throw new RuntimeException('Unable to confirm traffic batch.');
        }
    }

    /** 逐份读取待确认记录，同一次扫描可能多次返回同一个字段。 */
    public static function pending(int $limit = 10000, int $seconds = 30, ?callable $invalid = null): Generator
    {
        $deadline = hrtime(true) + $seconds * 1_000_000_000;
        $seen = [];
        $cursor = null;
        do {
            if (hrtime(true) >= $deadline) {
                throw new LengthException('Traffic scan timed out.');
            }
            $page = Redis::hscan(self::PENDING, $cursor, ['count' => 2]);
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
                if (count($seen) >= $limit || hrtime(true) >= $deadline) {
                    throw new LengthException('Traffic scan limit reached.');
                }
                $seen[$id] = true;
                try {
                    $batch = self::decode((string) $id, $payload);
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
    }

    /** 校验批次版本、接收顺序和双向增量，拒绝将损坏的记录当作空批。 */
    private static function decode(string $id, string $payload): array
    {
        $batch = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        if (!Str::isUuid($id) || ($batch['v'] ?? null) !== 1
            || !is_int($batch['seq'] ?? null) || $batch['seq'] <= 0
            || !is_array($batch['users'] ?? null) || !$batch['users']) {
            throw new InvalidArgumentException('Invalid pending traffic batch.');
        }

        foreach ($batch['users'] as $userId => $bytes) {
            $batch['users'][$userId] = self::directions($userId, $bytes);
        }
        return $batch;
    }

    /** 分段保存完成位，保留乱序消费留下的空位。 */
    private static function segment(int $sequence): string
    {
        return 'v2board_traffic_done_' . intdiv($sequence, self::SEGMENT_SIZE);
    }

    /** 在用户行锁内复核，删除正文后旧任务仍可能再次发布。 */
    public static function completed(int $sequence): bool
    {
        $bit = Redis::getbit(self::segment($sequence), $sequence % self::SEGMENT_SIZE);
        if ($bit !== 0 && $bit !== 1) {
            throw new RuntimeException('Unable to read traffic completion.');
        }
        return $bit === 1;
    }

    /** 为每份原始上报记录独立尝试次数。 */
    public static function attempt(string $id): int
    {
        $count = Redis::hincrby(self::ATTEMPTS, $id, 1);
        if (!is_int($count) || $count < 1) {
            throw new RuntimeException('Unable to record traffic attempt.');
        }
        return $count;
    }

    /** 提交前以单条命令登记整组，只允许一个未决的入账事务。 */
    public static function prepare(array $members, int $user, array $before, array $after): void
    {
        $token = (string) Str::uuid();
        $value = json_encode(compact('token', 'members', 'user', 'before', 'after'), JSON_THROW_ON_ERROR);
        if (!Redis::setnx(self::ACTIVE, $value)) {
            throw new RuntimeException('Another traffic transaction is pending.');
        }
    }

    /** 读取待判定的整组和实际发生变动的用户。 */
    public static function active(): ?array
    {
        $value = Redis::get(self::ACTIVE);
        return $value === null ? null : json_decode($value, true, 512, JSON_THROW_ON_ERROR);
    }

    /** 仅在持有判定用户行锁且复核本次身份后解除保护。 */
    public static function resolve(array $active, bool $committed): void
    {
        if ((self::active()['token'] ?? null) !== $active['token']) {
            return;
        }
        if ($committed) {
            self::complete($active['members']);
        }
        if (Redis::del(self::ACTIVE) !== 1) {
            throw new RuntimeException('Unable to release traffic transaction.');
        }
    }

    /** 整组先标记完成再清理正文，任何一步中断都可在行锁内重复执行。 */
    public static function complete(array $members): void
    {
        foreach ($members as $sequence) {
            $bit = Redis::setbit(self::segment($sequence), $sequence % self::SEGMENT_SIZE, 1);
            if ($bit !== 0 && $bit !== 1) {
                throw new RuntimeException('Unable to mark traffic completion.');
            }
        }
        $ids = array_keys($members);
        if (!is_int(Redis::hdel(self::ATTEMPTS, ...$ids)) || !is_int(Redis::hdel(self::PENDING, ...$ids))) {
            throw new RuntimeException('Unable to clean up posted traffic.');
        }
    }

    /** 与用户行锁配合保存本次清零的判定依据，不覆盖上次未决操作。 */
    public static function prepareReset(int $userId, array $reset): void
    {
        if (!Redis::hsetnx(self::RESETS, $userId, json_encode($reset, JSON_THROW_ON_ERROR))) {
            throw new RuntimeException('Unresolved traffic reset.');
        }
    }

    /** 定时扫描或在删除关联记录前查找未决清零。 */
    public static function resets(): array
    {
        return array_map(static fn ($value) => json_decode($value, true, 512, JSON_THROW_ON_ERROR),
            Redis::hgetall(self::RESETS));
    }

    /** 按锁定用户批查成功边界和候选记录，避免逐用户往返。 */
    public static function cycles(array $ids): array
    {
        $boundaries = Redis::hmget(self::BOUNDARIES, $ids);
        $resets = Redis::hmget(self::RESETS, $ids);
        $cycles = [];
        foreach ($ids as $i => $id) {
            $cycles[$id] = [(int) $boundaries[$i], $resets[$i] ? json_decode($resets[$i], true, 512, JSON_THROW_ON_ERROR) : null];
        }
        return $cycles;
    }

    /** 调用方持有用户行锁，先保存成功边界，再移除候选。 */
    public static function resolveReset(int $userId, int $sequence, bool $committed): void
    {
        if ($committed && !is_int(Redis::hset(self::BOUNDARIES, $userId, $sequence))) {
            throw new RuntimeException('Unable to confirm traffic reset.');
        }
        if (Redis::hdel(self::RESETS, $userId) !== 1) {
            throw new RuntimeException('Unable to release traffic reset.');
        }
    }

    /** 扫描结束后再次核实待处理数量，不能用空页判断已排空。 */
    public static function pendingCount(): int
    {
        $count = Redis::hlen(self::PENDING);
        if (!is_int($count) || $count < 0) {
            throw new RuntimeException('Unable to count traffic batches.');
        }
        return $count;
    }

    /** 停写后核对旧哈希的用户并集，保留没有接收顺序的旧量。 */
    public static function legacy(): Generator
    {
        $uploads = Redis::hgetall('v2board_upload_traffic');
        $downloads = Redis::hgetall('v2board_download_traffic');
        if (!is_array($uploads) || !is_array($downloads)) {
            throw new RuntimeException('Unable to read legacy traffic.');
        }
        foreach ($uploads + $downloads as $userId => $_) {
            yield $userId => self::directions($userId, [$uploads[$userId] ?? 0, $downloads[$userId] ?? 0]);
        }
    }
}
