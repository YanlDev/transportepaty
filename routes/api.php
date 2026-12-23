<?php

use App\Http\Controllers\Api\ConductoresController;
use App\Http\Controllers\Api\UnidadesController;
use App\Http\Middleware\AutenticarMonitorFlota;
use Illuminate\Support\Facades\Route;

/*
| API de solo lectura para el Monitor de Flota (otra aplicación).
| Entra con `Authorization: Bearer <MONITOR_FLOTA_TOKEN>`.
*/
Route::prefix('v1')
    ->middleware([AutenticarMonitorFlota::class, 'throttle:120,1'])
    ->name('api.')
    ->group(function () {
        Route::get('unidades/{placa}', [UnidadesController::class, 'show'])->name('unidades.show');
        Route::get('vueltas-abiertas', [UnidadesController::class, 'vueltasAbiertas'])->name('vueltas-abiertas');
        Route::get('vehiculos', [UnidadesController::class, 'vehiculos'])->name('vehiculos');
        Route::get('conductores', [ConductoresController::class, 'index'])->name('conductores');
    });
