<?php

declare(strict_types=1);

namespace Rta\ApiHealth;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Runs one check for one monitor: builds the request (auth, body), sends it, turns transport
 * errors into readable messages, applies the rules and masks secrets. Never throws for API problems.
 */
final class Checker
{
    public const MAX_BODY_BYTES = 2048;

    private const MASK = '***';

    /** Param/header/field names whose values are always masked. */
    private const SECRET_KEYS = [
        'password', 'passwd', 'pwd', 'secret', 'client_secret', 'token', 'access_token',
        'refresh_token', 'id_token', 'api_key', 'apikey', 'api-key', 'x-api-key', 'authorization',
    ];

    /** cURL codes for TLS/certificate problems. */
    private const SSL_CURL_CODES = [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91];

    private const MAX_ERROR_DETAIL = 300;

    public function __construct(
        private readonly ExpectationEvaluator $evaluator,
        private readonly Container $container,
    ) {
    }

    public function check(MonitorConfig $monitor): CheckResult
    {
        $token = null;

        if ($monitor->authType() === 'oauth2_client_credentials') {
            [$token, $error] = $this->fetchToken($monitor);

            if ($token === null) {
                return $this->failed($monitor, 'auth', (string) $error);
            }
        }

        [$url, $options] = $this->target($monitor);
        $started = hrtime(true);

        try {
            $response = $this->request($monitor, $token)->send($monitor->method, $url, $options);
        } catch (Throwable $e) {
            [$source, $message] = $this->describeException($e, $monitor->url, $monitor->timeout);

            return $this->failed($monitor, $source, $message, $this->elapsedMs($started));
        }

        $responseMs = $this->elapsedMs($started);
        $outcome = $this->evaluator->evaluate($monitor, $response);

        if ($monitor->checker !== null && ! $outcome->isDown()) {
            $outcome = $this->runCustomChecker($monitor, $response);
        }

        return new CheckResult(
            monitor: $monitor->name,
            status: $outcome->status,
            responseMs: $responseMs,
            httpStatus: $response->status(),
            error: $this->mask($outcome->reason, $monitor),
            errorSource: $outcome->isDown() ? ($outcome->source ?? 'checker') : null,
            bodyExcerpt: $this->excerpt($response->body(), $monitor),
            checkedAt: CarbonImmutable::now(),
        );
    }

    /** Hide credentials in text we store or email (query strings, JSON, XML, Bearer tokens, config values). */
    public function mask(?string $text, MonitorConfig $monitor): ?string
    {
        if ($text === null || $text === '') {
            return $text;
        }

        $keys = array_values(array_unique(array_map('strtolower', [...self::SECRET_KEYS, ...$monitor->mask])));
        usort($keys, fn ($a, $b) => strlen($b) <=> strlen($a)); // "client_secret" before "secret"

        // exact secret values from the config, raw and url-encoded
        foreach ($this->secretValues($monitor, $keys) as $value) {
            $text = str_replace([$value, urlencode($value), rawurlencode($value)], self::MASK, $text);
        }

        // Bearer/Basic first, so "Authorization: Bearer x" can't leak x
        $text = (string) preg_replace('/\b(Bearer|Basic)\s+[A-Za-z0-9\-._~+\/]+=*/i', '$1 '.self::MASK, $text);

        $alternation = implode('|', array_map(fn ($k) => preg_quote($k, '/'), $keys));

        // key=value, "key": "value", key: value
        $text = (string) preg_replace(
            '/(?<![A-Za-z0-9_\-])('.$alternation.')("?\s*[=:]\s*"?)([^&\s"\',;}<]+)/i',
            '$1$2'.self::MASK,
            $text,
        );

        // <key>value</key>
        return (string) preg_replace('/(<('.$alternation.')>)[^<]*(<\/\2>)/i', '$1'.self::MASK.'$3', $text);
    }

    // ---- request --------------------------------------------------------

    private function request(MonitorConfig $monitor, ?string $token): PendingRequest
    {
        $request = Http::timeout($monitor->timeout)
            ->withOptions(['verify' => $monitor->verifySsl])
            ->withHeaders($monitor->headers);

        $request = match ($monitor->authType()) {
            'bearer' => $request->withToken($monitor->auth['token']),
            'basic' => $request->withBasicAuth($monitor->auth['username'], $monitor->auth['password']),
            'oauth2_client_credentials' => $request->withToken((string) $token),
            default => $request,
        };

        if (is_string($monitor->body)) {
            return $request->withBody($monitor->body, $this->header($monitor, 'Content-Type') ?? 'text/plain');
        }

        return $monitor->bodyFormat === 'form' ? $request->asForm() : $request->asJson();
    }

    /** @return array{0: string, 1: array<string, mixed>} url and Guzzle options */
    private function target(MonitorConfig $monitor): array
    {
        $url = $monitor->url;
        $options = [];

        if ($monitor->query !== []) {
            // Guzzle's "query" option replaces the URL's query string, so merge both
            $query = $monitor->query;
            $parts = explode('?', $url, 2);

            if (isset($parts[1]) && $parts[1] !== '') {
                parse_str($parts[1], $fromUrl);
                $query = array_replace($fromUrl, $query);
                $url = $parts[0];
            }

            $options['query'] = $query;
        }

        if (is_array($monitor->body)) {
            $options[$monitor->bodyFormat === 'form' ? 'form_params' : 'json'] = $monitor->body;
        }

        return [$url, $options];
    }

