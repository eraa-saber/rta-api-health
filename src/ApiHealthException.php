<?php

declare(strict_types=1);

namespace Rta\ApiHealth;

use InvalidArgumentException;

/** Thrown for config mistakes and unknown monitor names, with a message that says how to fix it. */
final class ApiHealthException extends InvalidArgumentException
{
    private const HINT = ' Check config/api-health.php and the related .env values.';

    public static function invalidMonitor(string $monitor, string $problem): self
    {
        return new self(sprintf('Invalid api-health monitor [%s]: %s', $monitor, $problem).self::HINT);
    }

    public static function invalidName(mixed $name): self
    {
        $shown = is_string($name) ? '"'.$name.'"' : get_debug_type($name).' '.var_export($name, true);

        return new self(sprintf(
            'Invalid api-health monitor name %s: monitors must be keyed by a name of 1-100 characters '
            .'(letters, digits, "_", "-", "."), e.g. \'payments\' => [...].',
            $shown,
        ).self::HINT);
    }

    public static function invalidConfig(string $problem): self
    {
        return new self('Invalid api-health config: '.$problem.self::HINT);
    }

    /** @param list<string> $defined */
    public static function unknownMonitor(string $name, array $defined): self
    {
        return new self(sprintf(
            'Monitor [%s] is not defined in config/api-health.php. Defined monitors: %s.',
            $name,
            $defined === [] ? 'none' : implode(', ', $defined),
        ));
    }
}
