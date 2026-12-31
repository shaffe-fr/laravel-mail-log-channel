<?php

namespace Shaffe\MailLogChannel\Tests\Integration;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Orchestra\Testbench\TestCase;
use Shaffe\MailLogChannel\Mail\Log as MailableLog;
use Shaffe\MailLogChannel\MailLogChannelServiceProvider;

/**
 * Checks the email which is actually sent: its subject and its content.
 */
class RedactionTest extends TestCase
{
    /** @var array<int, mixed>|null Null when another test removed it. */
    private ?array $argv;

    protected function setUp(): void
    {
        parent::setUp();

        $this->argv = $_SERVER['argv'] ?? null;
        Mail::fake();
    }

    protected function tearDown(): void
    {
        if ($this->argv === null) {
            unset($_SERVER['argv']);
        } else {
            $_SERVER['argv'] = $this->argv;
        }

        parent::tearDown();
    }

    protected function getPackageProviders($app): array
    {
        return [MailLogChannelServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('mail.from.address', 'system@example.com');
        $app['config']->set('logging.channels.mail', [
            'driver' => 'mail',
            'to' => ['admin@example.com'],
            'level' => 'error',
            'throttle' => 60,
            'log_request_payload' => true,
            'redact_keys' => ['x-vault-key'],
        ]);
        $app['config']->set('cache.default', 'array');
    }

    /**
     * @return array{0: string, 1: string} The subject and the text of the only email sent.
     */
    private function sentEmail(): array
    {
        $mails = Mail::sent(MailableLog::class);
        $this->assertCount(1, $mails);

        $mail = $mails->first();
        $content = html_entity_decode(strip_tags($mail->viewData['content']), ENT_QUOTES);

        return [$mail->subject, $content];
    }

    private function secret(): string
    {
        // Built here, since the emails quote the source code.
        return str_repeat('SECRET', 2);
    }

    /**
     * The application believes that it runs in the console during the tests.
     */
    private function actAsWebServer(): void
    {
        (function () {
            $this->isRunningInConsole = false;
        })->call($this->app);
    }

    public function test_http_errors_are_redacted_everywhere(): void
    {
        $secret = $this->secret();
        $this->actAsWebServer();

        Route::post('/reset/{token}', function (Request $request) use ($secret) {
            Log::channel('mail')->error('refused: password='.$secret, [
                'api-key' => $secret,
                'x_vault_key' => $secret,
                'nested' => ['list' => [['client_secret' => $secret, 'name' => 'Ada']]],
                'object' => (object) ['accessToken' => $secret],
                'callback' => 'https://u:'.$secret.'@example.com/?token='.$secret.'&page=2',
                'exception' => new \RuntimeException(
                    'cannot reach redis://:'.$secret.'@cache/0',
                    0,
                    new \RuntimeException('GET /a?access_token='.$secret)
                ),
            ]);

            return 'ok';
        });

        $this->call(
            'POST',
            '/reset/'.$secret.'?user[api-key]='.$secret.'&page=2',
            ['settings' => '{"password":"'.$secret.'"}', 'link' => '/a?token='.$secret, 'item' => 'lamp'],
            [],
            ['doc' => UploadedFile::fake()->create('a?token='.$secret, 1)]
        )->assertOk();

        [$subject, $content] = $this->sentEmail();

        $this->assertStringNotContainsString($secret, $subject);
        $this->assertStringContainsString('POST /reset/[REDACTED]', $subject);
        $this->assertStringContainsString('refused: password=[REDACTED]', $subject);

        $this->assertStringContainsString('/reset/[REDACTED]?page=2&user%5Bapi-key%5D=[REDACTED]', $content);
        $this->assertStringContainsString('api-key: [REDACTED]', $content);
        $this->assertStringContainsString('x_vault_key: [REDACTED]', $content);
        $this->assertStringContainsString('"name": "Ada"', $content);
        $this->assertStringContainsString('"accessToken": "[REDACTED]"', $content);
        $this->assertStringContainsString('https://example.com/?token=[REDACTED]&page=2', $content);
        $this->assertStringContainsString('cannot reach redis://cache/0', $content);
        $this->assertStringContainsString('GET /a?access_token=[REDACTED]', $content);
        $this->assertStringContainsString('settings: {"password":"[REDACTED]"}', $content);
        $this->assertStringContainsString('item: lamp', $content);
        $this->assertStringContainsString('File: a?token=[REDACTED]', $content);
        $this->assertStringNotContainsString($secret, $content);
    }

    public function test_command_lines_are_redacted_in_the_subject_too(): void
    {
        $secret = $this->secret();
        $_SERVER['argv'] = ['artisan', 'app:sync', '--password='.$secret, '--api-key', $secret, '--vault=1', '--x-vault-key='.$secret];

        Log::channel('mail')->error('failed');

        [$subject, $content] = $this->sentEmail();
        $expected = 'app:sync --password=[REDACTED] --api-key [REDACTED] --vault=1 --x-vault-key=[REDACTED]';

        $this->assertStringContainsString($expected, $subject);
        $this->assertStringContainsString('Command: artisan '.$expected, $content);
        $this->assertStringNotContainsString($secret, $subject.$content);
    }

    public function test_laravel_context_is_redacted(): void
    {
        if (! class_exists(Context::class)) {
            $this->markTestSkipped('Laravel 10 has no Context.');
        }

        $secret = $this->secret();
        Context::add('tenant', 42);
        Context::add('api-key', $secret);
        Context::add('x_vault_key', $secret);
        Context::add('gateway', ['client_secret' => $secret, 'name' => 'pay']);
        Context::add('database', 'postgres://app:'.$secret.'@db/app');

        Log::channel('mail')->error('failed');

        [$subject, $content] = $this->sentEmail();

        $this->assertStringContainsString('Application Context', $content);
        $this->assertStringContainsString('tenant: 42', $content);
        $this->assertStringContainsString('api-key: [REDACTED]', $content);
        $this->assertStringContainsString('x_vault_key: [REDACTED]', $content);
        $this->assertStringContainsString('"name": "pay"', $content);
        $this->assertStringContainsString('database: postgres://db/app', $content);
        $this->assertStringNotContainsString($secret, $subject.$content);
    }
}
