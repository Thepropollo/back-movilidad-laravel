<?php

namespace Domain\Solicitudes\Actions;

use Domain\Auth\Models\User;
use Domain\Solicitudes\DataTransferObjects\MobilizationRequestData;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Solicitudes\Support\CommunicationNumber;
use Domain\Solicitudes\Support\RequestWorkflow;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateMobilizationRequestAction
{
    public function execute(MobilizationRequestData $data): MobilizationRequest
    {
        return DB::transaction(function () use ($data) {
            // Serializa los envíos del mismo docente para que un doble clic no cree dos solicitudes.
            User::query()->whereKey($data->requester_id)->lockForUpdate()->first();

            $duplicate = MobilizationRequest::query()
                ->where('requester_id', $data->requester_id)
                ->where('destination', $data->destination)
                ->whereDate('departure_date', $data->departure_date)
                ->where('departure_time', $data->departure_time)
                ->whereDate('return_date', $data->return_date)
                ->whereNotIn('status', ['rechazada', 'cancelada'])
                ->exists();
            if ($duplicate) {
                throw ValidationException::withMessages([
                    'destination' => ['Ya registró una solicitud con el mismo destino y horario.'],
                ]);
            }

            // The transaction also holds CommunicationNumber::next's lock until the insert.
            return $this->create($data);
        });
    }

    private function create(MobilizationRequestData $data): MobilizationRequest
    {
        $request = MobilizationRequest::create([
            'requester_id' => $data->requester_id,
            'mobilization_type' => $data->mobilization_type,
            'origin' => $data->origin,
            'destination' => $data->destination,
            'destination_address' => $data->destination_address,
            'destination_latitude' => $data->destination_latitude,
            'destination_longitude' => $data->destination_longitude,
            'travel_reason' => $data->travel_reason,
            'departure_date' => $data->departure_date,
            'departure_time' => $data->departure_time,
            'return_date' => $data->return_date,
            'return_time' => $data->return_time,
            'estimated_days' => $data->estimated_days,
            'projected_cost' => $data->projected_cost,
            'status' => $data->status,
            'confirmation_deadline' => now()->addDays(2),
            'occupant_count' => $data->occupant_count,
            'communication_number' => filled($data->communication_number)
                ? $data->communication_number
                : CommunicationNumber::next(now()->year),
            'activity_type' => $data->activity_type,
            'academic_program' => $data->academic_program,
            'public_servants_count' => $data->public_servants_count,
        ]);

        RequestWorkflow::record(
            $request,
            $request->status,
            'SOLICITUD_CREADA',
            $data->requester_id,
            'Solicitud registrada por el docente.',
            null
        );

        return $request;
    }
}
