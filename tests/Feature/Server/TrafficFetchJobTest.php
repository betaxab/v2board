<?php

namespace Tests\Feature\Server;

use App\Jobs\TrafficFetchJob;
use App\Utils\TrafficBatch;
use Brick\Math\Exception\IntegerOverflowException;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class TrafficFetchJobTest extends TestCase
{
    /** 提供上报字节和各方向应写入 Redis 的整字节数。 */
    public static function billingCases(): array
    {
        return [
            'free' => ['0', [100, 200], [0, 0]],
            'integer' => ['2', [10, 20], [20, 40]],
            'one decimal' => ['1.5', [3, 5], [4, 7]],
            '29 percent' => ['0.29', [100, 200], [29, 58]],
            '57 percent' => ['0.57', [100, 200], [57, 114]],
            '113 percent' => ['1.13', [100, 200], [113, 226]],
            'separate directions' => ['0.50', [1, 1], [0, 0]],
            'upload only' => ['0.50', [3, 0], [1, 0]],
            'maximum rate' => ['99999999.99', ['100', '1'], [9999999999, 99999999]],
            'large product' => ['0.29', [PHP_INT_MAX, 0], [2674777890687884984, 0]],
        ];
    }

    /** 每次上报分方向精确换算，两次上报之间不结转不足一字节的余量。 */
    #[DataProvider('billingCases')]
    public function testChargesWholeBytesPerReportAndDirection(string $rate, array $bytes, array $expected): void
    {
        $writes = [];
        Redis::shouldReceive('hincrby')->andReturnUsing(
            static function ($key, $userId, $increment) use (&$writes) {
                $writes[$key][$userId][] = $increment;
            }
        );

        for ($i = 0; $i < 2; $i++) {
            (new TrafficFetchJob([17 => $bytes], ['rate' => $rate], 'v2node'))->handle();
        }

        $this->assertSame([$expected[0], $expected[0]], $writes['v2board_upload_traffic'][17]);
        $this->assertSame([$expected[1], $expected[1]], $writes['v2board_download_traffic'][17]);
    }

    /** 批次模式复用原倍率样本，完整上报只发出一次创建命令。 */
    #[DataProvider('billingCases')]
    public function testBatchChargesEachDirectionOnce(string $rate, array $bytes, array $expected): void
    {
        config(['queue.traffic_batches' => true]);
        $id = (string) Str::uuid();
        $payload = json_encode(['v' => 1, 'seq' => 42, 'users' => [7 => [0, 0], 17 => $expected]]);
        Redis::shouldReceive('hsetnx')->once()->with(TrafficBatch::PENDING, $id, $payload)->andReturn(1);
        Redis::shouldReceive('hincrby')->never();

        (new TrafficFetchJob([17 => $bytes, 7 => [0, 0]], ['rate' => $rate], 'v2node', $id, 42))->handle();
    }

    /** 后续用户不合法时整份拒绝，包括倍率为零而原值无效的情况。 */
    #[TestWith([0, [1, 2]])]
    #[TestWith(['invalid', [0, 3]])]
    #[TestWith([9, [-1, 0]])]
    #[TestWith([9, ['9223372036854775808', 0]])]
    #[TestWith([9, [1.5, 0]])]
    #[TestWith([9, [1, 0, 2]])]
    #[TestWith([9, []])]
    public function testBadEntryPreventsPublication(int|string $user, array $bytes): void
    {
        Redis::shouldReceive('hsetnx')->never();
        $this->expectException(\InvalidArgumentException::class);
        (new TrafficFetchJob([7 => [1, 2], $user => $bytes], ['rate' => 0], 'v2node', (string) Str::uuid(), 1))->handle();
    }

    /** 消费旧任务或标识残缺时，禁止临时分配顺序或回写旧哈希。 */
    #[TestWith([null, null])]
    #[TestWith([null, 42])]
    #[TestWith(['00000000-0000-4000-8000-000000000001', null])]
    public function testMissingBatchIdentityFailsClosed(?string $id, ?int $sequence): void
    {
        config(['queue.traffic_batches' => true]);
        Redis::shouldReceive('hincrby', 'hsetnx', 'incr')->never();
        $job = new TrafficFetchJob([7 => [1, 2]], ['rate' => 1], 'v2node', $id, $sequence);
        $this->expectExceptionMessage('Missing traffic batch identity.');
        unserialize(serialize($job))->handle();
    }

    /** 批次最后一位用户溢出时也不发布前面的用户。 */
    public function testOverflowPreventsBatchPublication(): void
    {
        Redis::shouldReceive('hsetnx')->never();
        $this->expectException(IntegerOverflowException::class);
        (new TrafficFetchJob([7 => [1, 2], 9 => [3, PHP_INT_MAX]], ['rate' => 2], 'v2node', (string) Str::uuid(), 1))->handle();
    }

    /** 后续用户的扣量溢出时，前面的用户也不能在重试前被扣量。 */
    public function testOverflowPreventsPartialWrites(): void
    {
        Redis::shouldReceive('hincrby')->never();
        $this->expectException(IntegerOverflowException::class);

        (new TrafficFetchJob([7 => [1, 2], 9 => [3, PHP_INT_MAX]], ['rate' => '2'], 'v2node'))->handle();
    }

    /** 拒绝精度超过节点保存规则的倍率，避免静默舍入。 */
    public function testRejectsInvalidRateBeforeWriting(): void
    {
        Redis::shouldReceive('hincrby')->never();
        $this->expectException(ValidationException::class);

        (new TrafficFetchJob([7 => [100, 200]], ['rate' => '0.295'], 'v2node'))->handle();
    }
}
