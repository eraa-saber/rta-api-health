<?php

declare(strict_types=1);

namespace Rta\ApiHealth\Tests\Unit;

use Rta\ApiHealth\MonitorConfig;
use Rta\ApiHealth\ApiHealthException;
use Rta\ApiHealth\Tests\Fixtures\NotAChecker;
use Rta\ApiHealth\Tests\Fixtures\SmsCreditChecker;
use Rta\ApiHealth\Tests\TestCase;

final class MonitorConfigTest extends TestCase
{
    private function assertInvalid(string $expectedMessagePart, mixed $config, string|int $name = 'sms', array $defaults = []): void
    {
        try {
            MonitorConfig::fromArray($name, $config, $defaults);
            $this->fail('Expected InvalidMonitorConfig was not thrown.');
        } catch (ApiHealthException $e) {
            $this->assertStringContainsString($expectedMessagePart, $e->getMessage());
        }
    }

    public function test_minimal_monitor_gets_built_in_defaults(): void
    {
        $c = MonitorConfig::fromArray('sms', ['url' => 'https://sms.test/CheckCredit']);

        $this->assertSame('GET', $c->method);
        $this->assertSame(10, $c->timeout);
        $this->assertTrue($c->verifySsl);
        $this->assertNull($c->expectedStatus);
        $this->assertSame([], $c->json);
        $this->assertNull($c->auth);
    }

    public function test_config_defaults_apply_and_monitor_values_win(): void
    {
        $c = MonitorConfig::fromArray(
            'sms',
            ['url' => 'https://sms.test', 'timeout' => 30],
            ['timeout' => '5', 'verify_ssl' => 'false'],
        );

        $this->assertSame(30, $c->timeout);
        $this->assertFalse($c->verifySsl);
    }

    public function test_null_values_fall_back_to_defaults(): void
    {
        // e.g. 'timeout' => env('SMS_TIMEOUT') when SMS_TIMEOUT is not set
        $c = MonitorConfig::fromArray('sms', ['url' => 'https://sms.test', 'timeout' => null], ['timeout' => 25]);

        $this->assertSame(25, $c->timeout);
    }

    public function test_env_strings_are_cast(): void
    {
        $c = MonitorConfig::fromArray('sms', [
            'url' => 'https://sms.test',
            'timeout' => '30',
            'verify_ssl' => 'false',
            'expected_status' => '200',
            'method' => 'post',
        ]);

        $this->assertSame(30, $c->timeout);
        $this->assertFalse($c->verifySsl);
        $this->assertSame([200], $c->expectedStatus);
        $this->assertSame('POST', $c->method);
    }

    public function test_timeout_out_of_range_is_rejected(): void
    {
        $this->assertInvalid('"timeout" must be a whole number between 1 and 300, got 0', ['url' => 'https://sms.test', 'timeout' => 0]);
    }

    public function test_removed_options_are_reported_as_unknown(): void
    {
        $this->assertInvalid('unknown option(s): every', ['url' => 'https://sms.test', 'every' => 60]);
    }

    public function test_missing_url_is_rejected(): void
    {
        $this->assertInvalid('"url" is required', ['method' => 'GET']);
    }

    public function test_relative_url_from_missing_env_is_rejected_without_leaking_query(): void
    {
        try {
            MonitorConfig::fromArray('sms', ['url' => '/CheckCredit?password=secret']);
            $this->fail('Expected InvalidMonitorConfig.');
        } catch (ApiHealthException $e) {
            $this->assertStringContainsString('Invalid api-health monitor [sms]', $e->getMessage());
            $this->assertStringContainsString('got "/CheckCredit"', $e->getMessage());
            $this->assertStringNotContainsString('secret', $e->getMessage());
        }
    }

    public function test_unknown_option_is_rejected(): void
    {
        $this->assertInvalid('unknown option(s): expected_staus', ['url' => 'https://sms.test', 'expected_staus' => 200]);
    }

    public function test_invalid_method_is_rejected(): void
    {
        $this->assertInvalid('"method" must be one of', ['url' => 'https://sms.test', 'method' => 'FETCH']);
    }

