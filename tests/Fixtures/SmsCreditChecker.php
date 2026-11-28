<?php

declare(strict_types=1);

namespace Rta\ApiHealth\Tests\Fixtures;

use Illuminate\Http\Client\Response;
use Rta\ApiHealth\MonitorConfig;
use Rta\ApiHealth\ResponseChecker;
use Rta\ApiHealth\CheckOutcome;

/** Mirrors the real SMS provider: XML body holding the remaining credit (negative = error code). */
final class SmsCreditChecker implements ResponseChecker
{
    public function check(Response $response, MonitorConfig $monitor): CheckOutcome
    {
        $xml = @simplexml_load_string($response->body());

        if ($xml === false) {
            return CheckOutcome::down('SMS response is not valid XML');
        }

        $value = (int) (string) $xml;

        if ($value < 0) {
            return CheckOutcome::down("SMS API returned error code: {$value}");
        }

        if ($value === 0) {
            return CheckOutcome::down('SMS credit is empty');
        }

        if ($value <= 10) {
            return CheckOutcome::down("SMS credit is low: {$value} remaining");
        }

        return CheckOutcome::up();
    }
}
