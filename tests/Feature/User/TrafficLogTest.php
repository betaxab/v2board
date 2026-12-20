<?php

namespace Tests\Feature\User;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TrafficDatabaseTestCase;

#[Group('mysql')]
class TrafficLogTest extends TrafficDatabaseTestCase
{
    private const URL = '/api/v1/user/stat/getTrafficLog';

    /** 固定月初的查询日期，测试上月重置日前后的明细。 */
    protected function setUp(): void
    {
        parent::setUp();
        $this->installSchema();
        $this->travelTo(Carbon::parse('2026-12-02 12:00:00', 'Asia/Shanghai'));
        $this->loginTrafficUser();
        DB::table('v2_plan')->insert([
            'id' => 5, 'name' => 'Monthly', 'reset_traffic_method' => 1,
            'group_id' => 3, 'transfer_enable' => 100, 'created_at' => 1, 'updated_at' => 1,
        ]);
        DB::table('v2_user')->update(['plan_id' => 5]);
    }

    /** 构造应用时区下左闭右开的自定义日期请求。 */
    private function custom(string $start, string $end): string
    {
        return self::URL . '?' . http_build_query([
            'range' => 'custom', 'start_at' => strtotime($start), 'end_at' => strtotime($end),
        ]);
    }

    /** 旧客户端默认查近三十天，按日期和数值主键降序，不能指定其他账户。 */
    public function testLegacyRequestAndOwnership(): void
    {
        foreach ([
            ['1', '2026-11-02', 7, 1],
            ['9', '2026-11-03', 7, 2],
            ['10', '2026-11-19', 7, 3],
            ['11', '2026-11-20', 7, 4],
            ['12', '2026-12-02', 8, 5],
            ['13', '2026-12-03', 7, 6],
            ['9007199254740993', '2026-12-02', 7, 7],
            ['18446744073709551615', '2026-12-02', 7, 9007199254740993],
        ] as [$id, $day, $user, $bytes]) {
            DB::table('v2_stat_user')->insert([
                'id' => $id, 'user_id' => $user, 'u' => $bytes, 'd' => 20, 'record_type' => 'd',
                'record_at' => strtotime($day), 'server_type' => 'v2node', 'server_id' => 17,
                'server_rate' => $bytes === 7 ? '0.00' : '1.00', 'created_at' => 1, 'updated_at' => 1,
            ]);
        }

        $response = $this->getJson(self::URL)->assertOk();
        $this->assertSame([
            'range' => '30d', 'timezone' => 'Asia/Shanghai', 'start_at' => strtotime('2026-11-03'),
            'end_at' => strtotime('2026-12-03'), 'min_at' => strtotime('2026-10-02'),
            'today_at' => strtotime('2026-12-02'),
        ], $response->json('meta'));
        $this->assertSame(['9007199254740993', 7, 4, 3, 2], array_column($response->json('data'), 'u'));
        $response->assertJsonPath('data.1.server_rate', '0.00');
        $this->getJson(self::URL . '?range=30d&user[id]=8&user_id=8&group_id=99')
            ->assertExactJson($response->json());
        $this->getJson(self::URL . '?range=7d')->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.start_at', strtotime('2026-11-26'));
        $this->getJson($this->custom('2026-11-19', '2026-11-20'))->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.u', 3);
        $this->getJson(self::URL, ['authorization' => ''])->assertForbidden();
        DB::table('v2_user')->delete();
        $this->getJson(self::URL)->assertForbidden();
    }

    /** 同一天混有月记录时，仅返回节点日明细和历史日汇总。 */
    public function testOnlyDailyRecordsAreReturned(): void
    {
        $this->insertTraffic();
        DB::table('v2_stat_user')->where('server_id', 23)->update(['record_type' => 'm']);

        foreach ([self::URL, self::URL . '?range=7d', $this->custom('2026-12-02', '2026-12-03')] as $url) {
            $rows = $this->getJson($url)->assertOk()->json('data');
            $this->assertSame([27, 10], array_column($rows, 'u'));
            $this->assertSame('legacy', $rows[1]['name_kind']);
        }
    }

    /** 月重置允许查询保留期内的旧日期，空结果仍提供完整的日期范围。 */
    public function testPlanAndInheritedResetMethods(): void
    {
        $url = $this->custom('2026-10-02', '2026-11-01');
        foreach ([[0, 2], [1, 3], [null, '0'], [null, '1']] as [$method, $default]) {
            config(['v2board.reset_traffic_method' => $default]);
            DB::table('v2_plan')->update(['reset_traffic_method' => $method]);
            $this->getJson($url)->assertOk()->assertExactJson(['data' => [], 'meta' => [
                'range' => 'custom', 'timezone' => 'Asia/Shanghai', 'start_at' => strtotime('2026-10-02'),
                'end_at' => strtotime('2026-11-01'), 'min_at' => strtotime('2026-10-02'),
                'today_at' => strtotime('2026-12-02'),
            ]]);
        }
        foreach ([[2, 0], [3, 0], [4, 1], [null, 4], [null, 'invalid']] as [$method, $default]) {
            config(['v2board.reset_traffic_method' => $default]);
            DB::table('v2_plan')->update(['reset_traffic_method' => $method]);
            $this->getJson($url)->assertUnprocessable();
            $this->getJson(self::URL)->assertJsonPath('meta.min_at', strtotime('2026-11-03'));
        }
        DB::table('v2_plan')->update(['name' => 'TRIAL', 'reset_traffic_method' => 0]);
        $this->getJson($url)->assertUnprocessable();
        DB::table('v2_plan')->delete();
        $this->getJson($url)->assertUnprocessable();
        DB::table('v2_user')->update(['plan_id' => null]);
        $this->getJson($url)->assertUnprocessable();
        $this->getJson($this->custom('2026-11-03', '2026-12-03'))->assertOk();
    }

    /** 非法参数不得扩大查询范围或被替换成默认日期。 */
    public function testInvalidDatesAreRejected(): void
    {
        foreach ([
            'range=invalid', 'range=', 'range[]=30d', 'range=7d&start_at=', 'end_at=1',
            'range=custom', 'range=custom&start_at=1795017600', 'range=custom&end_at=1795104000',
            'range=custom&start_at[]=1&end_at=1795104000',
            'range=custom&start_at=1795017600&end_at=' . str_repeat('9', 100),
        ] as $query) {
            $this->getJson(self::URL . '?' . $query)->assertUnprocessable();
        }
        foreach ([
            ['2026-11-01 00:00:01', '2026-11-02'], ['2026-11-01', '2026-11-02 12:00'],
            ['2026-11-01', '2026-11-01'], ['2026-11-02', '2026-11-01'],
            ['2026-10-01', '2026-10-02'], ['2026-11-02', '2026-12-03'], ['2026-12-02', '2026-12-04'],
        ] as [$start, $end]) {
            $this->getJson($this->custom($start, $end))->assertUnprocessable();
        }
    }

    /** 跨年和二月月末按自然日计数，最早日期与定时清理一致。 */
    public function testCalendarBoundaries(): void
    {
        foreach (['2026-04-30' => '2026-02-28', '2024-04-30' => '2024-02-29', '2027-01-01' => '2026-11-01'] as $day => $min) {
            $this->travelTo(Carbon::parse($day));
            $this->getJson($this->custom($min, $min . ' +1 day'))->assertOk()
                ->assertJsonPath('meta.min_at', strtotime($min));
            $this->getJson($this->custom($day . ' -29 days', $day . ' +1 day'))->assertOk();
        }
    }
}
