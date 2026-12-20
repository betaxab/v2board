<?php

namespace Tests\Feature\Admin;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TrafficDatabaseTestCase;

#[Group('mysql')]
class NodeTrafficFilterTest extends TrafficDatabaseTestCase
{
    private string $path;
    private const NODE = 'server_type=v2node&server_id=17';
    private const GIB = 1073741824;

    /** 固定在月末以检查保留期和自定义区间的边界。 */
    protected function setUp(): void
    {
        parent::setUp();
        $this->installSchema();
        $this->travelTo(Carbon::parse('2026-04-30 12:00:00'));
        $this->path = $this->loginTrafficAdmin();
    }

    /** 生成一个用户的日记录，可指定大主键、历史倍率和上报日。 */
    private function usage(int $user, int $bytes, string $rate = '1', int $ago = 0, ?string $id = null): void
    {
        DB::table('v2_stat_user')->insert([
            'id' => $id, 'server_type' => 'v2node', 'server_id' => 17, 'user_id' => $user, 'server_rate' => $rate,
            'record_type' => 'd', 'record_at' => today()->subDays($ago)->timestamp, 'u' => $bytes, 'd' => 0,
            'created_at' => 1, 'updated_at' => 1,
        ]);
    }

    /** 不完整、互斥和超界条件必须报错，不能退回范围更大的查询。 */
    public function testInvalidConditions(): void
    {
        $node = self::NODE;
        foreach ([
            'view=detail' => 'view', 'view=user_rank' => 'view', 'view=node_rank' => 'view',
            'server_type=vmess&view=detail' => 'view', 'server_type=other' => 'server_type',
            'server_id=17' => 'server_type', 'server_type=vmess&server_id=0' => 'server_id',
            "$node&view=overview" => 'view', "$node&view=node_rank" => 'view',
            "$node&user_id=7&view=user_rank" => 'view', "$node&user_id=7&view=node_rank" => 'view',
            "$node&user_id=7&view=overview" => 'view', 'user_id=7&view=overview' => 'view',
            'user_id=7&view=user_rank' => 'view', 'user_id=' => 'user_id', 'user_id=0' => 'user_id',
            'user_id=7&email=a@example.test' => 'email', 'email=partial' => 'email',
            'sort=billed_total' => 'sort', 'user_id=7&sort=u' => 'sort', "$node&sort=record_at" => 'sort',
            'direction=sideways' => 'direction', 'current=0' => 'current', 'pageSize=101' => 'pageSize',
            'pageSize=0' => 'pageSize', 'include_nodes=2' => 'include_nodes', 'range=90d' => 'range',
            'start_at=1' => 'range', 'range=custom' => 'start_at',
            'server_rate=0' => 'server_rate', 'billed_min_gib=0' => 'billed_min_gib',
            "$node&server_rate=0.001" => 'server_rate', "$node&server_rate=100000000" => 'server_rate',
            "$node&server_rate=-1" => 'server_rate', 'actual_min_gib=-1' => 'actual_min_gib',
            'actual_min_gib=1e2' => 'actual_min_gib', 'actual_max_gib=1.001' => 'actual_max_gib',
            'actual_min_gib=2&actual_max_gib=1' => 'actual_max_gib',
            "$node&billed_min_gib=1.01&billed_max_gib=1" => 'billed_max_gib',
        ] as $query => $key) {
            $this->getJson("{$this->path}?$query")->assertUnprocessable()->assertInvalid($key);
        }
        $this->getJson("{$this->path}?email=missing@example.test")->assertUnprocessable()
            ->assertJsonPath('errors.email.0', '未找到用户');
    }

    /** 自定义范围只接受保留期内连续一至三十个自然日，左闭右开。 */
    public function testCalendarBounds(): void
    {
        $this->usage(7, 1);
        $this->usage(7, 2, '1', 1);
        $this->usage(7, 4, '1', 30);
        $url = "{$this->path}?user_id=7";
        $min = Carbon::parse('2026-02-28')->timestamp;
        $today = today()->timestamp;
        $tomorrow = today()->addDay()->timestamp;
        $start = today()->subDays(30)->timestamp;
        $this->getJson($url)->assertOk()->assertJsonPath('meta.min_at', $min)
            ->assertJsonPath('meta.end_at', $tomorrow)->assertJsonPath('summary.actual_total', '3');
        $this->getJson("$url&range=7d")->assertOk()->assertJsonPath('meta.start_at', today()->subDays(6)->timestamp);
        $custom = "$url&range=custom";
        $this->getJson("$custom&start_at=$start&end_at=$today")->assertOk()->assertJsonPath('summary.actual_total', '6');
        $this->getJson("$custom&start_at=$today&end_at=$tomorrow")->assertOk()->assertJsonPath('summary.actual_total', '1');
        $this->getJson("$custom&start_at=$min&end_at=" . ($min + 86400))->assertOk();
        foreach ([[$start, $tomorrow], [$today, $today], [$today, $start], [$start + 1, $today],
            [$min - 86400, $min], [$today, $tomorrow + 86400]] as [$from, $to]) {
            $this->getJson("$custom&start_at=$from&end_at=$to")->assertUnprocessable();
        }
    }

