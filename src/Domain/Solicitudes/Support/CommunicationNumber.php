<?php

namespace Domain\Solicitudes\Support;

use Domain\Solicitudes\Models\MobilizationRequest;
use Illuminate\Support\Facades\DB;

final class CommunicationNumber
{
    /**
     * Siguiente número "COM-AAAA-NNNN" para el año dado. Debe llamarse dentro de DB::transaction.
     * El lock de asesor por año serializa la numeración aun sin filas previas; el índice único en BD es la red de seguridad.
     */
    public static function next(int $year): string
    {
        $prefix = "COM-{$year}-";
        DB::select('SELECT pg_advisory_xact_lock(?)', [900000 + $year]);
        $last = MobilizationRequest::query()
            ->where('communication_number', 'like', $prefix.'%')
            ->orderByDesc('communication_number')
            ->value('communication_number');

        $sequence = $last ? (int) substr((string) $last, strlen($prefix)) + 1 : 1;

        return $prefix.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }

    /** Asigna número a una solicitud sin él. Devuelve el número asignado o null si ya tenía. */
    public static function assignIfBlank(MobilizationRequest $request): ?string
    {
        if (filled($request->communication_number)) {
            return null;
        }

        return DB::transaction(function () use ($request) {
            $number = self::next(($request->created_at ?? now())->year);
            $request->forceFill(['communication_number' => $number])->save();

            return $number;
        });
    }
}
