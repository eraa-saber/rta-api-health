<?php

declare(strict_types=1);

namespace Rta\ApiHealth\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Rta\ApiHealth\ApiHealthException;
use Rta\ApiHealth\Facades\Health;
use Rta\ApiHealth\Tests\TestCase;

final class HealthFacadeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->setMonitors([
            'sms' => ['url' => 'https://sms.test/CheckCredit'],
            'emc' => ['url' => 'https://emc.test/map'],
        ]);
    }

    public function test_never_failed_monitor_is_up(): void
    {
        $this->assertTrue(Health::isUp('sms'));
        $this->assertFalse(Health::isDown('sms'));

        $status = Health::status('sms');
        $this->assertSame('up', $status->status);
        $this->assertNull($status->since);
        $this->assertNull($status->error);
    }

    public function test_reflects_last_logged_status_without_http_calls(): void
    {
        Http::fake(['sms.test/*' => Http::sequence()->push('nope', 503)->push('OK'), 'emc.test/*' => Http::response('OK')]);

        Artisan::call('health:check');
        Http::assertSentCount(2);

        // reading the status must not hit the network
        $this->assertTrue(Health::isDown('sms'));
        $this->assertTrue(Health::isUp('emc'));
        $this->assertSame('Expected HTTP 2xx, got 503', Health::status('sms')->error);
        $this->assertNotNull(Health::status('sms')->since);

        $all = Health::all();
        $this->assertSame(['sms', 'emc'], array_keys($all));
        $this->assertTrue($all['sms']->isDown());
        $this->assertTrue($all['emc']->isUp());
        Http::assertSentCount(2);

        Artisan::call('health:check', ['monitor' => 'sms']); // sequence now answers OK

        $this->assertTrue(Health::isUp('sms'));
        $this->assertNull(Health::status('sms')->error);
    }

    public function test_unknown_monitor_throws(): void
    {
        $this->expectException(ApiHealthException::class);
        $this->expectExceptionMessage('Monitor [payments] is not defined');

        Health::isUp('payments');
    }

    public function test_status_command_prints_last_known_status(): void
    {
        Http::fake(['sms.test/*' => Http::response('nope', 503), 'emc.test/*' => Http::response('OK')]);
        Artisan::call('health:check');

        $this->assertSame(0, Artisan::call('health:status'));
        $output = Artisan::output();

        $this->assertStringContainsString('sms', $output);
        $this->assertStringContainsString('down', $output);
        $this->assertStringContainsString('Expected HTTP 2xx, got 503', $output);
        $this->assertStringContainsString('never failed', $output);
        Http::assertSentCount(2); // only the two checks, none from health:status
    }

    public function test_status_command_without_monitors(): void
    {
        $this->setMonitors([]);

        $this->assertSame(0, Artisan::call('health:status'));
        $this->assertStringContainsString('No monitors configured', Artisan::output());
    }
}
