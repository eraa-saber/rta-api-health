<?php

declare(strict_types=1);

namespace Rta\ApiHealth\Tests\Feature;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Rta\ApiHealth\Checker;
use Rta\ApiHealth\Tests\Fixtures\ExplodingChecker;
use Rta\ApiHealth\Tests\Fixtures\SmsCreditChecker;
use Rta\ApiHealth\Tests\TestCase;

final class CheckerTest extends TestCase
{
    private function checker(): Checker
    {
        return $this->app->make(Checker::class);
    }

    private function failConnection(string $curlMessage): void
    {
        Http::fake(function (Request $request) use ($curlMessage) {
            throw new ConnectException(
                $curlMessage.' (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for '.$request->url(),
                new PsrRequest('GET', $request->url()),
            );
        });
    }

    private function emcMonitorOptions(): array
    {
        return [
            'url' => 'https://emc.test/map',
            'method' => 'POST',
            'verify_ssl' => false,
            'auth' => [
                'type' => 'oauth2_client_credentials',
                'token_url' => 'https://token.test/oauth/token',
                'client_id' => 'rta',
                'client_secret' => 'emc-secret-123',
            ],
            'body' => ['GetEMCMapData' => ['body' => ['emcMapRequest' => ['mapLayer' => '1']]]],
            'json' => [
                'Message.Header.responseCode' => '200',
                'Message.Data.responseCode' => '200',
                'Message.Data.Error' => ['missing'],
                'Message.Data.emcMapOutput' => ['not_empty'],
            ],
        ];
    }

    public function test_healthy_response_is_up_with_timing_and_excerpt(): void
    {
        Http::fake(['api.test/*' => Http::response('OK', 200)]);

        $result = $this->checker()->check($this->monitor([], 'payments'));

        $this->assertSame('payments', $result->monitor);
        $this->assertSame('up', $result->status);
        $this->assertSame(200, $result->httpStatus);
        $this->assertIsInt($result->responseMs);
        $this->assertNull($result->error);
        $this->assertNull($result->errorSource);
        $this->assertSame('OK', $result->bodyExcerpt);
    }

    public function test_http_error_is_down(): void
    {
        Http::fake(['api.test/*' => Http::response('Service Unavailable', 503)]);

        $result = $this->checker()->check($this->monitor());

        $this->assertSame('down', $result->status);
        $this->assertSame(503, $result->httpStatus);
        $this->assertSame('http_status', $result->errorSource);
        $this->assertSame('Expected HTTP 2xx, got 503', $result->error);
    }

    public function test_sends_method_query_headers_and_json_body(): void
    {
        Http::fake(['api.test/*' => Http::response('OK')]);

        $this->checker()->check($this->monitor([
            'url' => 'https://api.test/ping?lang=en',
            'method' => 'POST',
            'query' => ['v' => '2'],
            'headers' => ['X-Api-Key' => 'k-123'],
            'body' => ['ping' => true],
        ]));

        Http::assertSent(function (Request $request) {
            return $request->method() === 'POST'
                && $request->url() === 'https://api.test/ping?lang=en&v=2'
                && $request->hasHeader('X-Api-Key', 'k-123')
                && $request->isJson()
                && $request->data() === ['ping' => true];
        });
    }

    public function test_sends_form_and_raw_bodies(): void
    {
        Http::fake(['api.test/*' => Http::response('OK')]);

        $this->checker()->check($this->monitor(['method' => 'POST', 'body' => ['a' => '1'], 'body_format' => 'form']));
        $this->checker()->check($this->monitor([
            'method' => 'POST',
            'body' => '<ping/>',
            'headers' => ['Content-Type' => 'text/xml'],
        ]));

        Http::assertSent(fn (Request $r) => $r->isForm() && $r->data() === ['a' => '1']);
        Http::assertSent(fn (Request $r) => $r->body() === '<ping/>' && $r->hasHeader('Content-Type', 'text/xml'));
    }

    public function test_bearer_and_basic_auth(): void
    {
        Http::fake(['api.test/*' => Http::response('OK')]);

        $this->checker()->check($this->monitor(['auth' => ['type' => 'bearer', 'token' => 'tok-1']]));
        $this->checker()->check($this->monitor(['auth' => ['type' => 'basic', 'username' => 'u', 'password' => 'p']]));

        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer tok-1'));
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Basic '.base64_encode('u:p')));
    }

