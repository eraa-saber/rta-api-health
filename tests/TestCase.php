<?php

declare(strict_types=1);

namespace Rta\ApiHealth\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Response;
use Orchestra\Testbench\TestCase as Orchestra;
use Rta\ApiHealth\ApiHealthServiceProvider;
use Rta\ApiHealth\MonitorConfig;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    // keep real console output so Artisan::output() works after RefreshDatabase's migrate
    public $mockConsoleOutput = false;

    protected function getPackageProviders($app)
    {
        return [ApiHealthServiceProvider::class];
    }

    protected function defineEnvironment($app)
    {
        $app['config']->set('app.name', 'RTA');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $app['config']->set('api-health.notify.mail', ['dev@company.test']);
    }

    /** Build a validated monitor; only "url" is filled in for you. */
    protected function monitor(array $options = [], string $name = 'api'): MonitorConfig
    {
        return MonitorConfig::fromArray($name, $options + ['url' => 'https://api.test/health']);
    }

    /** @param array<mixed>|string $body */
    protected function response(array|string $body = '', int $status = 200, array $headers = []): Response
    {
        if (is_array($body)) {
            $body = (string) json_encode($body);
            $headers += ['Content-Type' => 'application/json'];
        }

        return new Response(new \GuzzleHttp\Psr7\Response($status, $headers, $body));
    }

    protected function setMonitors(array $monitors): void
    {
        $this->app['config']->set('api-health.monitors', $monitors);
    }
}
