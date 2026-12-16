<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\LoginController;
use Illuminate\Support\Facades\Route;

Route::post('login', LoginController::class)->name('api.login');

Route::middleware('auth:sanctum')->prefix('accounts/{account}')->whereNumber('account')->group(function () {
    Route::get('/', [AccountController::class, 'show'])->can('view', 'account');
    Route::get('positions', [AccountController::class, 'positions'])->can('view', 'account');
    Route::get('summary', [AccountController::class, 'summary'])->can('view', 'account')->name('api.summary');
});