    /** @return array{0: ?string, 1: ?string} token, or null and the error */
    private function fetchToken(MonitorConfig $monitor): array
    {
        $auth = $monitor->auth ?? [];

        try {
            $response = Http::timeout($monitor->timeout)
                ->withOptions(['verify' => $monitor->verifySsl])
                ->acceptJson()
                ->asForm()
                ->post($auth['token_url'], array_filter([
                    'grant_type' => 'client_credentials',
                    'client_id' => $auth['client_id'] ?? null,
                    'client_secret' => $auth['client_secret'] ?? null,
                    'scope' => $auth['scope'] ?? null,
                ]));
        } catch (Throwable $e) {
            [, $message] = $this->describeException($e, $auth['token_url'], $monitor->timeout);

            return [null, 'Could not get access token: '.$message];
        }

        if (! $response->successful()) {
            return [null, sprintf('Token endpoint returned HTTP %d', $response->status())];
        }

        $token = $response->json('access_token');

        return is_string($token) && $token !== ''
            ? [$token, null]
            : [null, 'Token endpoint response has no access_token'];
    }

    private function runCustomChecker(MonitorConfig $monitor, Response $response): CheckOutcome
    {
        try {
            /** @var ResponseChecker $checker */
            $checker = $this->container->make($monitor->checker);

            return $checker->check($response, $monitor);
        } catch (Throwable $e) {
            return CheckOutcome::down(sprintf('Custom checker %s failed: %s', $monitor->checker, $e->getMessage()), 'checker');
        }
    }

    // ---- results ---------------------------------------------------------

    private function failed(MonitorConfig $monitor, string $source, string $message, ?int $responseMs = null): CheckResult
    {
        return new CheckResult(
            monitor: $monitor->name,
            status: CheckOutcome::DOWN,
            responseMs: $responseMs,
            httpStatus: null,
            error: $this->mask($message, $monitor),
            errorSource: $source,
            bodyExcerpt: null,
            checkedAt: CarbonImmutable::now(),
        );
    }

    /** @return array{0: string, 1: string} source and a readable message */
    private function describeException(Throwable $e, string $url, int $timeout): array
    {
        $raw = $e->getMessage();
        $host = parse_url($url, PHP_URL_HOST) ?: 'the server';
        $code = preg_match('/cURL error (\d+)/i', $raw, $m) === 1 ? (int) $m[1] : null;

        [$source, $friendly] = match (true) {
            $code === 28 || stripos($raw, 'timed out') !== false => ['timeout', "Request to {$host} timed out after {$timeout}s"],
            $code === 6 || stripos($raw, 'resolve host') !== false => ['dns', "Could not resolve host {$host} (DNS lookup failed)"],
            in_array($code, self::SSL_CURL_CODES, true) || preg_match('/\bSSL\b|certificate/i', $raw) === 1 => [
                'ssl', "SSL/TLS error connecting to {$host} (for an internal self-signed certificate set 'verify_ssl' => false)",
            ],
            $code === 7 => ['connection', "Could not connect to {$host} (connection refused or port closed)"],
            $code === 52 => ['connection', "{$host} closed the connection without sending a response"],
            $code === 56 => ['connection', "Connection to {$host} was reset"],
            default => ['connection', "Request to {$host} failed"],
        };

        // drop Guzzle's "(see https://curl.haxx.se/...) for <url>" tail
        $detail = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/\s*\(see https?:\/\/[^)]*\).*$/s', '', $raw)));
        if (mb_strlen($detail) > self::MAX_ERROR_DETAIL) {
            $detail = mb_substr($detail, 0, self::MAX_ERROR_DETAIL).'...';
        }

        return [$source, $detail === '' ? $friendly : "{$friendly}. {$detail}"];
    }

    private function excerpt(string $body, MonitorConfig $monitor): ?string
    {
        if ($body === '') {
            return null;
        }

        // mask before the final cut so a secret split by truncation can't leak;
        // the pre-cut keeps the regexes cheap on large bodies
        $masked = (string) $this->mask(substr($body, 0, self::MAX_BODY_BYTES * 4), $monitor);

        return strlen($masked) > self::MAX_BODY_BYTES
            ? mb_strcut($masked, 0, self::MAX_BODY_BYTES, 'UTF-8')
            : $masked;
    }

    // ---- small helpers ---------------------------------------------------

    /**
     * @param  list<string>  $keys
     * @return list<string> longest first
     */
    private function secretValues(MonitorConfig $monitor, array $keys): array
    {
        $values = [];

        $collect = function (array $data) use (&$collect, &$values, $keys): void {
            foreach ($data as $k => $v) {
                if (is_array($v)) {
                    $collect($v);
                } elseif (is_string($k) && in_array(strtolower($k), $keys, true) && is_scalar($v)) {
                    $values[] = (string) $v;
                }
            }
        };

        $collect($monitor->query);
        $collect($monitor->headers);
        if (is_array($monitor->body)) {
            $collect($monitor->body);
        }

        foreach (['token', 'password', 'client_secret'] as $authKey) {
            if (isset($monitor->auth[$authKey])) {
                $values[] = $monitor->auth[$authKey];
            }
        }

        // very short values would mask unrelated text
        $values = array_values(array_unique(array_filter($values, fn (string $v) => strlen($v) >= 3)));
        usort($values, fn ($a, $b) => strlen($b) <=> strlen($a));

        return $values;
    }

    private function header(MonitorConfig $monitor, string $name): ?string
    {
        foreach ($monitor->headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    private function elapsedMs(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
