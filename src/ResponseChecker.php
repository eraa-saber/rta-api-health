<?php

declare(strict_types=1);

namespace Rta\ApiHealth;

use Illuminate\Http\Client\Response;

/**
 * Custom rule for responses the config can't express (XML, numeric thresholds, ...).
 * Set it per monitor: 'checker' => MyChecker::class. Resolved from the container.
 * Runs after the config expectations pass.
 */
interface ResponseChecker
{
    public function check(Response $response, MonitorConfig $monitor): CheckOutcome;
}
