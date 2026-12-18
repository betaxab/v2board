<?php

namespace App\Payments;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class EPay
{
    private $config;

    public function __construct($config)
    {
        $this->config = $config;
    }

    public function form()
    {
        return [
            'url' => [
                'label' => 'URL（submit 或 MAPI 方式选其一）',
                'description' => 'https://xx.co/submit.php（普通）https://xx.co/mapi.php（MAPI 接口）',
                'type' => 'input',
            ],
            'pid' => [
                'label' => 'PID',
                'description' => '',
                'type' => 'input',
            ],
            'key' => [
                'label' => 'KEY',
                'description' => '',
                'type' => 'input',
            ],
            'mapi' => [
                'label' => '使用 MAPI（是填1不是填0）',
                'type' => 'input',
                'description' => '使用 MAPI 接口（是填1，不是填0）'
            ],
            'type' => [
                'label' => '支付方式（使用 MAPI 接口时不得为空）',
                'type' => 'input',
                'description' => '填写其一，例如：alipay,wxpay,qqpay'
            ],
            'return_url' => [
                'label' => '返回网址',
                'description' => '当支付完成后返回的网址，留空使用默认订单网址',
                'type' => 'input',
            ]
        ];
    }

    public function pay($order)
    {
        $useMapi = !empty($this->config['mapi']);
        $params = [
            'money' => $order['total_amount'] / 100,
            'name' => $order['trade_no'],
            'notify_url' => $order['notify_url'],
            'return_url' => !empty($this->config['return_url']) ? $this->config['return_url'] : $order['return_url'],
            'out_trade_no' => $order['trade_no'],
            'pid' => $this->config['pid']
        ];

        if (!empty($this->config['type'])) {
            $params['type'] = $this->config['type'];
        }

        if ($useMapi) {
            if (empty($this->config['type'])) {
                abort(500, "使用 MAPI 接口时必须填写支付方式");
            }
            // 必须传递客户 IP
            $params['clientip'] = request()->ip();
        }

        ksort($params);
        reset($params);
        $str = stripslashes(urldecode(http_build_query($params))) . $this->config['key'];
        $params['sign'] = md5($str);
        $params['sign_type'] = 'MD5';

        if (!$useMapi) {
            return [
                'type' => 1,
                'data' => $this->config['url'] . '?' . http_build_query($params),
            ];
        }

        try {
            $response = Http::asForm()
                ->withUserAgent(request()->userAgent() ?: 'V2Board')
                ->connectTimeout(5)
                ->timeout(15)
                ->withoutRedirecting()
                ->post($this->config['url'], $params);
        } catch (ConnectionException) {
            abort(502, 'Payment gateway request failed');
        }

        if (!$response->successful()) {
            abort(502, 'Payment gateway request failed');
        }
        $result = $response->json();
        if (!isset($result['code'])) {
            abort(502, 'Invalid payment gateway response');
        }
        if (!in_array($result['code'], [1, '1'], true)) {
            abort(500, 'Failed to create order: ' . ($result['msg'] ?? 'Unknown error'));
        }

        foreach (['payurl' => 1, 'urlscheme' => 1, 'qrcode' => 0] as $field => $type) {
            if (is_string($result[$field] ?? null) && trim($result[$field]) !== '') {
                return ['type' => $type, 'data' => $result[$field]];
            }
        }
        abort(502, 'The returned payment method is not supported');
    }

    public function notify($params)
    {
        $sign = $params['sign'];
        unset($params['sign']);
        unset($params['sign_type']);
        ksort($params);
        reset($params);
        $str = stripslashes(urldecode(http_build_query($params))) . $this->config['key'];
        $generateSignature = md5($str);
        if (!hash_equals($generateSignature, $sign)) {
            return false;
        }

        // 强制要求交易状态为成功，避免未支付/处理中状态被误入账
        $tradeStatus = $params['trade_status'] ?? '';
        if ($tradeStatus !== 'TRADE_SUCCESS') {
            return('fail');
        }

        return [
            'trade_no' => $params['out_trade_no'],
            'callback_no' => $params['trade_no']
        ];
    }
}
