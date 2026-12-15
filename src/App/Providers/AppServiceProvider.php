<?php

namespace App\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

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
    }
}
