<?php

use App\Support\DemoEnvironment;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    $port = config('reverb.public_port');

    return response()->view('portal', ['port' => $port, 'demo' => DemoEnvironment::enabled()])
        ->header('Cache-Control', 'private, no-store')
        ->header('Referrer-Policy', 'no-referrer')
        ->header('Content-Security-Policy', "default-src 'self'; connect-src 'self' ws://localhost:$port ws://127.0.0.1:$port; frame-ancestors 'none'; base-uri 'none'; object-src 'none'; form-action 'none'");
});
