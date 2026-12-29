<?php

namespace App\Http\Middleware;

use Closure;
use Domain\Auth\Models\AuditRequestLog;
use Domain\Auth\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class AuditMutations
{
    private const SENSITIVE = ['password', 'token', 'secret', 'declaration', 'authorization', 'cookie', 'api_key', 'national_id'];

    private const MAX_PAYLOAD_BYTES = 10240;

    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array($request->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $next($request);
        }

        $started = hrtime(true);
        $response = $next($request);

        try {
            // Login llega sin usuario autenticado: el correo viene en el cuerpo. Solo se identifica si la petición tuvo éxito.
            $user = $request->user();
            $email = is_string($request->input('email')) ? $request->input('email') : null;
            $identified = $user ?? ($email !== null && $response->isSuccessful() ? User::where('email', $email)->first() : null);
            AuditRequestLog::create([
                'user_id' => $identified?->id,
                'user_name' => $identified
                    ? trim($identified->first_name.' '.$identified->last_name)
                    : ($email !== null && ! $user ? 'Intento fallido' : 'Anónimo'),
                'user_email' => $identified?->email ?? $email,
                'method' => $request->method(),
                'path' => $request->route()?->uri() ?? $request->path(),
                'status_code' => $response->getStatusCode(),
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255) ?: null,
                'payload' => $this->payload($request),
                'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
            ]);
        } catch (Throwable $e) {
            Log::error('No se pudo registrar la auditoría de la petición.', ['exception' => $e->getMessage()]);
        }

        return $response;
    }

    /** @return array<string, mixed> */
    private function payload(Request $request): array
    {
        $payload = self::sanitize($request->all());
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return strlen((string) $json) > self::MAX_PAYLOAD_BYTES ? ['truncated' => true] : $payload;
    }

    /** Redacta claves sensibles y reemplaza archivos por nombre y tamaño. */
    public static function sanitize(array $data): array
    {
        $clean = [];
        foreach ($data as $key => $value) {
            $lowerKey = strtolower((string) $key);
            $isSensitive = in_array($lowerKey, self::SENSITIVE, true)
                || str_contains($lowerKey, 'password')
                || str_contains($lowerKey, 'token')
                || str_contains($lowerKey, 'secret');
            if ($isSensitive) {
                $clean[$key] = '[REDACTED]';
            } elseif ($value instanceof UploadedFile) {
                $clean[$key] = ['name' => $value->getClientOriginalName(), 'size' => $value->getSize()];
            } elseif (is_array($value)) {
                $clean[$key] = self::sanitize($value);
            } else {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }
}
