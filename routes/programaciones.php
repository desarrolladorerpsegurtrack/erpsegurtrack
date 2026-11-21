<?php

use App\Http\Controllers\BulkDestroyController;
use App\Http\Controllers\OperacionesController;
use App\Http\Controllers\ProgramacionesController;
use Illuminate\Support\Facades\Route;

Route::middleware('erp.module:programaciones.operaciones')->group(function () {
    Route::get('/modulos/programaciones/operaciones', [OperacionesController::class, 'index'])->name('modules.programaciones.operaciones.index');
    Route::get('/modulos/programaciones/operaciones/crear', [OperacionesController::class, 'create'])->name('modules.programaciones.operaciones.create');
    Route::post('/modulos/programaciones/operaciones', [OperacionesController::class, 'store'])->name('modules.programaciones.operaciones.store');
    Route::get('/modulos/programaciones/operaciones/{id}/editar', [OperacionesController::class, 'edit'])->name('modules.programaciones.operaciones.edit');
    Route::get('/modulos/programaciones/operaciones/{id}/lock-status', [OperacionesController::class, 'lockStatus'])->name('modules.programaciones.operaciones.lock-status');
    Route::post('/modulos/programaciones/operaciones/{id}/lock', [OperacionesController::class, 'acquireLock'])->name('modules.programaciones.operaciones.lock');
    Route::post('/modulos/programaciones/operaciones/{id}/unlock', [OperacionesController::class, 'releaseLock'])->name('modules.programaciones.operaciones.unlock');
    Route::put('/modulos/programaciones/operaciones/{id}', [OperacionesController::class, 'update'])->name('modules.programaciones.operaciones.update');
    Route::delete('/modulos/programaciones/operaciones/bulk-destroy', [BulkDestroyController::class, 'destroy'])->name('modules.programaciones.operaciones.bulk-destroy');
    Route::delete('/modulos/programaciones/operaciones/{id}', [OperacionesController::class, 'destroy'])->name('modules.programaciones.operaciones.destroy');
});

Route::middleware('erp.module:programaciones.calendario')->group(function () {
    Route::get('/modulos/programaciones/calendario', [ProgramacionesController::class, 'calendario'])->name('modules.programaciones.calendario.index');
});
