<?php

declare(strict_types=1);

namespace Rta\ApiHealth;

/** The verdict on one response: up, or down with a reason. Returned by custom ResponseChecker classes. */
final class CheckOutcome
{
    public const UP = 'up';
    public const DOWN = 'down';

    private function __construct(
        public readonly string $status,
        public readonly ?string $reason = null,
        public readonly ?string $source = null,
    ) {
    }

    public static function up(): self
    {
        return new self(self::UP);
    }

    /** @param string|null $source where it failed, e.g. "json"; null = set by the package */
    public static function down(string $reason, ?string $source = null): self
    {
        return new self(self::DOWN, $reason, $source);
    }

    public function isDown(): bool
    {
        return $this->status === self::DOWN;
    }
}
