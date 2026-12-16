<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\ChannelAuthController;
use App\Http\Controllers\LoginController;
use App\Http\Middleware\LimitApiRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('login', LoginController::class)->name('api.login');
Route::post('broadcasting/auth', ChannelAuthController::class)->middleware('auth:sanctum');
Route::post('logout', function (Request $request) {
    $request->user()->currentAccessToken()->delete();

    return response()->noContent();
})->middleware('auth:sanctum')->withoutMiddleware(LimitApiRequests::class);

Route::middleware('auth:sanctum')->prefix('accounts/{account}')->whereNumber('account')->group(function () {
    Route::get('/', [AccountController::class, 'show'])->can('view', 'account');
    Route::get('positions', [AccountController::class, 'positions'])->can('view', 'account');
    Route::get('summary', [AccountController::class, 'summary'])->can('view', 'account')->name('api.summary');
});
