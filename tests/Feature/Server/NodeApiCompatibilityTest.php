<?php

namespace Tests\Feature\Server;

use App\Jobs\StatServerJob;
use App\Jobs\StatUserJob;
use App\Jobs\TrafficFetchJob;
use App\Utils\CacheKey;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MessagePack\BufferUnpacker;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class NodeApiCompatibilityTest extends TestCase
{
    private const NODE_QUERY = '?token=node-test-token&node_type=v2node&node_id=1';
    private const SUBSCRIPTION = '/api/v1/client/subscribe';
    private const CLIENT_UUID = '11223344-5566-4788-8899-001122334455';

    /** 建立节点、可订阅用户和受限用户的测试数据。 */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.debug' => false,
            'cache.default' => 'array',
            'cache.stores.redis.driver' => 'array',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'v2board.server_token' => 'node-test-token',
            'v2board.server_pull_interval' => 60,
            'v2board.show_subscribe_method' => 0,
            'v2board.show_info_to_server_enable' => 0,
        ]);
        $this->createTables();

        DB::table('v2_server_v2node')->insert([
            'id' => 1,
            'group_id' => '[7]',
            'name' => 'Test Node',
            'host' => 'node.example.test',
            'listen_ip' => '0.0.0.0',
            'port' => '443',
            'server_port' => 8443,
            'protocol' => 'shadowsocks',
            'cipher' => 'aes-128-gcm',
            'network' => 'tcp',
            'rate' => '1',
            'show' => 1,
        ]);

        $user = [
            'uuid' => self::CLIENT_UUID,
            'group_id' => 7,
            'u' => 10,
            'd' => 20,
            'transfer_enable' => 1000,
            'device_limit' => 2,
        ];
        DB::table('v2_user')->insert([
            $user + ['id' => 1, 'token' => 'subscriber', 'verification_status' => 2],
            $user + ['id' => 2, 'token' => 'restricted', 'verification_status' => 3],
        ]);
    }

    /** 验证节点配置、ETag 和现有条件请求行为。 */
    public function testNodeConfiguration(): void
    {
        $path = '/api/v2/server/config' . self::NODE_QUERY;
        $config = $this->get($path)->assertOk()
            ->assertJsonPath('server_port', 8443)
            ->assertJsonPath('protocol', 'shadowsocks')
            ->assertJsonPath('base_config.pull_interval', 60);
        $eTag = '"' . sha1($config->getContent()) . '"';
        $config->assertHeader('ETag', $eTag);

        $this->get($path, ['If-None-Match' => trim($eTag, '"')])
            ->assertNoContent(304)
            ->assertHeader('ETag', $eTag);

        $legacyPath = '/api/v1/server/UniProxy/config' . self::NODE_QUERY;
        $legacy = $this->get($legacyPath)->assertOk()
            ->assertJsonPath('server_port', 8443);
        $this->get($legacyPath, ['If-None-Match' => $legacy->headers->get('ETag')])
            ->assertNoContent(304);
    }

    /** 验证节点配置的鉴权失败和节点不存在仍返回原有响应。 */
    public function testNodeConfigurationReturnsBusinessErrors(): void
    {
        $path = '/api/v2/server/config';

        $this->get($path)->assertOk()
            ->assertExactJson(['status' => 'fail', 'message' => 'token is null']);
        $this->get($path . '?token=invalid')->assertOk()
            ->assertExactJson(['status' => 'fail', 'message' => 'token is error']);
        $this->get($path . '?token=node-test-token&node_id=999')->assertOk()
            ->assertExactJson(['status' => 'fail', 'message' => 'server is not exist']);
    }

    /** 验证用户列表的 JSON 与 MessagePack 格式及各自的条件请求。 */
    public function testNodeUserListFormatsAndConditionalResponses(): void
    {
        $path = '/api/v1/server/UniProxy/user' . self::NODE_QUERY;
        $expected = ['users' => [['id' => 1, 'uuid' => self::CLIENT_UUID, 'device_limit' => 2]]];
        $memoryLimit = ini_get('memory_limit');

        try {
            $json = $this->get($path)->assertOk()->assertExactJson($expected);
            $binaryHeaders = ['X-Response-Format' => 'msgpack'];
            $binary = $this->get($path, $binaryHeaders)->assertOk()
                ->assertHeader('Content-Type', 'application/x-msgpack');
            $this->assertSame($expected, (new BufferUnpacker($binary->getContent()))->unpack());
            $this->assertNotSame($json->headers->get('ETag'), $binary->headers->get('ETag'));

            $this->get($path, ['If-None-Match' => $json->headers->get('ETag')])->assertNoContent(304);
            $this->get($path, $binaryHeaders + ['If-None-Match' => $binary->headers->get('ETag')])
                ->assertNoContent(304);
        } finally {
            ini_set('memory_limit', $memoryLimit);
        }
    }

    /** 验证流量上报鉴权、队列派发和在线计数。 */
    public function testNodeTrafficReport(): void
    {
        Bus::fake();
        $path = '/api/v1/server/UniProxy/push';
        $data = [1 => [100, 200]];

        $this->postJson($path . '?token=invalid', $data)->assertInternalServerError()
            ->assertJsonPath('message', 'token is error');
        Bus::assertNothingDispatched();

        $this->postJson($path . self::NODE_QUERY, $data)->assertOk()->assertExactJson(['data' => true]);
        Bus::assertDispatchedOnce(TrafficFetchJob::class);
        Bus::assertDispatchedOnce(StatUserJob::class);
        Bus::assertDispatchedOnce(StatServerJob::class);
        $this->assertSame(1, Cache::get(CacheKey::get('SERVER_V2NODE_ONLINE_USER', 1)));
    }

    /** 验证订阅鉴权及通用、Clash 和 sing-box 格式。 */
    public function testSubscriptionFormats(): void
    {
        $this->get(self::SUBSCRIPTION . '?token=invalid')->assertForbidden();
        $path = self::SUBSCRIPTION . '?token=subscriber';

        $general = $this->get($path . '&flag=general')->assertOk();
        $uri = base64_decode($general->getContent(), true);
        $this->assertStringStartsWith('ss://', $uri);
        $this->assertStringContainsString('@node.example.test:443#Test%20Node', $uri);

        $clash = $this->get($path . '&flag=clash')->assertOk();
        $this->assertSame('node.example.test', Yaml::parse($clash->getContent())['proxies'][0]['server']);

        $this->get($path . '&flag=sing-box%201.12.0')->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonFragment(['type' => 'shadowsocks', 'server' => 'node.example.test', 'server_port' => 443]);
    }

    /** 创建真实路由查询所需的最小数据表。 */
    private function createTables(): void
    {
        Schema::create('v2_user', function (Blueprint $table): void {
            $table->increments('id');
            $table->string('token')->unique();
            $table->string('uuid');
            $table->integer('group_id');
            $table->integer('verification_status');
            $table->integer('u');
            $table->integer('d');
            $table->integer('transfer_enable');
            $table->boolean('banned')->default(false);
            $table->integer('expired_at')->nullable();
            $table->integer('speed_limit')->nullable();
            $table->integer('device_limit')->nullable();
        });

        foreach (['shadowsocks', 'vmess', 'trojan', 'tuic', 'hysteria', 'vless', 'anytls'] as $protocol) {
            Schema::create('v2_server_' . $protocol, function (Blueprint $table): void {
                $table->integer('sort')->nullable();
            });
        }

        Schema::create('v2_server_v2node', function (Blueprint $table): void {
            $table->increments('id');
            foreach (['group_id', 'route_id', 'name', 'host', 'listen_ip', 'port', 'protocol', 'cipher', 'network', 'obfs', 'rate'] as $column) {
                $table->string($column)->nullable();
            }
            $table->integer('server_port');
            $table->boolean('show');
            foreach (['sort', 'parent_id', 'tls', 'created_at', 'updated_at'] as $column) {
                $table->integer($column)->nullable();
            }
        });
    }
}
