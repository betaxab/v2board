<?php

namespace Tests\Feature\Server;

use App\Jobs\TrafficFetchJob;
use Brick\Math\Exception\IntegerOverflowException;
use Illuminate\Support\Facades\Redis;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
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
