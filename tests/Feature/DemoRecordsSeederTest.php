<?php

namespace Tests\Feature;

use Database\Seeders\DemoRecordsSeeder;
use Database\Seeders\OperacionDiciembreSeeder;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Trips\Models\RouteSheet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoRecordsSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_agrega_registros_sobre_datos_existentes_una_sola_vez(): void
    {
        $this->seed(OperacionDiciembreSeeder::class);
        $before = MobilizationRequest::orderBy('id')->get()->toArray();

        $seeder = app(DemoRecordsSeeder::class)->setContainer($this->app);
        $seeder->run();

        $this->assertSame([], $seeder->failed);
        $this->assertSame($before, MobilizationRequest::orderBy('id')->take(count($before))->get()->toArray());
        $this->assertSame(count($before) + 7, MobilizationRequest::count());
        $sheets = RouteSheet::count();

        $seeder->run();

        $this->assertSame($sheets, RouteSheet::count());
    }
}
