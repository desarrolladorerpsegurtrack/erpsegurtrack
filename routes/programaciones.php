<?php

use App\Http\Controllers\OperacionesController;
use App\Http\Controllers\ProgramacionesController;
use Illuminate\Support\Facades\Route;

Route::middleware('erp.module:programaciones.operaciones')->group(function () {
    Route::get('/modulos/programaciones/operaciones', [OperacionesController::class, 'index'])->name('modules.programaciones.operaciones.index');
    Route::get('/modulos/programaciones/operaciones/atencion/{operationId}', [OperacionesController::class, 'attendanceData'])->name('modules.programaciones.operaciones.attendance.show');
    Route::get('/modulos/programaciones/operaciones/tecnicos/disponibilidad', [OperacionesController::class, 'technicianAvailability'])->name('modules.programaciones.operaciones.technicians.availability');
    Route::get('/modulos/programaciones/operaciones/ubicaciones/buscar', [OperacionesController::class, 'searchLocation'])->name('modules.programaciones.operaciones.location.search');
    Route::get('/modulos/programaciones/operaciones/ubicaciones/reversa', [OperacionesController::class, 'reverseLocation'])->name('modules.programaciones.operaciones.location.reverse');
    Route::post('/modulos/programaciones/operaciones/atender', [OperacionesController::class, 'attend'])->name('modules.programaciones.operaciones.attend');
    Route::post('/modulos/programaciones/operaciones/{operationId}/servicios/estado', [OperacionesController::class, 'updateServiceStatus'])->name('modules.programaciones.operaciones.service-status.update');
    Route::delete('/modulos/programaciones/operaciones/{operationId}/servicios', [OperacionesController::class, 'deleteService'])->name('modules.programaciones.operaciones.services.destroy');
    Route::post('/modulos/programaciones/operaciones/{operationId}/reabrir', [OperacionesController::class, 'reopenFinalized'])->name('modules.programaciones.operaciones.reopen.update');
});

Route::middleware('erp.module:programaciones.calendario')->group(function () {
    Route::get('/modulos/programaciones/calendario', [ProgramacionesController::class, 'calendario'])->name('modules.programaciones.calendario.index');
    Route::get('/modulos/programaciones/calendario/operaciones/{operationId}/asignaciones', [ProgramacionesController::class, 'detalleCalendario'])
        ->name('modules.programaciones.calendario.assignment-details');
});
