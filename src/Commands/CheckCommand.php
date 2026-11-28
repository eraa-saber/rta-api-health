<?php

declare(strict_types=1);

namespace Rta\ApiHealth\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Rta\ApiHealth\ApiHealthException;
use Rta\ApiHealth\Checker;
use Rta\ApiHealth\HealthManager;

/** Runs the checks, logs status changes and emails on them. This is what the scheduler runs. */
final class CheckCommand extends Command
{
    protected $signature = 'health:check {monitor? : Monitor name from config/api-health.php (default: all)}';

    protected $description = 'Check the configured APIs now, log status changes and send alerts';

    public function handle(HealthManager $health, Checker $checker): int
    {
        try {
            $name = $this->argument('monitor');
            $monitors = is_string($name) && $name !== '' ? [$health->monitor($name)] : $health->monitors();
        } catch (ApiHealthException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($monitors === []) {
            $this->warn('No monitors configured. Add them under "monitors" in config/api-health.php.');

            return self::SUCCESS;
        }

        if (! $this->laravel['config']->get('api-health.enabled', true)) {
            $this->warn('api-health is disabled (API_HEALTH_ENABLED=false), so nothing is scheduled. Running now because you asked.');
        }

        $rows = [];
        $anyDown = false;

        foreach ($monitors as $monitor) {
            $result = $checker->check($monitor);
            $anyDown = $anyDown || $result->isDown();

            try {
                $change = $health->record($result);
            } catch (QueryException $e) {
                $this->error('Could not write to api_health_logs. Did you run "php artisan migrate"? '.$e->getMessage());

                return self::FAILURE;
            }

            $rows[] = [
                $result->monitor,
                $result->isUp() ? '<info>up</info>' : '<error>down</error>',
                $result->httpStatus ?? '-',
                $result->responseMs === null ? '-' : $result->responseMs.' ms',
                match ($change) {
                    HealthManager::WENT_DOWN => 'went down',
                    HealthManager::RECOVERED => 'recovered',
                    default => '-',
                },
                $result->error ?? '',
            ];
        }

        $this->table(['Monitor', 'Status', 'HTTP', 'Time', 'Change', 'Error'], $rows);

        return $anyDown ? self::FAILURE : self::SUCCESS;
    }
}
