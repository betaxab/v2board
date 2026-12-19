<?php

namespace App\Http\Controllers\V1\Client;

use App\Http\Controllers\Controller;
use App\Protocols\Clash;
use App\Protocols\ClashMeta;
use App\Protocols\ClashNyanpasu;
use App\Protocols\ClashVerge;
use App\Protocols\FlClash;
use App\Protocols\Legacy;
use App\Protocols\Singbox;
use App\Protocols\Stash;
use App\Services\ServerService;
use App\Services\UserService;
use App\Utils\Helper;
use Illuminate\Http\Request;

class ClientController extends Controller
{
    public function subscribe(Request $request)
    {
        $flag = strtolower((string) ($request->input('flag') ?? $request->userAgent()));
        $user = $request->user;
        // account not expired and is not banned.
        $userService = new UserService();
        if ($userService->isAvailable($user)) {
            $serverService = new ServerService();
            $protocol = $this->resolveProtocol($flag);
            $servers = $serverService->getAvailableServers($user, $protocol === Singbox::class);
            // sing-box 自行校验证书，不能将固定指纹降级为跳过验证。
            if ($protocol === Singbox::class) {
                return (new Singbox($user, $servers, $request->boolean('emoji')))->handle();
            }

            $handlesSubscribeInfo = in_array($protocol, [
                Clash::class, ClashMeta::class, ClashNyanpasu::class,
                ClashVerge::class, FlClash::class, Stash::class,
            ], true);
            if ($flag && !$handlesSubscribeInfo) {
                $this->setSubscribeInfoToServers($servers, $user);
            }

            $allowInsecureWithoutPin = in_array($protocol, [
                Clash::class, ClashMeta::class, ClashNyanpasu::class, ClashVerge::class,
                FlClash::class,
            ], true);
            foreach ($servers as $key => $server) {
                $type = $server['type'] === 'v2node' ? $server['protocol'] : $server['type'];
                if ($type === 'shadowsocks' || (int)($server['tls'] ?? 1) !== 1) {
                    continue;
                }

                $tlsSettings = $server['tls_settings'] ?? $server['tlsSettings'] ?? [];
                $pcs = $tlsSettings['pinned_peer_cert_sha256'] ?? '';
                $hasPin = is_string($pcs) && trim($pcs) !== '';
                $remoteTls = $server['type'] === 'v2node' && ($tlsSettings['cert_mode'] ?? null) === 'remote';
                if (!$hasPin && !($allowInsecureWithoutPin && $remoteTls)) {
                    continue;
                }

                $fingerprint = Helper::getTlsCertificateFingerprint($server);
                if ($fingerprint !== null) {
                    $tlsSettings['pinned_peer_cert_sha256'] = $fingerprint;
                }
                // Keep self-signed nodes usable on clients without certificate pinning.
                $tlsSettings['allow_insecure'] = 1;
                if ($type === 'vmess') {
                    $tlsSettings['allowInsecure'] = 1;
                }
                $servers[$key]['tls_settings'] = $tlsSettings;
                foreach (['allow_insecure', 'insecure'] as $flagName) {
                    if (array_key_exists($flagName, $server)) {
                        $servers[$key][$flagName] = 1;
                    }
                }
            }

            return (new $protocol($user, $servers, $request->boolean('emoji')))->handle();
        }
    }

    /** 优先匹配客户端首段，首段未命中时才使用完整 User-Agent 的匹配结果。 */
    private function resolveProtocol(string $flag): string
    {
        $flag = trim($flag);
        if ($flag === '') {
            return Legacy::class;
        }
        if (preg_match('~^sing(?:box)?(?:[ /]+v?\d+(?:\.\d+)*\b|$)~', $flag)) {
            return Singbox::class;
        }
        $flag = match ($flag) {
            'meta' => 'clashmeta',
            'verge', 'clashverge' => 'clash-verge',
            default => str_replace('quantumult x', 'quantumult%20x', $flag),
        };
        $firstPart = preg_split('/[\s;]+/', $flag, 2)[0];
        $fallback = null;
        foreach (array_reverse(glob(app_path('Protocols/*.php'))) as $file) {
            $class = 'App\\Protocols\\' . basename($file, '.php');
            $keyword = get_class_vars($class)['flag'];
            if (str_contains($firstPart, $keyword)) {
                return $class;
            }
            if ($fallback === null && str_contains($flag, $keyword)) {
                $fallback = $class;
            }
        }
        return $fallback ?? Legacy::class;
    }

    private function setSubscribeInfoToServers(&$servers, $user)
    {
        if (!isset($servers[0])) return;
        if (!(int)config('v2board.show_info_to_server_enable', 0)) return;
        $useTraffic = $user['u'] + $user['d'];
        $totalTraffic = $user['transfer_enable'];
        $remainingTraffic = Helper::trafficConvert($totalTraffic - $useTraffic);
        $expiredDate = $user['expired_at'] ? date('Y-m-d', $user['expired_at']) : '长期有效';
        $userService = new UserService();
        $resetDay = $userService->getResetDay($user);
        array_unshift($servers, array_merge($servers[0], [
            'name' => "套餐到期：{$expiredDate}",
        ]));
        if ($resetDay) {
            array_unshift($servers, array_merge($servers[0], [
                'name' => "距离下次重置剩余：{$resetDay} 天",
            ]));
        }
        array_unshift($servers, array_merge($servers[0], [
            'name' => "剩余流量：{$remainingTraffic}",
        ]));
    }
}
