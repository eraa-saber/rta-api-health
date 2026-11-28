<?php

declare(strict_types=1);

namespace Rta\ApiHealth;

/** One monitor from config/api-health.php, validated. Identified by its config key. */
final class MonitorConfig
{
    public const OPTIONS = [
        'url', 'method', 'timeout', 'headers', 'query', 'body', 'body_format',
        'expected_status', 'body_contains', 'json', 'verify_ssl', 'mask', 'checker', 'auth',
    ];

    public const DEFAULTABLE = ['timeout', 'verify_ssl'];

    public const JSON_OPERATORS = ['exists', 'missing', 'not_empty', 'in'];

    private const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD'];

    /** type => [required fields, optional fields] */
    private const AUTH_FIELDS = [
        'bearer' => [['token'], []],
        'basic' => [['username', 'password'], []],
        'oauth2_client_credentials' => [['token_url', 'client_id', 'client_secret'], ['scope']],
    ];

    private const BUILT_IN_DEFAULTS = ['timeout' => 10, 'verify_ssl' => true];

    private const MAX_TIMEOUT = 300;

    private const NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.\-]{0,99}$/';

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $query
     * @param  array<mixed>|string|null  $body
     * @param  list<int>|null  $expectedStatus  null = any 2xx
     * @param  list<string>  $bodyContains
     * @param  array<string, mixed>  $json
     * @param  list<string>  $mask
     * @param  class-string<ResponseChecker>|null  $checker
     * @param  array<string, string>|null  $auth
     */
    public function __construct(
        public readonly string $name,
        public readonly string $url,
        public readonly string $method,
        public readonly int $timeout,
        public readonly array $headers,
        public readonly array $query,
        public readonly array|string|null $body,
        public readonly string $bodyFormat,
        public readonly ?array $expectedStatus,
        public readonly array $bodyContains,
        public readonly array $json,
        public readonly bool $verifySsl,
        public readonly array $mask,
        public readonly ?string $checker,
        public readonly ?array $auth,
    ) {
    }

    /**
     * Validate a raw config entry and build it. Env strings are cast ("30" => 30, "false" => false).
     *
     * @param  array<string, mixed>  $defaults  the api-health.defaults config
     *
     * @throws ApiHealthException
     */
    public static function fromArray(string|int $name, mixed $config, array $defaults = []): self
    {
        if (! is_string($name) || preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw ApiHealthException::invalidName($name);
        }

        if (! is_array($config)) {
            throw ApiHealthException::invalidMonitor($name, 'the definition must be an array of options.');
        }

        self::rejectUnknown($name, '', $config, self::OPTIONS);

        // null means "not set", so an empty env value falls back to the defaults
        $c = array_replace(
            self::BUILT_IN_DEFAULTS,
            array_filter($defaults, fn ($v) => $v !== null),
            array_filter($config, fn ($v) => $v !== null),
        );

        $body = $c['body'] ?? null;
        if ($body !== null && ! is_array($body) && ! is_string($body)) {
            throw ApiHealthException::invalidMonitor($name, '"body" must be an array (sent as json/form) or a raw string.');
        }

        $bodyFormat = self::oneOf($name, 'body_format', strtolower((string) ($c['body_format'] ?? 'json')), ['json', 'form']);
        if ($bodyFormat === 'form' && is_string($body)) {
            throw ApiHealthException::invalidMonitor($name, '"body_format" => "form" needs "body" to be an array.');
        }

        return new self(
            name: $name,
            url: self::url($name, 'url', $c['url'] ?? null),
            method: self::oneOf($name, 'method', strtoupper((string) ($c['method'] ?? 'GET')), self::METHODS),
            timeout: self::int($name, 'timeout', $c['timeout'], 1, self::MAX_TIMEOUT),
            headers: array_map('strval', self::map($name, 'headers', $c['headers'] ?? [], true)),
            query: self::map($name, 'query', $c['query'] ?? []),
            body: $body,
            bodyFormat: $bodyFormat,
            expectedStatus: self::expectedStatus($name, $c['expected_status'] ?? null),
            bodyContains: self::stringList($name, 'body_contains', $c['body_contains'] ?? []),
            json: self::json($name, $c['json'] ?? []),
            verifySsl: self::bool($name, 'verify_ssl', $c['verify_ssl']),
            mask: self::stringList($name, 'mask', $c['mask'] ?? []),
            checker: self::checker($name, $c['checker'] ?? null),
            auth: self::auth($name, $c['auth'] ?? null),
        );
    }

    /** @throws ApiHealthException */
    public static function validateDefaults(mixed $defaults): void
    {
        if ($defaults === null) {
            return;
        }

        if (! is_array($defaults)) {
            throw ApiHealthException::invalidConfig('"defaults" must be an array.');
        }

        $unknown = array_diff(array_keys($defaults), self::DEFAULTABLE);
        if ($unknown !== []) {
            throw ApiHealthException::invalidConfig(sprintf(
                '"defaults" has unknown option(s): %s. Allowed: %s.',
                implode(', ', $unknown),
                implode(', ', self::DEFAULTABLE),
            ));
        }
    }

    /** Operator name if $expected is an operator like ['not_empty'], otherwise null (a literal value). */
    public static function jsonOperator(mixed $expected): ?string
    {
        if (! is_array($expected) || ! isset($expected[0]) || ! is_string($expected[0])) {
            return null;
        }

        return in_array($expected[0], self::JSON_OPERATORS, true) ? $expected[0] : null;
    }

    public function authType(): ?string
    {
        return $this->auth['type'] ?? null;
    }

    // ---- validation helpers ---------------------------------------------

    /** @param array<mixed> $values @param list<string> $allowed */
    private static function rejectUnknown(string $name, string $prefix, array $values, array $allowed): void
    {
        $unknown = array_diff(array_keys($values), $allowed);

        if ($unknown !== []) {
            throw ApiHealthException::invalidMonitor($name, sprintf(
                '%sunknown option(s): %s. Allowed: %s.',
                $prefix,
                implode(', ', $unknown),
                implode(', ', $allowed),
            ));
        }
    }

    private static function url(string $name, string $key, mixed $value): string
    {
        if (! is_string($value) || trim($value) === '') {
            throw ApiHealthException::invalidMonitor($name, sprintf('"%s" is required (is its env variable set?).', $key));
        }

        $parts = parse_url($value);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if ($parts === false || ! in_array($scheme, ['http', 'https'], true) || empty($parts['host'])) {
            // show the value without its query string, which may hold credentials
            throw ApiHealthException::invalidMonitor($name, sprintf(
                '"%s" must be an absolute http(s) URL, got "%s" (is its env variable set?).',
                $key,
                strtok($value, '?'),
            ));
        }

        return $value;
    }

    /** @param list<string> $allowed */
    private static function oneOf(string $name, string $key, string $value, array $allowed): string
    {
        if (! in_array($value, $allowed, true)) {
            throw ApiHealthException::invalidMonitor($name, sprintf(
                '"%s" must be one of %s, got "%s".',
                $key,
                implode(', ', $allowed),
                $value,
            ));
        }

        return $value;
    }

    private static function int(string $name, string $key, mixed $value, int $min, int $max): int
    {
        if (is_string($value) && preg_match('/^\s*\d+\s*$/', $value) === 1) {
            $value = (int) trim($value);
        }

        if (! is_int($value) || $value < $min || $value > $max) {
            throw ApiHealthException::invalidMonitor($name, sprintf(
                '"%s" must be a whole number between %d and %d, got %s.',
                $key,
                $min,
                $max,
                self::describe($value),
            ));
        }

        return $value;
    }

    private static function bool(string $name, string $key, mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return match (is_scalar($value) ? strtolower(trim((string) $value)) : null) {
            '1', 'true', 'yes', 'on' => true,
            '0', 'false', 'no', 'off' => false,
            default => throw ApiHealthException::invalidMonitor($name, sprintf(
                '"%s" must be true or false, got %s.',
                $key,
                self::describe($value),
            )),
        };
    }

    /** @return array<string, mixed> */
    private static function map(string $name, string $key, mixed $value, bool $scalarValues = false): array
    {
        if (! is_array($value)) {
            throw ApiHealthException::invalidMonitor($name, sprintf('"%s" must be an array.', $key));
        }

        foreach ($value as $k => $v) {
            if (! is_string($k) || $k === '') {
                throw ApiHealthException::invalidMonitor($name, sprintf('"%s" must be keyed by name, e.g. [\'key\' => \'value\'].', $key));
            }

            if ($scalarValues && ! is_scalar($v) && $v !== null) {
                throw ApiHealthException::invalidMonitor($name, sprintf('"%s.%s" must be a string.', $key, $k));
            }
        }

        return $value;
    }

    /** @return list<string> */
    private static function stringList(string $name, string $key, mixed $value): array
    {
        $list = is_string($value) ? [$value] : $value;

        if (! is_array($list)) {
            throw ApiHealthException::invalidMonitor($name, sprintf('"%s" must be a string or a list of strings.', $key));
        }

        foreach ($list as $item) {
            if (! is_string($item) || $item === '') {
                throw ApiHealthException::invalidMonitor($name, sprintf('"%s" must contain only non-empty strings.', $key));
            }
        }

        return array_values($list);
    }

    /** @return list<int>|null */
    private static function expectedStatus(string $name, mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        $list = is_array($value) ? $value : [$value];

        if ($list === []) {
            throw ApiHealthException::invalidMonitor($name, '"expected_status" must not be an empty list (use null for any 2xx).');
        }

        return array_values(array_map(fn ($code) => self::int($name, 'expected_status', $code, 100, 599), $list));
    }

    /** @return array<string, mixed> */
    private static function json(string $name, mixed $value): array
    {
        $rules = self::map($name, 'json', $value);

        foreach ($rules as $path => $expected) {
            $operator = self::jsonOperator($expected);

            if ($operator === 'in' && (! isset($expected[1]) || ! is_array($expected[1]) || $expected[1] === [])) {
                throw ApiHealthException::invalidMonitor($name, sprintf(
                    '"json.%s": the "in" operator needs a non-empty list, e.g. [\'in\', [\'200\', \'201\']].',
                    $path,
                ));
            }

            // a list starting with an unknown word is most likely a mistyped operator
            if ($operator === null && is_array($expected) && array_is_list($expected) && isset($expected[0]) && is_string($expected[0])) {
                throw ApiHealthException::invalidMonitor($name, sprintf(
                    '"json.%s": unknown operator "%s". Allowed: %s.',
                    $path,
                    $expected[0],
                    implode(', ', self::JSON_OPERATORS),
                ));
            }
        }

        return $rules;
    }

    private static function checker(string $name, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value) || ! class_exists($value)) {
            throw ApiHealthException::invalidMonitor($name, sprintf('"checker" class %s does not exist.', self::describe($value)));
        }

        if (! is_subclass_of($value, ResponseChecker::class)) {
            throw ApiHealthException::invalidMonitor($name, sprintf('"checker" class %s must implement %s.', $value, ResponseChecker::class));
        }

        return $value;
    }

    /** @return array<string, string>|null */
    private static function auth(string $name, mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        if (! is_array($value)) {
            throw ApiHealthException::invalidMonitor($name, '"auth" must be an array with a "type".');
        }

        $type = self::oneOf($name, 'auth.type', (string) ($value['type'] ?? ''), array_keys(self::AUTH_FIELDS));
        [$required, $optional] = self::AUTH_FIELDS[$type];

        self::rejectUnknown($name, sprintf('"auth" (%s) has ', $type), $value, ['type', ...$required, ...$optional]);

        $auth = ['type' => $type];

        foreach ($required as $key) {
            if (! isset($value[$key]) || ! is_scalar($value[$key]) || (string) $value[$key] === '') {
                throw ApiHealthException::invalidMonitor($name, sprintf(
                    '"auth.%s" is required for auth type "%s" (is its env variable set?).',
                    $key,
                    $type,
                ));
            }
            $auth[$key] = (string) $value[$key];
        }

        foreach ($optional as $key) {
            if (isset($value[$key]) && $value[$key] !== '') {
                $auth[$key] = (string) $value[$key];
            }
        }

        if (isset($auth['token_url'])) {
            self::url($name, 'auth.token_url', $auth['token_url']);
        }

        return $auth;
    }

    private static function describe(mixed $value): string
    {
        return is_scalar($value) ? var_export($value, true) : get_debug_type($value);
    }
}
