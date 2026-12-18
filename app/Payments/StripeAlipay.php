<?php

/**
 * 自己写别抄，抄NMB抄
 */
namespace App\Payments;

use Stripe\PaymentMethod;
use Stripe\PaymentIntent;
use Stripe\Stripe;

class StripeAlipay {
    public function __construct($config)
    {
        $this->config = $config;
    }

    public function form()
    {
        return [
            'currency' => [
                'label' => '货币单位',
                'description' => '',
                'type' => 'input',
            ],
            'stripe_sk_live' => [
                'label' => 'SK_LIVE',
                'description' => '',
                'type' => 'input',
            ],
            'stripe_webhook_key' => [
                'label' => 'WebHook密钥签名',
                'description' => '',
                'type' => 'input',
            ],
            'return_url' => [
                'label' => '返回地址',
                'description' => '支付完成后的返回地址，留空使用默认订单地址',
                'type' => 'input',
            ]
        ];
    }

    public function pay($order)
    {
        $currency = $this->config['currency'];
        $exchange = $this->exchange('CNY', strtoupper($currency));
        if (!$exchange) {
            abort(500, __('Currency conversion has timed out, please try again later'));
        }
        $return_url = $this->config['return_url'];
        if (empty($return_url)) {
            $return_url = $order['return_url'];
        }
        Stripe::setApiKey($this->config['stripe_sk_live']);

        // Create a payment_methods
        $paymentId = PaymentMethod::create([
            'type' => 'alipay',
            'metadata' => [
                'user_id' => $order['user_id'],
                'out_trade_no' => $order['trade_no'],
                'identifier' => ''
            ]
        ]);
        // Create a Payment Intent
        $orderId=substr($order['trade_no'], -17);

        $intent = PaymentIntent::create([
            'payment_method_types' => ['alipay'],
            'amount' => floor($order['total_amount'] * $exchange),
            'currency' => $currency,
            'payment_method' => $paymentId,
            'confirm' => true,
            'statement_descriptor' => "ID#{$orderId}",
            'description' => $order['trade_no'],
            'metadata' => [
                'user_id' => $order['user_id'],
                'out_trade_no' => $order['trade_no'],
                'identifier' => ''
            ],
            'return_url' => $return_url
        ]);
        if (!$intent['next_action']['alipay_handle_redirect']['url']) {
            abort(500, __('Payment gateway request failed'));
        }
        return [
            'type' => 1,
            'data' => $intent['next_action']['alipay_handle_redirect']['url']
        ];
    }

    public function notify($params)
    {
        \Stripe\Stripe::setApiKey($this->config['stripe_sk_live']);
        try {
            $event = \Stripe\Webhook::constructEvent(
                request()->getContent() ?: json_encode($_POST),
                $_SERVER['HTTP_STRIPE_SIGNATURE'],
                $this->config['stripe_webhook_key']
            );
        } catch (\Stripe\Error\SignatureVerification $e) {
            abort(400);
        }

        switch ($event->type) {
            case 'payment_intent.succeeded':
                $object = $event->data->object;
                if ($object->status === 'succeeded') {
                    if (!isset($object->metadata->out_trade_no) && !isset($object->source->metadata)) {
                        die('order error');
                    }
                    $metaData = isset($object->metadata->out_trade_no) ? $object->metadata : $object->source->metadata;

                    $tradeNo = $metaData->out_trade_no;

                    return [
                        'trade_no' => $tradeNo,
                        'callback_no' => $object->id
                    ];
                }
                break;
            // legacy
            case 'charge.succeeded':
                $object = $event->data->object;
                if ($object->status === 'succeeded') {
                    if (!isset($object->metadata->out_trade_no) && !isset($object->source->metadata)) {
                        return('order error');
                    }
                    $metaData = isset($object->metadata->out_trade_no) ? $object->metadata : $object->source->metadata;
                    $tradeNo = $metaData->out_trade_no;
                    return [
                        'trade_no' => $tradeNo,
                        'callback_no' => $object->payment_method_details->alipay->transaction_id
                    ];
                }
                break;
            // checkout
            case 'checkout.session.completed':
                $object = $event->data->object;
                if ($object->payment_status === 'paid') {
                    return [
                        'trade_no' => $object->client_reference_id,
                        'callback_no' => $object->payment_intent
                    ];
                }
                break;
            case 'checkout.session.async_payment_succeeded':
                $object = $event->data->object;
                return [
                    'trade_no' => $object->client_reference_id,
                    'callback_no' => $object->payment_intent
                ];
                break;
            default:
                abort(500, 'event is not support');
        }
        return('success');
    }

    private function exchange($from, $to)
    {
        $result = file_get_contents("https://api.exchangerate-api.com/v4/latest/{$from}");
        $result = json_decode($result, true);
        return $result['rates'][$to];
    }
}
