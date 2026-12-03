<?php

namespace App\Http\Controllers\V2\Server;

use App\Http\Controllers\Controller;
use App\Services\ServerService;
use Illuminate\Http\Request;
use App\Utils\Helper;

class ServerController extends Controller
{
    // 后端获取配置
    public function config(Request $request)
    {
        $token = $request->input('token');
        if (empty($token)) {
            return response()->json([
                'status' => 'fail',
                'message' => 'token is null',
            ]);
        }

        if ($token !== config('v2board.server_token')) {
            return response()->json([
                'status' => 'fail',
                'message' => 'token is error',
            ]);
        }

        $serverService = new ServerService();
        $nodeInfo = $serverService->getServer($request->input('node_id'), 'v2node');
        if (!$nodeInfo) {
            return response()->json([
                'status' => 'fail',
                'message' => 'server is not exist',
            ]);
        }

        $response = [
            'listen_ip' => $nodeInfo->listen_ip,
            'server_port' => $nodeInfo->server_port,
            'network' => $nodeInfo->network,
            'network_settings' => $nodeInfo->network_settings,
            'trusted_x_forwarded_for'=> $nodeInfo->trusted_x_forwarded_for,
            'protocol' => $nodeInfo->protocol,
            'tls' => $nodeInfo->tls,
            'tls_settings' => $nodeInfo->tls_settings,
            'encryption' => $nodeInfo->encryption,
            'encryption_settings' => $nodeInfo->encryption_settings,
            'flow' => $nodeInfo->flow,
            'cipher' => $nodeInfo->cipher,
            'congestion_control' => $nodeInfo->congestion_control,
            'zero_rtt_handshake' => $nodeInfo->zero_rtt_handshake ? true : false,
            'up_mbps' => $nodeInfo->up_mbps,
            'down_mbps' => $nodeInfo->down_mbps,
            'obfs' => $nodeInfo->obfs,
            'obfs_password' => $nodeInfo->obfs_password,
            'padding_scheme' => $nodeInfo->padding_scheme
        ];

        if ($nodeInfo->cipher === '2022-blake3-aes-128-gcm') {
            $response['server_key'] = Helper::getServerKey($nodeInfo->created_at, 16);
        }

        if ($nodeInfo->cipher === '2022-blake3-aes-256-gcm') {
            $response['server_key'] = Helper::getServerKey($nodeInfo->created_at, 32);
        }

        if ($nodeInfo->up_mbps == 0 && $nodeInfo->down_mbps == 0) {
            $response['ignore_client_bandwidth'] = true;
        } else {
            $response['ignore_client_bandwidth'] = false;
        }

        $response['base_config'] = [
            'push_interval' => (int)config('v2board.server_push_interval', 60),
            'pull_interval' => (int)config('v2board.server_pull_interval', 60),
            'node_report_min_traffic' => (int)config('v2board.server_node_report_min_traffic', 0),
            'device_online_min_traffic' => (int)config('v2board.server_device_online_min_traffic', 0)
        ];

        if ($nodeInfo['route_id']) {
            $response['routes'] = $serverService->getRoutes($nodeInfo['route_id']);
        }

        $rsp = json_encode($response);
        $eTag = sha1($rsp);

        // 不使用 abort(304)，避免异常路径
        if ($request->header('If-None-Match') === $eTag) {
            return response('', 304)->header('ETag', "\"{$eTag}\"");
        }

        return response($response)->header('ETag', "\"{$eTag}\"");
    }
}
