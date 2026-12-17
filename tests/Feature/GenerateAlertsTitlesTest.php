<?php

namespace Tests\Feature;

use Carbon\Carbon;
use Domain\Alerts\Actions\GenerateAlertsAction;
use Domain\Alerts\Models\Alert;
use Domain\Auth\Models\Driver;
use Domain\Auth\Models\DriverLicense;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GenerateAlertsTitlesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function test_expired_license_gets_vencida_title_and_venció_message(): void
    {
        $license = $this->licenseExpiring(Carbon::today()->subDays(13));

        (new GenerateAlertsAction)->execute();

        $alert = Alert::where('key', 'licencia:'.$license->id)->firstOrFail();
        $this->assertSame('Licencia vencida', $alert->title);
        $this->assertSame('alta', $alert->severity);
        $this->assertStringContainsString('venció', $alert->message);
        $this->assertStringNotContainsString(' vence ', $alert->message);
    }

    public function test_license_expiring_within_30_days_gets_por_vencer_title(): void
    {
        $license = $this->licenseExpiring(Carbon::today()->addDays(30));

        (new GenerateAlertsAction)->execute();

        $alert = Alert::where('key', 'licencia:'.$license->id)->firstOrFail();
        $this->assertSame('Licencia por vencer', $alert->title);
        $this->assertSame('media', $alert->severity);
        $this->assertStringContainsString('vence', $alert->message);
    }

    private function licenseExpiring(Carbon $date): DriverLicense
    {
        return DriverLicense::create([
            'driver_id' => Driver::query()->firstOrFail()->id,
            'license_type' => 'B',
            'current_points' => 20,
            'expiration_date' => $date->toDateString(),
        ]);
    }
}
