<?php

use App\Http\Middleware\AuditMutations;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\EnsureUserHasPermission;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // API guests must receive JSON, even when the client requests HTML.
        $middleware->redirectGuestsTo(
            fn (Request $request) => $request->is('api/*') ? null : url('/'),
        );
        $middleware->append(SecurityHeaders::class);
        // Behind the host's proxy (Render) trust it for the visitor's IP (login throttling) and
        // https. Unset locally, so a client can't fake its IP there.
        // Render sits behind Cloudflare, so its edge (and Render's private hops) must be trusted
        // too; otherwise ip() is a rotating Cloudflare address and every limiter is keyed on it.
        if ($proxies = env('TRUSTED_PROXIES')) {
            $middleware->trustProxies(at: [
                ...array_map(fn ($ip) => trim($ip) === '*' ? 'REMOTE_ADDR' : trim($ip), explode(',', $proxies)),
                // shortcut: Cloudflare's list from cloudflare.com/ips (2026-12-20); refresh if it changes.
                '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
                '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
                '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
                '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
                '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
                '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
                '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10',
            ]);
        }
        $middleware->appendToGroup('api', AuditMutations::class);
        $middleware->alias([
            'active' => EnsureUserIsActive::class,
            'role' => EnsureUserHasRole::class,
            'permission' => EnsureUserHasPermission::class,
            'password.changed' => EnsurePasswordChanged::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );

        // Framework messages are English and 404s name internal model classes; users get Spanish.
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'El recurso solicitado no existe.'], 404);
            }
        });
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'Sesión no válida o vencida.'], 401);
            }
        });
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if ($request->is('api/*')) {
                return response()->json(['message' => 'Demasiados intentos. Espere un momento e intente de nuevo.'], 429, $e->getHeaders());
            }
        });

        // Las acciones lanzan ValidationException con mensaje genérico: en API se expone el primer error como message.
        $exceptions->render(function (ValidationException $e, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            $generic = 'The given data was invalid.';
            $message = $e->getMessage() === $generic ? (collect($e->errors())->flatten()->first() ?? $generic) : $e->getMessage();

            return response()->json(['message' => $message, 'errors' => $e->errors()], $e->status);
        });

        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*') || config('app.debug')) {
                return null;
            }

            if ($e instanceof ValidationException
                || $e instanceof AuthenticationException
                || $e instanceof AuthorizationException
                || $e instanceof HttpExceptionInterface) {
                return null;
            }

            report($e);

            return response()->json([
                'status' => 'error',
                'message' => 'Error interno del servidor.',
            ], 500);
        });
    })->create();

$app->useAppPath(dirname(__DIR__).'/src/App');

return $app;
