<?php

namespace Tests\Feature\Passport;

use App\Services\TurnstileService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TurnstileTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'array',
            'v2board.recaptcha_enable' => 1,
            'v2board.recaptcha_key' => 'test-secret',
            'v2board.register_limit_by_ip_enable' => 0,
        ]);
        Http::preventStrayRequests();
    }

    public function testRegistrationAndEmailRejectMissingAndInvalidTokens(): void
    {
        Http::fake(['*' => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);

        foreach (['auth/register', 'comm/sendEmailVerify'] as $route) {
            $payload = ['email' => 'user@example.test', 'password' => 'password'];
            foreach ([$payload, $payload + ['recaptcha_data' => 'invalid']] as $input) {
                $this->postJson('/api/v1/passport/' . $route, $input)
                    ->assertStatus(500)
                    ->assertJsonPath('message', __('Invalid code is incorrect'));
            }
        }
        Http::assertSentCount(2);
    }

    public function testValidTokenIsPostedToSiteverify(): void
    {
        Http::fake(['*' => Http::response(['success' => true])]);

        $this->assertTrue((new TurnstileService())->validate('test-token'));
        Http::assertSent(fn (Request $request) =>
            $request->method() === 'POST'
            && $request->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
            && $request['secret'] === 'test-secret'
            && $request['response'] === 'test-token'
        );
    }

    public function testInvalidInputAndMissingSecretSkipSiteverify(): void
    {
        Http::fake();
        $service = new TurnstileService();
        foreach ([null, ' ', [], 123, str_repeat('x', 2049)] as $token) {
            $this->assertFalse($service->validate($token));
        }

        config(['v2board.recaptcha_key' => null]);
        $this->assertFalse($service->validate('test-token'));
        Http::assertNothingSent();
    }

    public function testFailedOrMalformedResponsesDoNotPassValidation(): void
    {
        Http::fakeSequence()
            ->push(['success' => true], 503)
            ->push('invalid json')
            ->push(['success' => 'false'])
            ->pushFailedConnection();

        $service = new TurnstileService();
        for ($i = 0; $i < 4; $i++) {
            $this->assertFalse($service->validate('test-token'));
        }
    }
}
