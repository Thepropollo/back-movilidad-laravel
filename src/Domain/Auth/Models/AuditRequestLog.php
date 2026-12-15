<?php

namespace Domain\Auth\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'user_name',
    'user_email',
    'method',
    'path',
    'status_code',
    'ip_address',
    'user_agent',
    'payload',
    'duration_ms',
])]
class AuditRequestLog extends Model
{
    protected $table = 'audit_request_logs';

    const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Filtros de la pantalla de auditoría; los valores ya vienen validados. */
    public function scopeFilter(Builder $query, array $filters): Builder
    {
        return $query
            ->when($filters['method'] ?? null, fn (Builder $q, $m) => $q->where('method', $m))
            ->when($filters['user'] ?? null, function (Builder $q, $user) {
                $q->where(function (Builder $inner) use ($user) {
                    $inner->where('user_name', 'like', "%{$user}%")
                        ->orWhere('user_email', 'like', "%{$user}%");
                    if (ctype_digit((string) $user)) {
                        $inner->orWhere('user_id', (int) $user);
                    }
                });
            })
            ->when($filters['path'] ?? null, fn (Builder $q, $path) => $q->where('path', 'like', "%{$path}%"))
            ->when($filters['status'] ?? null, function (Builder $q, $status) {
                if (preg_match('/^([245])xx$/', $status, $m)) {
                    $q->whereBetween('status_code', [(int) $m[1] * 100, (int) $m[1] * 100 + 99]);
                } else {
                    $q->where('status_code', (int) $status);
                }
            })
            ->when($filters['from'] ?? null, fn (Builder $q, $from) => $q->whereDate('created_at', '>=', $from))
            ->when($filters['to'] ?? null, fn (Builder $q, $to) => $q->whereDate('created_at', '<=', $to));
    }
}
