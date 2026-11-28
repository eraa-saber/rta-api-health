<?php

declare(strict_types=1);

namespace Rta\ApiHealth\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Rta\ApiHealth\HealthLog;
use Rta\ApiHealth\Tests\TestCase;

final class CheckCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    public function test_checks_all_monitors_and_prints_table(): void
    {
        $this->setMonitors([
            'payments' => ['url' => 'https://pay.test/status'],
            'maps' => ['url' => 'https://maps.test/status'],
        ]);
        Http::fake(['*' => Http::response('OK')]);

        $code = Artisan::call('health:check');
        $output = Artisan::output();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('payments', $output);
        $this->assertStringContainsString('maps', $output);
        $this->assertStringContainsString('up', $output);
        Http::assertSentCount(2);
        $this->assertSame(0, HealthLog::query()->count()); // healthy checks write nothing
    }

    public function test_checks_a_single_monitor(): void
    {
        $this->setMonitors([
            'payments' => ['url' => 'https://pay.test/status'],
            'maps' => ['url' => 'https://maps.test/status'],
        ]);
        Http::fake(['*' => Http::response('OK')]);

        $this->assertSame(0, Artisan::call('health:check', ['monitor' => 'maps']));

        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'maps.test'));
    }

    public function test_down_monitor_is_logged_and_exits_1(): void
    {
        $this->setMonitors(['payments' => ['url' => 'https://pay.test/status']]);
        Http::fake(['*' => Http::response('nope', 500)]);

        $code = Artisan::call('health:check');
        $output = Artisan::output();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('went down', $output);
        $this->assertStringContainsString('Expected HTTP 2xx, got 500', $output);
        $this->assertSame(1, HealthLog::query()->where('status', 'down')->count());
    }

    public function test_recovery_is_shown(): void
    {
        $this->setMonitors(['payments' => ['url' => 'https://pay.test/status']]);
        Http::fake(['*' => Http::sequence()->push('nope', 500)->push('OK')]);

        Artisan::call('health:check');
        $this->assertSame(0, Artisan::call('health:check'));
        $this->assertStringContainsString('recovered', Artisan::output());
    }

    public function test_unknown_monitor(): void
    {
        $this->setMonitors(['payments' => ['url' => 'https://pay.test/status']]);

        $this->assertSame(1, Artisan::call('health:check', ['monitor' => 'sms']));
        $this->assertStringContainsString('Monitor [sms] is not defined', Artisan::output());
    }

    public function test_invalid_config_prints_clear_error(): void
    {
        $this->setMonitors(['sms' => ['url' => '/CheckCredit']]);

        $this->assertSame(1, Artisan::call('health:check'));
        $this->assertStringContainsString('Invalid api-health monitor [sms]', Artisan::output());
    }

    public function test_no_monitors_configured(): void
    {
        $this->setMonitors([]);

        $this->assertSame(0, Artisan::call('health:check'));
        $this->assertStringContainsString('No monitors configured', Artisan::output());
    }

    public function test_warns_when_disabled_but_still_runs(): void
    {
        $this->app['config']->set('api-health.enabled', false);
        $this->setMonitors(['payments' => ['url' => 'https://pay.test/status']]);
        Http::fake(['*' => Http::response('OK')]);

        $this->assertSame(0, Artisan::call('health:check'));
        $this->assertStringContainsString('api-health is disabled', Artisan::output());
        Http::assertSentCount(1);
    }
}
