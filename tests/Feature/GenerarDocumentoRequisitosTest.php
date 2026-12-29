<?php

namespace Tests\Feature;

use Domain\Auth\Models\User;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Trips\Models\RouteSheet;
use Domain\Vehicles\Models\Vehicle;
use Domain\Workshop\Models\DeliveryReceptionAct;
use Domain\Workshop\Models\IssueLog;
use Domain\Workshop\Models\SupplyInventory;
use Domain\Documents\Models\GeneratedDocument;
use Domain\Workshop\Models\WorkOrderSupplyProvision;
use Domain\Workshop\Models\WorkshopWorkOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AsignaHojaRuta;
use Tests\TestCase;

class GenerarDocumentoRequisitosTest extends TestCase
{
    use AsignaHojaRuta, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        User::where('email', 'docente@uleam.edu.ec')->update(['job_title' => 'Docente']);
    }

    private function como(string $email): void
    {
        Sanctum::actingAs(User::where('email', $email)->firstOrFail());
    }

    /** Solicitud completa; con $asignada, secretaría le asigna chofer, vehículo y kilometraje inicial. */
    private function solicitud(bool $asignada = false, string $destino = 'PORTOVIEJO'): int
    {
        $this->como('docente@uleam.edu.ec');
        $id = $this->postJson('/api/solicitudes', [
            'mobilization_type' => 'interna',
            'origin' => 'MANTA',
            'destination' => $destino,
            'travel_reason' => 'Prueba de datos obligatorios',
            'departure_date' => now()->addDays(3)->toDateString(),
            'departure_time' => '08:00',
            'return_date' => now()->addDays(4)->toDateString(),
            'return_time' => '18:00',
            'declaracion_fondos_aceptada' => true,
            'occupant_count' => 5,
            'activity_type' => 'visitas_academicas',
            'academic_program' => 'Sistemas',
        ])->assertCreated()->json('request.id');
        MobilizationRequest::whereKey($id)->update(['public_servants_count' => 3]);

        if ($asignada) {
            $this->como('secretaria@uleam.edu.ec');
            $this->asignarHojaRutaDisponible($id);
            RouteSheet::where('request_id', $id)->update(['initial_mileage' => 1000]);
        }

        return $id;
    }

    private function generar(string $type, array $datos = []): TestResponse
    {
        $this->como('secretaria@uleam.edu.ec');

        return $this->postJson('/api/documentos/generar', ['type' => $type] + $datos);
    }

    private function assertFalta(TestResponse $response, string $etiqueta): void
    {
        $response->assertStatus(422);
        $this->assertStringContainsString($etiqueta, (string) $response->json('message'));
    }

    private function vehiculo(): int
    {
        return (int) Vehicle::query()->orderBy('id')->value('id');
    }

    private function ordenTaller(array $datos = []): WorkshopWorkOrder
    {
        return WorkshopWorkOrder::create($datos + [
            'vehicle_id' => $this->vehiculo(),
            'responsible_mechanic_id' => User::where('email', 'secretaria@uleam.edu.ec')->value('id'),
            'supervisor_id' => User::where('email', 'secretaria@uleam.edu.ec')->value('id'),
            'maintenance_type' => 'preventivo',
            'work_details' => 'Cambio de aceite y filtros',
            'entry_date' => now(),
        ]);
    }

    private function novedad(array $datos = []): IssueLog
    {
        return IssueLog::create($datos + [
            'vehicle_id' => $this->vehiculo(),
            'reporting_driver_id' => User::where('email', 'secretaria@uleam.edu.ec')->value('id'),
            'breakdown_date' => now()->toDateString(),
            'description' => 'Falla en los frenos',
        ]);
    }

    public function test_orden_movilizacion_con_datos_completos_se_genera(): void
    {
        $this->generar('orden_movilizacion', ['request_id' => $this->solicitud(true)])->assertCreated();
    }

    public function test_hoja_ruta_sin_hoja_asignada_no_se_genera(): void
    {
        $id = $this->solicitud();

        $this->assertFalta($this->generar('hoja_ruta', ['request_id' => $id]), 'Hoja de ruta asignada');
    }

    public function test_hoja_ruta_con_datos_completos_se_genera(): void
    {
        $this->generar('hoja_ruta', ['request_id' => $this->solicitud(true)])->assertCreated();
    }

    public function test_acta_sin_actas_de_salida_y_llegada_no_se_genera(): void
    {
        $id = $this->solicitud(true);

        $this->assertFalta($this->generar('acta_entrega', ['request_id' => $id]), 'Acta de salida, Acta de llegada');
    }

    public function test_acta_con_salida_y_llegada_se_genera(): void
    {
        $id = $this->solicitud(true);
        $sheetId = RouteSheet::where('request_id', $id)->value('id');
        $mecanico = User::where('email', 'secretaria@uleam.edu.ec')->value('id');
        DeliveryReceptionAct::create(['route_sheet_id' => $sheetId, 'mechanic_or_guard_id' => $mecanico, 'registration_type' => 'salida', 'fuel_level' => 'lleno', 'checkpoint_mileage' => 1000]);
        DeliveryReceptionAct::create(['route_sheet_id' => $sheetId, 'mechanic_or_guard_id' => $mecanico, 'registration_type' => 'llegada', 'fuel_level' => 'medio', 'checkpoint_mileage' => 1100]);

        $this->generar('acta_entrega', ['request_id' => $id])->assertCreated();
    }

    public function test_orden_taller_sin_trabajo_realizado_no_se_genera(): void
    {
        $orden = $this->ordenTaller(['work_details' => '']);

        $this->assertFalta($this->generar('orden_taller', ['work_order_id' => $orden->id]), 'Trabajo realizado');
    }

    public function test_orden_taller_con_datos_completos_se_genera(): void
    {
        $orden = $this->ordenTaller();

        $this->generar('orden_taller', ['work_order_id' => $orden->id])->assertCreated();
    }

    public function test_libro_novedades_sin_descripcion_no_se_genera(): void
    {
        $novedad = $this->novedad(['description' => '']);

        $this->assertFalta($this->generar('libro_novedades', ['issue_log_id' => $novedad->id]), 'Descripción de la novedad');
    }

    public function test_libro_novedades_con_datos_completos_se_genera(): void
    {
        $novedad = $this->novedad();

        $this->generar('libro_novedades', ['issue_log_id' => $novedad->id])->assertCreated();
    }

    public function test_provision_sin_insumos_descontados_no_se_genera(): void
    {
        $orden = $this->ordenTaller();

        $this->assertFalta($this->generar('provision_lubricantes', ['work_order_id' => $orden->id]), 'Insumos descontados');
    }

    public function test_provision_con_insumos_se_genera(): void
    {
        $orden = $this->ordenTaller();
        $insumo = SupplyInventory::create(['supply_name' => 'Aceite 15W40', 'current_stock' => 20, 'measurement_unit' => 'L']);
        WorkOrderSupplyProvision::create([
            'work_order_id' => $orden->id,
            'supply_id' => $insumo->id,
            'quantity_used' => 4,
            'user_id' => User::where('email', 'secretaria@uleam.edu.ec')->value('id'),
        ]);

        $this->generar('provision_lubricantes', ['work_order_id' => $orden->id])->assertCreated();
    }

    public function test_informe_sin_viajes_en_el_periodo_no_se_genera(): void
    {
        $this->assertFalta(
            $this->generar('informe_mensual', ['from' => '1900-01-01', 'to' => '1900-01-02']),
            'Viajes registrados en el período'
        );
    }

    public function test_informe_con_viajes_se_genera(): void
    {
        $this->solicitud(true);

        $this->generar('informe_mensual', $this->periodoActual())->assertCreated();
    }

    public function test_informe_sin_periodo_no_se_genera(): void
    {
        $this->solicitud(true);

        $this->assertFalta($this->generar('informe_mensual'), 'Período del informe');
    }

    public function test_informe_con_mas_de_300_viajes_incluye_todos(): void
    {
        $id = $this->solicitud(true);
        $this->clonarViajes($id, 300);

        $documento = $this->generar('informe_mensual', $this->periodoActual())->assertCreated()->json('document');

        $this->assertSame(301, $this->viajesEnInforme($documento['id']));
    }

    public function test_descargar_no_cambia_el_hash_del_documento(): void
    {
        $documento = $this->generar('orden_movilizacion', ['request_id' => $this->solicitud(true)])->assertCreated()->json('document');
        $this->como('secretaria@uleam.edu.ec');
        $hashGuardado = GeneratedDocument::findOrFail($documento['id'])->file_hash;

        $primera = $this->get("/api/documentos/{$documento['id']}/archivo")->assertOk()->streamedContent();
        Carbon::setTestNow(now()->addDay());
        $segunda = $this->get("/api/documentos/{$documento['id']}/archivo")->assertOk()->streamedContent();
        Carbon::setTestNow();

        $this->assertSame($primera, $segunda);
        $this->assertSame($hashGuardado, hash('sha256', $segunda));
        $this->assertSame($hashGuardado, GeneratedDocument::findOrFail($documento['id'])->file_hash);
    }

    /** @return array{from: string, to: string} */
    private function periodoActual(): array
    {
        $ref = now()->addDays(3);

        return [
            'from' => $ref->copy()->startOfMonth()->toDateString(),
            'to' => $ref->copy()->endOfMonth()->toDateString(),
        ];
    }

    /** Duplica el viaje de la solicitud dada con motivos distintos, para poblar el período sin pasar por el flujo HTTP. */
    private function clonarViajes(int $id, int $cantidad): void
    {
        $origen = MobilizationRequest::with('routeSheet')->findOrFail($id);
        for ($n = 1; $n <= $cantidad; $n++) {
            $copia = $origen->replicate();
            $copia->travel_reason = "Viaje {$n}";
            $copia->communication_number = "T-{$n}";
            $copia->save();
            $hoja = $origen->routeSheet->replicate();
            $hoja->request_id = $copia->id;
            $hoja->save();
        }
    }

    /** Cuenta los viajes del informe leyendo el .xlsx guardado: cada viaje deja su motivo en la columna I. */
    private function viajesEnInforme(int $documentoId): int
    {
        $ruta = tempnam(sys_get_temp_dir(), 'informe');
        file_put_contents($ruta, Storage::disk()->get(GeneratedDocument::findOrFail($documentoId)->file_path));
        $libro = IOFactory::load($ruta);
        unlink($ruta);

        $motivos = [];
        foreach ($libro->getAllSheets() as $hoja) {
            foreach ($hoja->toArray(null, true, true, false) as $fila) {
                $motivos[] = (string) ($fila[8] ?? '');
            }
        }

        return count(array_filter($motivos, fn (string $motivo) => str_contains($motivo, 'Viaje ') || str_contains($motivo, 'Prueba de datos obligatorios')));
    }

    public function test_control_aceite_sin_vehiculos_no_se_genera(): void
    {
        // La base exige kilometraje en cada vehículo, así que el caso real sin datos es una flota vacía.
        DB::statement('SET session_replication_role = replica');
        try {
            Vehicle::query()->delete();
        } finally {
            DB::statement('SET session_replication_role = DEFAULT');
        }

        $this->assertFalta($this->generar('control_aceite'), 'Vehículos registrados');
    }

    public function test_control_aceite_con_kilometraje_completo_se_genera(): void
    {
        Vehicle::query()->update(['current_mileage' => 1000, 'next_oil_change_mileage' => 5000]);

        $this->generar('control_aceite')->assertCreated();
    }

    public function test_requisitos_indica_que_falta_y_que_esta_completo(): void
    {
        $this->como('secretaria@uleam.edu.ec');
        $sinHoja = $this->solicitud(false, 'PORTOVIEJO SIN HOJA');
        $this->getJson('/api/documentos/requisitos?type=hoja_ruta&request_id='.$sinHoja)
            ->assertOk()
            ->assertJsonPath('can_generate', false)
            ->assertJsonPath('missing.0', 'Hoja de ruta asignada');

        $completa = $this->solicitud(true, 'PORTOVIEJO CON HOJA');
        $this->getJson('/api/documentos/requisitos?type=hoja_ruta&request_id='.$completa)
            ->assertOk()
            ->assertJsonPath('can_generate', true)
            ->assertJsonPath('missing', []);
    }

    public function test_disponibles_solo_lista_registros_que_se_pueden_generar(): void
    {
        $sinHoja = $this->solicitud(false, 'PORTOVIEJO SIN HOJA');
        $completa = $this->solicitud(true, 'PORTOVIEJO CON HOJA');
        $this->como('secretaria@uleam.edu.ec');

        $ids = $this->getJson('/api/documentos/disponibles?type=hoja_ruta')->assertOk()->json('ids');

        $this->assertContains($completa, $ids);
        $this->assertNotContains($sinHoja, $ids);
    }

    public function test_disponibles_no_expone_solicitudes_ajenas(): void
    {
        $id = $this->solicitud(true);
        $otro = User::where('email', 'docente@uleam.edu.ec')->firstOrFail()->replicate();
        $otro->email = 'otro.docente@uleam.edu.ec';
        $otro->national_id = '1710034065';
        $otro->faculty_institution = 'OTRA';
        $otro->save();
        $otro->roles()->sync(User::where('email', 'docente@uleam.edu.ec')->firstOrFail()->roles->pluck('id'));
        Sanctum::actingAs($otro);

        $ids = $this->getJson('/api/documentos/disponibles?type=hoja_ruta')->assertOk()->json('ids');

        $this->assertNotContains($id, $ids);
    }

    public function test_catalogo_solo_ofrece_los_formatos_que_el_rol_puede_emitir(): void
    {
        $this->como('mecanico@uleam.edu.ec');
        $mecanico = array_keys($this->getJson('/api/documentos/catalogo')->assertOk()->json());
        $this->assertContains('acta_entrega', $mecanico);
        $this->assertNotContains('orden_movilizacion', $mecanico);

        $this->como('secretaria@uleam.edu.ec');
        $this->assertCount(8, $this->getJson('/api/documentos/catalogo')->assertOk()->json());
    }

    public function test_disponibles_devuelve_los_datos_para_llenar_el_selector_del_conductor(): void
    {
        $id = $this->solicitud(true, 'PORTOVIEJO SELECTOR');
        $this->como('conductor1@uleam.edu.ec');

        $items = $this->getJson('/api/documentos/disponibles?type=hoja_ruta')->assertOk()->json('items');

        $this->assertSame('PORTOVIEJO SELECTOR', collect($items)->firstWhere('id', $id)['destination'] ?? null);
    }
}