    public function test_invalid_names_are_rejected(): void
    {
        $this->assertInvalid('Invalid api-health monitor name', ['url' => 'https://a.test'], 0);
        $this->assertInvalid('Invalid api-health monitor name', ['url' => 'https://a.test'], 'has space');
        $this->assertInvalid('Invalid api-health monitor name', ['url' => 'https://a.test'], str_repeat('a', 101));
    }

    public function test_definition_must_be_array(): void
    {
        $this->assertInvalid('the definition must be an array', 'https://sms.test');
    }

    public function test_expected_status_must_be_valid_http_codes(): void
    {
        $this->assertInvalid('"expected_status"', ['url' => 'https://a.test', 'expected_status' => 700]);
        $this->assertInvalid('"expected_status" must not be an empty list', ['url' => 'https://a.test', 'expected_status' => []]);

        $c = MonitorConfig::fromArray('a', ['url' => 'https://a.test', 'expected_status' => [200, 204]]);
        $this->assertSame([200, 204], $c->expectedStatus);
    }

    public function test_body_contains_accepts_string_or_list(): void
    {
        $this->assertSame(['OK'], MonitorConfig::fromArray('a', ['url' => 'https://a.test', 'body_contains' => 'OK'])->bodyContains);
        $this->assertInvalid('"body_contains"', ['url' => 'https://a.test', 'body_contains' => 5]);
    }

    public function test_json_operators_are_validated(): void
    {
        $c = MonitorConfig::fromArray('a', ['url' => 'https://a.test', 'json' => [
            'status' => 'success',
            'data.items' => ['not_empty'],
            'code' => ['in', ['200', '201']],
        ]]);
        $this->assertCount(3, $c->json);

        $this->assertInvalid('unknown operator "not-empty"', ['url' => 'https://a.test', 'json' => ['x' => ['not-empty']]]);
        $this->assertInvalid('the "in" operator needs a non-empty list', ['url' => 'https://a.test', 'json' => ['x' => ['in']]]);
    }

    public function test_checker_must_exist_and_implement_contract(): void
    {
        $this->assertInvalid('does not exist', ['url' => 'https://a.test', 'checker' => 'App\\Nope']);
        $this->assertInvalid('must implement', ['url' => 'https://a.test', 'checker' => NotAChecker::class]);

        $c = MonitorConfig::fromArray('a', ['url' => 'https://a.test', 'checker' => SmsCreditChecker::class]);
        $this->assertSame(SmsCreditChecker::class, $c->checker);
    }

    public function test_auth_is_validated_per_type(): void
    {
        $this->assertInvalid('"auth.type" must be one of', ['url' => 'https://a.test', 'auth' => ['type' => 'jwt']]);
        $this->assertInvalid('"auth.client_secret" is required', ['url' => 'https://a.test', 'auth' => [
            'type' => 'oauth2_client_credentials',
            'token_url' => 'https://a.test/token',
            'client_id' => 'id',
            'client_secret' => null,
        ]]);
        $this->assertInvalid('"auth.token_url" must be an absolute http(s) URL', ['url' => 'https://a.test', 'auth' => [
            'type' => 'oauth2_client_credentials',
            'token_url' => '/token',
            'client_id' => 'id',
            'client_secret' => 'secret',
        ]]);
        $this->assertInvalid('unknown option(s): password', ['url' => 'https://a.test', 'auth' => [
            'type' => 'bearer',
            'token' => 't',
            'password' => 'p',
        ]]);

        $c = MonitorConfig::fromArray('a', ['url' => 'https://a.test', 'auth' => ['type' => 'basic', 'username' => 'u', 'password' => 'p']]);
        $this->assertSame(['type' => 'basic', 'username' => 'u', 'password' => 'p'], $c->auth);
    }

    public function test_form_body_must_be_array(): void
    {
        $this->assertInvalid('needs "body" to be an array', ['url' => 'https://a.test', 'body' => '<xml/>', 'body_format' => 'form']);
    }

    public function test_unknown_defaults_are_rejected(): void
    {
        $this->expectException(ApiHealthException::class);
        $this->expectExceptionMessage('"defaults" has unknown option(s): url');

        MonitorConfig::validateDefaults(['url' => 'https://a.test']);
    }
}
