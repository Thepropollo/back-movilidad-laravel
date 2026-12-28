<?php

namespace Domain\Compensations\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class MissingArrivalException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('La hoja no tiene llegada registrada; no se puede liquidar.');
    }

    public function render(Request $request): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
