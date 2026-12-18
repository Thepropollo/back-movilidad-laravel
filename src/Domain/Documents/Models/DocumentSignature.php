<?php

namespace Domain\Documents\Models;

use Domain\Auth\Models\User;
use Domain\Documents\Support\DigitalSignatureService;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'document_id',
    'user_id',
    'slot',
    'slot_label',
    'document_hash',
    'signed_payload',
    'crypto_signature',
    'key_fingerprint',
    'signature_image_path',
    'ip_address',
    'signed_at',
])]
class DocumentSignature extends Model
{
    protected $table = 'document_signatures';

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'signed_at' => 'datetime',
        ];
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(GeneratedDocument::class, 'document_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Firma criptográfica válida y payload firmado coherente con esta fila. */
    public function isValid(DigitalSignatureService $service): bool
    {
        if (! $this->signed_payload || ! $this->crypto_signature) {
            return false;
        }

        if (! $service->verify($this->signed_payload, $this->crypto_signature)) {
            return false;
        }

        $claims = json_decode($this->signed_payload, true);

        return is_array($claims)
            && ($claims['document_id'] ?? null) === $this->document_id
            && ($claims['slot'] ?? null) === $this->slot
            && ($claims['user_id'] ?? null) === $this->user_id
            && hash_equals((string) $this->document_hash, (string) ($claims['document_hash'] ?? ''));
    }
}
