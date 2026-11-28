<?php

declare(strict_types=1);

namespace Rta\ApiHealth\Tests\Unit;

use Rta\ApiHealth\ExpectationEvaluator;
use Rta\ApiHealth\Tests\TestCase;

final class ExpectationEvaluatorTest extends TestCase
{
    private ExpectationEvaluator $evaluator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->evaluator = new ExpectationEvaluator();
    }

    public function test_any_2xx_passes_by_default(): void
    {
        $this->assertSame('up', $this->evaluator->evaluate($this->monitor(), $this->response('', 204))->status);
    }

    public function test_non_2xx_fails_by_default(): void
    {
        $outcome = $this->evaluator->evaluate($this->monitor(), $this->response('oops', 500));

        $this->assertSame('down', $outcome->status);
        $this->assertSame('http_status', $outcome->source);
        $this->assertSame('Expected HTTP 2xx, got 500', $outcome->reason);
    }

    public function test_expected_status_list(): void
    {
        $monitor = $this->monitor(['expected_status' => [200, 401]]);

        $this->assertSame('up', $this->evaluator->evaluate($monitor, $this->response('', 401))->status);

        $outcome = $this->evaluator->evaluate($monitor, $this->response('', 204));
        $this->assertSame('Expected HTTP 200 or 401, got 204', $outcome->reason);
    }

    public function test_body_contains(): void
    {
        $monitor = $this->monitor(['body_contains' => ['OK', 'ready']]);

        $this->assertSame('up', $this->evaluator->evaluate($monitor, $this->response('OK, ready'))->status);

        $outcome = $this->evaluator->evaluate($monitor, $this->response('OK'));
        $this->assertSame('down', $outcome->status);
        $this->assertSame('body', $outcome->source);
        $this->assertSame('Response body does not contain "ready"', $outcome->reason);
    }

    public function test_json_equality_treats_numeric_strings_as_numbers(): void
    {
        $monitor = $this->monitor(['json' => ['Message.Header.responseCode' => '200', 'ok' => true]]);
        $body = ['Message' => ['Header' => ['responseCode' => 200]], 'ok' => true];

        $this->assertSame('up', $this->evaluator->evaluate($monitor, $this->response($body))->status);
    }

    public function test_json_equality_is_strict_for_non_numbers(): void
    {
        $monitor = $this->monitor(['json' => ['ok' => true]]);

        $outcome = $this->evaluator->evaluate($monitor, $this->response(['ok' => 'success']));

        $this->assertSame('down', $outcome->status);
        $this->assertSame('JSON "ok" expected true, got "success"', $outcome->reason);
    }

    public function test_json_missing_path(): void
    {
        $outcome = $this->evaluator->evaluate(
            $this->monitor(['json' => ['Status' => 'success']]),
            $this->response(['status' => 'success']),
            10,
        );

        $this->assertSame('JSON "Status" is missing (expected "success")', $outcome->reason);
    }

    public function test_json_operators(): void
    {
        $monitor = $this->monitor(['json' => [
            'data.output' => ['not_empty'],
            'data.error' => ['missing'],
            'data.id' => ['exists'],
            'data.code' => ['in', ['200', '201']],
        ]]);

        $good = ['data' => ['output' => ['x'], 'id' => null, 'code' => 201]];
        $this->assertSame('up', $this->evaluator->evaluate($monitor, $this->response($good))->status);

        $bad = ['data' => ['output' => [], 'error' => ['ErrCode' => 633], 'code' => '500']];
        $outcome = $this->evaluator->evaluate($monitor, $this->response($bad));

        $this->assertSame('down', $outcome->status);
        $this->assertSame('json', $outcome->source);
        $this->assertStringContainsString('JSON "data.output" is empty', $outcome->reason);
        $this->assertStringContainsString('JSON "data.error" should be missing but is {"ErrCode":633}', $outcome->reason);
        $this->assertStringContainsString('JSON "data.id" is missing', $outcome->reason);
        $this->assertStringContainsString('JSON "data.code" expected one of ["200","201"], got "500"', $outcome->reason);
    }

    public function test_whitespace_string_counts_as_empty(): void
    {
        $outcome = $this->evaluator->evaluate(
            $this->monitor(['json' => ['name' => ['not_empty']]]),
            $this->response(['name' => '  ']),
            10,
        );

        $this->assertSame('JSON "name" is empty', $outcome->reason);
    }

    public function test_invalid_json_body(): void
    {
        $outcome = $this->evaluator->evaluate($this->monitor(['json' => ['a' => 1]]), $this->response('<html>'));

        $this->assertSame('down', $outcome->status);
        $this->assertSame('Response body is not valid JSON', $outcome->reason);
    }


    public function test_all_failures_are_reported(): void
    {
        $monitor = $this->monitor(['body_contains' => 'OK', 'json' => ['a' => 1]]);

        $outcome = $this->evaluator->evaluate($monitor, $this->response('nope', 503));

        $this->assertSame('down', $outcome->status);
        $this->assertSame('http_status', $outcome->source);
        $this->assertSame(
            'Expected HTTP 2xx, got 503; Response body does not contain "OK"; Response body is not valid JSON',
            $outcome->reason,
        );
    }
}
