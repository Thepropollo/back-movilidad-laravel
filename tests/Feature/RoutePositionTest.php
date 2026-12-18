<?php

namespace Tests\Feature;

use Domain\Auth\Models\User;
use Domain\Trips\Models\RouteSheet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RoutePositionTest extends TestCase
{
    use RefreshDatabase;

    public function test_assigned_driver_reports_position_and_only_transport_staff_sees_it(): void
    {
        $this->seed();
        $sheet = RouteSheet::with(['driver.user', 'request.requester'])->whereHas('driver')->firstOrFail();
        $sheet->update(['trip_status' => 'en_ruta', 'driver_response' => 'aceptado']);
        $url = "/api/hojas-ruta/{$sheet->id}/posicion";
        $point = ['latitude' => -0.95, 'longitude' => -80.72];

        Sanctum::actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail());
        $this->postJson($url, $point)->assertForbidden();

        Sanctum::actingAs($sheet->driver->user);
        $this->postJson($url, ['latitude' => 200, 'longitude' => 0])->assertStatus(422);
        $this->postJson($url, $point)->assertNoContent();

        Sanctum::actingAs(User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail());
        $this->getJson("/api/mapas/viajes/{$sheet->id}")->assertOk()->assertJsonPath('position.latitude', -0.95);

        Sanctum::actingAs($sheet->request->requester);
        $this->getJson("/api/mapas/viajes/{$sheet->id}")->assertOk()->assertJsonPath('position', null);

        $sheet->update(['trip_status' => 'finalizado']);
        Sanctum::actingAs($sheet->driver->user);
        $this->postJson($url, $point)->assertStatus(422);
    }
}
