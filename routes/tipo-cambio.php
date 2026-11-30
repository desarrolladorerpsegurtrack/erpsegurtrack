<?php

use App\Http\Controllers\TipoCambioController;
use Illuminate\Support\Facades\Route;

Route::prefix('modules/tipo-cambio')
    ->name('modules.tipo-cambio.')
    ->controller(TipoCambioController::class)
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::post('/actualizar-hoy', 'syncToday')->name('sync-today');
        Route::patch('/{id}', 'update')->whereNumber('id')->name('update');
    });
