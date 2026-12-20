<?php

namespace Tests\Feature\Server;

use App\Http\Controllers\V1\Admin\StatController;
use App\Jobs\StatUserJob;
use App\Services\StatisticalService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TrafficDatabaseTestCase;

#[Group('mysql')]
class StatUserJobTest extends TrafficDatabaseTestCase
{
    /** 使用安装脚本的实际唯一键和定点列。 */
    protected function setUp(): void
    {
        parent::setUp();
        $this->installSchema();
    }

    /** 仅五列全部相同才累加，历史汇总和其他明细不受影响。 */
    public function testTrafficAccumulatesByUserDayNodeAndRate(): void
    {
        $this->travelTo(today()->setTime(12, 0));
        $today = today()->timestamp;
        $this->insertTraffic();
        $node = ['id' => 17, 'rate' => '1'];
        (new StatUserJob([7 => [3, 40], 8 => [1, 0]], $node, 'v2node'))->handle();
        (new StatUserJob([7 => [4, 5]], $node, 'vmess'))->handle();
        (new StatUserJob([7 => [6, 7]], ['id' => 17, 'rate' => '1.50'], 'v2node'))->handle();
        $this->travel(1)->day();
        (new StatUserJob([7 => [1, 4]], $node, 'v2node'))->handle();

        $rows = DB::table('v2_stat_user')->orderBy('id')
            ->get(['user_id', 'record_at', 'server_type', 'server_id', 'server_rate', 'u', 'd']);
        $this->assertSame([
            [7, $today, 'legacy', 0, '1.00', 10, 100],
            [7, $today, 'v2node', 17, '1.00', 30, 140],
            [7, $today, 'v2node', 23, '1.00', 33, 100],
            [8, $today, 'v2node', 17, '1.00', 1, 0],
            [7, $today, 'vmess', 17, '1.00', 4, 5],
            [7, $today, 'v2node', 17, '1.50', 6, 7],
            [7, today()->timestamp, 'v2node', 17, '1.00', 1, 4],
        ], $rows->map(fn ($row) => array_values((array)$row))->all());
    }

    /** 乱序数据按用户排序后分两批写入，全程无需查询节点、用户或表结构。 */
    public function testBatchWritesWithoutLookups(): void
    {
        $data = array_reverse(array_fill(1, 501, [1, 2]), true);
        DB::enableQueryLog();
        (new StatUserJob($data, ['id' => 1, 'rate' => 1], 'v2node'))->handle();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(2, $queries);
        foreach ($queries as $query) {
            $this->assertStringContainsString('on duplicate key update', strtolower($query['query']));
        }
        $this->assertSame(range(1, 501), DB::table('v2_stat_user')->orderBy('id')->pluck('user_id')->all());
    }

    /** 核对定点计费、零倍率和单向用量，区分实际用量排行和仪表盘计费排行。 */
    public function testActualAndBilledBytes(): void
    {
        $this->travelTo(today()->setTime(12, 0));
        $gib = 1024 ** 3;
        foreach ([
            ['1.00', 7, 10 * $gib, 0],
            ['2.00', 7, 0, 10 * $gib],
            ['0', 8, 123, 0],
            ['0.29', 9, 0, 100],
            ['0.50', 10, 0, 1],
        ] as [$rate, $user, $up, $down]) {
            (new StatUserJob([$user => [$up, $down]], ['id' => 17, 'rate' => $rate], 'v2node'))->handle();
        }

        $totals = DB::table('v2_stat_user')->groupBy('user_id')
            ->selectRaw('user_id, SUM(u + d) AS actual, SUM((u + d) * server_rate) AS billed')
            ->get()->keyBy('user_id');
        $this->assertSame((string)(20 * $gib), $totals[7]->actual);
        $this->assertSame((30 * $gib) . '.00', $totals[7]->billed);
        $this->assertSame('123', $totals[8]->actual);
        $this->assertSame('0.00', $totals[8]->billed);
        $this->assertSame('29.00', $totals[9]->billed);
        $this->assertSame('0.50', $totals[10]->billed);

        $stats = new StatisticalService();
        $stats->setStartAt(today()->timestamp);
        $stats->setEndAt(today()->addDay()->timestamp);
        $ranking = $stats->getRanking('user_consumption_rank');
        $this->assertSame([7, 8, 9, 10], $ranking->pluck('user_id')->all());
        $this->assertSame($totals[7]->actual, $ranking->first()->total);

        $dashboard = (new StatController())->getUserTodayRank()['data'];
        $this->assertSame([7, 9, 10, 8], array_column($dashboard, 'user_id'));
        $this->assertEquals(30, $dashboard[0]['total']);
    }

    /** 第 501 条数据违反非空约束时，第一批的 500 条记录也必须回滚。 */
    public function testFailedBatchRollsBackAllChunks(): void
    {
        $traffic = array_fill(1, 500, [1, 2]);
        $traffic[501] = [null, 2];
        try {
            (new StatUserJob($traffic, ['id' => 1, 'rate' => 1], 'v2node'))->handle();
            $this->fail('Expected the second batch to fail.');
        } catch (QueryException $e) {
            $this->assertSame(1048, $e->errorInfo[1]);
        }
        $this->assertDatabaseCount('v2_stat_user', 0);
    }
}
