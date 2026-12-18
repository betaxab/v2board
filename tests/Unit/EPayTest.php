<?php

namespace Tests\Unit;

use App\Payments\EPay;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class EPayTest extends TestCase
{
    private const ORDER = [
        'trade_no' => 'ORDER123',
        'total_amount' => 1234,
        'notify_url' => 'https://panel.test/notify',
        'return_url' => 'https://panel.test/#/order/ORDER123',
    ];

    private const CONFIG = [
        'url' => 'https://gateway.test/mapi.php',
        'pid' => '1001',
        'key' => 'test-key',
        'mapi' => '1',
        'type' => 'alipay',
    ];

    /** 普通模式应返回签名后的收银台链接，无需服务器代为下单。 */
    public function testSubmitRedirectsToCashier(): void
    {
        Http::fake();
        $payment = new EPay(['mapi' => '0', 'url' => 'https://gateway.test/submit.php'] + self::CONFIG);
        $result = $payment->pay(self::ORDER);

        Http::assertNothingSent();
        $this->assertSame(1, $result['type']);
        $this->assertStringStartsWith('https://gateway.test/submit.php?', $result['data']);
        parse_str(parse_url($result['data'], PHP_URL_QUERY), $params);
        $this->assertSame(self::ORDER['return_url'], $params['return_url']);
        $this->assertArrayNotHasKey('clientip', $params);
        $this->assertSame(md5('money=12.34&name=ORDER123&notify_url=https://panel.test/notify'
            . '&out_trade_no=ORDER123&pid=1001&return_url=https://panel.test/#/order/ORDER123&type=alipaytest-key'), $params['sign']);
    }

    /** MAPI 应校验证书、限制请求时间并优先使用网关返回的支付链接。 */
    public function testMapiPostsSignedFormWithTlsVerification(): void
    {
        request()->headers->remove('User-Agent');
        request()->server->set('REMOTE_ADDR', '192.0.2.1');
        Http::fake(function ($request, $options) {
            $this->assertTrue($options['verify']);
            $this->assertFalse($options['allow_redirects']);
            $this->assertSame(5, $options['connect_timeout']);
            $this->assertSame(15, $options['timeout']);
            $this->assertSame('POST', $request->method());
            $this->assertSame(self::CONFIG['url'], $request->url());
            $this->assertTrue($request->hasHeader('User-Agent', 'V2Board'));
            $this->assertTrue($request->isForm());
            $this->assertSame('192.0.2.1', $request['clientip']);
            $this->assertSame('https://panel.test/paid', $request['return_url']);
            $this->assertSame(md5('clientip=192.0.2.1&money=12.34&name=ORDER123&notify_url=https://panel.test/notify'
                . '&out_trade_no=ORDER123&pid=1001&return_url=https://panel.test/paid&type=alipaytest-key'), $request['sign']);
            return Http::response(['code' => '1', 'payurl' => 'https://gateway.test/pay', 'urlscheme' => 'alipays://pay']);
        });

        $payment = new EPay(['return_url' => 'https://panel.test/paid'] + self::CONFIG);
        $this->assertSame(['type' => 1, 'data' => 'https://gateway.test/pay'], $payment->pay(self::ORDER));
    }

    /** 没有支付链接时，MAPI 依次使用应用跳转链接和二维码。 */
    public function testMapiFallsBackToSchemeThenQrCode(): void
    {
        Http::fakeSequence()
            ->push(['code' => 1, 'urlscheme' => 'alipays://pay', 'qrcode' => 'qr'])
            ->push(['code' => 1, 'qrcode' => 'qr']);
        $payment = new EPay(self::CONFIG);
        $this->assertSame(['type' => 1, 'data' => 'alipays://pay'], $payment->pay(self::ORDER));
        $this->assertSame(['type' => 0, 'data' => 'qr'], $payment->pay(self::ORDER));
    }

    /** 连接失败、HTTP 错误和无效响应都不能被当成支付成功。 */
    public function testMapiRejectsGatewayFailures(): void
    {
        Http::fakeSequence()
            ->pushFailedConnection()
            ->push(['code' => 1, 'payurl' => 'https://gateway.test/pay'], 503)
            ->push('invalid JSON')
            ->push(['code' => 1]);
        $payment = new EPay(self::CONFIG);
        for ($i = 0; $i < 4; $i++) {
            try {
                $payment->pay(self::ORDER);
                $this->fail('Expected a gateway error.');
            } catch (HttpException $exception) {
                $this->assertSame(502, $exception->getStatusCode());
            }
        }
    }
}
