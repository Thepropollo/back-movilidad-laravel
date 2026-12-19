<?php

namespace Domain\Documents\Models;

use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Auth\Models\User;
use Domain\Workshop\Models\IssueLog;
use Domain\Workshop\Models\WorkshopWorkOrder;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'document_type',
    'source',
    'request_id',
    'work_order_id',
    'issue_log_id',
    'file_path',
    'original_filename',
    'mime_type',
    'file_hash',
    'generated_by',
])]
class GeneratedDocument extends Model
{
    protected $table = 'generated_documents';

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    /** @var array<string, array{code: string, label: string}> */
    public const CATALOG = [
        'orden_movilizacion' => ['code' => 'PST-01-F-003', 'label' => 'Orden de movilización'],
        'hoja_ruta' => ['code' => 'PST-01-F-006', 'label' => 'Hoja de ruta'],
        'acta_entrega' => ['code' => 'PST-01-F-004.1', 'label' => 'Acta de entrega-recepción'],
        'orden_taller' => ['code' => 'PST-01-F-003-OT', 'label' => 'Orden de revisión mecánica'],
        'libro_novedades' => ['code' => 'LIBRO-NOVEDADES', 'label' => 'Libro de novedades'],
        'provision_lubricantes' => ['code' => 'PROVISION-LUBRICANTES', 'label' => 'Provisión de lubricantes y filtros'],
        'informe_mensual' => ['code' => 'PAM-04-F-007', 'label' => 'Informe mensual de viajes'],
        'control_aceite' => ['code' => 'CTRL-ACEITE', 'label' => 'Control de cambio de aceite'],
    ];

    public function request(): BelongsTo
    {
        return $this->belongsTo(MobilizationRequest::class, 'request_id');
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkshopWorkOrder::class, 'work_order_id');
    }

    public function issueLog(): BelongsTo
    {
        return $this->belongsTo(IssueLog::class, 'issue_log_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    public function label(): string
    {
        return self::CATALOG[$this->document_type]['label'] ?? $this->document_type;
    }

    public function code(): string
    {
        return self::CATALOG[$this->document_type]['code'] ?? $this->document_type;
    }
}
