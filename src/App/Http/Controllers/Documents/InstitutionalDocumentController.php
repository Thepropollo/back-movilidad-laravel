<?php

namespace App\Http\Controllers\Documents;

use App\Http\Controllers\Controller;
use Domain\Documents\Actions\GenerateInstitutionalDocumentAction;
use Domain\Documents\Models\GeneratedDocument;
use Domain\Documents\Support\OfficeConverter;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Workshop\Models\DeliveryReceptionAct;
use Domain\Workshop\Models\IssueLog;
use Domain\Workshop\Models\WorkshopWorkOrder;
use Domain\Workshop\Support\WorkOrderVisibility;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class InstitutionalDocumentController extends Controller
{
    /** Período del informe mensual: obligatorio para emitirlo, así no se mezclan viajes de fechas distintas. */
    private const PERIODO_RULES = [
        'from' => 'nullable|date_format:Y-m-d',
        'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
    ];

    public function __construct(
        protected GenerateInstitutionalDocumentAction $generateAction
    ) {}

    public function catalog(Request $request)
    {
        $formats = array_filter(GeneratedDocument::CATALOG, function (string $type) use ($request) {
            try {
                $this->assertCanGenerate($request->user(), $type, null, null, null);

                return true;
            } catch (ValidationException) {
                return false;
            }
        }, ARRAY_FILTER_USE_KEY);

        return response()->json($formats);
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $query = GeneratedDocument::with(['author', 'request'])
            ->orderByDesc('id');

        if ($request->filled('request_id')) {
            $query->where('request_id', $request->integer('request_id'));
        }
        if ($request->filled('type')) {
            $query->where('document_type', $request->query('type'));
        }

        if (! $user->hasPermission('hojas_ruta.gestionar')) {
            $query->where(function ($q) use ($user) {
                $q->where('generated_by', $user->id);
                if ($user->hasRole(['docente', 'solicitante'])) {
                    $q->orWhereHas('request', fn ($r) => $r->where('requester_id', $user->id));
                }
                if ($user->hasRole(['responsable_facultad']) && trim((string) $user->faculty_institution) !== '') {
                    $q->orWhereHas('request.requester', fn ($r) => $r->where('faculty_institution', $user->faculty_institution));
                }
                if ($user->hasRole(['gerencia_administrativa', 'rector'])) {
                    $q->orWhereHas('request', fn ($r) => $r->where('mobilization_type', 'externa'));
                }
                if ($user->hasRole(['conductor', 'chofer'])) {
                    $q->orWhereHas('request.routeSheet.driver', fn ($r) => $r->where('user_id', $user->id));
                }
                if ($user->hasRole(['estudiante', 'pasajero'])) {
                    $q->orWhereHas('request.passengers', fn ($r) => $r->where('user_id', $user->id));
                }
                if ($user->hasRole(['mecanico'])) {
                    $q->orWhereIn('work_order_id', WorkshopWorkOrder::query()
                        ->select('id')
                        ->where('responsible_mechanic_id', $user->id));
                    $q->orWhereIn('issue_log_id', WorkshopWorkOrder::query()
                        ->select('issue_log_id')
                        ->where('responsible_mechanic_id', $user->id)
                        ->whereNotNull('issue_log_id'));
                    $q->orWhere(function ($documentQuery) use ($user) {
                        $documentQuery->where('document_type', 'acta_entrega')
                            ->whereIn('request_id', DeliveryReceptionAct::query()
                                ->join('route_sheets', 'route_sheets.id', '=', 'delivery_reception_acts.route_sheet_id')
                                ->select('route_sheets.request_id')
                                ->where('delivery_reception_acts.mechanic_or_guard_id', $user->id));
                    });
                }
            });
        }

        return response()->json(
            $query->limit(200)->get()->map(fn (GeneratedDocument $doc) => $this->present($doc, $user))->values()
        );
    }

    public function generate(Request $request)
    {
        $data = $request->validate(array_merge([
            'type' => 'required|string|in:'.implode(',', array_keys(GeneratedDocument::CATALOG)),
            'request_id' => 'nullable|integer|exists:mobilization_requests,id',
            'work_order_id' => 'nullable|integer|exists:workshop_work_orders,id',
            'issue_log_id' => 'nullable|integer|exists:issue_logs,id',
        ], self::PERIODO_RULES));

        $user = $request->user();
        $this->assertCanGenerate($user, $data['type'], $data['request_id'] ?? null, $data['work_order_id'] ?? null, $data['issue_log_id'] ?? null);

        $document = $this->generateAction->execute(
            type: $data['type'],
            actor: $user,
            requestId: isset($data['request_id']) ? (int) $data['request_id'] : null,
            workOrderId: isset($data['work_order_id']) ? (int) $data['work_order_id'] : null,
            issueLogId: isset($data['issue_log_id']) ? (int) $data['issue_log_id'] : null,
            filters: [
                'from' => $data['from'] ?? null,
                'to' => $data['to'] ?? null,
            ],
        );

        return response()->json([
            'message' => 'Documento generado.',
            'document' => $this->present($document->fresh(['author', 'request']), $user),
        ], 201);
    }

    /**
     * Datos que faltan para emitir el formato con esos vínculos. La interfaz usa esto para bloquear "Generar".
     */
    public function requisitos(Request $request)
    {
        $data = $request->validate(array_merge([
            'type' => 'required|string|in:'.implode(',', array_keys(GeneratedDocument::CATALOG)),
            'request_id' => 'nullable|integer|exists:mobilization_requests,id',
            'work_order_id' => 'nullable|integer|exists:workshop_work_orders,id',
            'issue_log_id' => 'nullable|integer|exists:issue_logs,id',
        ], self::PERIODO_RULES));

        $user = $request->user();
        $requestId = isset($data['request_id']) ? (int) $data['request_id'] : null;
        $workOrderId = isset($data['work_order_id']) ? (int) $data['work_order_id'] : null;
        $issueLogId = isset($data['issue_log_id']) ? (int) $data['issue_log_id'] : null;
        $this->assertCanGenerate($user, $data['type'], $requestId, $workOrderId, $issueLogId);

        $missing = $this->generateAction->missingRequirements(
            $data['type'],
            $requestId,
            $workOrderId,
            $issueLogId,
            ['from' => $data['from'] ?? null, 'to' => $data['to'] ?? null],
        );

        return response()->json(['can_generate' => $missing === [], 'missing' => $missing]);
    }

    /**
     * Ids con los que el formato se puede emitir: la interfaz solo ofrece esos.
     * shortcut: revisa registro por registro; si son miles, filtrar en SQL.
     */
    public function disponibles(Request $request)
    {
        $type = $request->validate([
            'type' => 'required|string|in:orden_movilizacion,hoja_ruta,acta_entrega,orden_taller,provision_lubricantes,libro_novedades',
        ])['type'];
        $user = $request->user();
        $this->assertCanGenerate($user, $type, null, null, null);

        [$model, $slot] = match ($type) {
            'orden_taller', 'provision_lubricantes' => [WorkshopWorkOrder::class, 1],
            'libro_novedades' => [IssueLog::class, 2],
            default => [MobilizationRequest::class, 0],
        };

        $ids = $model::query()->orderByDesc('id')->pluck('id')->filter(function (int $id) use ($user, $type, $slot) {
            $link = [null, null, null];
            $link[$slot] = $id;
            try {
                $this->assertCanGenerate($user, $type, ...$link);
            } catch (ValidationException) {
                return false;
            }

            return $this->generateAction->missingRequirements($type, ...$link) === [];
        })->values();

        // La pantalla no puede armar estas opciones con sus propios listados: no incluyen todo lo que el rol puede emitir.
        $columns = $model === MobilizationRequest::class ? ['id', 'destination', 'status'] : ['id'];
        $items = $model::query()->whereKey($ids)->orderByDesc('id')->get()->map->only($columns)->values();

        return response()->json(['ids' => $ids, 'items' => $items]);
    }

    /** Sirve el archivo guardado al generarse: no lo regenera, así el hash no cambia entre descargas. */
    public function download(Request $request, int $id): Response
    {
        $document = GeneratedDocument::findOrFail($id);
        $this->assertCanDownload($request->user(), $document);

        if (! Storage::disk()->exists($document->file_path)) {
            abort(404, 'Archivo no encontrado.');
        }

        $filename = str_replace(['"', "\r", "\n"], '', $document->original_filename);

        return Storage::disk()->response(
            $document->file_path,
            $filename,
            [
                'Content-Type' => $document->mime_type ?: 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$filename.'"',
            ]
        );
    }

    /**
     * Vista previa en el navegador: PDF tal cual; DOCX/XLSX convertidos a PDF con LibreOffice.
     */
    public function preview(Request $request, int $id): Response
    {
        $document = GeneratedDocument::findOrFail($id);
        $this->assertCanDownload($request->user(), $document);

        if (! Storage::disk()->exists($document->file_path)) {
            abort(404, 'Archivo no encontrado.');
        }

        $binary = Storage::disk()->get($document->file_path);
        if (in_array($document->mime_type, ['image/jpeg', 'image/png'], true)) {
            $name = str_replace(['"', "\r", "\n"], '', (string) $document->original_filename);

            return response($binary, 200, [
                'Content-Type' => $document->mime_type,
                'Content-Disposition' => 'inline; filename="'.$name.'"',
            ]);
        }

        if ($document->mime_type !== 'application/pdf') {
            $extension = strtolower(pathinfo((string) $document->original_filename, PATHINFO_EXTENSION));
            try {
                $binary = app(OfficeConverter::class)->toPdf($binary, $extension);
            } catch (\RuntimeException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        }

        $filename = pathinfo(str_replace(['"', "\r", "\n"], '', (string) $document->original_filename), PATHINFO_FILENAME).'.pdf';

        return response($binary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
        ]);
    }

    private function assertCanGenerate($user, string $type, ?int $requestId, ?int $workOrderId, ?int $issueLogId): void
    {
        if ($user->hasPermission('hojas_ruta.gestionar')) {
            return;
        }

        $allowed = match ($type) {
            'orden_movilizacion', 'hoja_ruta' => $user->hasPermission(['solicitudes.crear', 'viajes.aprobar', 'conductor.operar', 'invitaciones.responder']),
            'acta_entrega', 'orden_taller', 'provision_lubricantes', 'control_aceite' => $user->hasPermission('talleres.gestionar'),
            'libro_novedades' => $user->hasPermission(['talleres.gestionar', 'conductor.operar']),
            'informe_mensual' => $user->hasPermission('informes.mensual_oficial'),
            default => false,
        };

        if (! $allowed) {
            throw ValidationException::withMessages(['type' => ['No puede emitir este formato.']]);
        }

        if ($requestId) {
            $requestModel = MobilizationRequest::with(['requester', 'routeSheet.driver', 'passengers'])->findOrFail($requestId);
            $mechanicAct = $type === 'acta_entrega'
                && $user->hasPermission('talleres.gestionar')
                && DeliveryReceptionAct::query()
                    ->where('mechanic_or_guard_id', $user->id)
                    ->whereHas('routeSheet', fn ($q) => $q->where('request_id', $requestId))
                    ->exists();
            $owns = $requestModel->requester_id === $user->id
                || ($user->hasPermission('solicitudes.ver_facultad') && trim((string) $user->faculty_institution) !== '' && optional($requestModel->requester)->faculty_institution === $user->faculty_institution)
                || ($user->hasPermission('viajes.aprobar') && $requestModel->mobilization_type === 'externa')
                || optional($requestModel->routeSheet?->driver)->user_id === $user->id
                || $requestModel->passengers->contains('user_id', $user->id)
                || $mechanicAct;
            if (! $owns) {
                throw ValidationException::withMessages(['request_id' => ['No tiene acceso a esta solicitud.']]);
            }
        }

        if ($workOrderId && WorkOrderVisibility::restrictsToAssigned($user)) {
            $workOrder = WorkshopWorkOrder::findOrFail($workOrderId);
            if ((int) $workOrder->responsible_mechanic_id !== (int) $user->id) {
                throw ValidationException::withMessages(['work_order_id' => ['La orden no está asignada a este mecánico.']]);
            }
        }

        if ($issueLogId && $user->hasPermission('conductor.operar') && ! $user->hasPermission(['hojas_ruta.gestionar', 'talleres.gestionar'])) {
            $issue = IssueLog::findOrFail($issueLogId);
            if ((int) $issue->reporting_driver_id !== (int) $user->id) {
                throw ValidationException::withMessages(['issue_log_id' => ['Solo puede emitir su propia novedad.']]);
            }
        }

        if ($issueLogId && WorkOrderVisibility::restrictsToAssigned($user)) {
            $assigned = WorkshopWorkOrder::query()
                ->where('issue_log_id', $issueLogId)
                ->where('responsible_mechanic_id', $user->id)
                ->exists();
            if (! $assigned) {
                throw ValidationException::withMessages(['issue_log_id' => ['La novedad no está asignada a este mecánico.']]);
            }
        }
    }

    private function assertCanDownload($user, GeneratedDocument $document): void
    {
        try {
            $this->assertCanGenerate(
                $user,
                $document->document_type,
                $document->request_id,
                $document->work_order_id,
                $document->issue_log_id
            );
        } catch (ValidationException $e) {
            if ((int) $document->generated_by !== (int) $user->id) {
                abort(403, 'No puede descargar este documento.');
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function present(GeneratedDocument $document, $user): array
    {
        $document->loadMissing(['author']);
        try {
            $this->assertCanDownload($user, $document);
            $canDownload = true;
        } catch (HttpException) {
            $canDownload = false;
        }

        return [
            'id' => $document->id,
            'document_type' => $document->document_type,
            'label' => $document->label(),
            'code' => $document->code(),
            'source' => $document->source,
            'request_id' => $document->request_id,
            'work_order_id' => $document->work_order_id,
            'issue_log_id' => $document->issue_log_id,
            'original_filename' => $document->original_filename,
            'mime_type' => $document->mime_type,
            'file_hash' => $document->file_hash,
            'generated_by' => $document->generated_by,
            'created_at' => optional($document->created_at)?->toIso8601String(),
            'author' => $document->author ? [
                'id' => $document->author->id,
                'first_name' => $document->author->first_name,
                'last_name' => $document->author->last_name,
            ] : null,
            'can_download' => $canDownload,
        ];
    }
}
