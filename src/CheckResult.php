<?php

declare(strict_types=1);

namespace Rta\ApiHealth;

use Carbon\CarbonImmutable;

/**
 * Everything known about one check of one monitor. Secrets are already masked.
 * errorSource: connection, timeout, dns, ssl, auth, http_status, body, json or checker.
 */
final class CheckResult
{
    public function __construct(
        public readonly string $monitor,
        public readonly string $status,
        public readonly ?int $responseMs,
        public readonly ?int $httpStatus,
        public readonly ?string $error,
        public readonly ?string $errorSource,
        public readonly ?string $bodyExcerpt,
        public readonly CarbonImmutable $checkedAt,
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
