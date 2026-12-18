<?php

namespace Tests\Unit;

use App\Payments\StripeWepay;
use Illuminate\Http\Request;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class StripeWepayTest extends TestCase
{
    private const CONFIG = [
        'currency' => 'CNY',
        'stripe_sk_live' => 'sk_test_example',
        'stripe_webhook_key' => 'whsec_example',
    ];

    /** 通过 Stripe SDK 组装请求，拦截 HTTP 调用并返回模拟支付意图。 */
    private function payWithNextAction(?array $action): array
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('request')
            ->willReturnCallback(function ($method, $url, $headers, $params) use ($action) {
                $this->assertSame('post', $method);
                $this->assertSame('https://api.stripe.com/v1/payment_intents', $url);
                $this->assertSame(['wechat_pay'], $params['payment_method_types']);
                $this->assertSame('wechat_pay', $params['payment_method_data']['type']);
                $this->assertSame('web', $params['payment_method_options']['wechat_pay']['client']);
                $this->assertSame('true', $params['confirm']);
                $this->assertSame(1234, $params['amount']);
                $this->assertSame('cny', $params['currency']);
                $this->assertSame('ORDER123', $params['metadata']['out_trade_no']);
                return [json_encode([
                    'id' => 'pi_test',
                    'object' => 'payment_intent',
                    'next_action' => $action,
                ]), 200, []];
            });

        ApiRequestor::setHttpClient($client);
        try {
            return (new StripeWepay(self::CONFIG))->pay([
                'user_id' => 7,
                'trade_no' => 'ORDER123',
                'total_amount' => 1234,
                'return_url' => 'https://panel.test/paid',
            ]);
        } finally {
            ApiRequestor::setHttpClient(null);
        }
    }

    /** 前端需要微信二维码原始内容，不使用 Stripe 返回的图片地址。 */
    public function testWebPaymentReturnsQrCodeData(): void
    {
        $result = $this->payWithNextAction([
            'type' => 'wechat_pay_display_qr_code',
            'wechat_pay_display_qr_code' => [
                'data' => 'weixin://wxpay/test',
                'image_data_url' => 'data:image/png;base64,example',
            ],
        ]);
        $this->assertSame(['type' => 0, 'data' => 'weixin://wxpay/test'], $result);
    }

    /** Stripe 未返回二维码时应报告网关错误。 */
    public function testMissingQrCodeFails(): void
    {
        try {
            $this->payWithNextAction(null);
            $this->fail('Expected a gateway error.');
        } catch (HttpException $exception) {
            $this->assertSame(502, $exception->getStatusCode());
        }
    }

    /** 使用测试密钥对原始请求体签名，交给 Stripe SDK 验签。 */
    private function notify(string $type, array $object, string $secret = self::CONFIG['stripe_webhook_key']): array|false
    {
        $body = json_encode(['object' => 'event', 'type' => $type, 'data' => ['object' => $object]]);
        $timestamp = time();
        $signature = hash_hmac('sha256', "{$timestamp}.{$body}", $secret);
        $this->app->instance('request', Request::create('/notify', 'POST', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        ], $body));

        return (new StripeWepay(self::CONFIG))->notify([]);
    }

    /** 新版支付意图和旧版 Charge 回调都应返回订单号及对应交易 ID。 */
    public function testSignedPaymentIntentAndLegacyCharge(): void
    {
        $intent = [
            'object' => 'payment_intent', 'id' => 'pi_test', 'status' => 'succeeded',
            'metadata' => ['out_trade_no' => 'ORDER123'],
        ];
        $this->assertSame(['trade_no' => 'ORDER123', 'callback_no' => 'pi_test'],
            $this->notify('payment_intent.succeeded', $intent));

        $charge = [
            'object' => 'charge', 'id' => 'ch_test', 'status' => 'succeeded',
            'source' => ['object' => 'source', 'metadata' => ['out_trade_no' => 'ORDER123']],
        ];
        $this->assertSame(['trade_no' => 'ORDER123', 'callback_no' => 'ch_test'],
            $this->notify('charge.succeeded', $charge));
    }

    /** 验签失败、状态异常或缺少订单号时不得入账。 */
    public function testInvalidNotificationsAreRejected(): void
    {
        $intent = [
            'object' => 'payment_intent', 'id' => 'pi_test', 'status' => 'succeeded',
            'metadata' => ['out_trade_no' => 'ORDER123'],
        ];
        $this->assertFalse($this->notify('payment_intent.succeeded', $intent, 'wrong-secret'));
        $this->assertFalse($this->notify('payment_intent.processing', $intent));
        $this->assertFalse($this->notify('payment_intent.succeeded', ['status' => 'processing'] + $intent));
        unset($intent['metadata']);
        $this->assertFalse($this->notify('payment_intent.succeeded', $intent));
    }
}
