<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/docs', function () {
    abort_if(app()->environment('production'), 404);

    return redirect('/scalar');
});

Route::get('/openapi.json', function () {
    abort_if(app()->environment('production'), 404);

    return response(file_get_contents(storage_path('api-docs/openapi.json')), 200, [
        'Content-Type' => 'application/json',
    ]);
});

Route::get('/openapi.yaml', function () {
    abort_if(app()->environment('production'), 404);

    return response(file_get_contents(base_path('openapi.yaml')), 200, [
        'Content-Type' => 'application/x-yaml',
    ]);
});
