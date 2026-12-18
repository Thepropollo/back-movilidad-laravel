<?php

namespace Database\Seeders;

use Domain\Auth\Models\User;
use Domain\Documents\Actions\GenerateInstitutionalDocumentAction;
use Domain\Documents\Actions\SignInstitutionalDocumentAction;
use Domain\Documents\Models\GeneratedDocument;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Solicitudes\Support\CommunicationNumber;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Deja cada campo lleno y cada tipo/categoría con al menos un registro, y emite todos los documentos.
 * Corre al final. Solo completa lo vacío y agrega lo que falta: no borra, y se puede repetir.
 */
class CatalogCoverageSeeder extends Seeder
{
    private const ACTIVIDADES = ['visitas_academicas', 'clases_practicas', 'proyectos_vinculacion', 'congresos_cursos', 'reuniones_interinstitucionales', 'reuniones_matriz', 'otros'];

    private const CIUDADES = [
        'MANTA' => [-0.9677, -80.7089], 'PORTOVIEJO' => [-1.0546, -80.4545], 'JIPIJAPA' => [-1.3487, -80.5788],
        'CHONE' => [-0.6981, -80.0936], 'BAHÍA DE CARÁQUEZ' => [-0.5983, -80.4237], 'GUAYAQUIL' => [-2.1894, -79.8891],
        'QUITO' => [-0.1807, -78.4678], 'SANTO DOMINGO' => [-0.2530, -79.1754], 'MONTECRISTI' => [-1.0458, -80.6589],
        'PEDERNALES' => [0.0719, -80.0517],
    ];

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new \RuntimeException('CatalogCoverageSeeder solo se puede ejecutar en entornos local o testing.');
        }

        DB::transaction(function (): void {
            $this->vehiculos();
            $this->solicitudes();
            $this->viajes();
            $this->inspecciones();
            $this->taller();
            $this->pagos();
        });
        $this->documentos();
        $this->bitacoras();
    }

    private function usuario(string $email): int
    {
        return User::where('email', $email)->firstOrFail()->id;
    }

    /** Actualiza solo las columnas que siguen vacías. */
    private function completar(string $tabla, int $id, array $valores): void
    {
        foreach ($valores as $columna => $valor) {
            DB::table($tabla)->where('id', $id)->whereNull($columna)->update([$columna => $valor]);
        }
    }

    /** Inserta si no existe y devuelve el id. */
    private function asegurar(string $tabla, array $clave, array $valores = []): int
    {
        return DB::table($tabla)->where($clave)->value('id') ?? DB::table($tabla)->insertGetId($clave + $valores);
    }

    private function vehiculos(): void
    {
        $hoy = DatabaseSeeder::ahora();

        foreach ([
            ['MBA-6150', 'Toyota', 'Corolla', 2019, 'Blanco', 'extra', 'disponible', 'MT-2026-010'],
            ['MBA-8321', 'Mazda', 'CX-5', 2023, 'Rojo', 'super', 'disponible', 'MT-2026-011'],
            ['MBA-0457', 'Nissan', 'Urvan', 2012, 'Blanco', 'diesel', 'inactivo', 'MT-2026-012'],
        ] as [$placa, $marca, $modelo, $anio, $color, $combustible, $estado, $matricula]) {
            $this->asegurar('vehicles', ['plate' => $placa], [
                'brand' => $marca, 'model' => $modelo, 'year' => $anio, 'color' => $color, 'fuel_type' => $combustible,
                'current_mileage' => 30000, 'next_oil_change_mileage' => 35000, 'operational_status' => $estado,
                'registration_number' => $matricula, 'created_at' => $hoy, 'updated_at' => $hoy,
            ]);
        }

        $categorias = DB::table('consumption_categories')->pluck('id', 'name');
        foreach (DB::table('vehicles')->get() as $v) {
            [$categoria, $asientos] = match (true) {
                str_contains($v->model, 'Bus') => ['Bus / buseta', 38],
                (bool) preg_match('/H-?1|Carnival|Urvan/', $v->model) => ['Furgoneta', 12],
                (bool) preg_match('/CX-5/', $v->model) => ['SUV', 5],
                (bool) preg_match('/Hilux|D-Max/', $v->model) => ['Camioneta', 5],
                default => ['Automóvil', 5],
            };
            $this->completar('vehicles', $v->id, ['consumption_category_id' => $categorias[$categoria] ?? null, 'seats' => $asientos]);

            foreach (['matricula', 'seguro_soat', 'permiso_circulacion', 'revision_tecnica'] as $i => $tipo) {
                $this->asegurar('vehicle_legal_documents', ['vehicle_id' => $v->id, 'document_type' => $tipo], [
                    'issue_date' => $hoy->copy()->subMonths(3 + $i)->toDateString(),
                    'expiration_date' => $hoy->copy()->addMonths(9 - $i)->toDateString(),
                ]);
            }
        }

        foreach (DB::table('service_stations')->orderBy('id')->get() as $i => $estacion) {
            $this->completar('service_stations', $estacion->id, [
                'price_per_liter' => 0.475, 'monthly_quota_liters' => 4000 + $i * 500,
                'contract_start' => $hoy->copy()->startOfYear()->toDateString(), 'contract_end' => $hoy->copy()->addYear()->toDateString(),
            ]);
        }

        $tarifas = [
            'viatico_diario' => 'Viático diario', 'alojamiento_diario' => 'Alojamiento diario', 'alimentacion_diaria' => 'Alimentación diaria',
            'extra_50' => 'Hora suplementaria (50%)', 'extra_100' => 'Hora extraordinaria (100%)',
            'precio_diesel' => 'Galón de diésel', 'precio_extra' => 'Galón de extra', 'precio_super' => 'Galón de súper',
        ];
        foreach (DB::table('rate_configurations')->get() as $tarifa) {
            $this->completar('rate_configurations', $tarifa->id, ['rate_label' => $tarifas[$tarifa->rate_key] ?? $tarifa->rate_key, 'updated_at' => $hoy]);
        }
    }

    private function solicitudes(): void
    {
        $hoy = DatabaseSeeder::ahora();
        $docente = $this->usuario('docente@uleam.edu.ec');
        $secretaria = $this->usuario('secretaria@uleam.edu.ec');

        foreach ([
            ['DEMO-CATALOGO: reunión interinstitucional cancelada por el solicitante.', 'interna', 'PEDERNALES', 'cancelada', 12],
            ['DEMO-CATALOGO: proyecto de vinculación comunitaria en Pedernales.', 'interna', 'PEDERNALES', 'pendiente_secretaria', 6],
            ['DEMO-CATALOGO: reunión en la extensión Santo Domingo.', 'externa', 'SANTO DOMINGO', 'pendiente_gerencia', 10],
        ] as [$motivo, $tipo, $destino, $estado, $dias]) {
            $salida = $hoy->copy()->addDays($dias)->toDateString();
            $this->asegurar('mobilization_requests', ['travel_reason' => $motivo], [
                'requester_id' => $docente, 'mobilization_type' => $tipo, 'origin' => 'MANTA', 'destination' => $destino,
                'departure_date' => $salida, 'departure_time' => '07:00:00', 'return_date' => $salida, 'return_time' => '18:00:00',
                'estimated_days' => 1, 'projected_cost' => 95, 'occupant_count' => 4, 'status' => $estado,
                'secretaria_approver_id' => $estado === 'pendiente_secretaria' ? null : $secretaria,
                'created_at' => $hoy->copy()->subDay(),
            ]);
        }

        foreach (MobilizationRequest::with('requester')->orderBy('id')->get() as $i => $r) {
            CommunicationNumber::assignIfBlank($r);
            [$lat, $lng] = self::CIUDADES[mb_strtoupper($r->destination)] ?? self::CIUDADES['MANTA'];
            $this->completar('mobilization_requests', $r->id, [
                'activity_type' => self::ACTIVIDADES[$i % count(self::ACTIVIDADES)],
                'academic_program' => ['Tecnologías de la Información', 'Ingeniería Civil', 'Medicina', 'Biología Marina', 'Turismo'][$i % 5],
                'destination_address' => 'Centro de '.mb_convert_case($r->destination, MB_CASE_TITLE).', Ecuador',
                'destination_latitude' => $lat,
                'destination_longitude' => $lng,
                'secretaria_observation' => match ($r->status) {
                    'rechazada' => 'Sin unidades disponibles en la fecha solicitada.',
                    'cancelada' => 'Cancelada a pedido del solicitante.',
                    'pendiente_secretaria' => 'En revisión de disponibilidad de flota.',
                    default => 'Documentación completa y unidad disponible.',
                },
                'confirmation_deadline' => $r->departure_date->copy()->subDay()->setTime(17, 0),
            ]);
            DB::table('mobilization_requests')->where('id', $r->id)->where('public_servants_count', 0)->update(['public_servants_count' => 1]);
        }
    }

    private function viajes(): void
    {
        foreach (DB::table('route_sheets as s')->join('mobilization_requests as r', 'r.id', '=', 's.request_id')
            ->get(['s.id', 's.trip_status', 'r.destination_latitude as lat', 'r.destination_longitude as lng']) as $s) {
            if ($s->trip_status === 'en_ruta') {
                $this->completar('route_sheets', $s->id, ['last_latitude' => $s->lat, 'last_longitude' => $s->lng, 'last_position_at' => DatabaseSeeder::ahora()]);
            }
            $this->asegurar('route_sheet_stops', ['route_sheet_id' => $s->id, 'sequence' => 1], [
                'location' => 'Campus ULEAM, Manta', 'visited_canton' => 'Manta', 'latitude' => -0.9526, 'longitude' => -80.7445,
                'departure_at' => DatabaseSeeder::ahora()->setTime(7, 0), 'arrival_time' => DatabaseSeeder::ahora()->setTime(7, 0),
                'notes' => 'Punto de partida.',
            ]);
        }

        // Un chofer que rechaza y un estudiante que no asiste, ambos con motivo.
        $pendiente = DB::table('route_sheets')->where('driver_response', 'pendiente')->orderByDesc('id')->first();
        if ($pendiente && ! DB::table('route_sheets')->where('driver_response', 'rechazado')->exists()) {
            DB::table('route_sheets')->where('id', $pendiente->id)->update([
                'driver_response' => 'rechazado', 'driver_reject_reason' => 'Cruce con turno asignado.', 'driver_responded_at' => DatabaseSeeder::ahora(),
            ]);
        }
        $invitado = DB::table('passenger_manifests')->where('invitation_status', 'invitado')->orderByDesc('id')->first();
        if ($invitado && ! DB::table('passenger_manifests')->where('invitation_status', 'rechazado')->exists()) {
            DB::table('passenger_manifests')->where('id', $invitado->id)->update([
                'invitation_status' => 'rechazado', 'reject_reason' => 'Cruce con examen final.', 'responded_at' => DatabaseSeeder::ahora(),
            ]);
        }

        $orden = DB::table('fuel_orders')->first();
        if ($orden) {
            $this->asegurar('fuel_orders', ['order_code' => 'ULEAM-ANULADA1'], [
                'route_sheet_id' => $orden->route_sheet_id, 'station_id' => $orden->station_id, 'transport_chief_id' => $orden->transport_chief_id,
                'dispatched_fuel_type' => 'extra', 'authorized_gallons' => 8, 'order_status' => 'anulada',
            ]);
        }
    }

    private function inspecciones(): void
    {
        $mecanico = $this->usuario('mecanico@uleam.edu.ec');
        $hojas = DB::table('route_sheets')->whereIn('trip_status', ['finalizado', 'pendiente_feedback', 'en_ruta'])->orderBy('id')->get();

        foreach ($hojas as $h) {
            foreach (['salida', 'llegada'] as $tipo) {
                if ($tipo === 'llegada' && $h->trip_status === 'en_ruta') {
                    continue;
                }
                $km = $tipo === 'salida' ? $h->initial_mileage : ($h->final_mileage ?? $h->initial_mileage);
                $this->asegurar('delivery_reception_acts', ['route_sheet_id' => $h->id, 'registration_type' => $tipo], [
                    'mechanic_or_guard_id' => $mecanico, 'fuel_level' => ['full', '3/4', '1/2', '1/4'][($h->id + ($tipo === 'llegada' ? 2 : 0)) % 4],
                    'checkpoint_mileage' => $km, 'general_observations' => 'Inspección de '.$tipo.' registrada.', 'created_at' => DatabaseSeeder::ahora(),
                ]);
            }
        }

        $componentes = DB::table('checklist_inventory_components')->pluck('id');
        foreach (DB::table('delivery_reception_acts')->orderBy('id')->get() as $acta) {
            foreach ($componentes as $i => $componente) {
                $this->asegurar('act_checklist_details', ['act_id' => $acta->id, 'component_id' => $componente], [
                    'physical_condition' => ['BUENO', 'BUENO', 'BUENO', 'REGULAR', 'BUENO', 'MALO'][($acta->id + $i) % 6],
                ]);
            }
            foreach (['delantera_izquierda', 'delantera_derecha', 'trasera_izquierda', 'trasera_derecha', 'repuesto'] as $i => $posicion) {
                $this->asegurar('act_tire_states', ['act_id' => $acta->id, 'tire_position' => $posicion], [
                    'wear_condition' => ['BUENO', 'BUENO', 'REGULAR', 'BUENO', 'MALO'][$i],
                ]);
            }
        }
    }

    private function taller(): void
    {
        $hoy = DatabaseSeeder::ahora();
        $mecanico = $this->usuario('mecanico@uleam.edu.ec');
        $vehiculo = DB::table('vehicles')->where('plate', 'MBA-6150')->value('id');
        $conductor = $this->usuario('conductor1@uleam.edu.ec');

        $novedad = fn (string $texto, string $estado) => $this->asegurar('issue_logs', ['description' => $texto], [
            'vehicle_id' => $vehiculo, 'reporting_driver_id' => $conductor, 'breakdown_date' => $hoy->copy()->subDays(3)->toDateString(),
            'status' => $estado, 'created_at' => $hoy->copy()->subDays(3),
        ]);
        $novedad('Ruido en la suspensión trasera al pasar reductores.', 'pendiente');
        $aceite = $novedad('Cambio de aceite programado por kilometraje.', 'solventado');
        $this->asegurar('workshop_work_orders', ['issue_log_id' => $aceite], [
            'vehicle_id' => $vehiculo, 'supervisor_id' => $this->usuario('secretaria@uleam.edu.ec'), 'responsible_mechanic_id' => $mecanico, 'maintenance_type' => 'cambio_aceite',
            'work_details' => 'Cambio de aceite 15W40 y filtro.', 'work_performed' => 'Aceite y filtro reemplazados; niveles verificados.',
            'entry_date' => $hoy->copy()->subDays(2)->setTime(8, 0), 'exit_date' => $hoy->copy()->subDays(2)->setTime(12, 0),
        ]);

        foreach (DB::table('issue_logs')->whereNull('route_sheet_id')->get() as $n) {
            $hoja = DB::table('route_sheets')->where('vehicle_id', $n->vehicle_id)->value('id');
            $this->completar('issue_logs', $n->id, ['route_sheet_id' => $hoja]);
        }
        foreach (DB::table('workshop_work_orders')->whereNotNull('exit_date')->get() as $o) {
            $this->completar('workshop_work_orders', $o->id, ['work_performed' => 'Trabajo ejecutado y unidad probada: '.$o->work_details]);
        }

        // Cada unidad de medida, cada categoría y los tres niveles de existencia (ok, bajo, agotado).
        foreach ([
            ['Aceite de Transmisión 75W90', 3, 'Litro'], ['Filtro de Combustible D-Max', 0, 'Unidad'],
            ['Líquido Refrigerante', 18, 'Galón'], ['Grasa de Chasis', 4, 'Libra'], ['Juego de Plumas Limpiaparabrisas', 7, 'Juego'],
        ] as [$nombre, $stock, $unidad]) {
            $this->asegurar('supply_inventories', ['supply_name' => $nombre], ['current_stock' => $stock, 'measurement_unit' => $unidad]);
        }
        foreach (DB::table('supply_inventories')->get() as $s) {
            $this->asegurar('supply_entries', ['supply_id' => $s->id], [
                'user_id' => $mecanico, 'quantity' => max(1, $s->current_stock), 'reference' => 'Factura 001-001-'.str_pad((string) $s->id, 6, '0', STR_PAD_LEFT),
                'created_at' => $hoy->copy()->subDays(20),
            ]);
        }
        DB::table('work_order_supply_provisions')->whereNull('user_id')->update(['user_id' => $mecanico]);
    }

    private function pagos(): void
    {
        $tarifa = DB::table('rate_configurations')->where('rate_key', 'viatico_diario')->value('id');
        $libres = DB::table('route_sheets')->whereIn('trip_status', ['finalizado', 'pendiente_feedback'])
            ->whereNotIn('id', DB::table('driver_compensations')->pluck('route_sheet_id'))->orderBy('id')->pluck('id');

        foreach (['confirmado_conductor', 'en_disputa', 'verificado_movilidad'] as $i => $estado) {
            if (DB::table('driver_compensations')->where('payment_status', $estado)->exists() || ! isset($libres[$i])) {
                continue;
            }
            DB::table('driver_compensations')->insert([
                'route_sheet_id' => $libres[$i], 'applied_rate_id' => $tarifa, 'allowances_amount' => 80,
                'overtime_50_amount' => 10, 'overtime_100_amount' => 15, 'total_payout' => 105, 'payment_status' => $estado,
            ]);
        }
    }

    private function documentos(): void
    {
        $generar = app(GenerateInstitutionalDocumentAction::class);
        $secretaria = User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail();
        $omitidos = [];

        // Repone archivos que no estén en el disco actual (p. ej. sembrados antes en otra máquina).
        foreach (GeneratedDocument::where('source', 'generated')->get() as $doc) {
            if (! Storage::disk()->exists($doc->file_path)) {
                $generar->rebuild($doc);
            }
        }

        $emitir = function (string $tipo, string $columna = null, int $id = null) use ($generar, $secretaria, &$omitidos): void {
            $ya = GeneratedDocument::where('document_type', $tipo)->when($columna, fn ($q) => $q->where($columna, $id))->first();
            if ($ya) {
                $generar->refreshUnsigned($ya);

                return;
            }
            try {
                $generar->execute($tipo, $secretaria,
                    requestId: $columna === 'request_id' ? $id : null,
                    workOrderId: $columna === 'work_order_id' ? $id : null,
                    issueLogId: $columna === 'issue_log_id' ? $id : null,
                    filters: $columna ? [] : ['from' => DatabaseSeeder::ahora()->startOfMonth()->toDateString(), 'to' => DatabaseSeeder::ahora()->toDateString()]);
            } catch (ValidationException $e) {
                $omitidos[] = "{$tipo} {$id}: ".$e->getMessage();
            }
        };

        foreach (DB::table('route_sheets')->orderBy('id')->pluck('request_id') as $id) {
            $emitir('orden_movilizacion', 'request_id', $id);
            $emitir('hoja_ruta', 'request_id', $id);
        }
        foreach (DB::table('route_sheets as s')->join('delivery_reception_acts as a', 'a.route_sheet_id', '=', 's.id')->distinct()->pluck('s.request_id') as $id) {
            $emitir('acta_entrega', 'request_id', $id);
        }
        foreach (DB::table('workshop_work_orders')->pluck('id') as $id) {
            $emitir('orden_taller', 'work_order_id', $id);
        }
        foreach (DB::table('work_order_supply_provisions')->distinct()->pluck('work_order_id') as $id) {
            $emitir('provision_lubricantes', 'work_order_id', $id);
        }
        foreach (DB::table('issue_logs')->pluck('id') as $id) {
            $emitir('libro_novedades', 'issue_log_id', $id);
        }
        $emitir('informe_mensual');
        $emitir('control_aceite');

        $this->firmar($secretaria);

        foreach ($omitidos as $linea) {
            $this->command?->warn('Documento omitido — '.$linea);
        }
    }

    /** Firma por completo los documentos de viajes finalizados; el resto queda pendiente para mostrar el flujo. */
    private function firmar(User $secretaria): void
    {
        $firmar = app(SignInstitutionalDocumentAction::class);
        $hojas = DB::table('route_sheets')->where('trip_status', 'finalizado')->pluck('request_id');

        foreach (GeneratedDocument::whereIn('request_id', $hojas)->get() as $doc) {
            foreach (GeneratedDocument::signatureSlots($doc->document_type) as $slot => $config) {
                if ($doc->signatures()->where('slot', $slot)->exists()) {
                    continue;
                }
                foreach (User::whereHas('role', fn ($q) => $q->whereIn('name', $config['roles']))->orderBy('id')->get() as $firmante) {
                    try {
                        $firmar->execute($doc, $firmante, $slot);
                        break;
                    } catch (ValidationException|HttpException) {
                        // no es el firmante de este documento; probar el siguiente
                    }
                }
            }
        }
    }

    private function bitacoras(): void
    {
        $admin = User::where('email', 'admin@uleam.edu.ec')->firstOrFail();
        foreach ([['POST', 'api/solicitudes', 201], ['PUT', 'api/admin/rates/1', 200], ['PATCH', 'api/vehicles/1', 200], ['DELETE', 'api/admin/users/999', 404]] as $i => [$metodo, $ruta, $codigo]) {
            $this->asegurar('audit_request_logs', ['method' => $metodo, 'path' => $ruta, 'user_email' => $admin->email], [
                'user_id' => $admin->id, 'user_name' => trim($admin->first_name.' '.$admin->last_name), 'status_code' => $codigo,
                'ip_address' => '192.168.10.'.(20 + $i), 'user_agent' => 'Mozilla/5.0', 'duration_ms' => 80 + $i * 15, 'created_at' => DatabaseSeeder::ahora()->subDays($i),
            ]);
        }
        foreach (DB::table('alerts')->orderBy('id')->limit(5)->get() as $a) {
            $this->asegurar('alert_reads', ['alert_id' => $a->id, 'user_id' => $a->user_id ?? $admin->id], ['read_at' => DatabaseSeeder::ahora()]);
        }
    }
}
