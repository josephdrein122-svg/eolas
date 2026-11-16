<?php

use App\Http\Controllers\IonadAccessCodeController;
use App\Http\Controllers\IonadCarQuoteController;
use App\Http\Controllers\IonadExtensionConnectController;
use App\Http\Controllers\IonadExtensionTokenController;
use App\Http\Middleware\AuthenticateIonadExtension;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('/integrations/ionad/connect/exchange', [IonadExtensionConnectController::class, 'exchange'])
    ->middleware(['web', 'auth', 'mfa', 'brand', 'permission:quotes.view', 'throttle:ionad-connect'])
    ->name('ionad.connect.exchange');
Route::options('/integrations/ionad/connect/exchange', fn (Request $request) => AuthenticateIonadExtension::withCors($request, response()->noContent()));
Route::post('/integrations/ionad/redeem', [IonadAccessCodeController::class, 'redeem'])
    ->middleware('throttle:ionad-redeem')
    ->name('ionad.redeem');
Route::options('/integrations/ionad/redeem', fn (Request $request) => AuthenticateIonadExtension::withCors($request, response()->noContent()));

Route::middleware(['ionad', 'throttle:ionad'])->group(function () {
    Route::get('/integrations/ionad/car-quotes/{quoteReference}', [IonadCarQuoteController::class, 'show'])
        ->where('quoteReference', '[A-Za-z0-9][A-Za-z0-9_-]{0,99}')
        ->name('ionad.car-quotes.show');
    Route::delete('/integrations/ionad/token', [IonadExtensionTokenController::class, 'revokeCurrent'])
        ->name('ionad.token.current');
    Route::options('/integrations/ionad/car-quotes/{quoteReference}', fn () => response()->noContent())
        ->where('quoteReference', '[A-Za-z0-9][A-Za-z0-9_-]{0,99}');
});
