<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/** Brevo HTTPS transport. The API is faked: nothing leaves the machine. */
class BrevoTransportTest extends TestCase
{
    private const KEY = 'xkeysib-synthetic-test-key-0000';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'mail.default' => 'brevo',
            'mail.mailers.brevo.key' => self::KEY,
            'mail.from' => ['address' => 'no-reply@example.test', 'name' => 'DevBoard'],
            'devboard.frontend_url' => 'https://app.example.test',
        ]);
    }

    public function test_sends_the_message_over_https_with_the_key_in_the_header_only(): void
    {
        Http::fake(['api.brevo.com/*' => Http::response(['messageId' => '<abc@smtp-relay.mailin.fr>'], 201)]);

        $user = User::factory()->make(['email' => 'person@example.test', 'name' => 'Synthetic Person']);
        $user->notify(new ResetPassword('synthetic-reset-token'));

        Http::assertSentCount(1);
        Http::assertSent(function (Request $r) {
            $body = $r->data();

            return $r->url() === 'https://api.brevo.com/v3/smtp/email'
                && $r->method() === 'POST'
                && $r->header('api-key') === [self::KEY]
                && $body['sender'] === ['email' => 'no-reply@example.test', 'name' => 'DevBoard']
                && $body['to'] === [['email' => 'person@example.test']]
                && $body['subject'] === 'Reset your password'
                && str_contains($body['htmlContent'], 'https://app.example.test/reset-password?token=synthetic-reset-token')
                && ! str_contains(json_encode($body), self::KEY);
        });
    }

    public function test_plain_text_mail_uses_text_content(): void
    {
        Http::fake(['api.brevo.com/*' => Http::response(['messageId' => '<x>'], 201)]);

        Mail::raw('Plain body', fn ($m) => $m->to('a@example.test')->cc('b@example.test')->bcc('c@example.test')->subject('Hi'));

        Http::assertSent(fn (Request $r) => $r->data()['textContent'] === 'Plain body'
            && ! isset($r->data()['htmlContent'])
            && $r->data()['to'] === [['email' => 'a@example.test']]
            && $r->data()['cc'] === [['email' => 'b@example.test']]
            && $r->data()['bcc'] === [['email' => 'c@example.test']]);
    }

    public function test_api_errors_raise_a_transport_error_without_secrets_or_content(): void
    {
        Http::fake(['api.brevo.com/*' => Http::response(['code' => 'unauthorized', 'message' => 'Key not found'], 401)]);

        try {
            Mail::raw('Reset link https://app.example.test/reset-password?token=secret-token', fn ($m) => $m->to('a@example.test')->subject('S'));
            $this->fail('Expected a transport error.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('HTTP 401, unauthorized', $e->getMessage());
            $this->assertStringNotContainsString(self::KEY, $e->getMessage());
            $this->assertStringNotContainsString('secret-token', $e->getMessage());
        }
        Http::assertSentCount(1);   // a 401 is not retried
    }

    public function test_rate_limits_and_server_errors_are_retried(): void
    {
        Http::fakeSequence('api.brevo.com/*')
            ->push(['message' => 'slow down'], 429)
            ->push(['messageId' => '<ok>'], 201);

        Mail::raw('Body', fn ($m) => $m->to('a@example.test')->subject('S'));

        Http::assertSentCount(2);
    }

    public function test_a_missing_key_fails_clearly_without_calling_the_api(): void
    {
        config(['mail.mailers.brevo.key' => null]);
        Http::fake();

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('BREVO_API_KEY');
        try {
            Mail::raw('Body', fn ($m) => $m->to('a@example.test')->subject('S'));
        } finally {
            Http::assertNothingSent();
        }
    }
}
