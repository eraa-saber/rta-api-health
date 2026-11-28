<?php

declare(strict_types=1);

namespace Rta\ApiHealth\Tests\Fixtures;

use Illuminate\Http\Client\Response;
use Rta\ApiHealth\MonitorConfig;
use Rta\ApiHealth\ResponseChecker;
use Rta\ApiHealth\CheckOutcome;
use RuntimeException;

final class ExplodingChecker implements ResponseChecker
{
    public function check(Response $response, MonitorConfig $monitor): CheckOutcome
    {
        throw new RuntimeException('boom');
    }
}
