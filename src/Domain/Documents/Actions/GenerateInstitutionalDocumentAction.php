<?php

namespace Domain\Documents\Actions;

use Domain\Auth\Models\User;
use Domain\Documents\Models\GeneratedDocument;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Trips\Models\RouteSheet;
use Domain\Documents\Support\DocxTemplate;
use Domain\Documents\Support\OfficeConverter;
use Domain\Solicitudes\Support\RequestWorkflow;
use Domain\Documents\Support\SimplePdf;
use Domain\Documents\Support\SpreadsheetTemplate;
use Domain\Vehicles\Models\Vehicle;
use Domain\Workshop\Models\IssueLog;
use Domain\Workshop\Models\WorkshopWorkOrder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class GenerateInstitutionalDocumentAction
{
    /** @var array<string, string> */
    private const ACTIVITIES = [
        'visitas_academicas' => 'Visitas académicas',
        'clases_practicas' => 'Clases prácticas',
        'proyectos_vinculacion' => 'Proyectos de vinculación',
        'congresos_cursos' => 'Congresos y/o cursos',
        'reuniones_interinstitucionales' => 'Reuniones interinstitucionales',
        'reuniones_matriz' => 'Reuniones en matriz y/o extensión',
        'otros' => 'Otros',
    ];

    /** Tipos que se emiten como plantilla .docx original (formato institucional). */
    public const DOCX_TYPES = ['orden_movilizacion', 'hoja_ruta', 'acta_entrega', 'orden_taller', 'libro_novedades', 'provision_lubricantes'];

    /** Tipos que se emiten como hoja de cálculo institucional (.xlsx). */
    public const XLSX_TYPES = ['informe_mensual', 'control_aceite'];

    public const DOCX_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    public const XLSX_MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    private const TEMPLATE_DIR = __DIR__.'/../../../../resources/documentos/plantillas/';

    /**
     * @param  array{from?: string, to?: string}  $filters
     */
    public function execute(
        string $type,
        User $actor,
        ?int $requestId = null,
        ?int $workOrderId = null,
        ?int $issueLogId = null,
        array $filters = []
    ): GeneratedDocument {
        if (! isset(GeneratedDocument::CATALOG[$type])) {
            throw ValidationException::withMessages(['type' => ['Tipo de documento no soportado.']]);
        }

        if ($type === 'orden_movilizacion') {
            $this->requestOrFail($requestId)->ensureFundsDeclared();
        }

        if ($existing = $this->existingUniqueDocument($type, $requestId)) {
            return $this->refreshUnsigned($existing);
        }

        $binary = $this->buildPdf($type, $requestId, $workOrderId, $issueLogId, $filters);
        $hash = hash('sha256', $binary);

        [$extension, $mime] = $this->formatOf($type);
        $filename = $type.'-'.Str::uuid().'.'.$extension;
        $path = 'documentos/'.$filename;
        Storage::disk()->put($path, $binary);

        $document = GeneratedDocument::create([
            'document_type' => $type,
            'source' => 'generated',
            'request_id' => $requestId,
            'work_order_id' => $workOrderId,
            'issue_log_id' => $issueLogId,
            'file_path' => $path,
            'original_filename' => $filename,
            'mime_type' => $mime,
            'file_hash' => $hash,
            'generated_by' => $actor->id,
        ]);

        if ($requestId) {
            $request = MobilizationRequest::find($requestId);
            if ($request) {
                RequestWorkflow::record(
                    $request,
                    $request->status,
                    'DOCUMENTO_GENERADO',
                    $actor->id,
                    GeneratedDocument::CATALOG[$type]['label'].' emitido como respaldo físico.'
                );
            }
        }

        return $document;
    }

    /**
     * Tipos con una sola orden por solicitud. Los demás (orden de taller, novedad, acta) admiten varias instancias.
     *
     * @var list<string>
     */
    public const UNIQUE_PER_REQUEST = ['orden_movilizacion', 'hoja_ruta'];

    /**
     * Reutiliza la orden existente de la solicitud: la más reciente.
     * shortcut: sin bloqueo de fila, dos generaciones simultáneas podrían crear dos órdenes; subir a lockForUpdate sobre la solicitud si ocurre.
     */
    private function existingUniqueDocument(string $type, ?int $requestId): ?GeneratedDocument
    {
        if ($requestId === null || ! in_array($type, self::UNIQUE_PER_REQUEST, true)) {
            return null;
        }

        return GeneratedDocument::query()
            ->where('document_type', $type)
            ->where('request_id', $requestId)
            ->orderByDesc('id')
            ->first();
    }

    public function rebuild(GeneratedDocument $document): string
    {
        $binary = $this->buildPdf(
            $document->document_type,
            $document->request_id,
            $document->work_order_id,
            $document->issue_log_id,
            []
        );
        Storage::disk()->put($document->file_path, $binary);
        $document->update(['file_hash' => hash('sha256', $binary)]);

        return $binary;
    }

    /**
     * Regenera un .docx generado para que no muestre datos viejos. Solo se invoca al emitir de nuevo, nunca al descargar.
     */
    public function refreshUnsigned(GeneratedDocument $document): GeneratedDocument
    {
        if ($document->source !== 'generated'
            || $document->mime_type !== self::DOCX_MIME
            || ! in_array($document->document_type, self::DOCX_TYPES, true)
            || ($document->request_id === null && $document->work_order_id === null && $document->issue_log_id === null)) {
            return $document;
        }

        $this->rebuild($document);

        return $document->fresh();
    }

    /**
     * Reconstruye un documento legado guardado como PDF: los tipos DOCX/XLSX se convierten a PDF
     * para no mezclar formatos bajo un nombre .pdf.
     */
    public function rebuildAsPdf(GeneratedDocument $document): string
    {
        $binary = $this->buildPdf(
            $document->document_type,
            $document->request_id,
            $document->work_order_id,
            $document->issue_log_id,
            []
        );
        [$extension] = $this->formatOf($document->document_type);
        if ($extension !== 'pdf') {
            $binary = app(OfficeConverter::class)->toPdf($binary, $extension);
        }
        Storage::disk()->put($document->file_path, $binary);
        $document->update(['file_hash' => hash('sha256', $binary), 'mime_type' => 'application/pdf']);

        return $binary;
    }

    /**
     * Datos obligatorios que la plantilla necesita, por tipo. Lista vacía = el documento puede emitirse.
     *
     * @param  array{from?: string, to?: string}  $filters
     * @return list<string> etiquetas de los datos que faltan
     */
    public function missingRequirements(string $type, ?int $requestId, ?int $workOrderId, ?int $issueLogId, array $filters = []): array
    {
        return match ($type) {
            'orden_movilizacion' => $this->missingOrden($this->requestOrFail($requestId)),
            'hoja_ruta' => $this->missingHojaRuta($this->requestOrFail($requestId)),
            'acta_entrega' => $this->missingActa($this->requestOrFail($requestId)),
            'orden_taller' => $this->missingOrdenTaller($this->workOrderOrFail($workOrderId)),
            'libro_novedades' => $this->missingLibro($this->issueOrFail($issueLogId)),
            'provision_lubricantes' => $this->missingProvision($this->workOrderOrFail($workOrderId)),
            'informe_mensual' => $this->missingInforme($filters),
            'control_aceite' => $this->missingAceite(),
            default => ['Tipo de documento'],
        };
    }

    /**
     * @param  array{from?: string, to?: string}  $filters
     */
    private function buildPdf(
        string $type,
        ?int $requestId,
        ?int $workOrderId,
        ?int $issueLogId,
        array $filters
    ): string {
        // Único punto de control: lo usan emitir y reconstruir.
        $missing = $this->missingRequirements($type, $requestId, $workOrderId, $issueLogId, $filters);
        if ($missing !== []) {
            throw ValidationException::withMessages(['type' => ['Faltan datos para generar este documento: '.implode(', ', $missing).'.']]);
        }

        return match ($type) {
            'orden_movilizacion' => $this->ordenDocx($this->requestOrFail($requestId)),
            'hoja_ruta' => $this->hojaRutaDocx($this->requestOrFail($requestId)),
            'acta_entrega' => $this->actaDocx($this->requestOrFail($requestId)),
            'orden_taller' => $this->ordenTallerDocx($this->workOrderOrFail($workOrderId)),
            'libro_novedades' => $this->libroDocx($this->issueOrFail($issueLogId)),
            'provision_lubricantes' => $this->provisionDocx($this->workOrderOrFail($workOrderId)),
            'informe_mensual' => $this->informeMensual($filters),
            'control_aceite' => $this->controlAceite(),
            default => throw ValidationException::withMessages(['type' => ['Tipo no implementado.']]),
        };
    }

    /** Etiqueta del dato faltante cuando el informe mensual no trae período. */
    private const PERIODO_INFORME = 'Período del informe (desde y hasta)';

    /** Texto visible cuando un dato requerido del documento aún no está cargado. */
    public const PENDING_DATA = 'Pendiente de datos';

    /**
     * Quiénes aprobaron la solicitud. En un rechazo el mismo campo guarda a quien rechazó, así que no cuenta.
     *
     * @return array<string, User>
     */
    private function approvers(MobilizationRequest $request): array
    {
        if ($request->status === 'rechazada') {
            return [];
        }

        return array_filter([
            'Autorizado por Secretaría' => $request->secretariaApprover,
            'Aprobado por la Gerencia Administrativa' => $request->managementApprover,
        ]);
    }

    private function ordenDocx(MobilizationRequest $request): string
    {
        $request->loadMissing([
            'requester',
            'secretariaApprover',
            'managementApprover',
            'routeSheet.vehicle',
            'routeSheet.driver.user',
            'routeSheet.driver.licenses',
            'passengers',
        ]);
        // Orden externa usa el mismo formato que la interna (confirmado por el usuario).
        $template = DocxTemplate::fromFile(self::TEMPLATE_DIR.'PST-01-F-003-orden-movilizacion-interna.docx');

        $driverUser = $request->routeSheet?->driver?->user;
        $license = $request->routeSheet?->driver?->licenses?->first();
        $vehicle = $request->routeSheet?->vehicle;
        $secretaria = $request->secretariaApprover;
        // Quien aprobó sale siempre; la celda nunca conserva el ejemplo de la plantilla.
        $approver = $this->firmanteOrden($request);
        $autoridad = $approver ? trim($this->personName($approver).($approver->job_title ? ', '.$approver->job_title : '')) : null;
        $requester = $request->requester;

        $template->setRight('No.', str_pad((string) $request->id, 3, '0', STR_PAD_LEFT));
        $template->setRight('Ciudad', $request->origin);
        $template->setRight('Desde', optional($request->departure_date)?->format('d/m/y'));
        $template->setRight('Hora', $this->hhmm($request->departure_time), 0);
        $template->setRight('Hasta', optional($request->return_date)?->format('d/m/y'));
        $template->setRight('Hora', $this->hhmm($request->return_time), 1);
        $template->setRight('Motivo', $request->travel_reason);
        $template->setRight('No. Ocupantes', $request->occupant_count ?: max(1, $request->passengers->count()));
        $template->setInline('AUTORIZACIÓN', $autoridad ?? '');
        $template->setRight('Fecha', optional($request->created_at)?->format('d/m/Y'));
        $template->setRight('No. De Comunicación', $request->communication_number ?: self::PENDING_DATA);
        $template->setRight('Lugar Origen', $request->origin);
        $template->setRight('Lugar Destino', $request->destination);
        $template->setRight('Kilometraje Inicio', $request->routeSheet?->initial_mileage);
        $template->setRight('Kilometraje Fin', $request->routeSheet?->final_mileage);

        $template->setRight('Nombres', $this->personName($driverUser), 0);
        $template->setRight('Cargo', $driverUser?->job_title ?: 'Conductor institucional', 0);
        $template->setRight('Número de Cédula/Pasaporte', $driverUser?->national_id);
        $template->setRight('Tipo de Licencia', $license?->license_type);

        $template->setRight('Número de Placa', $vehicle?->plate);
        $template->setRight('Marca/Modelo', trim(($vehicle?->brand.' '.$vehicle?->model) ?: ''));
        $template->setRight('Color', $vehicle?->color);
        $template->setRight('Número Matrícula', $vehicle?->registration_number ?: self::PENDING_DATA);

        $template->setRight('Nombres', $this->personName($requester), 1);
        $template->setRight('Cargo', $requester?->job_title ?: self::PENDING_DATA, 1);

        $template->setRight('Elaborado por', $this->personName($secretaria));
        $template->setRight('Fecha de Emisión', now()->format('d/m/Y'));

        if ($autoridad) {
            $template->setBelow('AUTORIZACIÓN', $autoridad, 0, 2);
        }

        return $template->toBinary();
    }

    /**
     * @return array{0: string, 1: string} extensión y tipo MIME del documento
     */
    private function formatOf(string $type): array
    {
        if (in_array($type, self::DOCX_TYPES, true)) {
            return ['docx', self::DOCX_MIME];
        }
        if (in_array($type, self::XLSX_TYPES, true)) {
            return ['xlsx', self::XLSX_MIME];
        }

        return ['pdf', 'application/pdf'];
    }

    private function dateOf(mixed $value, string $format): ?string
    {
        return $value ? Carbon::parse($value)->format($format) : null;
    }

    private function hhmm(?string $time): string
    {
        return $time ? substr($time, 0, 5) : '';
    }

    private function personName(?User $user): string
    {
        return trim(($user?->first_name.' '.$user?->last_name) ?: '');
    }

    /**
     * @param  array<string, mixed>  $required  ['Etiqueta' => valor]
     * @return list<string> etiquetas cuyo valor es nulo o vacío
     */
    private function missingOf(array $required): array
    {
        return array_keys(array_filter($required, fn ($value) => $value === null || (is_string($value) && trim($value) === '')));
    }

    /** Firmante de la orden: Secretaría en interna, Gerencia en externa. */
    private function firmanteOrden(MobilizationRequest $request): ?User
    {
        $approvers = $this->approvers($request);

        return $request->mobilization_type === 'externa'
            ? ($approvers['Aprobado por la Gerencia Administrativa'] ?? null)
            : ($approvers['Autorizado por Secretaría'] ?? null);
    }

    /** @return list<string> */
    private function missingOrden(MobilizationRequest $request): array
    {
        $request->loadMissing(['requester', 'secretariaApprover', 'managementApprover', 'routeSheet.vehicle', 'routeSheet.driver.user', 'routeSheet.driver.licenses']);
        $driverUser = $request->routeSheet?->driver?->user;
        $license = $request->routeSheet?->driver?->licenses?->first();
        $vehicle = $request->routeSheet?->vehicle;

        return $this->missingOf([
            'Solicitud: origen' => $request->origin,
            'Solicitud: destino' => $request->destination,
            'Solicitud: fecha de salida' => $request->departure_date,
            'Solicitud: fecha de retorno' => $request->return_date,
            'Solicitud: motivo' => $request->travel_reason,
            'Solicitud: cargo del solicitante' => $request->requester?->job_title,
            'Hoja de ruta: chofer' => $this->personName($driverUser),
            'Chofer: cédula' => $driverUser?->national_id,
            'Chofer: tipo de licencia' => $license?->license_type,
            'Vehículo: placa' => $vehicle?->plate,
            'Vehículo: matrícula' => $vehicle?->registration_number,
            'Solicitud: número de comunicación' => $request->communication_number,
            'Firmante de la autorización' => $this->firmanteOrden($request),
        ]);
    }

    /** @return list<string> */
    private function missingHojaRuta(MobilizationRequest $request): array
    {
        $request->loadMissing(['requester', 'routeSheet.vehicle', 'routeSheet.driver.user']);
        $sheet = $request->routeSheet;
        if (! $sheet) {
            return ['Hoja de ruta asignada'];
        }

        return $this->missingOf([
            'Vehículo: placa' => $sheet->vehicle?->plate,
            'Chofer' => $this->personName($sheet->driver?->user),
            'Destino' => $request->destination,
            'Fecha de salida' => $request->departure_date,
            'Fecha de retorno' => $request->return_date,
            'Hora de salida' => $request->departure_time,
            'Hora de llegada' => $request->return_time,
            'Kilometraje inicial' => $sheet->initial_mileage,
            'Comisionado: nombre' => $this->personName($request->requester),
            'Carrera' => $request->academic_program,
            'Número de servidores públicos' => $request->public_servants_count,
        ]);
    }

    /** @return list<string> */
    private function missingActa(MobilizationRequest $request): array
    {
        $request->loadMissing(['routeSheet.vehicle', 'routeSheet.driver.user', 'routeSheet.deliveryActs']);
        $sheet = $request->routeSheet;
        if (! $sheet) {
            return ['Hoja de ruta asignada'];
        }
        $salida = $sheet->deliveryActs->firstWhere('registration_type', 'salida');
        $llegada = $sheet->deliveryActs->firstWhere('registration_type', 'llegada');

        return $this->missingOf([
            'Acta de salida' => $salida,
            'Acta de llegada' => $llegada,
            'Chofer' => $this->personName($sheet->driver?->user),
            'Vehículo: placa' => $sheet->vehicle?->plate,
            'Vehículo: matrícula' => $sheet->vehicle?->registration_number,
            'Fecha de salida' => $request->departure_date,
            'Fecha de llegada' => $request->return_date,
            'Kilometraje de salida' => $salida?->checkpoint_mileage,
            'Kilometraje de llegada' => $llegada?->checkpoint_mileage,
            'Combustible de salida' => $salida?->fuel_level,
            'Combustible de llegada' => $llegada?->fuel_level,
        ]);
    }

    /** @return list<string> */
    private function missingOrdenTaller(WorkshopWorkOrder $order): array
    {
        $order->loadMissing(['vehicle', 'responsibleMechanic']);

        return $this->missingOf([
            'Fecha de ingreso' => $order->entry_date,
            'Mecánico responsable' => $this->personName($order->responsibleMechanic),
            'Vehículo: placa' => $order->vehicle?->plate,
            'Vehículo: marca y modelo' => trim($order->vehicle?->brand.' '.$order->vehicle?->model),
            'Trabajo realizado' => $order->work_details,
        ]);
    }

    /** @return list<string> */
    private function missingLibro(IssueLog $issue): array
    {
        $issue->loadMissing(['vehicle']);
        $vehicle = $issue->vehicle;

        return $this->missingOf([
            'Fecha de avería' => $issue->breakdown_date,
            'Descripción de la novedad' => $issue->description,
            'Vehículo: placa' => $vehicle?->plate,
            'Vehículo: marca y modelo' => trim($vehicle?->brand.' '.$vehicle?->model),
            'Vehículo: kilometraje' => $vehicle?->current_mileage,
        ]);
    }

    /** @return list<string> */
    private function missingProvision(WorkshopWorkOrder $order): array
    {
        $order->loadMissing(['vehicle', 'supplyProvisions']);
        $vehicle = $order->vehicle;

        return $this->missingOf([
            'Fecha de salida o ingreso' => $order->exit_date ?? $order->entry_date,
            'Vehículo: placa' => $vehicle?->plate,
            'Vehículo: marca y modelo' => trim($vehicle?->brand.' '.$vehicle?->model),
            'Vehículo: kilometraje' => $vehicle?->current_mileage,
            'Insumos descontados' => $order->supplyProvisions->count() ?: null,
        ]);
    }

    /**
     * El informe exige período completo y que haya viajes en él.
     *
     * @param  array{from?: string, to?: string}  $filters
     * @return list<string>
     */
    private function missingInforme(array $filters): array
    {
        if (empty($filters['from']) || empty($filters['to'])) {
            return [self::PERIODO_INFORME];
        }

        return $this->informeQuery($filters)->doesntExist() ? ['Viajes registrados en el período'] : [];
    }

    /** @return list<string> */
    private function missingAceite(): array
    {
        $vehicles = Vehicle::query()->orderBy('plate')->get();
        if ($vehicles->isEmpty()) {
            return ['Vehículos registrados'];
        }

        return $vehicles
            ->filter(fn (Vehicle $vehicle) => $vehicle->current_mileage === null || $vehicle->next_oil_change_mileage === null)
            ->map(fn (Vehicle $vehicle) => 'Vehículo '.$vehicle->plate.': kilometraje y próximo cambio de aceite')
            ->values()
            ->all();
    }

    private const HOJA_ACTIVITY_LABELS = [
        'visitas_academicas' => 'VISITAS ACADÉMICAS',
        'clases_practicas' => 'CLASES PRÁCTICAS',
        'proyectos_vinculacion' => 'PROYECTOS DE VINCULACIÓN',
        'congresos_cursos' => 'CONGRESOS Y/O CURSOS',
        'reuniones_interinstitucionales' => 'REUNIONES INTERINSTITUCIONALES',
        'reuniones_matriz' => 'REUNIONES EN MATRIZ Y/O EXTENSIÓN',
        'otros' => 'OTROS',
    ];

    private function hojaRutaDocx(MobilizationRequest $request): string
    {
        $request->loadMissing([
            'requester',
            'passengers.user',
            'routeSheet.vehicle',
            'routeSheet.driver.user',
            'routeSheet.stops',
        ]);
        $sheet = $request->routeSheet;
        if (! $sheet) {
            throw ValidationException::withMessages(['request_id' => ['Aún no hay hoja de ruta asignada.']]);
        }
        $template = DocxTemplate::fromFile(self::TEMPLATE_DIR.'PST-01-F-006-hoja-de-ruta.docx');
        $vehicle = $sheet->vehicle;
        $driver = $sheet->driver?->user;
        $requester = $request->requester;

        $template->setInline('VEHÍCULO UTILIZADO', trim(($vehicle?->brand.' '.$vehicle?->model) ?: ''));
        $template->setInline('PLACA', $vehicle?->plate);
        $template->setInline('NOMBRE DEL CHOFER', $this->personName($driver));
        $template->setInline('DESTINO', $request->destination);
        $template->setInline('FECHA DE SALIDA', optional($request->departure_date)?->format('d/m/Y'));
        $template->setInline('FECHA DE RETORNO', optional($request->return_date)?->format('d/m/Y'));
        $template->setInline('HORA DE SALIDA DE LA ULEAM', $this->hhmm($request->departure_time));
        $template->setInline('HORA DE LLEGADA A LA ULEAM', $this->hhmm($request->return_time));
        $template->setInline('KM. (INICIO)', $sheet->initial_mileage);
        $template->setInline('KM. (LLEGADA)', $sheet->final_mileage);
        $template->setInline('COMISIONADO RESPONSABLE', $this->personName($requester));

        $template->setCellPairs('N.º ALUMNOS', [
            'N.º ALUMNOS' => $request->passengers->where('invitation_status', 'aceptado')->count(),
            'CURSO' => '',
            'FACULTAD/EXTENSIÓN' => $requester?->faculty_institution,
            'CARRERA' => $request->academic_program ?: self::PENDING_DATA,
        ]);
        $template->setCellPairs('N.º SERVIDORES PÚBLICOS', [
            'N.º SERVIDORES PÚBLICOS' => $request->public_servants_count ?? self::PENDING_DATA,
            'UNIDAD, ÁREA O DEPARTAMENTO' => '',
        ]);

        foreach (self::HOJA_ACTIVITY_LABELS as $key => $label) {
            if ($request->activity_type === $key) {
                $template->markInside($label);
            }
        }
        $template->appendInCell('DESCRIPCIÓN DE LA ACTIVIDAD', [(string) $request->travel_reason]);

        $stops = $sheet->stops->map(fn ($stop) => [
            (string) ($stop->location ?: $stop->visited_canton),
            $this->hhmm($stop->arrival_time),
            '',
        ])->values()->all();
        $template->fillRepeatingRows(0, 9, $stops);

        $notes = [];
        foreach ($this->approvers($request) as $label => $user) {
            $notes[] = $label.': '.$this->personName($user);
        }
        if ($notes !== []) {
            $template->appendInCell('OBSERVACIONES', $notes);
        }

        return $template->toBinary();
    }

    /**
     * Componentes del checklist con fila propia en el acta: nombre del componente
     * => [etiqueta de la fila en la plantilla, patrón del nombre guardado].
     */
    private const ACTA_ACCESSORY_ROWS = [
        ['Espejo retrovisor', '/retrovisor|espejo/i'],
        ['Limpiadores', '/limpia/i'],
        ['Cinturones de seguridad', '/cintur/i'],
        ['Faros y Luces', '/luces/i'],
        ['Extinguidor', '/extintor/i'],
        ['Gato', '/gato/i'],
        ['Reflejantes de emergencia / (señalamientos)', '/tri[aá]ngulo/i'],
    ];

    private function actaDocx(MobilizationRequest $request): string
    {
        $request->loadMissing([
            'routeSheet.vehicle',
            'routeSheet.driver.user',
            'routeSheet.deliveryActs.checklistDetails.component',
            'routeSheet.deliveryActs.mechanicOrGuard',
        ]);
        $sheet = $request->routeSheet;
        if (! $sheet) {
            throw ValidationException::withMessages(['request_id' => ['No hay inspección asociada.']]);
        }
        $salida = $sheet->deliveryActs->firstWhere('registration_type', 'salida');
        $llegada = $sheet->deliveryActs->firstWhere('registration_type', 'llegada');
        $vehicle = $sheet->vehicle;
        $driver = $sheet->driver?->user;

        $template = DocxTemplate::fromFile(self::TEMPLATE_DIR.'PST-01-F-004.1-acta-entrega-recepcion.docx');
        $template->setRight('FECHA DE ENTREGA', $this->dateOf($salida?->created_at ?? $request->departure_date, 'd/m/Y'));
        $template->setRight('ÁREA / UNIDAD / CHOFER', $this->personName($driver));

        $template->setRight('Marca', $vehicle?->brand);
        $template->setRight('Modelo', $vehicle?->model);
        $template->setRight('Año', $vehicle?->year);
        $template->setRight('Matrícula', $vehicle?->registration_number ?: self::PENDING_DATA);
        $template->setRight('Placas', $vehicle?->plate);
        $template->setRight('Color', $vehicle?->color);
        $template->setRight('Fecha de salida', optional($request->departure_date)?->format('d/m/Y'));
        $template->setRight('Fecha de llegada', optional($request->return_date)?->format('d/m/Y'));
        $template->setRight('Kilometraje salida', $salida?->checkpoint_mileage);
        $template->setRight('Kilometraje llegada', $llegada?->checkpoint_mileage);
        $template->setRight('TANQUE GASOLINA SALIDA', $salida?->fuel_level);
        $template->setRight('TANQUE GASOLINA LLEGADA', $llegada?->fuel_level);

        // Accesorios: SI si el estado es BUENO o REGULAR, NO si es MALO.
        $extra = [];
        $matched = [];
        foreach ($salida?->checklistDetails ?? [] as $row) {
            $name = (string) ($row->component?->component_name ?? '');
            $condition = strtoupper((string) $row->physical_condition);
            $target = null;
            foreach (self::ACTA_ACCESSORY_ROWS as [$label, $pattern]) {
                if ($name !== '' && preg_match($pattern, $name)) {
                    $target = $label;
                    break;
                }
            }
            if ($target === null) {
                $extra[] = $name.': '.$condition;

                continue;
            }
            $template->setRelative($target, $condition === 'MALO' ? 2 : 1, 'X');
            $matched[] = $target;
        }

        $observations = [];
        if ($extra !== []) {
            $observations[] = 'Otros componentes revisados: '.implode('; ', $extra).'.';
        }
        if ($llegada?->created_at) {
            $observations[] = 'Recepción de llegada registrada el '.$this->dateOf($llegada->created_at, 'd/m/Y H:i').'.';
        }
        if ($observations !== []) {
            // Un solo párrafo: la celda de observaciones no debe crecer y empujar la firma a otra hoja.
            $template->removeEmptyParagraphs('OBSERVACIONES');
            $template->appendInCell('OBSERVACIONES', [implode(' ', $observations)]);
        }

        return $template->toBinary();
    }

    private function ordenTallerDocx(WorkshopWorkOrder $order): string
    {
        $order->loadMissing(['vehicle', 'responsibleMechanic', 'supervisor', 'issueLog']);
        $template = DocxTemplate::fromFile(self::TEMPLATE_DIR.'PST-01-F-003-orden-revision-mecanica.docx');

        $tipo = $order->maintenance_type === 'correctivo' ? 'CORRECTIVO' : 'PREVENTIVO';
        $template->setRelative($tipo, 1, 'X');

        $template->setRight('FECHA:', optional($order->entry_date)?->format('d/m/Y') ?: 'Sin registro');
        $template->setRight('MECÁNICO:', $this->personName($order->responsibleMechanic) ?: 'Sin registro');
        $template->setRight('VEHÍCULO:', trim(($order->vehicle?->brand.' '.$order->vehicle?->model) ?: '') ?: 'Sin registro');
        $template->setRight('PLACA:', $order->vehicle?->plate ?: 'Sin registro');

        $detail = trim((string) ($order->work_details ?: 'Sin detalle'));
        if ($order->issueLog) {
            $detail .= "\nNovedad asociada: ".$order->issueLog->description;
        }
        $template->setBelow('DETALLE', $detail, 0, 1);


        return $template->toBinary();
    }

    private const PROVISION_ROWS = [
        ['ACEITE', '/aceite(?!.*filtro)/i'],
        ['FILTRO DE ACEITE', '/filtro.*aceite/i'],
        ['FILTRO DE AIRE', '/filtro.*aire/i'],
        ['FILTRO DE COMBUSTIBLE', '/filtro.*combust/i'],
    ];

    private function provisionDocx(WorkshopWorkOrder $order): string
    {
        $order->loadMissing(['vehicle', 'responsibleMechanic', 'supplyProvisions.supply']);
        $template = DocxTemplate::fromFile(self::TEMPLATE_DIR.'PST-02-F-004-provision-lubricantes.docx');

        $template->setInline('Fecha', $this->dateOf($order->exit_date ?? $order->entry_date, 'd/m/Y') ?? 'Sin registro');
        $template->setInline('N.º de oficio', $order->id);
        $template->setRight('MARCA', $order->vehicle?->brand ?: 'Sin registro');
        $template->setRight('MODELO', $order->vehicle?->model ?: 'Sin registro');
        $template->setRight('PLACA', $order->vehicle?->plate ?: 'Sin registro');
        $template->setRight('KILOMETRAJE', $order->vehicle?->current_mileage ?? 'Sin registro');

        $lines = [];
        foreach ($order->supplyProvisions as $row) {
            $name = (string) ($row->supply?->supply_name ?? $row->supply_id);
            $quantity = trim($row->quantity_used.' '.($row->supply?->measurement_unit ?? ''));
            $line = $name.': '.$quantity;
            foreach (self::PROVISION_ROWS as [$label, $pattern]) {
                if (preg_match($pattern, $name)) {
                    $template->markInside($label);
                    break;
                }
            }
            $lines[] = $line;
        }
        $observations = array_merge(
            ['Cantidades: '.(implode('; ', $lines) ?: 'sin insumos descontados').'.'],
            $order->work_details ? ['Trabajo: '.$order->work_details.'.'] : [],
        );
        $template->removeEmptyParagraphs('OBSERVACIONES');
        $template->appendInCell('OBSERVACIONES', [implode(' ', $observations)]);


        return $template->toBinary();
    }

    private function libroDocx(IssueLog $issue): string
    {
        $issue->loadMissing(['vehicle', 'reportingDriver']);
        $template = DocxTemplate::fromFile(self::TEMPLATE_DIR.'LIBRO-DE-NOVEDADES.docx');
        $vehicle = $issue->vehicle;

        $template->setRight('FECHA DE AVERÍA', $this->dateOf($issue->breakdown_date, 'd/m/Y'));
        $template->setRight('MARCA', $vehicle?->brand);
        $template->setRight('MODELO', $vehicle?->model);
        $template->setRight('PLACA', $vehicle?->plate);
        $template->setRight('KILOMETRAJE', $vehicle?->current_mileage);
        $template->appendInCell('NOVEDADES', [(string) $issue->description]);


        return $template->toBinary();
    }

    /**
     * Informe mensual PAM-04-F-007: una página por cada 15 viajes, sobre la
     * plantilla original, con el conductor y el período en la cabecera.
     *
     * @param  array{from?: string, to?: string}  $filters
     */
    public function informeMensual(array $filters = []): string
    {
        // Sin límite: un período con más viajes debe salir completo, no truncado en silencio.
        $sheets = $this->informeQuery($filters)->orderByDesc('id')->get();

        $template = SpreadsheetTemplate::fromFile(self::TEMPLATE_DIR.'PAM-04-F-007-informe-mensual.xlsx');
        $drivers = $sheets->map(fn ($s) => $this->personName($s->driver?->user))->filter()->unique()->values();
        $dates = $sheets->map(fn ($s) => $s->request?->departure_date)->filter();
        $from = $filters['from'] ?? $dates->min()?->format('Y-m-d');
        $to = $filters['to'] ?? $dates->max()?->format('Y-m-d');

        $pages = $sheets->chunk(15);
        if ($pages->isEmpty()) {
            $pages = collect([collect()]);
        }
        foreach ($pages as $number => $chunk) {
            $ws = $template->newPage('Informe '.($number + 1));
            // Cada página del informe debe imprimirse en una sola hoja A4 horizontal.
            $ws->getPageSetup()->setFitToPage(true)->setFitToWidth(1)->setFitToHeight(1);
            $ws->setCellValue('A6', $drivers->count() === 1 ? 'NOMBRE DEL CONDUCTOR: '.$drivers->first() : 'NOMBRE DEL CONDUCTOR: varios');
            $ws->setCellValue('K6', $this->periodText($from, $to));
            $ws->setCellValue('A25', 'Manta, '.now()->format('d').' de '.$this->monthName((int) now()->format('n')).' de '.now()->format('Y'));

            $row = 10;
            foreach ($chunk as $sheet) {
                $request = $sheet->request;
                $ws->setCellValue("A{$row}", $sheet->vehicle?->plate);
                $ws->setCellValue("C{$row}", $this->dateOf($request?->departure_date, 'd/m/Y'));
                $ws->setCellValue("D{$row}", $this->hhmm($request?->departure_time));
                $ws->setCellValue("E{$row}", $this->hhmm($request?->return_time));
                $ws->setCellValue("F{$row}", $sheet->initial_mileage);
                $ws->setCellValue("G{$row}", $sheet->final_mileage);
                if ($sheet->initial_mileage !== null && $sheet->final_mileage !== null) {
                    $ws->setCellValue("H{$row}", $sheet->final_mileage - $sheet->initial_mileage);
                }
                $ws->setCellValue("I{$row}", $request?->destination ? $request->destination.' · '.$request->travel_reason : $request?->travel_reason);
                $ws->setCellValue("J{$row}", $request?->requester?->faculty_institution);
                $ws->setCellValue("K{$row}", implode(' / ', array_map($this->personName(...), $request ? $this->approvers($request) : [])));
                $ws->setCellValue("M{$row}", $sheet->fuelOrders->sum('actual_dispatched_gallons') ?: $sheet->fuelOrders->sum('authorized_gallons') ?: null);
                $row++;
            }

            // Los textos de ejemplo de la plantilla no se muestran como datos reales.
            $ws->setCellValue('A31', $drivers->count() === 1 ? $drivers->first() : '');
            $ws->setCellValue('D31', '');
        }

        return $template->toBinary();
    }

    /**
     * Control de cambio de aceite: una hoja por vehículo, como en el formato original.
     */
    private function controlAceite(): string
    {
        $vehicles = Vehicle::query()->orderBy('plate')->get();
        $template = SpreadsheetTemplate::fromFile(self::TEMPLATE_DIR.'CTRL-ACEITE-control-cambio-aceite.xlsx');

        if ($vehicles->isEmpty()) {
            $template->newPage('Sin vehículos');
        }
        foreach ($vehicles as $vehicle) {
            $ws = $template->newPage((string) $vehicle->plate);
            $status = $vehicle->isOilChangeOverdue() ? 'VENCIDO' : 'OK';
            $ws->setCellValue('A6', trim($vehicle->brand.' '.$vehicle->model.' · '.$vehicle->plate).' · Estado: '.$status);
            $ws->setCellValue('E8', $vehicle->current_mileage);
            $ws->setCellValue('F8', $vehicle->next_oil_change_mileage);
        }

        return $template->toBinary();
    }

    /**
     * @param  array{from?: string, to?: string}  $filters
     */
    private function informeQuery(array $filters): \Illuminate\Database\Eloquent\Builder
    {
        $query = RouteSheet::with(['request.secretariaApprover', 'request.managementApprover', 'request.requester', 'vehicle', 'driver.user', 'fuelOrders']);
        if (! empty($filters['from'])) {
            $query->whereHas('request', fn ($q) => $q->whereDate('departure_date', '>=', $filters['from']));
        }
        if (! empty($filters['to'])) {
            $query->whereHas('request', fn ($q) => $q->whereDate('departure_date', '<=', $filters['to']));
        }

        return $query;
    }

    private function periodText(?string $from, ?string $to): string
    {
        $fmt = fn (?string $d) => $d ? Carbon::parse($d)->format('d/m/Y') : '—';

        return $fmt($from).' al '.$fmt($to);
    }

    private function monthName(int $month): string
    {
        return ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'][$month - 1];
    }

    private function requestOrFail(?int $id): MobilizationRequest
    {
        if (! $id) {
            throw ValidationException::withMessages(['request_id' => ['La solicitud es requerida.']]);
        }

        return MobilizationRequest::findOrFail($id);
    }

    private function workOrderOrFail(?int $id): WorkshopWorkOrder
    {
        if (! $id) {
            throw ValidationException::withMessages(['work_order_id' => ['La orden de taller es requerida.']]);
        }

        return WorkshopWorkOrder::findOrFail($id);
    }

    private function issueOrFail(?int $id): IssueLog
    {
        if (! $id) {
            throw ValidationException::withMessages(['issue_log_id' => ['La novedad es requerida.']]);
        }

        return IssueLog::findOrFail($id);
    }
}
