<?php

namespace Tests\Feature\Server;

use App\Protocols\Clash;
use App\Protocols\ClashMeta;
use App\Protocols\ClashNyanpasu;
use App\Protocols\ClashVerge;
use App\Protocols\FlClash;
use App\Protocols\General;
use App\Protocols\HiddifyNext;
use App\Protocols\Legacy;
use App\Protocols\Passwall;
use App\Protocols\SagerNet;
use App\Protocols\Shadowrocket;
use App\Protocols\Shadowsocks;
use App\Protocols\SSRPlus;
use App\Protocols\V2rayN;
use App\Protocols\V2rayNG;
use App\Protocols\Loon;
use App\Protocols\QuantumultX;
use App\Protocols\Singbox;
use App\Protocols\Stash;
use App\Protocols\Surfboard;
use App\Protocols\Surge;
use App\Protocols\v2RayTun;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class SubscriptionProtocolsTest extends TestCase
{
    private const USER = [
        'uuid' => '12345678-1234-1234-1234-123456789abc', 'token' => 'test-token',
        'u' => 100, 'd' => 200, 'transfer_enable' => 1073741824, 'expired_at' => null,
    ];

    private const YAML_CLIENTS = [
        Clash::class => 'Clash/1.0',
        ClashMeta::class => 'ClashMetaForAndroid/2.11.15',
        ClashVerge::class => 'Clash-Verge/v2.4.0',
        ClashNyanpasu::class => 'Clash-Nyanpasu/v1.9.9',
        FlClash::class => 'FlClash/v0.8.88 clash-verge Platform/windows',
        Stash::class => 'Stash/3.1.0',
    ];

    /** 创建同时覆盖旧表和统一节点格式的测试数据。 */
    private function servers(): array
    {
        $base = ['host' => 'node.example.test', 'port' => 443, 'type' => 'v2node'];
        return [
            ['id' => 1, 'name' => '香港', 'protocol' => 'shadowsocks', 'cipher' => 'aes-128-gcm',
                'tls' => 3, 'tls_settings' => ['plugin' => 'shadow-tls', 'shadow_tls' => 'sni.test:443;other.test',
                    'shadow_tls_version' => 3, 'shadow_tls_password' => 'secret']] + $base,
            ['id' => 2, 'name' => 'Tokyo', 'type' => 'vmess', 'network' => 'ws', 'tls' => 1,
                'networkSettings' => ['headers' => ['Host' => 'ws.test'], 'path' => '/socket'],
                'tlsSettings' => ['serverName' => 'tls.test', 'allowInsecure' => 1, 'ech' => 'cloudflare',
                    'pinned_peer_cert_sha256' => str_repeat('AB', 32)]] + $base,
            ['id' => 3, 'name' => 'HY2', 'type' => 'hysteria', 'version' => '2',
                'port' => '6000-6999,8000', 'server_name' => 'hy.test', 'insecure' => 1] + $base,
            ['id' => 4, 'name' => 'Any', 'protocol' => 'anytls'] + $base,
            ['id' => 5, 'name' => 'Reality', 'protocol' => 'vless', 'tls' => 2, 'flow' => 'xtls-rprx-vision',
                'tls_settings' => ['public_key' => 'public', 'short_id' => 'abcd']] + $base,
            ['id' => 6, 'name' => 'TUIC', 'protocol' => 'tuic'] + $base,
            ['id' => 7, 'name' => 'US-Trojan', 'protocol' => 'trojan', 'server_name' => 'trojan.test'] + $base,
            ['id' => 8, 'name' => 'KCP', 'protocol' => 'vmess', 'network' => 'kcp', 'tls' => 0] + $base,
            ['id' => 9, 'name' => 'HY1', 'type' => 'hysteria', 'version' => 1, 'up_mbps' => 50, 'down_mbps' => 100] + $base,
            ['id' => 10, 'name' => 'HY1-Unversioned', 'type' => 'hysteria', 'up_mbps' => 50, 'down_mbps' => 100] + $base,
            ['id' => 11, 'name' => 'HY1-V2node', 'protocol' => 'hysteria', 'version' => '1', 'up_mbps' => 50, 'down_mbps' => 100] + $base,
            ['id' => 12, 'name' => 'Native-HY2', 'protocol' => 'hysteria2',
                'tls_settings' => ['server_name' => 'native.test']] + $base,
        ];
    }

    /** 分别验证各客户端的传输参数、证书指纹和策略组。 */
    public function testClashClientsKeepTransportPinsAndGroupMembership(): void
    {
        $servers = $this->servers();
        $servers[0]['name'] = 'HK-01';
        $servers[1]['name'] = 'HK-Relay-JP-01';
        foreach (self::YAML_CLIENTS as $client => $agent) {
            request()->headers->set('User-Agent', $agent);
            $response = (new $client(self::USER, $servers, true))->handle();
            $config = Yaml::parse($response->getContent());
            $nodes = array_column($config['proxies'], null, 'name');
            $this->assertSame('sni.test', $nodes['🇭🇰 HK-01']['plugin-opts']['host']);
            $this->assertSame('ws.test', $nodes['🇯🇵 HK-Relay-JP-01']['ws-opts']['headers']['Host']);
            $this->assertSame('tls.test', $nodes['🇯🇵 HK-Relay-JP-01']['servername']);
            $pin = $client === Stash::class ? 'server-cert-fingerprint' : 'fingerprint';
            $this->assertSame(str_repeat('ab', 32), $nodes['🇯🇵 HK-Relay-JP-01'][$pin]);
            $this->assertSame('6000-6999,8000', $nodes['HY2']['ports']);
            $this->assertSame(self::USER['uuid'], $nodes['HY2'][$client === Stash::class ? 'auth' : 'password']);
            if ($client === Stash::class) {
                $this->assertArrayNotHasKey('ech-opts', $nodes['🇯🇵 HK-Relay-JP-01']);
                $this->assertSame(5, $nodes['TUIC']['version']);
                $this->assertTrue($nodes['HY2']['fast-open']);
                $this->assertArrayNotHasKey('password', $nodes['HY2']);
            } else {
                $this->assertTrue($nodes['🇯🇵 HK-Relay-JP-01']['ech-opts']['enable']);
                $this->assertArrayNotHasKey('auth', $nodes['HY2']);
            }
            $this->assertSame('public', $nodes['Reality']['reality-opts']['public-key']);
            $this->assertSame('trojan.test', $nodes['🇺🇸 US-Trojan']['sni']);
            $this->assertArrayNotHasKey('KCP', $nodes);
            $groups = array_column($config['proxy-groups'], 'proxies', 'name');
            $this->assertCount(2, $groups['Info']);
            $this->assertSame(self::USER['uuid'], $nodes[$groups['Info'][0]]['uuid']);
            $this->assertEmpty(array_intersect($groups['Info'], reset($groups)));
            $this->assertSame('DOMAIN,localhost,DIRECT', $config['rules'][0]);
        }
    }

    /** YAML 节点和策略组都应排除 HY1，保留两种来源的 HY2。 */
    public function testHysteriaVersionsInYamlSubscriptions(): void
    {
        foreach (self::YAML_CLIENTS as $client => $agent) {
            request()->headers->set('User-Agent', $agent);
            $response = (new $client(self::USER, $this->servers()))->handle();
            $config = Yaml::parse($response->getContent());
            $nodes = array_column($config['proxies'], 'type', 'name');
            $this->assertSame('hysteria2', $nodes['HY2']);
            $this->assertSame('hysteria2', $nodes['Native-HY2']);
            $this->assertNotContains('hysteria', $nodes);
            $this->assertStringNotContainsString('HY1', $response->getContent());
        }
    }

    /** 自定义策略组应保留固定项、展开正则、去重，并独立过滤高倍率节点。 */
    public function testCustomClashGroups(): void
    {
        $servers = $this->servers();
        $servers[1]['name'] = 'Tokyo (2X)';
        $client = new class(self::USER, $servers) extends Clash {
            public string $path;

            /** 使用临时模板，避免覆盖本地的自定义订阅文件。 */
            protected function template(string $name, bool $legacy = false): string
            {
                return $this->path;
            }
        };

        $client->path = tempnam(sys_get_temp_dir(), 'clash-');
        try {
            file_put_contents($client->path, Yaml::dump(['proxy-groups' => [
                ['name' => 'Japan', 'proxies' => ['DIRECT', '/Tokyo/', '/Tokyo/']],
                ['name' => 'auto-economy', 'proxies' => ['DIRECT']],
            ]]));
            $groups = Yaml::parse($client->handle()->getContent())['proxy-groups'];
        } finally {
            unlink($client->path);
        }
        $this->assertSame(['DIRECT', 'Tokyo (2X)'], $groups[0]['proxies']);
        $this->assertNotContains('Tokyo (2X)', $groups[1]['proxies']);
        $this->assertContains('香港', $groups[1]['proxies']);
        $this->assertNotContains('KCP', $groups[1]['proxies']);
    }

    /** 新旧 sing-box 都保留 ShadowTLS 内部出站，并按版本输出 ECH 和 AnyTLS。 */
    public function testSingboxKeepsInternalOutboundsOutOfSelectors(): void
    {
        foreach ([
            'sing-box 1.12.0' => true,
            'sing-box/v1.13.0' => true,
            'SFI/1.12.1 (Build 1; sing-box 1.11.3)' => false,
            'sing-box 1.10.0' => false,
            'sing-box' => false,
        ] as $agent => $modern) {
            request()->headers->set('User-Agent', $agent);
            $response = (new Singbox(self::USER, $this->servers()))->handle();
            $nodes = array_column($response->getData(true)['outbounds'], null, 'tag');
            $this->assertSame('shadowtls-1', $nodes['香港']['detour']);
            $this->assertSame('sni.test', $nodes['shadowtls-1']['tls']['server_name']);
            $this->assertContains('香港', $nodes['节点选择']['outbounds']);
            $this->assertNotContains('shadowtls-1', $nodes['自动选择']['outbounds']);
            $this->assertSame('hy.test', $nodes['HY2']['tls']['server_name']);
            $this->assertSame($modern, isset($nodes['Any']));
            $this->assertSame($modern, isset($nodes['Tokyo']['tls']['ech']));
            $this->assertSame($modern, isset($nodes['shadowtls-1']['domain_resolver']));
            $this->assertSame($modern, isset($nodes['HY2']['domain_resolver']));
            $this->assertSame($modern, in_array('Any', $nodes['节点选择']['outbounds'], true));
        }
    }

    /** 按 sing-box 内核版本分别验证两代 Hysteria 的跳跃端口和单端口。 */
    public function testSingboxHysteriaPortHoppingByVersion(): void
    {
        $hy2 = $this->servers()[2];
        $servers = [
            ['name' => 'HY1', 'version' => 1, 'up_mbps' => 50, 'down_mbps' => 100] + $hy2,
            $hy2,
            ['name' => 'Single', 'port' => 443] + $hy2,
        ];
        foreach ([
            'sing-box' => [],
            'sing-box/1.10.7' => [],
            'sing-box 1.11.0' => ['HY2'],
            'sing-box/v1.12.0' => ['HY1', 'HY2'],
        ] as $agent => $hopping) {
            request()->headers->set('User-Agent', $agent);
            $response = (new Singbox(self::USER, $servers))->handle();
            $nodes = array_column($response->getData(true)['outbounds'], null, 'tag');
            foreach (['HY1', 'HY2', 'Single'] as $name) {
                $node = $nodes[$name];
                if (in_array($name, $hopping, true)) {
                    $this->assertSame(['6000:6999', '8000'], $node['server_ports']);
                    $this->assertSame('30s', $node['hop_interval']);
                    $this->assertArrayNotHasKey('server_port', $node);
                } else {
                    $this->assertSame($name === 'Single' ? 443 : 6000, $node['server_port']);
                    $this->assertArrayNotHasKey('server_ports', $node);
                    $this->assertArrayNotHasKey('hop_interval', $node);
                }
            }
        }
    }

    /** 两代 sing-box 都应在填充策略组前过滤不支持的传输和 VLESS 加密。 */
    public function testSingboxFiltersUnsupportedNodesBeforeBuildingGroups(): void
    {
        $base = ['type' => 'v2node', 'host' => 'example.test', 'port' => 443, 'tls' => 0];
        $servers = [
            ['name' => 'KCP', 'type' => 'vmess', 'network' => 'kcp'] + $base,
            ['name' => 'mKCP', 'protocol' => 'vmess', 'network' => 'mKCP'] + $base,
            ['name' => 'VMess XHTTP', 'protocol' => 'vmess', 'network' => 'xhttp'] + $base,
            ['name' => 'VLESS XHTTP', 'protocol' => 'vless', 'network' => 'xhttp'] + $base,
            ['name' => 'SplitHTTP', 'protocol' => 'vless', 'network' => 'splithttp'] + $base,
            ['name' => 'Encrypted', 'protocol' => 'vless', 'encryption' => 'mlkem768x25519plus',
                'encryption_settings' => ['password' => 'sample']] + $base,
            ['name' => 'Plain', 'protocol' => 'vless', 'encryption' => 'none', 'network' => 'tcp'] + $base,
            ['name' => 'Upgrade', 'protocol' => 'vmess', 'network' => 'httpupgrade'] + $base,
        ];
        foreach (['sing-box 1.11.3', 'sing-box 1.12.0'] as $agent) {
            request()->headers->set('User-Agent', $agent);
            $response = (new Singbox(self::USER, $servers))->handle();
            $nodes = array_column($response->getData(true)['outbounds'], null, 'tag');
            $this->assertSame('httpupgrade', $nodes['Upgrade']['transport']['type']);
            foreach (['KCP', 'mKCP', 'VMess XHTTP', 'VLESS XHTTP', 'SplitHTTP', 'Encrypted'] as $name) {
                $this->assertArrayNotHasKey($name, $nodes);
                $this->assertNotContains($name, $nodes['节点选择']['outbounds']);
                $this->assertNotContains($name, $nodes['自动选择']['outbounds']);
            }
            $this->assertContains('Plain', $nodes['自动选择']['outbounds']);
        }
    }

    /** Loon 的 VMess 节点必须依次输出端口、加密方式和带引号的 UUID。 */
    public function testLoonVmessPositionalArguments(): void
    {
        $server = $this->servers()[1];
        foreach ([null, 'auto', 'aes-128-gcm', 'chacha20-poly1305', 'none'] as $security) {
            $server['networkSettings']['security'] = $security;
            $line = Loon::buildVmess(self::USER['uuid'], $server);
            $this->assertStringStartsWith('Tokyo=vmess,node.example.test,443,' . ($security ?? 'auto')
                . ',"' . self::USER['uuid'] . '",', $line);
            $this->assertStringContainsString('transport=ws', $line);
        }
    }

    /** 仅接受单个 Host 的客户端应从数组中取首个有效值，空数组不能中断订阅。 */
    public function testWebSocketHostListsInLineSubscriptions(): void
    {
        foreach ([Loon::class, Surge::class, Surfboard::class, QuantumultX::class] as $client) {
            $builders = ['buildVmess', 'buildTrojan'];
            if ($client !== Surfboard::class) {
                $builders[] = 'buildVless';
            }
            foreach ($builders as $builder) {
                $server = ['host' => 'node.test', 'port' => 443, 'name' => 'WS', 'network' => 'ws', 'tls' => 1];
                $settings = $builder === 'buildVmess' ? 'networkSettings' : 'network_settings';
                $server[$settings] = ['headers' => ['Host' => 'ws.test'], 'path' => '/socket'];
                $expected = $client::$builder(self::USER['uuid'], $server);
                $this->assertStringContainsString('ws.test', $expected);
                $server[$settings]['headers']['Host'] = ['', 'ws.test', 'second.test'];
                $this->assertSame($expected, $client::$builder(self::USER['uuid'], $server));
                $server[$settings]['headers']['Host'] = [];
                $this->assertStringContainsString('/socket', $client::$builder(self::USER['uuid'], $server));
            }
        }
    }

    /** Surge 的 VLESS 加密及 Vision 参数不依赖传输层 TLS。 */
    public function testSurgeVlessEncryptionWithAndWithoutTls(): void
    {
        $server = $this->servers()[4];
        $server['encryption'] = 'mlkem768x25519plus';
        $server['encryption_settings'] = ['mode' => 'native', 'rtt' => '0rtt', 'client_padding' => '80-100', 'password' => 'sample'];
        foreach ([0, 1, 2] as $tls) {
            $server['tls'] = $tls;
            $line = Surge::buildVless(self::USER['uuid'], $server);
            $this->assertStringContainsString('encryption=mlkem768x25519plus.native.0rtt.80-100.sample', $line);
            $this->assertStringContainsString('flow=xtls-rprx-vision', $line);
            $this->assertStringContainsString($tls ? 'tls=true' : 'tls=false', $line);
            $this->assertSame($tls === 2, str_contains($line, 'reality-public-key=public'));
        }
        unset($server['encryption_settings']['password']);
        $this->assertSame('', Surge::buildVless(self::USER['uuid'], $server));
        $server['encryption'] = 'none';
        $this->assertStringNotContainsString('encryption=', Surge::buildVless(self::USER['uuid'], $server));
    }

    /** Surge 和 Surfboard 应同时为 TCP、WebSocket 写入指定的 VMess 加密方式。 */
    public function testVmessEncryptionForSurgeAndSurfboard(): void
    {
        $server = $this->servers()[1];
        foreach ([Surge::class, Surfboard::class] as $client) {
            foreach (['tcp', 'ws'] as $network) {
                $server['network'] = $network;
                foreach (['aes-128-gcm' => 'aes-128-gcm', 'chacha20-poly1305' => 'chacha20-ietf-poly1305'] as $security => $cipher) {
                    $server['networkSettings']['security'] = $security;
                    $line = $client::buildVmess(self::USER['uuid'], $server);
                    $this->assertStringContainsString("encrypt-method={$cipher}", $line);
                }
                $server['networkSettings']['security'] = 'auto';
                $this->assertStringNotContainsString('encrypt-method=', $client::buildVmess(self::USER['uuid'], $server));
            }
        }
    }

    public function testShadowsocksSubscriptionOnlyIncludesPlainShadowsocks(): void
    {
        $servers = $this->servers();
        $servers[] = ['name' => 'Plain SS', 'tls' => 0] + $servers[0];
        $result = (new Shadowsocks(self::USER, $servers))->handle();
        $config = json_decode($result, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['Plain SS'], array_column($config['servers'], 'remarks'));
    }

    /** 检查按行输出的协议过滤、证书指纹和托管订阅链接。 */
    public function testLineSubscriptionsKeepSupportedNodesOnly(): void
    {
        config(['v2board.subscribe_url' => ' https://panel.example.test ', 'v2board.show_subscribe_method' => 0]);
        request()->headers->set('User-Agent', 'Loon/853');
        $loon = (new Loon(self::USER, $this->servers()))->handle()->getContent();
        $this->assertStringContainsString('shadow-tls-sni=sni.test', $loon);
        $this->assertStringContainsString('tls-cert-sha256=' . str_repeat('ab', 32), $loon);
        $this->assertStringContainsString('Any=anytls', $loon);
        $this->assertStringNotContainsString('HY1', $loon);
        $this->assertSame(2, substr_count($loon, '=hysteria2'));
        $this->assertStringNotContainsString('KCP=', $loon);

        request()->headers->set('User-Agent', 'Quantumult%20X/1.6.0');
        $qx = base64_decode((new QuantumultX(self::USER, $this->servers()))->handle()->getContent(), true);
        $this->assertStringContainsString('您无法在本应用上使用全部服务器', $qx);
        $this->assertStringNotContainsString('secret', $qx);
        $this->assertStringNotContainsString('HY1', $qx);
        $this->assertStringContainsString('tag=Tokyo', $qx);
        $this->assertStringContainsString('tag=Any', $qx);

        foreach ([Surge::class, Surfboard::class] as $client) {
            request()->headers->set('User-Agent', $client === Surge::class ? 'Surge iOS/3430' : 'Surfboard');
            $config = (new $client(self::USER, $this->servers(), true))->handle()->getContent();
            $this->assertStringContainsString('https://panel.example.test/api/v1/client/subscribe?token=test-token&emoji=1', $config);
            $this->assertStringContainsString('server-cert-fingerprint-sha256=' . str_repeat('ab', 32), $config);
            $this->assertStringContainsString('Any=anytls', $config);
            $this->assertStringNotContainsString('HY1', $config);
            $this->assertSame($client === Surge::class ? 2 : 0, substr_count($config, '=hysteria2'));
            $this->assertSame($client === Surge::class, str_contains($config, 'TUIC=tuic-v5'));
            $this->assertSame($client === Surge::class, str_contains($config, 'shadow-tls-sni=sni.test'));
        }
    }

    /** 验证混合协议的分享链接、客户端迁移提示和 Shadowrocket 的状态行。 */
    public function testUriClientsHandleMixedNodes(): void
    {
        request()->headers->set('User-Agent', 'Shadowrocket/2615');
        foreach ([General::class, Legacy::class, HiddifyNext::class, Passwall::class, SagerNet::class,
            Shadowrocket::class, SSRPlus::class, V2rayN::class, V2rayNG::class, v2RayTun::class] as $client) {
            $result = (new $client(self::USER, $this->servers()))->handle();
            $body = base64_decode(is_string($result) ? $result : $result->getContent(), true);
            $this->assertStringContainsString('ss://', $body);
            $this->assertStringContainsString('vmess://', $body);
            $this->assertStringNotContainsString('hysteria://', $body);
            $this->assertStringNotContainsString('HY1', $body);
            $this->assertSame(2, substr_count($body, 'hysteria2://'));
            $this->assertStringContainsString('insecure=1&sni=hy.test', $body);
            $this->assertStringContainsString('sni=native.test', $body);
            $this->assertSame(in_array($client, [General::class, Legacy::class], true),
                str_contains(rawurldecode($body), '不受支持的客户端'));
            $this->assertSame($client === Shadowrocket::class, str_starts_with($body, 'STATUS='));
            $this->assertSame($client === Shadowrocket::class, str_contains(rawurldecode($body), '🇺🇸 US-Trojan'));
        }
    }

    /** 检查空订阅、旧选项签名和分享链接的 Emoji 去重。 */
    public function testUriFormatsPreserveOptionsAndEmptySubscriptions(): void
    {
        $this->assertSame('', (new Legacy(self::USER, []))->handle());
        $this->assertSame('', (new General(self::USER, []))->handle());
        $servers = [$this->servers()[0]];
        $servers[0]['name'] = '🇭🇰 香港';
        $body = (new Passwall(self::USER, $servers, true))->handle();
        $this->assertSame(1, substr_count(rawurldecode(base64_decode($body)), '🇭🇰'));
        $response = (new v2RayTun(self::USER, $servers, ['announce' => 'hello']))->handle();
        $this->assertSame('hello', $response->headers->get('announce'));
        $this->assertSame($body, $response->getContent());
    }
}
