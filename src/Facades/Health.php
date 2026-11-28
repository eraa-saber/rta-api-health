<?php

declare(strict_types=1);

namespace Rta\ApiHealth\Facades;

use Illuminate\Support\Facades\Facade;
use Rta\ApiHealth\HealthManager;

/**
 * @method static bool isUp(string $monitor)
 * @method static bool isDown(string $monitor)
 * @method static \Rta\ApiHealth\MonitorStatus status(string $monitor)
 * @method static array<string, \Rta\ApiHealth\MonitorStatus> all()
 *
 * @see HealthManager
 */
class Health extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return HealthManager::class;
    }
}
