<?php

declare(strict_types=1);

namespace Rta\ApiHealth;

use Carbon\CarbonImmutable;

/** Current status of a monitor, as returned by Health::status(). */
final class MonitorStatus
{
    public function __construct(
        public readonly string $monitor,
        public readonly string $status,          // up | down
        public readonly ?CarbonImmutable $since, // when it went down / recovered; null = never failed
        public readonly ?string $error,          // reason while down
    ) {
    }

    public function isUp(): bool
    {
        return $this->status === CheckOutcome::UP;
    }

    public function isDown(): bool
    {
        return $this->status === CheckOutcome::DOWN;
    }
}
