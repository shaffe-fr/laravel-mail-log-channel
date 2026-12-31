<?php

namespace Shaffe\MailLogChannel\Tests;

use PHPUnit\Framework\TestCase;
use Shaffe\MailLogChannel\Redactor;

class RedactorTest extends TestCase
{
    public function test_names_are_matched_whatever_their_case_and_separators(): void
    {
        $redactor = new Redactor(['X-Vault-Key', 'user.ssn']);

        foreach ([
            'password', 'PASSWORD', 'api_key', 'api-key', 'API-Key', 'apiKey', 'AccessToken', '--new-password',
            'user[password]', 'users[0][api-key]', 'auth.token', 'auth.token.value', 'Authorization',
            'x_vault_key', 'xVaultKey', 'user.ssn',
        ] as $name) {
            $this->assertTrue($redactor->isSensitive($name), $name);
        }

        foreach (['', 0, 'user', 'passwords', 'token_count', 'description', 'ssn', 'a.b[c]'] as $name) {
            $this->assertFalse($redactor->isSensitive($name), (string) $name);
        }
    }

    public function test_names_inside_texts_are_redacted(): void
    {
        $redactor = new Redactor();

        foreach ([
            // Credentials of URLs
            'postgres://app:SECRET@db/app' => 'postgres://db/app',
            'postgres://app:SECRET@x@db/app' => 'postgres://db/app',
            'postgres://app:SEC/RET@db/app' => '[REDACTED]',
            'redis://:SEC/RET@db' => '[REDACTED]',
            'postgres://app:a"SECRET@db/app' => 'postgres://db/app',
            'from http://a.com/?token=SECRET to redis://:SECRET@b' => 'from http://a.com/?token=[REDACTED] to redis://b',
            'Get "https://u:SECRET@a.com/?token=SECRET": EOF' => 'Get "https://a.com/?token=[REDACTED]": EOF',
            // Parameters
            '/a?user[api-key]=SECRET&page=2' => '/a?user[api-key]=[REDACTED]&page=2',
            '/a?user%5Bpassword%5D=SECRET' => '/a?user%5Bpassword%5D=[REDACTED]',
            '/a?page=1#access_token=SECRET' => '/a?page=1#access_token=[REDACTED]',
            '/a?next=/b?token=SECRET&page=2' => '/a?next=/b?token=[REDACTED]&page=2',
            '/a?next=https://u:SECRET@b.com/&page=2' => '/a?next=https://b.com/&page=2',
            '/a?next=%2Fb%3Ftoken%3DSECRET&page=2' => '/a?next=%2Fb%3Ftoken%3D%5BREDACTED%5D&page=2',
            '/a?db=postgres%3A%2F%2Fu%3ASECRET%40h' => '/a?db=postgres%3A%2F%2Fh',
            'token=SECRET&page=2' => 'token=[REDACTED]&page=2',
            'host=db user=app password=SECRET dbname=app' => 'host=db user=app password=[REDACTED] dbname=app',
            "cannot connect: password='SEC RET' host=db" => 'cannot connect: password=[REDACTED] host=db',
            'Server=db;Database=app;Password=SECRET' => 'Server=db;Database=app;Password=[REDACTED]',
            'exec: mysqldump --password=SECRET app' => 'exec: mysqldump --password=[REDACTED] app',
            // JSON
            '{"user":{"password":"SEC\"RET","name":"Ada"}}' => '{"user":{"password":"[REDACTED]","name":"Ada"}}',
            '{"token": {"value":["}SECRET"]}, "id":1}' => '{"token": "[REDACTED]", "id":1}',
            '{"cvc":123,"id":1}' => '{"cvc":"[REDACTED]","id":1}',
            'body: {"apiKey":"SECRET"} (400)' => 'body: {"apiKey":"[REDACTED]"} (400)',
            '{"id":1,"password":"SECR' => '{"id":1,"password":"[REDACTED]"',
            // Left untouched
            'the "password": must be longer' => 'the "password": must be longer',
            '{"a":"b=c","n":[1,2]}' => '{"a":"b=c","n":[1,2]}',
            '/a?next=%2Fb%3Fpage%3D2+x&z' => '/a?next=%2Fb%3Fpage%3D2+x&z',
            "a=1, b=2; (c=3) d='4 5'" => "a=1, b=2; (c=3) d='4 5'",
            'https://a.com/A%20b/?q=a+b&mail=a@b.c#top' => 'https://a.com/A%20b/?q=a+b&mail=a@b.c#top',
            'http://npm.test:4873/@scope/name' => 'http://npm.test:4873/@scope/name',
            "invalid UTF-8: \xA0\x85=1" => "invalid UTF-8: \xA0\x85=1",
        ] as $text => $expected) {
            $this->assertSame($expected, $redactor->text($text));
            $this->assertSame($expected, $redactor->text($expected), 'Redacting twice changes nothing');
        }
    }

