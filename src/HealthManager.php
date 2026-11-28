<?php

declare(strict_types=1);

namespace Rta\ApiHealth;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Reads the monitors from the config, answers "is this API up?" from the last log row,
 * and records status changes (log row + email). Behind the Health facade.
 */
final class HealthManager
{
    public const WENT_DOWN = 'went_down';
    public const RECOVERED = 'recovered';

    public function __construct(private readonly Config $config)
    {
    }

    // ---- monitors from config -------------------------------------------

    /** @return list<string> */
    public function names(): array
    {
        return array_map('strval', array_keys($this->rawMonitors()));
    }

    /**
     * @return array<string, MonitorConfig>
     *
     * @throws ApiHealthException
     */
    public function monitors(): array
    {
        $monitors = [];

        foreach ($this->rawMonitors() as $name => $definition) {
            $monitors[(string) $name] = $this->build($name, $definition);
        }

        return $monitors;
    }

    /** @throws ApiHealthException */
    public function monitor(string $name): MonitorConfig
    {
        $raw = $this->rawMonitors();

        if (! array_key_exists($name, $raw)) {
            throw ApiHealthException::unknownMonitor($name, $this->names());
        }

        return $this->build($name, $raw[$name]);
    }

    // ---- status (no HTTP calls) -----------------------------------------

    public function isUp(string $monitor): bool
    {
        return $this->status($monitor)->isUp();
    }

    public function isDown(string $monitor): bool
    {
        return $this->status($monitor)->isDown();
    }

    /** @throws ApiHealthException for a monitor that is not in the config */
    public function status(string $monitor): MonitorStatus
    {
        if (! in_array($monitor, $this->names(), true)) {
            throw ApiHealthException::unknownMonitor($monitor, $this->names());
        }

        return $this->statusFromLog($monitor);
    }

    /** @return array<string, MonitorStatus> every monitor in the config */
    public function all(): array
    {
        $statuses = [];

        foreach ($this->names() as $monitor) {
            $statuses[$monitor] = $this->statusFromLog($monitor);
        }

        return $statuses;
    }

    // ---- recording ------------------------------------------------------

    /**
     * Compare a result with the last logged status. Only on a change: write a row and email.
     *
     * @return string|null WENT_DOWN, RECOVERED, or null when nothing changed
     */
    public function record(CheckResult $result): ?string
    {
        $last = HealthLog::latestFor($result->monitor);
        $wasDown = $last !== null && $last->status === CheckOutcome::DOWN;

        if ($result->isDown() && ! $wasDown) {
            Log::error(sprintf('[api-health] %s is down: %s', $result->monitor, $result->error));

            $log = HealthLog::query()->create([
                'monitor' => $result->monitor,
                'status' => CheckOutcome::DOWN,
                'error_source' => $result->errorSource,
                'error' => $result->error,
                'http_status' => $result->httpStatus,
                'response_ms' => $result->responseMs,
                'body_excerpt' => $result->bodyExcerpt,
                'checked_at' => $result->checkedAt,
            ]);

            $this->sendAlert($log, HealthAlert::down($result));

            return self::WENT_DOWN;
        }

        if ($result->isUp() && $wasDown) {
            $alert = HealthAlert::recovered($result->monitor, $last->checked_at, $result->checkedAt);

            Log::info(sprintf('[api-health] %s recovered after %s', $result->monitor, HealthAlert::humanDuration((int) $alert->downtimeSeconds)));

            $log = HealthLog::query()->create([
                'monitor' => $result->monitor,
                'status' => CheckOutcome::UP,
                'http_status' => $result->httpStatus,
                'response_ms' => $result->responseMs,
                'downtime_seconds' => $alert->downtimeSeconds,
                'checked_at' => $result->checkedAt,
            ]);

            $this->sendAlert($log, $alert);

            return self::RECOVERED;
        }

        return null;
    }

    // ---- internals ------------------------------------------------------

    private function sendAlert(HealthLog $log, HealthAlert $alert): void
    {
        $mail = $this->config->get('api-health.notify.mail', []);
        $recipients = array_values(array_filter(array_map('trim', is_string($mail) ? explode(',', $mail) : (array) $mail)));

        if ($recipients === []) {
            Log::warning('[api-health] No alert recipients set (API_HEALTH_MAIL_TO); email not sent for '.$log->monitor);

            return;
        }

        try {
            Notification::route('mail', $recipients)->notify($alert);
            $log->forceFill(['alert_sent' => true])->save();
        } catch (Throwable $e) {
            // a broken mailer must not break the health check itself
            Log::error(sprintf('[api-health] Failed to send alert email for %s: %s', $log->monitor, $e->getMessage()));
        }
    }

    private function statusFromLog(string $monitor): MonitorStatus
    {
        $log = HealthLog::latestFor($monitor);

        // no row yet = it has never failed
        if ($log === null) {
            return new MonitorStatus($monitor, CheckOutcome::UP, null, null);
        }

        return new MonitorStatus(
            monitor: $monitor,
            status: $log->status,
            since: $log->checked_at,
            error: $log->status === CheckOutcome::DOWN ? $log->error : null,
        );
    }

    /** @return array<string|int, mixed> */
    private function rawMonitors(): array
    {
        $monitors = $this->config->get('api-health.monitors', []);

        if ($monitors === null) {
            return [];
        }

        if (! is_array($monitors)) {
            throw ApiHealthException::invalidConfig('"monitors" must be an array keyed by monitor name.');
        }

        return $monitors;
    }

    private function build(string|int $name, mixed $definition): MonitorConfig
    {
        $defaults = $this->config->get('api-health.defaults', []);
        MonitorConfig::validateDefaults($defaults);

        return MonitorConfig::fromArray($name, $definition, $defaults ?? []);
    }
}
