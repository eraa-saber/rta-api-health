<?php

declare(strict_types=1);

namespace Rta\ApiHealth\Tests\Feature;

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Rta\ApiHealth\ApiHealthException;
use Rta\ApiHealth\ApiHealthServiceProvider;
use Rta\ApiHealth\Tests\TestCase;

final class ScheduleTest extends TestCase
{
    /** @return list<Event> */
    private function healthEvents(): array
    {
        // fresh Schedule so callAfterResolving runs with the current config
        $this->app->forgetInstance(Schedule::class);
        $schedule = $this->app->make(Schedule::class);

        return array_values(array_filter(
            $schedule->events(),
            fn (Event $e) => str_contains((string) $e->command, 'health:check'),
        ));
    }

    public function test_registers_hourly_by_default_without_overlapping(): void
    {
        $events = $this->healthEvents();

        $this->assertCount(1, $events);
        $this->assertSame('0 * * * *', $events[0]->expression);
        $this->assertTrue($events[0]->withoutOverlapping);
    }

    public function test_alias_from_config(): void
    {
        $this->app['config']->set('api-health.schedule', 'everyThirtyMinutes');

        $this->assertSame('*/30 * * * *', $this->healthEvents()[0]->expression);
    }

    public function test_cron_expression_from_config(): void
    {
        $this->app['config']->set('api-health.schedule', '15 8-17 * * 1-5');

        $this->assertSame('15 8-17 * * 1-5', $this->healthEvents()[0]->expression);
    }

    public function test_disabled_registers_nothing(): void
    {
        $this->app['config']->set('api-health.enabled', false);

        $this->assertSame([], $this->healthEvents());
    }

    public function test_frequency_parsing(): void
    {
        $this->assertSame('0 * * * *', ApiHealthServiceProvider::cronFor(null));
        $this->assertSame('0 * * * *', ApiHealthServiceProvider::cronFor(''));
        $this->assertSame('0 0 * * *', ApiHealthServiceProvider::cronFor('daily'));
        $this->assertSame('*/5 * * * *', ApiHealthServiceProvider::cronFor(' */5 * * * * '));
    }

    public function test_invalid_frequency_is_a_clear_error(): void
    {
        $this->expectException(ApiHealthException::class);
        $this->expectExceptionMessage('"schedule" must be a cron expression');

        ApiHealthServiceProvider::cronFor('every hour');
    }
}
