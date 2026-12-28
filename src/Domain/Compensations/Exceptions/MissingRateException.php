<?php

namespace Domain\Compensations\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class MissingRateException extends RuntimeException
{
    public function __construct(public readonly string $rateKey)
    {
        parent::__construct("Falta la tarifa '{$rateKey}' en el catálogo de tarifas; no se puede calcular la liquidación.");
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
