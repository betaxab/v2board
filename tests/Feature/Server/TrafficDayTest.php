<?php

namespace Tests\Feature\Server;

use App\Jobs\StatServerJob;
use App\Jobs\StatUserJob;
use App\Jobs\TrafficFetchJob;
use App\Services\StatisticalService;
use App\Services\UserService;
use App\Utils\CacheKey;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Group;
use Tests\TrafficDatabaseTestCase;

#[Group('mysql')]
class TrafficDayTest extends TrafficDatabaseTestCase
{
    private const NODE = ['id' => 17, 'rate' => '1.00'];
    private const DATA = [7 => [10, 20]];

    /** 按应用时区在午夜前一秒准备上报。 */
    protected function setUp(): void
    {
        parent::setUp();
        $this->installSchema();
        $this->travelTo(Carbon::parse('2026-04-30 23:59:59', 'Asia/Shanghai'));
    }

    /** 零点前接收，跨日消费和首次失败后重试仍归属同一天。 */
    public function testQueuedTrafficKeepsReceptionDay(): void
    {
        Redis::shouldReceive('get')->once()->with(CacheKey::TRAFFIC_SEQUENCE)->andReturn('0');
        Redis::shouldReceive('incr')->once()->with(CacheKey::TRAFFIC_SEQUENCE)->andReturn(1);
        Bus::fake();
        (new UserService())->trafficFetch(self::NODE, 'v2node', self::DATA);
        Bus::assertDispatchedOnce(TrafficFetchJob::class);
        Bus::assertDispatchedOnce(StatUserJob::class);
        Bus::assertDispatchedOnce(StatServerJob::class);
        Redis::shouldReceive('hsetnx')->once()->withArgs(function ($key, $id, $value) {
            $this->assertSame(CacheKey::TRAFFIC_PENDING, $key);
            $this->assertSame(['v' => 1, 'seq' => 1, 'users' => self::DATA], json_decode($value, true));
            return \Illuminate\Support\Str::isUuid($id);
        })->andReturn(1);
        Bus::dispatched(TrafficFetchJob::class)->sole()->handle();
        $user = serialize(Bus::dispatched(StatUserJob::class)->sole());
        $server = serialize(Bus::dispatched(StatServerJob::class)->sole());
        $day = today()->timestamp;
        DB::statement('RENAME TABLE v2_stat_user TO offline_stat_user');
        try {
            unserialize($user)->handle();
            $this->fail('Expected the first attempt to fail.');
        } catch (QueryException $e) {
            $this->assertSame(1146, $e->errorInfo[1]);
        } finally {
            DB::statement('RENAME TABLE offline_stat_user TO v2_stat_user');
        }

        $this->travel(2)->seconds();
        unserialize($user)->handle();
        unserialize($server)->handle();
        foreach (['v2_stat_user', 'v2_stat_server'] as $table) {
            $this->assertDatabaseCount($table, 1);
            $this->assertDatabaseHas($table, [
                'record_at' => $day, 'server_type' => 'v2node', 'server_id' => 17, 'u' => 10, 'd' => 20,
            ]);
        }
    }

    /** 旧任务的序列化内容没有接收日，按执行日入账。 */
    public function testLegacyJobsUseExecutionDay(): void
    {
        $user = serialize(new StatUserJob(self::DATA, self::NODE, 'v2node', 'd'));
        $server = serialize(new StatServerJob(self::DATA, self::NODE, 'v2node', 'd'));
        $this->assertStringNotContainsString('recordAt', $user . $server);
        $this->travel(2)->seconds();
        unserialize($user)->handle();
        unserialize($server)->handle();
        $day = Carbon::parse('2026-05-01', 'Asia/Shanghai')->timestamp;
        $this->assertDatabaseHas('v2_stat_user', ['record_at' => $day]);
        $this->assertDatabaseHas('v2_stat_server', ['record_at' => $day]);
    }

    /** 无效节点在派发前被拒绝，直接消费也不得产生任何统计记录。 */
    public function testInvalidNodeCannotDispatchOrWrite(): void
    {
        Bus::fake();
        foreach ([[0, 'legacy'], [0, 'v2node'], [-1, 'vmess'], ['1', 'vmess'], [1, 'legacy'], [1, 'unknown']] as [$id, $type]) {
            $node = ['id' => $id, 'rate' => 1];
            foreach ([
                fn () => (new UserService())->trafficFetch($node, $type, self::DATA),
                fn () => (new StatUserJob(self::DATA, $node, $type))->handle(),
                fn () => (new StatServerJob(self::DATA, $node, $type))->handle(),
            ] as $action) {
                try {
                    $action();
                    $this->fail('Invalid node was accepted.');
                } catch (InvalidArgumentException $e) {
                    $this->assertSame('Invalid traffic node.', $e->getMessage());
                }
            }
        }
        Bus::assertNothingDispatched();
        $this->assertDatabaseCount('v2_stat_user', 0);
        $this->assertDatabaseCount('v2_stat_server', 0);
    }

    /** 平年零点和闰年中午清理均保留二月最后一天，普通日志仍按一个月清理。 */
    public function testCleanupKeepsTheEntireBoundaryDay(): void
    {
        $now = time();
        foreach ([$now, strtotime('-40 days', $now)] as $time) {
            DB::table('v2_log')->insert([
                'title' => 'test', 'uri' => '/', 'method' => 'GET', 'created_at' => $time, 'updated_at' => $time,
            ]);
        }
        foreach (['2024-04-30 12:00:00' => '2024-02-29', '2026-04-30 00:00:02' => '2026-02-28'] as $time => $firstDay) {
            $this->travelTo(Carbon::parse($time, 'Asia/Shanghai'));
            $start = Carbon::parse($firstDay, 'Asia/Shanghai')->timestamp;
            $this->assertSame($start, StatisticalService::trafficRetentionStart());
            foreach ([$start - 1, $start, $start + 86400] as $day) {
                (new StatUserJob(self::DATA, self::NODE, 'v2node', 'd', $day))->handle();
                (new StatServerJob(self::DATA, self::NODE, 'v2node', 'd', $day))->handle();
            }

            $this->artisan('reset:log')->assertSuccessful();
            foreach (['v2_stat_user', 'v2_stat_server'] as $table) {
                $this->assertSame([$start, $start + 86400], DB::table($table)->orderBy('record_at')->pluck('record_at')->all());
            }
            $this->assertSame([$now], DB::table('v2_log')->pluck('created_at')->all());
        }
    }
}
