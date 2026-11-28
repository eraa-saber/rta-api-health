<?php

declare(strict_types=1);

namespace Rta\ApiHealth\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Rta\ApiHealth\Tests\TestCase;

final class PackageSetupTest extends TestCase
{
    public function test_config_is_merged_with_safe_defaults(): void
    {
        $this->assertTrue(config('api-health.enabled'));
        $this->assertSame('hourly', config('api-health.schedule'));
        $this->assertSame([], config('api-health.monitors'));
        $this->assertSame(10, config('api-health.defaults.timeout'));
    }

    public function test_migration_creates_the_logs_table(): void
    {
        $this->assertTrue(Schema::hasColumns('api_health_logs', [
            'monitor', 'status', 'error_source', 'error', 'http_status', 'response_ms',
            'body_excerpt', 'downtime_seconds', 'alert_sent', 'checked_at',
        ]));
    }

    public function test_migration_rolls_back_cleanly(): void
    {
        Artisan::call('migrate:rollback');

        $this->assertFalse(Schema::hasTable('api_health_logs'));
    }

    public function test_config_is_publishable(): void
    {
        $target = config_path('api-health.php');
        @unlink($target);

        Artisan::call('vendor:publish', ['--tag' => 'api-health-config']);

        $this->assertFileExists($target);
        unlink($target);
    }

    public function test_commands_are_registered(): void
    {
        $this->assertArrayHasKey('health:check', Artisan::all());
        $this->assertArrayHasKey('health:status', Artisan::all());
    }
}
