<?php

namespace Tests\Feature\Admin;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TrafficDatabaseTestCase;

#[Group('mysql')]
class NodeTrafficTest extends TrafficDatabaseTestCase
{
    private string $path;
    private const GIB = 1073741824;

    /** 安装真实结构，以缓存身份访问受保护的管理路由。 */
    protected function setUp(): void
    {
        parent::setUp();
        $this->installSchema();
        $this->travelTo(today()->setTime(12, 0));
        $this->path = $this->loginTrafficAdmin();
    }

    /** 普通用户与匿名请求都不能读取后台节点名或邮箱。 */
    public function testRequiresAdministrator(): void
    {
        Cache::forever('ordinary', ['id' => 7, 'is_admin' => 0]);
        foreach (['ordinary', ''] as $token) {
            $this->withHeader('authorization', $token)->getJson($this->path)->assertForbidden();
        }
    }

    /** 构造同号跨类型节点、隐藏节点和已删除用户，节点当前倍率与历史倍率不同。 */
    private function seedReports(): void
    {
        DB::table('v2_user')->insert([
            'id' => 6260, 'email' => 'owner@example.test', 'uuid' => 'sample', 'token' => 'sample',
            'password' => 'unused', 'created_at' => 1, 'updated_at' => 1,
        ]);
        DB::table('v2_server_v2node')->insert([
            'id' => 17, 'group_id' => '[3]', 'name' => 'HK-BGP', 'node_name' => '香港', 'show' => 0,
            'host' => 'hidden.example.test', 'port' => '443', 'server_port' => 443, 'rate' => '9.00',
            'protocol' => 'vmess', 'tls' => 0, 'network' => 'tcp', 'up_mbps' => 100, 'down_mbps' => 100,
            'created_at' => 1, 'updated_at' => 1,
        ]);
        $base = ['record_type' => 'd', 'record_at' => today()->timestamp, 'created_at' => 1, 'updated_at' => 1];
        foreach ([['v2node', 3, 29], ['vmess', 1, 7]] as [$type, $u, $d]) {
            DB::table('v2_stat_server')->insert([
                'server_type' => $type, 'server_id' => 17, 'u' => $u * self::GIB, 'd' => $d * self::GIB,
            ] + $base);
        }
        foreach ([
            ['v2node', 6260, 0, 1, 10], ['v2node', 6260, 1, 2, 10],
            ['v2node', 7001, 0, 1, 12], ['vmess', 6260, 0, 1, 8],
        ] as [$type, $id, $ago, $rate, $gib]) {
            DB::table('v2_stat_user')->insert([
                'server_type' => $type, 'server_id' => 17, 'user_id' => $id, 'server_rate' => $rate,
                'record_at' => today()->subDays($ago)->timestamp, 'u' => self::GIB, 'd' => ($gib - 1) * self::GIB,
            ] + $base);
        }
    }

    /** 对照概览、用户排行、节点排行、明细和空结果的合计与字段类型。 */
    public function testReportTotalsAndDrillDown(): void
    {
        $this->seedReports();
        $node = 'server_type=v2node&server_id=17';
        $this->getJson($this->path)->assertOk()->assertJsonMissingPath('nodes')
            ->assertJsonPath('view', 'overview')->assertJsonPath('meta.pageSize', 20)
            ->assertJsonPath('summary', ['u' => '4294967296', 'd' => '38654705664',
                'actual_total' => '42949672960', 'billed_total' => null])
            ->assertJsonPath('data.0.name', 'HK-BGP')->assertJsonPath('data.0.node_name', '香港')
            ->assertJsonPath('data.0.share_percent', '80.00')->assertJsonPath('data.1.share_percent', '20.00')
            ->assertJsonPath('data.1.server_type', 'vmess')->assertJsonPath('data.1.name', null)
            ->assertJsonMissingPath('data.0.host')->assertJsonMissingPath('data.0.user_id');
        $this->getJson("{$this->path}?$node")->assertOk()->assertJsonPath('view', 'user_rank')
            ->assertJsonPath('summary.actual_total', '34359738368')->assertJsonPath('summary.billed_total', '45097156608.00')
            ->assertJsonPath('data.0.user_id', 6260)->assertJsonPath('data.0.email', 'owner@example.test')
            ->assertJsonPath('data.1.user_id', 7001)->assertJsonPath('data.1.email', null);
        $this->getJson("{$this->path}?email=owner%40example.test&view=node_rank")->assertOk()
            ->assertJsonPath('meta.user.user_id', 6260)->assertJsonPath('total', 2)
            ->assertJsonPath('summary.actual_total', '30064771072')->assertJsonPath('summary.billed_total', '40802189312.00');
        $this->getJson("{$this->path}?$node&user_id=6260")->assertOk()->assertJsonPath('view', 'detail')
            ->assertJsonPath('meta.sort', 'record_at')->assertJsonPath('total', 2)
            ->assertJsonPath('summary.actual_total', '21474836480')->assertJsonPath('summary.billed_total', '32212254720.00')
            ->assertJsonPath('data.0.server_rate', '1.00')->assertJsonPath('data.1.server_rate', '2.00');
        $this->getJson("{$this->path}?$node&actual_min_gib=50")->assertOk()->assertJsonPath('total', 0)
            ->assertJsonPath('data', [])->assertJsonPath('summary.billed_total', '0.00');
        $this->getJson("{$this->path}?user_id=7001")->assertOk()->assertJsonPath('meta.user.email', null)
            ->assertJsonPath('total', 1);
    }

