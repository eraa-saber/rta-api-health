<?php

declare(strict_types=1);

namespace Rta\ApiHealth\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Rta\ApiHealth\ApiHealthException;
use Rta\ApiHealth\HealthManager;
use Rta\ApiHealth\MonitorStatus;

/** Prints the last known status of every monitor. No HTTP calls. */
final class StatusCommand extends Command
{
    protected $signature = 'health:status';

    protected $description = 'Show the last known status of every configured API';

    public function handle(HealthManager $health): int
    {
        try {
            $statuses = $health->all();
        } catch (ApiHealthException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (QueryException $e) {
            $this->error('Could not read api_health_logs. Did you run "php artisan migrate"? '.$e->getMessage());

            return self::FAILURE;
        }

        if ($statuses === []) {
            $this->warn('No monitors configured. Add them under "monitors" in config/api-health.php.');

            return self::SUCCESS;
        }

        $this->table(['Monitor', 'Status', 'Since', 'Error'], array_map(fn (MonitorStatus $s) => [
            $s->monitor,
            $s->isUp() ? '<info>up</info>' : '<error>down</error>',
            $s->since?->toDateTimeString() ?? 'never failed',
            $s->error ?? '',
        ], array_values($statuses)));

        return self::SUCCESS;
    }
}
