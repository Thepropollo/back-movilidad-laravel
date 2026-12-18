<?php

namespace Database\Seeders;

use Domain\Alerts\Actions\GenerateAlertsAction;
use Domain\Auth\Models\User;
use Domain\Compensations\Actions\CalculateDriverCompensationAction;
use Domain\Documents\Actions\GenerateInstitutionalDocumentAction;
use Domain\Documents\Actions\SignInstitutionalDocumentAction;
use Domain\Compensations\Models\DriverCompensation;
use Domain\Documents\Models\GeneratedDocument;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Trips\Models\RouteSheet;
use Domain\Workshop\Models\IssueLog;
use Domain\Workshop\Models\SupplyInventory;
use Domain\Workshop\Models\WorkOrderSupplyProvision;
use Domain\Workshop\Models\WorkshopWorkOrder;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Cubre estados, documentos, firmas, compensaciones y alertas que los seeders anteriores no dejan.
 * Corre después de DatabaseSeeder::completarDatosInstitucionales (los documentos usan matrícula y cargos).
 * Idempotente: cada paso comprueba si ya existe antes de crear.
 */
class WorkflowCoverageSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new \RuntimeException('WorkflowCoverageSeeder solo se puede ejecutar en entornos local o testing.');
        }

        DB::transaction(function (): void {
            $hoy = DatabaseSeeder::ahora();
            $secretaria = User::where('email', 'secretaria@uleam.edu.ec')->firstOrFail();
            $gerencia = User::where('email', 'gerencia@uleam.edu.ec')->firstOrFail();
            $docente = User::where('email', 'docente@uleam.edu.ec')->firstOrFail();

            // 1. Estados que faltaban: rechazada y autorizada por secretaría (espera a la Gerencia Administrativa).
            MobilizationRequest::firstOrCreate(
                ['travel_reason' => 'DEMO-COBERTURA: solicitud rechazada por falta de unidades disponibles.'],
                [
                    'requester_id' => $docente->id,
                    'mobilization_type' => 'interna',
                    'origin' => 'MANTA',
                    'destination' => 'JIPIJAPA',
                    'departure_date' => $hoy->copy()->subDays(11)->toDateString(),
                    'departure_time' => '07:00:00',
                    'return_date' => $hoy->copy()->subDays(11)->toDateString(),
                    'return_time' => '17:00:00',
                    'estimated_days' => 1,
                    'projected_cost' => 70.00,
                    'occupant_count' => 6,
                    'status' => 'rechazada',
                    'secretaria_approver_id' => $secretaria->id,
                    'created_at' => $hoy->copy()->subDays(15),
                ]
            );

            MobilizationRequest::firstOrCreate(
                ['travel_reason' => 'DEMO-COBERTURA: pasantía externa autorizada por secretaría, pendiente de la Gerencia Administrativa.'],
                [
                    'requester_id' => $docente->id,
                    'mobilization_type' => 'externa',
                    'origin' => 'MANTA',
                    'destination' => 'GUAYAQUIL',
                    'departure_date' => $hoy->copy()->addDays(7)->toDateString(),
                    'departure_time' => '06:00:00',
                    'return_date' => $hoy->copy()->addDays(9)->toDateString(),
                    'return_time' => '18:00:00',
                    'estimated_days' => 3,
                    'projected_cost' => 210.00,
                    'occupant_count' => 5,
                    'status' => 'autorizada_secretaria',
                    'secretaria_approver_id' => $secretaria->id,
                    'created_at' => $hoy->copy()->subDay(),
                ]
            );

            // Se buscan por datos de negocio, no por id: los ids cambian en tests (las secuencias no se reinician).
            $aprobadaInterna = $this->solicitudId('Práctica de campo de Topografía y Obras Viales en Chone.');
            $aprobadaExterna = $this->solicitudId('Congreso Académico de TI ULEAM');
            $enRuta = $this->solicitudId('Participación en el Congreso Nacional de Tecnologías Aplicadas e Inteligencia Artificial.');
            $visitaGuayaquil = $this->solicitudId('Visita Técnica a Puerto de Guayaquil');
            $novedadAbierta = IssueLog::where('description', 'like', 'Desgaste severo en pastillas%')->firstOrFail();
            $novedadCerrada = IssueLog::where('description', 'like', 'Filtro de aire saturado%')->firstOrFail();
            $ordenAbierta = WorkshopWorkOrder::where('issue_log_id', $novedadAbierta->id)->firstOrFail();
            $ordenCerrada = WorkshopWorkOrder::where('issue_log_id', $novedadCerrada->id)->firstOrFail();

            // 2. Documentos: una orden sin firmar (interna aprobada) y una firmada por autoridad (externa aprobada).
            $this->documento('orden_movilizacion', $secretaria, requestId: $aprobadaInterna);
            $this->documento('orden_movilizacion', $secretaria, requestId: $aprobadaExterna);
            $this->firmarSiFalta($this->documentoDe('orden_movilizacion', $aprobadaExterna), $gerencia, 'autoridad');

            $this->documento('hoja_ruta', $secretaria, requestId: $aprobadaExterna);
            $this->documento('hoja_ruta', $secretaria, requestId: $enRuta);
            $this->documento('acta_entrega', $secretaria, requestId: $visitaGuayaquil);

            // 3. Taller: orden abierta y cerrada, libro de novedades y provisión de lubricantes.
            $this->documento('orden_taller', $secretaria, workOrderId: $ordenAbierta->id);
            $this->documento('orden_taller', $secretaria, workOrderId: $ordenCerrada->id);
            $this->documento('libro_novedades', $secretaria, issueLogId: $novedadAbierta->id);

            $cerrada = $ordenCerrada;
            if ($cerrada) {
                foreach (['Filtro de Aceite Hilux / D-Max' => 1, 'Pastillas de Freno Delanteras' => 2] as $insumo => $cantidad) {
                    $supply = SupplyInventory::where('supply_name', $insumo)->first();
                    if ($supply) {
                        WorkOrderSupplyProvision::firstOrCreate(
                            ['work_order_id' => $cerrada->id, 'supply_id' => $supply->id],
                            ['quantity_used' => $cantidad]
                        );
                    }
                }
                $this->documento('provision_lubricantes', $secretaria, workOrderId: $cerrada->id);
            }

            // 4. Informe mensual del periodo de la demo.
            $this->documento('informe_mensual', $secretaria, filters: [
                'from' => $hoy->copy()->startOfMonth()->toDateString(),
                'to' => $hoy->toDateString(),
            ]);

            // 5. Compensación de conductor pendiente de comprobante (hoja 2 tiene acta de salida y llegada).
            $sheet = RouteSheet::where('request_id', $visitaGuayaquil)->first();
            if ($sheet && ! DriverCompensation::where('route_sheet_id', $sheet->id)->exists()) {
                $calculo = app(CalculateDriverCompensationAction::class)->execute($sheet->id);
                DriverCompensation::create([
                    'route_sheet_id' => $sheet->id,
                    'applied_rate_id' => $calculo['applied_rate_id'],
                    'allowances_amount' => $calculo['allowances_amount'],
                    'overtime_50_amount' => $calculo['overtime_50_amount'],
                    'overtime_100_amount' => $calculo['overtime_100_amount'],
                    'total_payout' => $calculo['total_payout'],
                    'payment_status' => 'pendiente_comprobante',
                ]);
            }

            app(GenerateAlertsAction::class)->execute();
        });
    }

    /**
     * Genera el documento solo si aún no existe uno igual (idempotente).
     */
    private function documento(string $tipo, User $actor, ?int $requestId = null, ?int $workOrderId = null, ?int $issueLogId = null, array $filters = []): GeneratedDocument
    {
        $existente = GeneratedDocument::query()
            ->where('document_type', $tipo)
            ->when($requestId, fn ($q) => $q->where('request_id', $requestId))
            ->when($workOrderId, fn ($q) => $q->where('work_order_id', $workOrderId))
            ->when($issueLogId, fn ($q) => $q->where('issue_log_id', $issueLogId))
            ->first();

        if ($existente) {
            return $existente;
        }

        return app(GenerateInstitutionalDocumentAction::class)->execute($tipo, $actor, $requestId, $workOrderId, $issueLogId, $filters);
    }

    private function solicitudId(string $motivo): int
    {
        return MobilizationRequest::where('travel_reason', $motivo)->firstOrFail()->id;
    }

    private function documentoDe(string $tipo, int $requestId): ?GeneratedDocument
    {
        return GeneratedDocument::where('document_type', $tipo)->where('request_id', $requestId)->first();
    }

    private function firmarSiFalta(?GeneratedDocument $documento, User $firmante, string $slot): void
    {
        if (! $documento || $documento->signatures()->where('slot', $slot)->exists()) {
            return;
        }

        app(SignInstitutionalDocumentAction::class)->execute($documento, $firmante, $slot);
    }
}
