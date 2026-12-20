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

    /** 使用预先初始化的顺序键，避免键丢失后从头编号。 */
    public static function nextSequence(): int
    {
        $current = Redis::get(self::SEQUENCE);
        if (!is_string($current) || !ctype_digit($current)) {
            throw new RuntimeException('Traffic sequence is not initialized.');
        }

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
    public static function pending(int $limit = 10000, int $seconds = 30): Generator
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
                yield $id => self::decode($id, $payload);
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