    public function test_emc_style_oauth_monitor_is_up(): void
    {
        Http::fake([
            'token.test/*' => Http::response(['access_token' => 'tok-abc', 'expires_in' => 3600]),
            'emc.test/*' => Http::response(['Message' => [
                'Header' => ['responseCode' => '200'],
                'Data' => ['responseCode' => '200', 'emcMapOutput' => [['id' => 1]]],
            ]]),
        ]);

        $monitor = $this->monitor($this->emcMonitorOptions(), 'emc_map');

        $this->assertSame('up', $this->checker()->check($monitor)->status);

        // token request + the check
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'token.test')
            && $r['grant_type'] === 'client_credentials'
            && $r['client_secret'] === 'emc-secret-123');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'emc.test')
            && $r->hasHeader('Authorization', 'Bearer tok-abc'));
    }

    public function test_emc_style_failures_are_reported(): void
    {
        Http::fake([
            'token.test/*' => Http::response(['access_token' => 'tok-abc']),
            'emc.test/*' => Http::response(['Message' => [
                'Header' => ['responseCode' => '200'],
                'Data' => ['Error' => ['ErrCode' => 633, 'Msg' => 'General Error']],
            ]]),
        ]);

        $result = $this->checker()->check($this->monitor($this->emcMonitorOptions(), 'emc_map'));

        $this->assertSame('down', $result->status);
        $this->assertSame('json', $result->errorSource);
        $this->assertStringContainsString('JSON "Message.Data.responseCode" is missing', $result->error);
        $this->assertStringContainsString('JSON "Message.Data.Error" should be missing', $result->error);
    }

    public function test_token_failure_is_down_with_auth_source(): void
    {
        Http::fake(['token.test/*' => Http::response(['error' => 'invalid_client'], 401)]);

        $result = $this->checker()->check($this->monitor($this->emcMonitorOptions(), 'emc_map'));

        $this->assertSame('down', $result->status);
        $this->assertSame('auth', $result->errorSource);
        $this->assertSame('Token endpoint returned HTTP 401', $result->error);
        Http::assertSentCount(1); // the check itself is not attempted
    }

    public function test_token_without_access_token_is_auth_failure(): void
    {
        Http::fake(['token.test/*' => Http::response(['nope' => true])]);

        $result = $this->checker()->check($this->monitor($this->emcMonitorOptions()));

        $this->assertSame('auth', $result->errorSource);
        $this->assertSame('Token endpoint response has no access_token', $result->error);
    }


    public function test_timeout_is_classified_and_credentials_are_masked(): void
    {
        $this->failConnection('cURL error 28: Operation timed out after 10001 milliseconds with 0 bytes received');

        $result = $this->checker()->check($this->monitor([
            'url' => 'https://sms.test/CheckCredit',
            'query' => ['username' => 'rta', 'password' => 'Sms-P@ss'],
        ]));

        $this->assertSame('down', $result->status);
        $this->assertSame('timeout', $result->errorSource);
        $this->assertNull($result->httpStatus);
        $this->assertStringStartsWith('Request to sms.test timed out after 10s.', $result->error);
        $this->assertStringContainsString('cURL error 28', $result->error);
        $this->assertStringNotContainsString('Sms-P@ss', $result->error);
        $this->assertStringNotContainsString('Sms-P%40ss', $result->error);
    }

    public function test_dns_failure(): void
    {
        $this->failConnection('cURL error 6: Could not resolve host: api.test');

        $result = $this->checker()->check($this->monitor());

        $this->assertSame('dns', $result->errorSource);
        $this->assertStringStartsWith('Could not resolve host api.test (DNS lookup failed)', $result->error);
    }

    public function test_ssl_failure_suggests_verify_ssl(): void
    {
        $this->failConnection('cURL error 60: SSL certificate problem: self signed certificate');

        $result = $this->checker()->check($this->monitor());

        $this->assertSame('ssl', $result->errorSource);
        $this->assertStringContainsString("'verify_ssl' => false", $result->error);
    }

    public function test_connection_refused(): void
    {
        $this->failConnection('cURL error 7: Failed to connect to api.test port 443: Connection refused');

        $result = $this->checker()->check($this->monitor());

        $this->assertSame('connection', $result->errorSource);
        $this->assertStringStartsWith('Could not connect to api.test', $result->error);
    }

    public function test_custom_checker_sms_credit_levels(): void
    {
        $monitor = $this->monitor(['url' => 'https://sms.test/CheckCredit', 'checker' => SmsCreditChecker::class], 'sms');
        $xml = fn (int $v) => '<?xml version="1.0" encoding="utf-8"?><int xmlns="http://tempuri.org/">'.$v.'</int>';

        $cases = [
            [500, 'up', null],
            [5, 'down', 'SMS credit is low: 5 remaining'],
            [0, 'down', 'SMS credit is empty'],
            [-3, 'down', 'SMS API returned error code: -3'],
        ];

        $sequence = Http::sequence();
        foreach ($cases as [$credit]) {
            $sequence->push($xml($credit));
        }
        Http::fake(['sms.test/*' => $sequence]);

        foreach ($cases as [$credit, $status, $error]) {
            $result = $this->checker()->check($monitor);

            $this->assertSame($status, $result->status, "credit {$credit}");
            $this->assertSame($error, $result->error, "credit {$credit}");
            $this->assertSame($status === 'up' ? null : 'checker', $result->errorSource);
        }
    }

    public function test_custom_checker_is_skipped_when_expectations_already_failed(): void
    {
        Http::fake(['sms.test/*' => Http::response('Server Error', 500)]);

        $result = $this->checker()->check($this->monitor(['url' => 'https://sms.test/x', 'checker' => SmsCreditChecker::class]));

        $this->assertSame('http_status', $result->errorSource);
        $this->assertSame('Expected HTTP 2xx, got 500', $result->error);
    }

    public function test_custom_checker_exception_is_down(): void
    {
        Http::fake(['api.test/*' => Http::response('OK')]);

        $result = $this->checker()->check($this->monitor(['checker' => ExplodingChecker::class]));

        $this->assertSame('down', $result->status);
        $this->assertSame('checker', $result->errorSource);
        $this->assertStringContainsString('ExplodingChecker failed: boom', $result->error);
    }


    public function test_body_excerpt_is_truncated_to_2kb_and_masked(): void
    {
        $body = '{"token":"abcdef123456","data":"'.str_repeat('é', 3000).'"}';
        Http::fake(['api.test/*' => Http::response($body, 500)]);

        $result = $this->checker()->check($this->monitor());

        $this->assertLessThanOrEqual(Checker::MAX_BODY_BYTES, strlen($result->bodyExcerpt));
        $this->assertTrue(mb_check_encoding($result->bodyExcerpt, 'UTF-8'));
        $this->assertStringStartsWith('{"token":"***"', $result->bodyExcerpt);
        $this->assertStringNotContainsString('abcdef123456', $result->bodyExcerpt);
    }
}
