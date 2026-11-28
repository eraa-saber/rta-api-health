<?php

declare(strict_types=1);

namespace Rta\ApiHealth;

use Cron\CronExpression;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Rta\ApiHealth\Commands\CheckCommand;
use Rta\ApiHealth\Commands\StatusCommand;

class ApiHealthServiceProvider extends ServiceProvider
{
    /** Values accepted by the "schedule" config besides a raw cron expression. */
    public const SCHEDULES = [
        'everyMinute' => '* * * * *',
        'everyFiveMinutes' => '*/5 * * * *',
        'everyTenMinutes' => '*/10 * * * *',
        'everyFifteenMinutes' => '*/15 * * * *',
        'everyThirtyMinutes' => '*/30 * * * *',
        'hourly' => '0 * * * *',
        'everyTwoHours' => '0 */2 * * *',
        'everySixHours' => '0 */6 * * *',
        'daily' => '0 0 * * *',
    ];

    /** Lock expiry for withoutOverlapping, so a killed run can't block checks for a whole day. */
    private const OVERLAP_LOCK_MINUTES = 60;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/api-health.php', 'api-health');

        $this->app->singleton(HealthManager::class);
        $this->app->singleton(Checker::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../config/api-health.php' => $this->app->configPath('api-health.php'),
        ], 'api-health-config');

        $this->commands([CheckCommand::class, StatusCommand::class]);

        // register ourselves in the app's scheduler, no Kernel changes needed
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $config = $this->app['config'];

            if (! filter_var($config->get('api-health.enabled', true), FILTER_VALIDATE_BOOLEAN)) {
                return;
            }

            $schedule->command('health:check')
                ->cron(self::cronFor($config->get('api-health.schedule')))
                ->withoutOverlapping(self::OVERLAP_LOCK_MINUTES);
        });
    }

    /** Turn the "schedule" config value (alias or cron expression) into a cron expression. */
    public static function cronFor(mixed $value): string
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return self::SCHEDULES['hourly'];
        }

        if (is_string($value)) {
            $value = trim($value);

            if (isset(self::SCHEDULES[$value])) {
                return self::SCHEDULES[$value];
            }

            if (preg_match('/^\S+(\s+\S+){4}$/', $value) === 1 && CronExpression::isValidExpression($value)) {
                return $value;
            }
        }

        throw ApiHealthException::invalidConfig(sprintf(
            '"schedule" must be a cron expression (e.g. "*/30 * * * *") or one of: %s. Got %s.',
            implode(', ', array_keys(self::SCHEDULES)),
            is_scalar($value) ? var_export($value, true) : get_debug_type($value),
        ));
    }
}