    /** 先筛历史倍率，再以分组合计或单条用量应用闭区间，下钻去掉阈值后可对账。 */
    public function testGroupedAndIndividualFilters(): void
    {
        $this->usage(7, 6 * self::GIB, '2');
        $this->usage(7, 6 * self::GIB, '2', 1);
        $this->usage(7, self::GIB, '0');
        $this->usage(8, 4 * self::GIB, '2');
        $url = "{$this->path}?" . self::NODE;
        $this->getJson("$url&server_rate=2&actual_min_gib=10")->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.actual_total', (string)(12 * self::GIB));
        $this->getJson("$url&server_rate=2&actual_min_gib=10&view=detail")->assertOk()->assertJsonPath('total', 0);
        $range = 'server_rate=2&actual_min_gib=12&actual_max_gib=12.00&billed_min_gib=24&billed_max_gib=24';
        $rank = $this->getJson("$url&$range")->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('summary.billed_total', '25769803776.00')->json('summary');
        $this->getJson("{$this->path}?user_id=7&view=node_rank&$range")->assertOk()->assertJsonPath('summary', $rank);
        $this->getJson("$url&view=detail&$range")->assertOk()->assertJsonPath('total', 0);
        $this->getJson("$url&user_id=7&server_rate=2")->assertOk()->assertJsonPath('total', 2)->assertJsonPath('summary', $rank);
        $this->getJson("$url&user_id=7&server_rate=0&billed_max_gib=0")->assertOk()
            ->assertJsonPath('data.0.server_rate', '0.00')->assertJsonPath('summary.actual_total', (string)self::GIB)
            ->assertJsonPath('summary.billed_total', '0.00');
        $this->getJson("$url&sort=billed_total&direction=asc&pageSize=1")->assertOk()
            ->assertJsonPath('data.0.user_id', 8)->assertJsonPath('summary.billed_total', '34359738368.00');
    }

    /** 0.01 GiB 位于相邻整数字节之间，半字节计费不能提前取整。 */
    public function testFractionalByteLimits(): void
    {
        $this->usage(7, 10737418);
        $this->usage(8, 10737419);
        $this->usage(9, 1, '0.50');
        $url = "{$this->path}?" . self::NODE;
        foreach (['actual', 'billed'] as $type) {
            $this->getJson("$url&{$type}_min_gib=0.01")->assertOk()->assertJsonPath('total', 1)
                ->assertJsonPath('data.0.user_id', 8);
            $this->getJson("$url&view=detail&{$type}_max_gib=0.01&sort=actual_total")->assertOk()
                ->assertJsonPath('total', 2)->assertJsonPath('data.0.user_id', 7)
                ->assertJsonPath('data.1.billed_total', '0.50')->assertJsonPath('summary.billed_total', '10737418.50');
        }
    }

    /** 并列排行跨页稳定，明细以无符号大整数倒序排序，响应保持字符串。 */
    public function testStablePaginationAndLargeIds(): void
    {
        foreach (range(1, 21) as $id) {
            $this->usage($id, 1);
        }
        $url = "{$this->path}?" . self::NODE;
        $this->getJson("$url&current=2")->assertOk()->assertJsonPath('data.0.rank', 21)
            ->assertJsonPath('data.0.user_id', 21)->assertJsonPath('summary.actual_total', '21');
        $ids = ['2147483648', '9007199254740993', '9223372036854775808', '18446744073709551615'];
        foreach ($ids as $index => $id) {
            $this->usage(22 + $index, 1, id: $id);
        }
        $rows = $this->getJson("$url&view=detail&sort=billed_total&pageSize=4")->assertOk()
            ->assertJsonPath('summary.billed_total', '25.00')->json('data');
        $this->assertSame(array_reverse($ids), array_column($rows, 'id'));
    }
}
