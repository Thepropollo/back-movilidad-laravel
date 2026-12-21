<?php

namespace App\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // IDs no numéricos en la URL dan 404 en vez de un TypeError (500) en los controladores tipados.
        Route::pattern('id', '[0-9]+');
        Route::pattern('hoja_ruta_id', '[0-9]+');
        // bcrypt ignores everything after 72 bytes, so a longer password would not mean what it says.
        Password::defaults(fn () => Password::min(12)->max(72)->letters()->numbers());

        // Resource routes: a non-numeric id must 404, not reach Postgres as a bigint.
        Route::pattern('usuario', '[0-9]+');
        Route::pattern('vehiculo', '[0-9]+');
        Route::pattern('chofere', '[0-9]+');
        // Por email+IP para que un campus detrás de una misma IP no se bloquee;
        // el límite por IP solo frena ataques de muchos correos.
        RateLimiter::for('login', function (Request $request) {
            $email = Str::lower(trim((string) $request->input('email')));

            return [
                Limit::perMinute(10)->by($email.'|'.$request->ip()),
                Limit::perMinute(300)->by($request->ip()),
            ];
        });
    }
}
