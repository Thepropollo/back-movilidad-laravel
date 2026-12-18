<?php

namespace Domain\Documents\Actions;

use Domain\Auth\Models\User;
use Domain\Documents\Models\DocumentSignature;
use Domain\Documents\Models\GeneratedDocument;
use Domain\Solicitudes\Models\MobilizationRequest;
use Domain\Solicitudes\Support\CommunicationNumber;
use Domain\Documents\Support\DigitalSignatureService;
use Domain\Solicitudes\Support\RequestWorkflow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class SignInstitutionalDocumentAction
{
    public function __construct(
        protected GenerateInstitutionalDocumentAction $generateAction,
        protected DigitalSignatureService $digitalSignature
    ) {}

    public function execute(
        GeneratedDocument $document,
        User $actor,
        string $slot,
        ?string $ipAddress = null
    ): DocumentSignature {
        return DB::transaction(function () use ($document, $actor, $slot, $ipAddress) {
            $document = GeneratedDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();

            // La orden se firma después de asignar chofer y vehículo: sus datos van impresos en el documento.
            if ($document->document_type === 'orden_movilizacion') {
                $closedRequest = $document->request;
                if ($closedRequest && in_array($closedRequest->status, ['finalizada', 'rechazada'], true)) {
                    throw ValidationException::withMessages(['document' => ['La solicitud ya fue cerrada; la orden no puede firmarse.']]);
                }
                $routeSheet = $closedRequest?->routeSheet;
                if (! $routeSheet?->driver_id || ! $routeSheet?->vehicle_id) {
                    throw ValidationException::withMessages(['document' => ['Primero asigne chofer y vehículo a la solicitud; la orden se firma con esos datos.']]);
                }
                if (! $routeSheet->vehicle->registration_number) {
                    throw ValidationException::withMessages(['document' => ['La unidad asignada no tiene matrícula registrada; no se puede firmar la orden.']]);
                }
                if (blank($closedRequest->requester?->job_title)) {
                    throw ValidationException::withMessages(['document' => ['El solicitante no tiene cargo registrado; complete su cargo antes de firmar la orden.']]);
                }
                // Número de comunicación: se asigna con la numeración existente si la solicitud no lo tiene.
                CommunicationNumber::assignIfBlank($closedRequest);
            }

            $slots = GeneratedDocument::signatureSlots($document->document_type);
            if (! isset($slots[$slot])) {
                throw ValidationException::withMessages(['slot' => ['Este documento no tiene ese espacio de firma.']]);
            }

            if (! $actor->hasRole($slots[$slot]['roles'])) {
                throw ValidationException::withMessages(['slot' => ['Su rol no puede firmar como '.$slots[$slot]['label'].'.']]);
            }

            if ($document->signatures()->where('slot', $slot)->exists()) {
                throw ValidationException::withMessages(['slot' => ['Ese espacio ya está firmado.']]);
            }

            if ($document->signatures()->where('user_id', $actor->id)->exists()) {
                throw ValidationException::withMessages(['slot' => ['Ya firmó este documento con otro espacio. Cada espacio debe firmarlo una persona distinta.']]);
            }

            if ($document->source === 'generated') {
                $this->generateAction->rebuild($document);
                $document = $document->fresh();
            }

            $hash = $document->file_hash;
            if (! $hash && $document->file_path && Storage::disk()->exists($document->file_path)) {
                $hash = hash('sha256', Storage::disk()->get($document->file_path));
                $document->update(['file_hash' => $hash]);
            }

            if (! $hash) {
                throw ValidationException::withMessages(['document' => ['El documento no tiene archivo disponible para firmar.']]);
            }

            $signedAt = now();
            $crypto = $this->digitalSignature->sign([
                'document_id' => $document->id,
                'document_type' => $document->document_type,
                'request_id' => $document->request_id,
                'slot' => $slot,
                'user_id' => $actor->id,
                'national_id' => $actor->national_id,
                'document_hash' => $hash,
                'signed_at' => $signedAt->toIso8601String(),
            ]);

            $signature = DocumentSignature::create([
                'document_id' => $document->id,
                'user_id' => $actor->id,
                'slot' => $slot,
                'slot_label' => $slots[$slot]['label'],
                'document_hash' => $hash,
                'signed_payload' => $crypto['payload'],
                'crypto_signature' => $crypto['signature'],
                'key_fingerprint' => $crypto['fingerprint'],
                'ip_address' => $ipAddress,
                'signed_at' => $signedAt,
            ]);

            if ($document->request_id) {
                $request = MobilizationRequest::find($document->request_id);
                if ($request) {
                    RequestWorkflow::record(
                        $request,
                        $request->status,
                        'DOCUMENTO_FIRMADO',
                        $actor->id,
                        $document->label().' firmado digitalmente como '.$slots[$slot]['label'].'.'
                    );
                }
            }

            return $signature->fresh('user');
        });
    }
}
