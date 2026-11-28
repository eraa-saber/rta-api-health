<?php

declare(strict_types=1);

namespace Rta\ApiHealth;

use Illuminate\Database\Eloquent\Model;

/**
 * One row per status change of a monitor (went down / recovered).
 *
 * @property string $monitor
 * @property string $status
 * @property ?string $error_source
 * @property ?string $error
 * @property ?int $http_status
 * @property ?int $response_ms
 * @property ?string $body_excerpt
 * @property ?int $downtime_seconds
 * @property bool $alert_sent
 * @property \Carbon\CarbonImmutable $checked_at
 */
class HealthLog extends Model
{
    protected $table = 'api_health_logs';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'http_status' => 'integer',
        'response_ms' => 'integer',
        'downtime_seconds' => 'integer',
        'alert_sent' => 'boolean',
        'checked_at' => 'immutable_datetime',
    ];

    public static function latestFor(string $monitor): ?self
    {
        return static::query()
            ->where('monitor', $monitor)
            ->orderByDesc('checked_at')
            ->orderByDesc('id')
            ->first();
    }
}
