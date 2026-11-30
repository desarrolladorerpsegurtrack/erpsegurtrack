<?php

use App\Http\Controllers\OperacionesController;
use App\Http\Controllers\ProgramacionesController;
use Illuminate\Support\Facades\Route;

Route::middleware('erp.module:programaciones.operaciones')->group(function () {
    Route::get('/modulos/programaciones/operaciones', [OperacionesController::class, 'index'])->name('modules.programaciones.operaciones.index');
    Route::get('/modulos/programaciones/operaciones/atencion/{operationId}', [OperacionesController::class, 'attendanceData'])->name('modules.programaciones.operaciones.attendance.show');
    Route::get('/modulos/programaciones/operaciones/ubicaciones/buscar', [OperacionesController::class, 'searchLocation'])->name('modules.programaciones.operaciones.location.search');
    Route::get('/modulos/programaciones/operaciones/ubicaciones/reversa', [OperacionesController::class, 'reverseLocation'])->name('modules.programaciones.operaciones.location.reverse');
    Route::post('/modulos/programaciones/operaciones/atender', [OperacionesController::class, 'attend'])->name('modules.programaciones.operaciones.attend');
});

Route::middleware('erp.module:programaciones.calendario')->group(function () {
    Route::get('/modulos/programaciones/calendario', [ProgramacionesController::class, 'calendario'])->name('modules.programaciones.calendario.index');
});
