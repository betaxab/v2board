<?php

namespace Tests\Feature\Admin;

use App\Http\Middleware\Admin;
use App\Http\Middleware\RequestLog;
use App\Models\ServerV2node;
use PHPUnit\Framework\Attributes\Group;
use Tests\TrafficDatabaseTestCase;

#[Group('mysql')]
class NodeTrafficSettingsTest extends TrafficDatabaseTestCase
{
    private string $path;

    /** 在独立数据库中测试实际管理路由，保留字符串和空值中间件。 */
    protected function setUp(): void
    {
        parent::setUp();
        $this->installSchema();
        $this->withoutMiddleware([Admin::class, RequestLog::class]);
        $securePath = config('v2board.secure_path', config('v2board.frontend_admin_path', hash('crc32b', config('app.key'))));
        $this->path = "/api/v1/{$securePath}/server";
    }

    /** 提交完整节点表单，允许模拟未传流量显示名称的旧客户端。 */
    private function save(array $values)
    {
        return $this->postJson("{$this->path}/v2node/save", $values + [
            'group_id' => [1], 'name' => '内部节点', 'host' => 'node.example.test',
            'listen_ip' => '0.0.0.0', 'port' => '443', 'server_port' => 443,
            'rate' => '1', 'show' => 0, 'protocol' => 'vmess', 'network' => 'tcp',
            'tls' => 0, 'disable_sni' => 0, 'zero_rtt_handshake' => 0,
        ]);
    }

    /** 公开名按字符限长，旧表单保留原值，空白和空值均可清除。 */
    public function testTrafficNameRoundTrip(): void
    {
        $name = '🚀' . str_repeat('港', 254);
        $this->save(['node_name' => "  $name  ", 'rate' => 0])->assertOk();
        $node = ServerV2node::sole();
        $this->assertSame($name, $node->node_name);
        $this->assertSame('0', $node->rate);
        $edit = ['id' => $node->id];
        $this->save($edit)->assertOk();
        $this->save($edit + ['node_name' => $name . '港'])->assertInvalid('node_name');
        $this->save($edit + ['rate' => '1.234'])->assertInvalid('rate');
        $this->assertSame($name, $node->refresh()->node_name);
        $this->assertSame('1', $node->rate);
        $this->save($edit + ['node_name' => '   '])->assertOk();
        $this->assertNull($node->refresh()->node_name);
        $this->save($edit + ['node_name' => '香港'])->assertOk();
        $this->save($edit + ['node_name' => null])->assertOk();
        $this->assertNull($node->refresh()->node_name);
    }

    /** 保存、改名和快捷隐藏均校验生效后的名称，复制不继承公开名。 */
    public function testHiddenNameConflictAndCopy(): void
    {
        $this->save(['node_name' => '内部节点'])->assertInvalid('node_name');
        $this->save(['node_name' => '香港'])->assertOk();
        $node = ServerV2node::sole();
        $edit = ['id' => $node->id];
        $this->save($edit + ['name' => '香港'])->assertInvalid('node_name');
        $this->assertSame('内部节点', $node->refresh()->name);
        $this->save($edit + ['show' => 1, 'node_name' => '内部节点'])->assertOk();
        $this->postJson("{$this->path}/v2node/update", $edit + ['show' => 0])->assertInvalid('node_name');
        $this->postJson("{$this->path}/v2node/copy", $edit)->assertOk();
        $this->assertSame(1, $node->refresh()->show);
        $this->assertSame('内部节点', $node->node_name);
        $copy = ServerV2node::whereKeyNot($node->id)->sole();
        $this->assertSame(0, $copy->show);
        $this->assertNull($copy->node_name);
    }

    /** 各协议保存倍率时去除多余的零，保留有效小数和边界值。 */
    public function testRateNormalizationAcrossAllNodeTypes(): void
    {
        $params = [
            'name' => '测试节点', 'host' => 'node.example.test', 'group_id' => [1],
            'port' => '443', 'server_port' => 443, 'rate' => '000000000000.05',
            'tls' => 0, 'network' => 'tcp', 'protocol' => 'vmess', 'cipher' => 'aes-128-gcm',
            'version' => 2, 'insecure' => 0, 'disable_sni' => 0, 'zero_rtt_handshake' => 0,
            'listen_ip' => '0.0.0.0', 'show' => 0,
        ];
        foreach (['vmess', 'shadowsocks', 'trojan', 'tuic', 'vless', 'hysteria', 'anytls', 'v2node'] as $type) {
            $this->postJson("{$this->path}/$type/save", $params)->assertOk();
            $this->assertDatabaseHas("v2_server_$type", ['rate' => '0.05']);
        }

        $node = ServerV2node::sole();
        foreach ([
            '000000000001' => '1',
            '000000000000' => '0',
            '000000001.50' => '1.5',
            '0.29' => '0.29',
            '00099999999.99' => '99999999.99',
        ] as $rate => $expected) {
            $this->save(['id' => $node->id, 'rate' => $rate])->assertOk();
            $this->assertSame($expected, $node->refresh()->rate);
        }
    }

    /** 只提交倍率，借助其余必填项的报错检查各入口的倍率校验结果。 */
    public function testRateValidationAcrossAllNodeTypes(): void
    {
        foreach (['vmess', 'shadowsocks', 'trojan', 'tuic', 'vless', 'hysteria', 'anytls', 'v2node'] as $type) {
            $url = "{$this->path}/$type/save";
            foreach ([0, 1, '1.00', '99999999.99'] as $rate) {
                $this->postJson($url, compact('rate'))->assertInvalid('name')->assertValid('rate');
            }
            foreach (['-1', '100000000', '1e2', '1.234', 'not-numeric'] as $rate) {
                $this->postJson($url, compact('rate'))->assertInvalid('rate');
            }
            $this->assertDatabaseCount("v2_server_$type", 0);
        }
    }
}
