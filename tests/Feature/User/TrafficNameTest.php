<?php

namespace Tests\Feature\User;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TrafficDatabaseTestCase;

#[Group('mysql')]
class TrafficNameTest extends TrafficDatabaseTestCase
{
    private const URL = '/api/v1/user/stat/getTrafficLog';

    /** 复用同一登录会话，验证线路权限和名称按查询时的状态生效。 */
    protected function setUp(): void
    {
        parent::setUp();
        $this->installSchema();
        $this->travelTo(today()->setTime(12, 0));
        $this->loginTrafficUser();
    }

    /** 为各协议填入真实表要求的字段，内部地址仅用于泄露检查。 */
    private function node(int $id, string $name, array $values = [], string $type = 'v2node'): void
    {
        $extra = match ($type) {
            'v2node' => ['protocol' => 'vmess', 'tls' => 0, 'network' => 'tcp', 'up_mbps' => 100, 'down_mbps' => 100],
            'vmess' => ['network' => 'tcp'],
            'vless' => ['network' => 'tcp', 'tls' => 1],
            'hysteria' => ['version' => 2, 'up_mbps' => 100, 'down_mbps' => 100],
            'shadowsocks' => ['cipher' => 'aes-128-gcm'],
            default => [],
        };
        DB::table("v2_server_$type")->insert($values + $extra + [
            'id' => $id, 'group_id' => '[3]', 'name' => $name, 'host' => 'private.example.test',
            'port' => '443', 'server_port' => 443, 'rate' => '9.00', 'show' => 1,
            'created_at' => 1, 'updated_at' => 1,
        ]);
    }

    /** 构造历史倍率与当前节点不同的日明细。 */
    private function traffic(string $type = 'v2node', int $id = 17, int $daysAgo = 0): void
    {
        DB::table('v2_stat_user')->insert([
            'user_id' => 7, 'server_type' => $type, 'server_id' => $id, 'server_rate' => '1.25',
            'u' => 10, 'd' => 20, 'record_type' => 'd', 'record_at' => today()->subDays($daysAgo)->timestamp,
            'created_at' => 1, 'updated_at' => 1,
        ]);
    }

    /** 检查原文及精确的响应白名单，避免名称分支意外带出节点配置。 */
    private function assertLine(string $kind, string $name): void
    {
        $response = $this->getJson(self::URL)->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame([
            'u' => 10, 'd' => 20, 'record_at' => today()->timestamp, 'user_id' => 7,
            'server_rate' => '1.25', 'server_name' => $name, 'name_kind' => $kind,
        ], $response->json('data.0'));
        foreach (['INTERNAL', 'private.example.test', 'server_id', 'server_type', 'node_name', 'parent_id', 'group_id'] as $key) {
            $this->assertStringNotContainsString($key, $response->getContent());
        }
    }

    /** 仅按可见直接子节点解析隐藏父节点，删除后不再使用孤立子节点。 */
    public function testHiddenReporterAndChildren(): void
    {
        $this->traffic();
        $this->node(17, 'INTERNAL', ['show' => 0, 'node_name' => '公开线路']);
        $this->node(18, '香港', ['parent_id' => 17, 'group_id' => '["4"]', 'node_name' => '子节点公开名']);
        $this->node(19, '孙节点', ['parent_id' => 18]);
        $this->assertLine('other', '其他线路');

        $parent = DB::table('v2_server_v2node')->where('id', 17);
        $child = DB::table('v2_server_v2node')->where('id', 18);
        $child->update(['group_id' => '["3"]']);
        $this->assertLine('named', '公开线路');
        $parent->update(['node_name' => ' 🇭🇰 香港 01 ']);
        $this->assertLine('named', '🇭🇰 香港 01');
        $parent->update(['node_name' => 'INTERNAL']);
        $this->assertLine('named', '香港');
        $child->update(['name' => 'INTERNAL']);
        $this->assertLine('other', '其他线路');
        $parent->update(['node_name' => null]);
        $child->update(['name' => '香港']);
        $this->node(20, '另一入口', ['parent_id' => 17]);
        $this->assertLine('shared', '共享线路');
        $parent->update(['show' => 1, 'name' => '可见节点']);
        $this->assertLine('named', '可见节点');
        $parent->delete();
        $this->assertLine('other', '其他线路');
    }

    /** 权限或账户可用性变动后仍可访问本人用量，但不能获取真实线路。 */
    public function testAccountChangesImmediatelyRestrictNames(): void
    {
        $this->traffic();
        $this->node(17, '线路', ['node_name' => '新名称']);
        $this->assertLine('named', '新名称');
        $user = DB::table('v2_user')->where('id', 7);
        $active = (array)$user->first(['group_id', 'verification_status', 'banned', 'expired_at', 'transfer_enable']);
        foreach ([
            ['group_id' => 4], ['verification_status' => 3], ['verification_status' => 4],
            ['banned' => 1], ['expired_at' => time() - 1], ['transfer_enable' => 0],
        ] as $change) {
            $user->update($change + $active);
            $this->assertLine('other', '其他线路');
        }
        $user->update($active);
        $this->assertLine('named', '新名称');
    }

    /** 只统计查询节点表的 SQL，不将认证或日期范围查询计入。 */
    private function nodeQueries(int $rows): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->getJson(self::URL)->assertOk()->assertJsonCount($rows, 'data');
        DB::disableQueryLog();
        return [array_filter(DB::getQueryLog(), fn ($query) => str_contains($query['query'], 'v2_server_')), $response];
    }

    /** 同号不同类型和同名不同 ID 均分行，增加日期不增加节点查询次数。 */
    public function testBatchLookupsByType(): void
    {
        $types = ['v2node', 'vmess', 'vless', 'trojan', 'tuic', 'hysteria', 'shadowsocks', 'anytls'];
        foreach ($types as $type) {
            $this->node(17, $type, [], $type);
            $this->traffic($type);
        }
        $this->node(18, 'v2node');
        $this->traffic('v2node', 18);
        [$queries, $response] = $this->nodeQueries(9);
        $this->assertCount(8, $queries);
        $this->assertSame(array_reverse([...$types, 'v2node']), array_column($response->json('data'), 'server_name'));
        for ($day = 1; $day < 30; $day++) {
            $this->traffic('v2node', 17, $day);
        }
        $this->assertCount(8, $this->nodeQueries(38)[0]);
        DB::table('v2_user')->update(['verification_status' => 4]);
        $this->assertCount(0, $this->nodeQueries(38)[0]);
    }

    /** 历史行和未知类型保留原用量，不按任意输入选择节点表。 */
    public function testLegacyAndUnsupportedRowsSkipNodeLookup(): void
    {
        $this->traffic('legacy', 0);
        $this->assertLine('legacy', '历史汇总');
        $this->assertCount(0, $this->nodeQueries(1)[0]);
        $this->traffic('unknown');
        [$queries, $response] = $this->nodeQueries(2);
        $this->assertCount(0, $queries);
        $response->assertJsonPath('data.0.name_kind', 'other')->assertJsonPath('data.0.server_name', '其他线路')
            ->assertJsonPath('data.0.u', 10)->assertJsonPath('data.1.name_kind', 'legacy');
    }
}