    public function test_a_text_too_complex_to_parse_is_never_shown_in_clear(): void
    {
        $nested = '{"token":'.str_repeat('[', 200000).'"SECRET"'.str_repeat(']', 200000).'}';

        $this->assertStringNotContainsString('SECRET', (new Redactor())->text($nested));
    }

    public function test_command_lines_are_redacted(): void
    {
        $redactor = new Redactor(['db-pass']);

        foreach ([
            '--password=SECRET -v' => '--password=[REDACTED] -v',
            '--password SECRET run' => '--password [REDACTED] run',
            '--api-key SECRET --Api_Key=SECRET' => '--api-key [REDACTED] --Api_Key=[REDACTED]',
            '--db_pass=SECRET' => '--db_pass=[REDACTED]',
            '--token -9SECRET run' => '--token [REDACTED] run',
            '--token --password SECRET run' => '--token [REDACTED] [REDACTED] run',
            'PASSWORD=SECRET password reset' => 'PASSWORD=[REDACTED] password reset',
            '--url=https://u:SECRET@example.com/?token=SECRET&page=2' => '--url=https://example.com/?token=[REDACTED]&page=2',
            '/path?token=a"SECRET&a=1' => '/path?token=[REDACTED]&a=1',
            '--data={"token":"SECRET"}' => '--data={"token":"[REDACTED]"}',
            '--order=42 --name Ada' => '--order=42 --name Ada',
        ] as $arguments => $expected) {
            $this->assertSame(
                'artisan app:run '.$expected,
                $redactor->command(['artisan', 'app:run', ...explode(' ', $arguments)])
            );
        }
    }

    public function test_request_urls_are_redacted(): void
    {
        $redactor = new Redactor();

        $this->assertSame(
            'https://a.com/reset/[REDACTED]/7?api-key=[REDACTED]&page=2',
            $redactor->url('https://a.com/reset/SEC%20RET/7?api-key="SECRET&page=2', ['token' => 'SEC RET', 'id' => '7'])
        );
        $this->assertSame('https://a.com/r-[REDACTED].html', $redactor->url('https://a.com/r-SECRET.html', ['token' => 'SECRET']));
        $this->assertSame('https://a.com/a', $redactor->url('https://a.com/a', ['token' => null, 'nonce' => '']));
    }

    public function test_values_of_any_type_are_redacted(): void
    {
        $recursive = ['name' => 'loop'];
        $recursive['self'] = &$recursive;

        $result = (new Redactor())->value([
            'password' => ['SECRET'],
            'id' => 7,
            'ratio' => 1.5,
            'none' => null,
            'list' => [['client-secret' => 'SECRET', 'name' => 'Ada']],
            'object' => (object) ['accessToken' => 'SECRET', 'url' => 'redis://:SECRET@b'],
            'closure' => fn () => 'SECRET',
            'invalid' => new class() implements \JsonSerializable
            {
                public function jsonSerialize(): mixed
                {
                    throw new \RuntimeException('SECRET');
                }
            },
            'recursive' => $recursive,
        ]);

        $this->assertSame('[REDACTED]', $result['password']);
        $this->assertSame([7, 1.5, null], [$result['id'], $result['ratio'], $result['none']]);
        $this->assertSame([['client-secret' => '[REDACTED]', 'name' => 'Ada']], $result['list']);
        $this->assertSame(['accessToken' => '[REDACTED]', 'url' => 'redis://b'], $result['object']);
        $this->assertSame('{}', json_encode($result['closure']));
        $this->assertStringStartsWith('[', $result['invalid']);
        $this->assertStringNotContainsString('SECRET', (string) json_encode($result));
    }
}