    /** 检查完整候选集及批量补名，概览和类型筛选均不得扫描用户日表。 */
    public function testOverviewQueriesAndPagination(): void
    {
        $this->seedReports();
        foreach (range(18, 40) as $id) {
            DB::table('v2_stat_server')->insert([
                'server_type' => 'v2node', 'server_id' => $id, 'record_type' => $id === 40 ? 'm' : 'd',
                'record_at' => today()->timestamp, 'u' => $id === 39 ? 0 : self::GIB, 'd' => 0,
                'created_at' => 1, 'updated_at' => 1,
            ]);
        }
        DB::enableQueryLog();
        $this->getJson("{$this->path}?include_nodes=1&current=2")->assertOk()
            ->assertJsonPath('total', 23)->assertJsonPath('data.0.rank', 21)->assertJsonPath('data.0.server_id', 36)
            ->assertJsonPath('data.0.share_percent', '1.64')->assertJsonCount(24, 'nodes');
        $this->getJson("{$this->path}?server_type=v2node&include_nodes=1&actual_min_gib=2")->assertOk()
            ->assertJsonPath('total', 1)->assertJsonPath('data.0.share_percent', '100.00')->assertJsonCount(24, 'nodes');
        $this->getJson("{$this->path}?current=3")->assertOk()->assertJsonPath('total', 23)
            ->assertJsonPath('data', [])->assertJsonPath('summary.actual_total', (string)(61 * self::GIB));
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
        $this->assertStringNotContainsString('v2_stat_user', $sql);
        $this->assertStringNotContainsString('v2_user', $sql);
        $this->assertSame(2, substr_count($sql, 'from `v2_server_v2node`'));
        $this->assertSame(2, substr_count($sql, 'from `v2_server_vmess`'));
        DB::flushQueryLog();
        $this->getJson("{$this->path}?server_type=v2node&server_id=17&view=detail")->assertOk()->assertJsonPath('total', 3);
        $this->assertSame(1, substr_count(implode("\n", array_column(DB::getQueryLog(), 'query')), 'from `v2_user`'));
    }

    /** 旧汇总只进入未限制节点范围的单用户明细，候选排除其他用户和非日记录。 */
    public function testLegacyAndUserScopedCandidates(): void
    {
        $this->insertTraffic();
        DB::table('v2_stat_user')->where('server_id', 0)->update(['server_rate' => 2]);
        foreach ([[8, 'd'], [7, 'm']] as [$user, $type]) {
            DB::table('v2_stat_user')->insert([
                'server_id' => 50, 'server_type' => 'vmess', 'user_id' => $user, 'server_rate' => 1,
                'record_type' => $type, 'record_at' => today()->timestamp, 'u' => 1, 'd' => 0,
                'created_at' => 1, 'updated_at' => 1,
            ]);
        }
        $url = "{$this->path}?user_id=7&include_nodes=1";
        $this->getJson($url)->assertOk()->assertJsonPath('view', 'detail')->assertJsonPath('total', 3)
            ->assertJsonPath('summary.billed_total', '480.00')->assertJsonPath('data.2.server_id', null)
            ->assertJsonPath('data.2.server_type', null)->assertJsonPath('data.2.node_name', null)
            ->assertJsonPath('data.2.name', null)->assertJsonCount(2, 'nodes');
        foreach (['view=node_rank', 'server_type=v2node'] as $condition) {
            $this->getJson("$url&$condition")->assertOk()->assertJsonPath('total', 2)
                ->assertJsonPath('summary.billed_total', '260.00');
        }
        $this->getJson("$url&server_type=vmess&server_id=17")->assertOk()
            ->assertJsonPath('total', 0)->assertJsonCount(2, 'nodes');
    }
}
