<?php

declare(strict_types=1);

namespace Rta\ApiHealth\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Rta\ApiHealth\CheckResult;
use Rta\ApiHealth\HealthAlert;
use Rta\ApiHealth\HealthLog;
use Rta\ApiHealth\HealthManager;
use Rta\ApiHealth\Tests\TestCase;
use RuntimeException;

final class RecordStatusTest extends TestCase
{
    private function record(CheckResult $result): ?string
    {
        return $this->app->make(HealthManager::class)->record($result);
    }

    private function checkResult(string $status, string $at = '2026-11-28 10:00:00', string $monitor = 'sms'): CheckResult
    {
        $down = $status === 'down';

        return new CheckResult(
            monitor: $monitor,
            status: $status,
            responseMs: 120,
            httpStatus: $down ? 500 : 200,
            error: $down ? 'Expected HTTP 2xx, got 500' : null,
            errorSource: $down ? 'http_status' : null,
            bodyExcerpt: $down ? 'Server Error' : 'OK',
            checkedAt: CarbonImmutable::parse($at),
        );
    }

    private function sentAlerts(string $type): int
    {
        return Notification::sent(new AnonymousNotifiable(), HealthAlert::class)
            ->filter(fn (HealthAlert $n) => $n->type === $type)
            ->count();
    }

    public function test_healthy_check_writes_nothing(): void
    {
        Notification::fake();

        $this->assertNull($this->record($this->checkResult('up')));

        $this->assertSame(0, HealthLog::query()->count());
        Notification::assertNothingSent();
    }

    public function test_first_failure_logs_and_emails(): void
    {
        Notification::fake();

        $this->assertSame(HealthManager::WENT_DOWN, $this->record($this->checkResult('down')));

        $log = HealthLog::query()->sole();
        $this->assertSame('sms', $log->monitor);
        $this->assertSame('down', $log->status);
        $this->assertSame('http_status', $log->error_source);
        $this->assertSame('Expected HTTP 2xx, got 500', $log->error);
        $this->assertSame(500, $log->http_status);
        $this->assertSame('Server Error', $log->body_excerpt);
        $this->assertTrue($log->alert_sent);

        Notification::assertSentTo(
            new AnonymousNotifiable(),
            HealthAlert::class,
            fn (HealthAlert $n, $channels, $notifiable) => $n->type === HealthAlert::DOWN
                && $n->monitor === 'sms'
                && $notifiable->routes['mail'] === ['dev@company.test'],
        );
    }

    public function test_repeated_failures_do_not_log_or_email_again(): void
    {
        Notification::fake();

        $this->record($this->checkResult('down', '2026-11-28 10:00:00'));
        $this->assertNull($this->record($this->checkResult('down', '2026-11-28 11:00:00')));
        $this->assertNull($this->record($this->checkResult('down', '2026-11-28 12:00:00')));

        $this->assertSame(1, HealthLog::query()->count());
        $this->assertSame(1, $this->sentAlerts(HealthAlert::DOWN));
    }

    public function test_recovery_logs_downtime_and_emails(): void
    {
        Notification::fake();

        $this->record($this->checkResult('down', '2026-11-28 10:00:00'));
        $this->assertSame(HealthManager::RECOVERED, $this->record($this->checkResult('up', '2026-11-28 12:30:00')));

        $log = HealthLog::query()->where('status', 'up')->sole();
        $this->assertSame(9000, $log->downtime_seconds);
        $this->assertNull($log->error);

        Notification::assertSentTo(
            new AnonymousNotifiable(),
            HealthAlert::class,
            fn (HealthAlert $n) => $n->type === HealthAlert::RECOVERED
                && $n->downtimeSeconds === 9000
                && $n->downSince->toDateTimeString() === '2026-11-28 10:00:00',
        );
    }

    public function test_goes_down_again_after_recovery(): void
    {
        Notification::fake();

        $this->record($this->checkResult('down', '2026-11-28 10:00:00'));
        $this->record($this->checkResult('up', '2026-11-28 11:00:00'));
        $this->assertSame(HealthManager::WENT_DOWN, $this->record($this->checkResult('down', '2026-11-28 12:00:00')));

        $this->assertSame(3, HealthLog::query()->count());
        $this->assertSame(2, $this->sentAlerts(HealthAlert::DOWN));
        $this->assertSame(1, $this->sentAlerts(HealthAlert::RECOVERED));
    }

    public function test_monitors_are_tracked_independently(): void
    {
        Notification::fake();

        $this->record($this->checkResult('down', monitor: 'sms'));

        $this->assertNull($this->record($this->checkResult('up', monitor: 'payments')));
        $this->assertSame(HealthManager::WENT_DOWN, $this->record($this->checkResult('down', monitor: 'payments')));
    }

    public function test_no_recipients_still_logs_but_sends_nothing(): void
    {
        Notification::fake();
        $this->app['config']->set('api-health.notify.mail', []);

        $this->record($this->checkResult('down'));

        $this->assertFalse(HealthLog::query()->sole()->alert_sent);
        Notification::assertNothingSent();
    }

    public function test_recipients_can_be_a_comma_separated_string(): void
    {
        Notification::fake();
        $this->app['config']->set('api-health.notify.mail', 'a@x.test, b@x.test');

        $this->record($this->checkResult('down'));

        Notification::assertSentTo(
            new AnonymousNotifiable(),
            HealthAlert::class,
            fn ($n, $c, $notifiable) => $notifiable->routes['mail'] === ['a@x.test', 'b@x.test'],
        );
    }

    public function test_mail_failure_does_not_break_the_check(): void
    {
        Notification::shouldReceive('send')->andThrow(new RuntimeException('SMTP down'));
        Log::spy();

        $this->assertSame(HealthManager::WENT_DOWN, $this->record($this->checkResult('down')));

        $this->assertFalse(HealthLog::query()->sole()->alert_sent);
        Log::shouldHaveReceived('error')->withArgs(fn ($msg) => str_contains($msg, 'Failed to send alert email for sms: SMTP down'));
    }

    public function test_emails_render_the_details(): void
    {
        $down = HealthAlert::down($this->checkResult('down'))->toMail(new AnonymousNotifiable());
        $this->assertSame('[RTA] API down: sms', $down->subject);
        $this->assertContains('**Reason:** Expected HTTP 2xx, got 500', $down->introLines);
        $this->assertContains('**HTTP status:** 500', $down->introLines);

        $up = HealthAlert::recovered(
            'sms',
            CarbonImmutable::parse('2026-11-28 10:00:00'),
            CarbonImmutable::parse('2026-11-28 12:30:00'),
        )->toMail(new AnonymousNotifiable());
        $this->assertSame('[RTA] API recovered: sms', $up->subject);
        $this->assertContains('**Downtime:** 2 hours 30 minutes', $up->introLines);
    }
}
