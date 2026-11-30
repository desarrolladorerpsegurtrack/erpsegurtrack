<?php

use App\Http\Controllers\CuentasPorCobrarController;
use App\Http\Controllers\BulkDestroyController;
use Illuminate\Support\Facades\Route;

Route::middleware('erp.module:cuentasporcobrar')->group(function () {
    Route::get('/modulos/cuentas-por-cobrar', [CuentasPorCobrarController::class, 'index'])->name('modules.cuentasporcobrar');
    Route::get('/modulos/cuentas-por-cobrar/tipo-cambio-activo', [CuentasPorCobrarController::class, 'activeTipoCambio'])
        ->name('modules.cuentasporcobrar.tipo-cambio-activo');
    Route::get('/modulos/cuentas-por-cobrar/export/{format}', [CuentasPorCobrarController::class, 'export'])
        ->middleware('erp.action:cuentasporcobrar,exportar')
        ->name('modules.cuentasporcobrar.export')->where('format', 'pdf|xlsx');
    Route::post('/modulos/cuentas-por-cobrar/export/{format}', [CuentasPorCobrarController::class, 'export'])
        ->middleware('erp.action:cuentasporcobrar,exportar')
        ->name('modules.cuentasporcobrar.export.post')->where('format', 'pdf|xlsx');
    Route::get('/modulos/cuentas-por-cobrar/servicios/export/{format}', [CuentasPorCobrarController::class, 'exportServices'])
        ->middleware('erp.action:cuentasporcobrar,exportar')
        ->name('modules.cuentasporcobrar.services.export')->where('format', 'xlsx');
    Route::get('/modulos/cuentas-por-cobrar/cotizaciones/export/{format}', [CuentasPorCobrarController::class, 'exportQuotations'])
        ->middleware('erp.action:cuentasporcobrar,exportar')
        ->name('modules.cuentasporcobrar.quotations.export')->where('format', 'pdf|xlsx');
    Route::post('/modulos/cuentas-por-cobrar/cotizaciones/export/{format}', [CuentasPorCobrarController::class, 'exportQuotations'])
        ->middleware('erp.action:cuentasporcobrar,exportar')
        ->name('modules.cuentasporcobrar.quotations.export.post')->where('format', 'pdf|xlsx');
    Route::get('/modulos/cuentas-por-cobrar/crear', [CuentasPorCobrarController::class, 'create'])
        ->middleware('erp.action:cuentasporcobrar,crear')
        ->name('modules.cuentasporcobrar.create');
    Route::post('/modulos/cuentas-por-cobrar', [CuentasPorCobrarController::class, 'store'])
        ->middleware('erp.action:cuentasporcobrar,crear')
        ->name('modules.cuentasporcobrar.store');
    Route::post('/modulos/cuentas-por-cobrar/cobrar-servicios', [CuentasPorCobrarController::class, 'cobrarServicios'])
        ->middleware('erp.action:cuentasporcobrar,crear')
        ->name('modules.cuentasporcobrar.cobrar-servicios');
    Route::get('/modulos/cuentas-por-cobrar/cliente/{id}/notas-credito', [CuentasPorCobrarController::class, 'getNotasCreditoCliente'])
        ->name('modules.cuentasporcobrar.cliente.notas-credito');
    Route::patch('/modulos/cuentas-por-cobrar/servicio/{id}/precio', [CuentasPorCobrarController::class, 'updateServicePrice'])
        ->middleware('erp.action:cuentasporcobrar,editar')
        ->name('modules.cuentasporcobrar.servicios.precio');
    Route::post('/modulos/cuentas-por-cobrar/{id}/facturar', [CuentasPorCobrarController::class, 'registrarFactura'])
        ->middleware('erp.action:cuentasporcobrar,crear')
        ->name('modules.cuentasporcobrar.facturar');
    Route::post('/modulos/cuentas-por-cobrar/{id}/revertir-pago', [CuentasPorCobrarController::class, 'revertirPago'])
        ->middleware('erp.action:cuentasporcobrar,editar')
        ->name('modules.cuentasporcobrar.revertir-pago');
    Route::patch('/modulos/cuentas-por-cobrar/{id}/detalle', [CuentasPorCobrarController::class, 'updatePaymentDetails'])
        ->middleware('erp.action:cuentasporcobrar,editar')
        ->name('modules.cuentasporcobrar.detalle.update');
    Route::post('/modulos/cuentas-por-cobrar/dar-de-baja-servicios', [CuentasPorCobrarController::class, 'darDeBajaServicios'])
        ->middleware('erp.action:cuentasporcobrar,dar_de_baja')
        ->name('modules.cuentasporcobrar.dar-de-baja-servicios');
    Route::get('/modulos/cuentas-por-cobrar/{id}/detalle', [CuentasPorCobrarController::class, 'getPaymentDetails'])->name('modules.cuentasporcobrar.detalle');
    Route::get('/modulos/cuentas-por-cobrar/cliente/{id}/deudas', [CuentasPorCobrarController::class, 'getDeudasCliente'])->name('modules.cuentasporcobrar.cliente.deudas');
    Route::get('/modulos/cuentas-por-cobrar/{id}/editar', [CuentasPorCobrarController::class, 'edit'])
        ->middleware('erp.action:cuentasporcobrar,editar')
        ->name('modules.cuentasporcobrar.edit');
    Route::post('/modulos/cuentas-por-cobrar/cotizacion/{id}/aprobar', [CuentasPorCobrarController::class, 'approveQuotation'])
        ->middleware('erp.action:cuentasporcobrar,aprobar')
        ->name('modules.cuentasporcobrar.quotations.approve');
    Route::post('/modulos/cuentas-por-cobrar/cotizaciones/anular', [CuentasPorCobrarController::class, 'anularCotizaciones'])
        ->middleware('erp.action:ventas.cotizaciones,anular')
        ->name('modules.cuentasporcobrar.quotations.anular');
    Route::get('/modulos/cuentas-por-cobrar/{id}/lock-status', [CuentasPorCobrarController::class, 'lockStatus'])->name('modules.cuentasporcobrar.lock-status');
    Route::post('/modulos/cuentas-por-cobrar/{id}/lock', [CuentasPorCobrarController::class, 'acquireLock'])
        ->middleware('erp.action:cuentasporcobrar,editar')
        ->name('modules.cuentasporcobrar.lock');
    Route::post('/modulos/cuentas-por-cobrar/{id}/unlock', [CuentasPorCobrarController::class, 'releaseLock'])
        ->middleware('erp.action:cuentasporcobrar,editar')
        ->name('modules.cuentasporcobrar.unlock');
    Route::put('/modulos/cuentas-por-cobrar/{id}', [CuentasPorCobrarController::class, 'update'])
        ->middleware('erp.action:cuentasporcobrar,editar')
        ->name('modules.cuentasporcobrar.update');
    Route::delete('/modulos/cuentas-por-cobrar/bulk-destroy', [BulkDestroyController::class, 'destroy'])
        ->middleware('erp.action:cuentasporcobrar,eliminar')
        ->name('modules.cuentasporcobrar.bulk-destroy');
    Route::delete('/modulos/cuentas-por-cobrar/{id}', [CuentasPorCobrarController::class, 'destroy'])
        ->middleware('erp.action:cuentasporcobrar,eliminar')
        ->name('modules.cuentasporcobrar.destroy');
});
