<?php

namespace Tests\Feature\Server;

use App\Jobs\StatServerJob;
use App\Jobs\StatUserJob;
use App\Jobs\TrafficFetchJob;
use App\Services\TrafficService;
use App\Services\UserService;
use App\Utils\CacheKey;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class TrafficBatchTest extends TestCase
{
    private TrafficService $traffic;
    private const NODE = ['id' => 17, 'rate' => '0.50'];
    private const DATA = [7 => [1, 5], 8 => [6, 1]];

    /** 检查发布与只读核对不会回退到旧计数器。 */
    protected function setUp(): void
    {
        parent::setUp();
        $this->traffic = new TrafficService();
        Redis::shouldReceive('hincrby', 'del', 'hdel', 'expire')->never();
    }

    /** 调度进程异常退出后，残留锁应在一个落库周期内过期。 */
    public function testTrafficUpdateLockExpiresAfterOneMinute(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->sole(fn ($event) => str_ends_with($event->command ?? '', ' traffic:update'));

        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(1, $event->expiresAt);
    }

    /** 独立同值请求分别计量，跨日乱序消费不更改接收顺序和统计日。 */
    public function testReceptionOrderSurvivesQueueDelay(): void
    {
        Bus::fake();
        $this->travelTo(Carbon::parse('2026-04-30 23:59:59'));
        $day = today()->timestamp;
        Redis::shouldReceive('get')->twice()->with(CacheKey::TRAFFIC_SEQUENCE)->andReturn('40', '41');
        Redis::shouldReceive('incr')->twice()->with(CacheKey::TRAFFIC_SEQUENCE)->andReturn(41, 42);
        $service = new UserService();
        for ($i = 0; $i < 2; $i++) {
            $service->trafficFetch(self::NODE, 'v2node', self::DATA);
        }

        $this->travel(2)->seconds();
        foreach ([StatUserJob::class, StatServerJob::class] as $class) {
            Bus::assertDispatchedTimes($class, 2);
            foreach (Bus::dispatched($class) as $job) {
                $this->assertEquals(new $class(self::DATA, self::NODE, 'v2node', 'd', $day), $job);
            }
        }

        $published = [];
        Redis::shouldReceive('hsetnx')->twice()->andReturnUsing(function ($key, $id, $payload) use (&$published) {
            $this->assertSame(CacheKey::TRAFFIC_PENDING, $key);
            $this->assertTrue(Str::isUuid($id));
            $published[$id] = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            return 1;
        });
        Bus::assertDispatchedTimes(TrafficFetchJob::class, 2);
        foreach (Bus::dispatched(TrafficFetchJob::class)->reverse() as $job) {
            unserialize(serialize($job))->handle();
        }
        $this->assertSame([42, 41], array_column($published, 'seq'));
        foreach ($published as $batch) {
            $this->assertSame([7 => [0, 2], 8 => [3, 0]], $batch['users']);
        }
    }

    /** 单向请求也要给两个日统计任务完整的原始字节对，不能先应用倍率。 */
    public function testSingleDirectionsAreFilledBeforeDispatch(): void
    {
        Bus::fake();
        Redis::shouldReceive('get')->once()->andReturn('0');
        Redis::shouldReceive('incr')->once()->andReturn(1);
        $this->freezeTime();
        $data = [7 => [3], 8 => [1 => 5], 9 => ['10', '20']];
        $expected = [7 => [3, 0], 8 => [0, 5], 9 => ['10', '20']];
        (new UserService())->trafficFetch(self::NODE, 'v2node', $data);
        foreach ([StatUserJob::class, StatServerJob::class] as $class) {
            $this->assertEquals(
                new $class($expected, self::NODE, 'v2node', 'd', today()->timestamp),
                Bus::dispatched($class)->sole()
            );
        }
        $payload = json_encode(['v' => 1, 'seq' => 1, 'users' => [7 => [1, 0], 8 => [0, 2], 9 => [5, 10]]]);
        Redis::shouldReceive('hsetnx')->once()->with(CacheKey::TRAFFIC_PENDING, \Mockery::type('string'), $payload)->andReturn(1);
        Bus::dispatched(TrafficFetchJob::class)->sole()->handle();
    }

    /** 顺序键缺失、无效或溢出均不能派发任务。 */
    #[TestWith([null, null])]
    #[TestWith(['bad', null])]
    #[TestWith(['9223372036854775807', false])]
    #[TestWith(['42', 1])]
    public function testUnavailableSequencePreventsDispatch(?string $current, int|false|null $next): void
    {
        Bus::fake();
        Redis::shouldReceive('get')->once()->andReturn($current);
        Redis::shouldReceive('incr')->times($next === null ? 0 : 1)->andReturn($next);
        $this->expectException(RuntimeException::class);
        try {
            (new UserService())->trafficFetch(self::NODE, 'v2node', self::DATA);
        } finally {
            Bus::assertNothingDispatched();
        }
    }

    /** 模拟写前中断与写成后断连，重新投递时核对原始字节。 */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testRetryUsesTheSamePayload(bool $written): void
    {
        $id = (string) Str::uuid();
        $payload = json_encode(['v' => 1, 'seq' => 42, 'users' => [7 => [0, 2], 8 => [3, 0]]]);
        $job = new TrafficFetchJob(self::DATA, self::NODE, 'v2node', $id, 42);
        Redis::shouldReceive('hsetnx')->once()->with(CacheKey::TRAFFIC_PENDING, $id, $payload)
            ->andThrow(new RuntimeException('Disconnected'));
        Redis::shouldReceive('hsetnx')->once()->with(CacheKey::TRAFFIC_PENDING, $id, $payload)->andReturn($written ? 0 : 1);
        Redis::shouldReceive('hget')->times($written ? 1 : 0)->with(CacheKey::TRAFFIC_PENDING, $id)->andReturn($payload);
        try {
            $job->handle();
            $this->fail('Connection loss was ignored.');
        } catch (RuntimeException $e) {
            $this->assertSame('Disconnected', $e->getMessage());
        }
        unserialize(serialize($job))->handle();
    }

    /** 相同标识的内容冲突或字段消失时禁止把重试当成成功。 */
    #[TestWith([null])]
    #[TestWith(['unrelated'])]
    public function testUnconfirmedRetryIsRejected(?string $existing): void
    {
        Redis::shouldReceive('hsetnx')->once()->andReturn(0);
        Redis::shouldReceive('hget')->once()->andReturn($existing);
        $this->expectExceptionMessage('Unable to confirm traffic batch.');
        (new TrafficFetchJob(self::DATA, self::NODE, 'v2node', (string) Str::uuid(), 42))->handle();
    }

    /** 模拟空页、超量页、重复字段及带数据的末页。 */
    public function testScanKeepsIndependentBatchesAndBothDirections(): void
    {
        $a = (string) Str::uuid();
        $b = (string) Str::uuid();
        $c = (string) Str::uuid();
        $d = (string) Str::uuid();
        $up = '{"v":1,"seq":20,"users":{"7":[10]}}';
        $down = '{"v":1,"seq":21,"users":{"7":{"1":15}}}';
        $options = ['count' => 2];
        Redis::shouldReceive('hscan')->once()->with(CacheKey::TRAFFIC_PENDING, null, $options)->andReturn([3, []]);
        Redis::shouldReceive('hscan')->once()->with(CacheKey::TRAFFIC_PENDING, 3, $options)
            ->andReturn([8, [$a => $up, $b => $down, $c => $up]]);
        Redis::shouldReceive('hscan')->once()->with(CacheKey::TRAFFIC_PENDING, 8, $options)
            ->andReturn(['0', [$a => $up, $d => $down]]);
        $batches = iterator_to_array($this->traffic->pending(), false);
        $this->assertSame([20, 21, 20, 21], array_column($batches, 'seq'));
        $this->assertSame([10, 0], $batches[0]['users'][7]);
        $this->assertSame([0, 15], $batches[1]['users'][7]);
    }

    /** 超预算退出后可从头找回全部记录。 */
    public function testInterruptedScanCanRestart(): void
    {
        $row = '{"v":1,"seq":1,"users":{"7":[10,20]}}';
        $rows = [(string) Str::uuid() => $row, (string) Str::uuid() => $row];
        Redis::shouldReceive('hscan')->twice()->andReturn([0, $rows]);
        try {
            iterator_to_array($this->traffic->pending(1));
            $this->fail('Scan budget was ignored.');
        } catch (\LengthException $e) {
            $this->assertSame('Traffic scan limit reached.', $e->getMessage());
        }
        $this->assertSame(array_keys($rows), array_keys(iterator_to_array($this->traffic->pending())));
    }

    /** 原哈希按用户并集核对，任一方向缺失均不漏人。 */
    public function testLegacyUnion(): void
    {
        Redis::shouldReceive('hgetall')->once()->with('v2board_upload_traffic')->andReturn([7 => '10', 9 => '3']);
        Redis::shouldReceive('hgetall')->once()->with('v2board_download_traffic')->andReturn([8 => '20', 9 => '6']);
        $this->assertSame([7 => [10, 0], 9 => [3, 6], 8 => [0, 20]], iterator_to_array($this->traffic->legacy()));
    }

    /** 调度允许新到的批次留待下一轮，但有续扫游标时仍需报告积压。 */
    #[TestWith([0, 0])]
    #[TestWith([1, 1])]
    public function testScheduledPendingBatches(int $hasCursor, int $exit): void
    {
        Redis::shouldReceive('get')->with(CacheKey::TRAFFIC_SEQUENCE)->andReturn('1');
        Redis::shouldReceive('get')->with(CacheKey::TRAFFIC_ACTIVE)->andReturnNull();
        Redis::shouldReceive('get')->with(CacheKey::TRAFFIC_CURSOR)->andReturnNull();
        Redis::shouldReceive('exists')->with(CacheKey::TRAFFIC_LEGACY_UPLOAD)->andReturn(0);
        Redis::shouldReceive('exists')->with(CacheKey::TRAFFIC_LEGACY_DOWNLOAD)->andReturn(0);
        Redis::shouldReceive('hscan')->once()->andReturn(false);
        Redis::shouldReceive('hlen')->once()->with(CacheKey::TRAFFIC_PENDING)->andReturn(1);
        Redis::shouldReceive('exists')->once()->with(CacheKey::TRAFFIC_CURSOR)->andReturn($hasCursor);

        $this->artisan('traffic:update')->assertExitCode($exit);
    }

    /** 只有末次核对确认新旧数据都为空时才允许只读检查成功。 */
    #[TestWith([0, [], 0])]
    #[TestWith([0, [7 => '10'], 1])]
    #[TestWith([1, [], 1])]
    #[TestWith([false, [], 1])]
    public function testInspectionExitStatus(int|false $remaining, array $uploads, int $exit): void
    {
        Bus::fake();
        DB::shouldReceive('statement', 'update', 'beginTransaction')->never();
        Redis::shouldReceive('hscan')->once()->andReturn(false);
        Redis::shouldReceive('hlen')->once()->andReturn($remaining);
        Redis::shouldReceive('hgetall')->andReturn($uploads, [], []);
        Redis::shouldReceive('get')->andReturnNull();
        $this->artisan('traffic:update --inspect')->assertExitCode($exit);
        Bus::assertNothingDispatched();
    }

    /** 坏批次保留在原处，控制台不暴露内容。 */
    #[TestWith(['not-json'])]
    #[TestWith(['{"v":2,"seq":1,"users":{"7":[10,20]}}'])]
    #[TestWith(['{"v":1,"seq":0,"users":{"7":[10,20]}}'])]
    #[TestWith(['{"v":1,"seq":1,"users":{"7":["private-data",0]}}'])]
    public function testCorruptBatchIsNotSilentlyIgnored(string $payload): void
    {
        Redis::shouldReceive('hscan')->once()->andReturn([0, [(string) Str::uuid() => $payload]]);
        $this->artisan('traffic:update --inspect')->expectsOutputToContain('Traffic update interrupted:')
            ->doesntExpectOutputToContain('private-data')->assertFailed();
    }
}
