<?php

/**
 * 自己写别抄，抄NMB抄
 */
namespace App\Payments;

use Stripe\Event;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Exception\UnexpectedValueException;
use Stripe\PaymentMethod;
use Stripe\StripeClient;
use Stripe\Webhook;

class StripeWepay
{
    private $config;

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
            ]
        ];
    }

    public function pay($order)
    {
        $currency = strtolower($this->config['currency']);
        $exchange = $currency === 'cny' ? 1 : $this->exchange('CNY', strtoupper($currency));
        if (!$exchange) {
            abort(500, __('Currency conversion has timed out, please try again later'));
        }
        $stripe = new StripeClient($this->config['stripe_sk_live']);
        $orderId = substr($order['trade_no'], -17);
        $metadata = [
            'user_id' => $order['user_id'],
            'out_trade_no' => $order['trade_no'],
            'identifier' => '',
        ];

        $intent = $stripe->paymentIntents->create([
            'payment_method_types' => [PaymentMethod::TYPE_WECHAT_PAY],
            'payment_method_data' => [
                'type' => PaymentMethod::TYPE_WECHAT_PAY,
                'metadata' => $metadata,
            ],
            'payment_method_options' => [
                'wechat_pay' => ['client' => 'web'],
            ],
            'amount' => (int) floor($order['total_amount'] * $exchange),
            'currency' => $currency,
            'confirm' => true,
            'statement_descriptor' => "ID#{$orderId}",
            'description' => $order['trade_no'],
            'metadata' => $metadata,
            'return_url' => $order['return_url'],
        ]);

        $qrCode = $intent->next_action->wechat_pay_display_qr_code->data ?? null;
        if (!is_string($qrCode) || trim($qrCode) === '') {
            abort(502, __('Payment gateway request failed'));
        }
        return [
            'type' => 0,
            'data' => $qrCode,
        ];
    }

    public function notify($params)
    {
        $secret = $this->config['stripe_webhook_key'] ?? '';
        if (empty($secret)) {
            return false;
        }

        try {
            $event = Webhook::constructEvent(
                request()->getContent(),
                request()->header('Stripe-Signature', ''),
                $secret
            );
        } catch (SignatureVerificationException | UnexpectedValueException) {
            return false;
        }

        if (!in_array($event->type, [Event::PAYMENT_INTENT_SUCCEEDED, Event::CHARGE_SUCCEEDED], true)) {
            return false;
        }

        $object = $event->data->object;
        // 旧版 Charge 的订单号可能只保存在 Source 上。
        $tradeNo = $object->metadata->out_trade_no ?? $object->source->metadata->out_trade_no ?? null;
        if (($object->status ?? null) !== 'succeeded' || empty($tradeNo) || empty($object->id)) {
            return false;
        }

        return [
            'trade_no' => $tradeNo,
            'callback_no' => $object->id,
        ];
    }

    private function exchange($from, $to)
    {
        $result = file_get_contents("https://api.exchangerate-api.com/v4/latest/{$from}");
        $result = json_decode($result, true);
        return $result['rates'][$to];
    }
}
