<?php

declare(strict_types=1);

namespace Rta\ApiHealth;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;

/** Applies the config rules (expected_status, body_contains, json) to a response; all must pass. */
final class ExpectationEvaluator
{
    private const MAX_SHOWN_LENGTH = 100;

    public function evaluate(MonitorConfig $monitor, Response $response): CheckOutcome
    {
        /** @var list<array{0: string, 1: string}> $failures [source, message] */
        $failures = [
            ...$this->checkStatus($monitor, $response),
            ...$this->checkBody($monitor, $response),
            ...$this->checkJson($monitor, $response),
        ];

        if ($failures === []) {
            return CheckOutcome::up();
        }

        return CheckOutcome::down(implode('; ', array_column($failures, 1)), $failures[0][0]);
    }

    /** @return list<array{0: string, 1: string}> */
    private function checkStatus(MonitorConfig $monitor, Response $response): array
    {
        $status = $response->status();

        $ok = $monitor->expectedStatus === null
            ? $status >= 200 && $status < 300
            : in_array($status, $monitor->expectedStatus, true);

        if ($ok) {
            return [];
        }

        $expected = $monitor->expectedStatus === null ? '2xx' : implode(' or ', $monitor->expectedStatus);

        return [['http_status', "Expected HTTP {$expected}, got {$status}"]];
    }

    /** @return list<array{0: string, 1: string}> */
    private function checkBody(MonitorConfig $monitor, Response $response): array
    {
        $failures = [];

        foreach ($monitor->bodyContains as $needle) {
            if (! str_contains($response->body(), $needle)) {
                $failures[] = ['body', sprintf('Response body does not contain "%s"', $needle)];
            }
        }

        return $failures;
    }

    /** @return list<array{0: string, 1: string}> */
    private function checkJson(MonitorConfig $monitor, Response $response): array
    {
        if ($monitor->json === []) {
            return [];
        }

        $data = json_decode($response->body(), true);

        if (! is_array($data)) {
            return [['json', 'Response body is not valid JSON']];
        }

        $failures = [];

        foreach ($monitor->json as $path => $expected) {
            $problem = $this->checkPath($data, (string) $path, $expected);

            if ($problem !== null) {
                $failures[] = ['json', sprintf('JSON "%s" %s', $path, $problem)];
            }
        }

        return $failures;
    }

    /** @param array<mixed> $data */
    private function checkPath(array $data, string $path, mixed $expected): ?string
    {
        $exists = Arr::has($data, $path);
        $actual = $exists ? Arr::get($data, $path) : null;

        switch (MonitorConfig::jsonOperator($expected)) {
            case 'exists':
                return $exists ? null : 'is missing';

            case 'missing':
                return $exists ? 'should be missing but is '.$this->show($actual) : null;

            case 'not_empty':
                if (! $exists) {
                    return 'is missing';
                }

                return $this->isEmpty($actual) ? 'is empty' : null;

            case 'in':
                if (! $exists) {
                    return 'is missing';
                }

                foreach ($expected[1] as $option) {
                    if ($this->same($actual, $option)) {
                        return null;
                    }
                }

                return sprintf('expected one of %s, got %s', $this->show($expected[1]), $this->show($actual));

            default:
                if (! $exists) {
                    return sprintf('is missing (expected %s)', $this->show($expected));
                }

                return $this->same($actual, $expected)
                    ? null
                    : sprintf('expected %s, got %s', $this->show($expected), $this->show($actual));
        }
    }

    /** Numbers compare loosely ("200" == 200); everything else strictly. */
    private function same(mixed $actual, mixed $expected): bool
    {
        if (is_numeric($actual) && is_numeric($expected) && ! is_bool($actual) && ! is_bool($expected)) {
            return $actual == $expected;
        }

        return $actual === $expected;
    }

    private function isEmpty(mixed $value): bool
    {
        return $value === null || $value === [] || (is_string($value) && trim($value) === '');
    }

    private function show(mixed $value): string
    {
        $shown = (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return mb_strlen($shown) > self::MAX_SHOWN_LENGTH
            ? mb_substr($shown, 0, self::MAX_SHOWN_LENGTH).'...'
            : $shown;
    }
}
