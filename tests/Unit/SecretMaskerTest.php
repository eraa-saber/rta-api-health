<?php

declare(strict_types=1);

namespace Rta\ApiHealth\Tests\Unit;

use Rta\ApiHealth\Checker;
use Rta\ApiHealth\Tests\TestCase;

final class SecretMaskerTest extends TestCase
{
    private Checker $masker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->masker = $this->app->make(Checker::class);
    }

    public function test_masks_query_string_credentials(): void
    {
        $text = 'cURL error 28: timed out for https://sms.test/CheckCredit?username=rta&password=p%40ss&x=1';

        $masked = $this->masker->mask($text, $this->monitor());

        $this->assertStringContainsString('password=***&x=1', $masked);
        $this->assertStringContainsString('username=rta', $masked);
    }

    public function test_masks_literal_values_from_config_anywhere(): void
    {
        $monitor = $this->monitor(['query' => ['username' => 'rta', 'password' => 'S3cr3t!']]);

        $masked = $this->masker->mask('echo: S3cr3t! and S3cr3t%21', $monitor);

        $this->assertSame('echo: *** and ***', $masked);
    }

    public function test_masks_json_xml_and_bearer(): void
    {
        $text = '{"access_token": "abc.def", "client_secret":"xyz"} <Password>p1</Password> Authorization: Bearer eyJhbGci.x.y';

        $masked = $this->masker->mask($text, $this->monitor());

        $this->assertStringNotContainsString('abc.def', $masked);
        $this->assertStringNotContainsString('xyz', $masked);
        $this->assertStringNotContainsString('p1<', $masked);
        $this->assertStringNotContainsString('eyJhbGci', $masked);
        $this->assertStringContainsString('<Password>***</Password>', $masked);
    }

    public function test_masks_auth_secrets_and_custom_keys(): void
    {
        $monitor = $this->monitor([
            'mask' => ['pin'],
            'auth' => [
                'type' => 'oauth2_client_credentials',
                'token_url' => 'https://a.test/token',
                'client_id' => 'client',
                'client_secret' => 'very-secret-value',
            ],
        ]);

        $masked = $this->masker->mask('pin=1234 secret is very-secret-value', $monitor);

        $this->assertSame('pin=*** secret is ***', $masked);
    }

    public function test_leaves_normal_text_alone(): void
    {
        $this->assertSame('Expected HTTP 2xx, got 500', $this->masker->mask('Expected HTTP 2xx, got 500', $this->monitor()));
        $this->assertNull($this->masker->mask(null, $this->monitor()));
    }
}
