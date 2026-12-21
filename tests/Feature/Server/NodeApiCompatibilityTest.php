<?php

namespace Tests\Feature\Server;

use App\Jobs\StatServerJob;
use App\Jobs\StatUserJob;
use App\Jobs\TrafficFetchJob;
use App\Models\User;
use App\Services\ServerService;
use App\Utils\CacheKey;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Redis;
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
            'node_name' => 'Traffic only',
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
        $nodes = (new ServerService())->getAvailableV2node(User::findOrFail(1));
        $this->assertArrayNotHasKey('node_name', $nodes[0]);
        $path = '/api/v2/server/config' . self::NODE_QUERY;
        $config = $this->get($path)->assertOk()
            ->assertJsonMissingPath('node_name')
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
            ->assertJsonMissingPath('node_name')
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
        Redis::shouldReceive('get')->once()->with(CacheKey::TRAFFIC_SEQUENCE)->andReturn('0');
        Redis::shouldReceive('incr')->once()->with(CacheKey::TRAFFIC_SEQUENCE)->andReturn(1);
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
        $this->assertStringNotContainsString('Traffic%20only', $uri);
        $this->assertStringContainsString('@node.example.test:443#Test%20Node', $uri);

        $clash = $this->get($path . '&flag=clash')->assertOk()->assertDontSee('Traffic only');
        $this->assertSame('node.example.test', Yaml::parse($clash->getContent())['proxies'][0]['server']);

        $this->get($path . '&flag=sing-box%201.13.0')->assertOk()
            ->assertDontSee('Traffic only')->assertHeader('Content-Type', 'application/json')
            ->assertJsonFragment(['type' => 'shadowsocks', 'server' => 'node.example.test', 'server_port' => 443]);
    }

    public function testSingboxDoesNotReplaceSubscriptionWithDirectOnlyConfig(): void
    {
        foreach ([['network' => 'xhttp'], ['protocol' => 'hysteria', 'network' => 'tcp']] as $node) {
            DB::table('v2_server_v2node')->update($node);
            $this->getJson(self::SUBSCRIPTION . '?token=subscriber&flag=sing-box%201.14.10')
                ->assertStatus(503)
                ->assertJsonPath('message', 'No compatible sing-box nodes available');
        }
    }

    /** 混合客户端标识应选择真实客户端，显式 flag 则优先于 User-Agent。 */
    public function testSubscriptionClientDetection(): void
    {
        DB::table('v2_server_v2node')->update(['name' => 'HK-01']);
        $path = self::SUBSCRIPTION . '?token=subscriber&emoji=1';
        $hiddify = ['User-Agent' => 'HiddifyNext/2.5.7 (windows) like ClashMeta v2ray sing-box'];
        $body = $this->get($path, $hiddify)->assertOk()->assertHeader('Profile-Title')->getContent();
        $this->assertStringContainsString('#🇭🇰 HK-01', rawurldecode(base64_decode($body, true)));

        foreach ([
            'meta' => $hiddify['User-Agent'],
            'clashmeta' => $hiddify['User-Agent'],
            'verge' => 'Clash-Verge/v2.4.0',
            'clashverge' => 'Clash-Verge/v2.4.0',
            'clash-verge' => 'Clash-Verge/v2.4.0',
            'flclash' => 'FlClash/v0.8.88',
            'nyanpasu' => 'Clash-Nyanpasu/v1.9.9',
            'stash' => 'Stash/3.1.0',
        ] as $flag => $agent) {
            $yaml = $this->get($path . '&flag=' . $flag, ['User-Agent' => $agent])->assertOk()->getContent();
            $this->assertSame('🇭🇰 HK-01', Yaml::parse($yaml)['proxies'][0]['name']);
        }
        $flclash = ['User-Agent' => 'FlClash/v0.8.88 clash-verge Platform/windows'];
        $yaml = $this->get($path, $flclash)->assertOk()->getContent();
        $this->assertSame('node.example.test', Yaml::parse($yaml)['proxies'][0]['server']);

        $this->get($path . '&flag=shadowsocks')->assertOk()->assertJsonPath('servers.0.remarks', '🇭🇰 HK-01');
        $this->get($path, ['User-Agent' => 'SFI/1.12.1 (Build 1; sing-box 1.13.0)'])
            ->assertOk()->assertJsonFragment(['tag' => '🇭🇰 HK-01', 'domain_resolver' => 'local']);
    }

    public function testSingboxRequiresCoreVersion113OrLater(): void
    {
        $path = self::SUBSCRIPTION . '?token=subscriber';
        foreach ([
            ['sing-box 1.12.99', 'sing-box/1.14.10'],
            ['singbox/v1.11.3', 'generic-client'],
            ['sing', 'SFI/1.14.0 (Build 1; sing-box 1.12.0)'],
            [null, 'sing-box/1.10.7'],
        ] as [$flag, $agent]) {
            $url = $flag === null ? $path : $path . '&flag=' . rawurlencode($flag);
            $this->get($url, ['User-Agent' => $agent])->assertStatus(400)
                ->assertExactJson(['message' => 'Please upgrade sing-box to version 1.13 or later.']);
        }

        $this->get($path . '&flag=sing-box%201.13', ['User-Agent' => 'sing-box/1.12.0'])
            ->assertOk()->assertJsonFragment(['domain_resolver' => 'local']);
    }

    /** 首段已识别的客户端不应被后续兼容声明覆盖。 */
    public function testSubscriptionPrefersFirstUserAgentToken(): void
    {
        $path = self::SUBSCRIPTION . '?token=subscriber';
        foreach ([
            'Shadowrocket/2615 (compatible; sing-box 1.12.0)' => 'STATUS=',
            'Passwall/1.0;sing-box 1.12.0' => 'ss://',
            'Passwall/1.0 (like FlClash HiddifyNext)' => 'ss://',
        ] as $agent => $prefix) {
            $body = $this->get($path, ['User-Agent' => $agent])->assertOk()->assertHeaderMissing('Profile-Title')->getContent();
            $this->assertStringStartsWith($prefix, base64_decode($body, true) ?: '', $agent);
        }
        $stash = $this->get($path, ['User-Agent' => 'Stash/3.1.0; sing-box 1.12.0'])->assertOk();
        $this->assertSame('Test Node', Yaml::parse($stash->getContent())['proxies'][0]['name']);
    }

    /** sing 和 singbox 作为完整别名生效，未知客户端仍收到旧版订阅提示。 */
    public function testSingboxAliasesAndLegacyFallback(): void
    {
        $path = self::SUBSCRIPTION . '?token=subscriber';
        foreach (['sing', 'singbox', 'singbox 1.14.10', 'SingBox/1.13.0', 'sing/v1.13.0'] as $alias) {
            $this->get($path . '&flag=' . rawurlencode($alias), ['User-Agent' => 'HiddifyNext/2.5.7'])
                ->assertOk()->assertJsonFragment(['type' => 'shadowsocks', 'server' => 'node.example.test']);
        }

        $this->get($path, ['User-Agent' => 'SingBox/1.13.0'])
            ->assertOk()->assertJsonFragment(['domain_resolver' => 'local']);

        $legacy = $this->get($path . '&flag=legacy')->assertOk()->getContent();
        $this->assertStringContainsString('不受支持的客户端', rawurldecode(base64_decode($legacy, true)));
        foreach (['Browsing/1.0', 'UnknownClient/2.0', ''] as $agent) {
            $this->assertSame($legacy, $this->get($path, ['User-Agent' => $agent])->assertOk()->getContent(), $agent);
        }
    }

    /** 旧版本仅返回升级提示，符合最低版本要求后下发真实节点。 */
    public function testSubscriptionVersionCheck(): void
    {
        $path = self::SUBSCRIPTION . '?token=subscriber';
        $old = $this->get($path, ['User-Agent' => 'Clash-Verge/v2.3.9'])->assertOk()->getContent();
        $this->assertStringNotContainsString('node.example.test', $old);
        $this->assertStringNotContainsString(self::CLIENT_UUID, $old);
        $this->assertStringContainsString('Clash 版本太低已失效', $old);
        $this->assertCount(9, Yaml::parse($old)['proxies']);
        $this->get($path, ['User-Agent' => 'Clash-Verge/v2.4.0'])->assertOk()->assertSee('node.example.test');
        $this->get($path . '&flag=loon')->assertOk()->assertSee('Loon 版本太低已失效')->assertDontSee('node.example.test');
        $this->get($path, ['User-Agent' => 'Loon/852'])->assertOk()
            ->assertDontSee('node.example.test')
            ->assertSee(',1,auto,"00000000-0000-0000-0000-000000000000",transport=tcp,', false);
        $this->get($path, ['User-Agent' => 'Loon/853'])->assertOk()->assertSee('node.example.test');
    }

    /** 同一请求头下，各订阅格式只应用自身的版本限制。 */
    public function testClientVersionChecksAreIndependent(): void
    {
        $path = self::SUBSCRIPTION . '?token=subscriber&flag=';
        $verge = ['User-Agent' => 'Clash-Verge/v2.3.9'];
        $this->get($path . 'clash', $verge)->assertOk()->assertSee('node.example.test');
        foreach (['clash-verge', 'clashmeta'] as $flag) {
            $this->get($path . $flag, $verge)->assertOk()->assertDontSee('node.example.test')->assertSee('Clash 版本太低已失效');
        }
        $this->get($path . 'clash', ['User-Agent' => 'ClashX/1.118.0'])->assertOk()->assertSee('本客户端由于过时已终止支持');
        $this->get($path . 'flclash', ['User-Agent' => 'FlClash/v0.6.9'])->assertOk()->assertSee('Clash 版本太低已失效');
        $this->get($path . 'stash', ['User-Agent' => 'Stash/3.0.9'])->assertOk()->assertSee('Stash 版本太低已失效');
        foreach (['clash-verge', 'nyanpasu', 'flclash', 'stash'] as $flag) {
            $this->get($path . $flag, ['User-Agent' => 'generic'])->assertOk()
                ->assertDontSee('node.example.test')->assertDontSee(self::CLIENT_UUID)->assertSee('版本太低已失效');
        }
    }

    /** 旧版客户端只收到各自的提示，支持的版本可正常获得真实节点。 */
    public function testClientSpecificUpgradeNotices(): void
    {
        $path = self::SUBSCRIPTION . '?token=subscriber';
        foreach ([
            ['Shadowrocket/2614', 'Shadowrocket/2615', 'Shadowrocket 版本太低已失效', true],
            ['v2rayN/5.29', 'v2rayN/5.30', 'V2rayN 已过期失效', true],
            ['v2rayN/5.29 (Windows)', 'v2rayN/5.30 (Windows)', 'V2rayN 已过期失效', true],
            ['v2rayNG/1.7.19', 'v2rayNG/1.7.20', 'V2rayNG 已过期失效', true],
            ['v2rayNG/1.7.19 Android', 'v2rayNG/1.10.0', 'V2rayNG 已过期失效', true],
            ['v2rayNG/1.6.0', 'v2rayNG/1.20.1 Android', 'V2rayNG 已过期失效', true],
            ['Quantumult%20X/1.5.9', 'Quantumult X/1.6.0', 'Quantumult X 版本太低已失效', false],
            ['Surge iOS/3429', 'Surge iOS/3430', 'Surge 已过期失效', false],
            ['Surge Mac/3121', 'Surge Mac/3122', 'Surge 已过期失效', false],
            ['Surfboard Profile Fetcher', 'Surfboard', 'Surfboard太旧已终止支持', false],
        ] as [$old, $current, $notice, $encoded]) {
            $body = $this->get($path, ['User-Agent' => $old])->assertOk()->getContent();
            $body = $encoded ? rawurldecode(base64_decode($body, true)) : $body;
            $this->assertStringContainsString($notice, $body, $old);
            $this->assertStringNotContainsString('node.example.test', $body, $old);
            $this->assertStringNotContainsString(self::CLIENT_UUID, $body, $old);
            $this->assertStringNotContainsString('$subscribe_info', $body, $old);

            $body = $this->get($path, ['User-Agent' => $current])->assertOk()->getContent();
            $this->assertStringContainsString('node.example.test', base64_decode($body, true) ?: $body, $current);
        }
    }

    public function testSingboxVerifiesRemoteCertificatesAndRejectsUnusablePins(): void
    {
        Schema::table('v2_server_v2node', fn (Blueprint $table) => $table->text('tls_settings')->nullable());
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $csr = openssl_csr_new(['commonName' => 'node.example.test'], $key);
        $cert = openssl_csr_sign($csr, null, $key, 1);
        openssl_x509_export($cert, $pem);
        $settings = [
            'cert_mode' => 'remote',
            'server_name' => 'node.example.test',
            'tls_cert' => $pem . 'PRIVATE MATERIAL',
            'tls_key' => 'PRIVATE MATERIAL',
            'allow_insecure' => 1,
            'pinned_peer_cert_sha256' => openssl_x509_fingerprint($cert, 'sha256'),
        ];
        $table = DB::table('v2_server_v2node');
        $table->update(['protocol' => 'trojan', 'tls' => 1, 'tls_settings' => json_encode($settings)]);
        $path = self::SUBSCRIPTION . '?token=subscriber&flag=sing-box%20';
        $publicKey = openssl_pkey_get_details($key)['key'];
        $der = base64_decode(implode('', array_slice(explode("\n", trim($publicKey)), 1, -1)), true);
        $pin = base64_encode(hash('sha256', $der, true));
        foreach (['1.13.0', '1.14.10'] as $version) {
            $response = $this->getJson($path . $version)->assertOk();
            $this->assertStringNotContainsString('PRIVATE MATERIAL', $response->getContent());
            $nodes = array_column($response->json('outbounds'), null, 'tag');
            $tls = $nodes['Test Node']['tls'];
            $this->assertFalse($tls['insecure']);
            $this->assertSame([$pin], $tls['certificate_public_key_sha256']);
            $this->assertArrayNotHasKey('certificate', $tls);
        }

        foreach (['tls_cert' => '', 'pinned_peer_cert_sha256' => str_repeat('ab', 32)] as $field => $value) {
            $table->update(['tls_settings' => json_encode([$field => $value] + $settings)]);
            $this->getJson($path . '1.14.10')->assertStatus(503);
        }

        $table->update(['tls_settings' => json_encode(['cert_mode' => 'remote'])]);
        $this->getJson($path . '1.14.10')->assertOk()->assertJsonFragment(['insecure' => false]);
    }

    /** 只含逗号的跳跃端口也需要完整传递给订阅生成器。 */
    public function testSubscriptionPreservesMultiplePorts(): void
    {
        DB::table('v2_server_v2node')->update(['protocol' => 'hysteria2', 'port' => '6000,8000']);
        $path = self::SUBSCRIPTION . '?token=subscriber';
        $yaml = $this->get($path . '&flag=clash')->assertOk()->getContent();
        $node = Yaml::parse($yaml)['proxies'][0];
        $this->assertSame(6000, $node['port']);
        $this->assertSame('6000,8000', $node['ports']);
        $this->get($path . '&flag=sing-box%201.13.0')->assertOk()
            ->assertJsonFragment(['server_ports' => ['6000:6000', '8000:8000']]);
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
            $table->string('node_name')->nullable();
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
