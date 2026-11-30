<?php

namespace App\Console\Commands;

use App\Services\CxcService;
use Illuminate\Console\Command;

class LimpiarCxcsServiciosInactivos extends Command
{
    protected $signature = 'cxc:limpiar-servicios-inactivos
        {--execute : Aplicar los cambios; sin esta opción solo muestra una vista previa}';

    protected $description = 'Limpia de las CXC los servicios inactivos sin documentos ni pagos registrados.';

    public function handle(CxcService $cxcService): int
    {
        try {
            $execute = (bool) $this->option('execute');
            $summary = $cxcService->limpiarCxcsServiciosInactivos($execute);
        } catch (\Throwable $exception) {
            report($exception);
            $this->error('No se pudieron limpiar las CXC de servicios inactivos: ' . $exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Servicios inactivos encontrados: ' . $summary['inactive_services']);
        $this->info('CXC revisadas: ' . $summary['reviewed']);
        $this->info('CXC protegidas por documento o actividad de pago: ' . $summary['protected']);
        $this->info('CXC ambiguas no procesadas: ' . $summary['ambiguous']);
        if ($summary['ambiguous_ids'] !== []) {
            $this->line('IDs CXC ambiguas: ' . implode(', ', $summary['ambiguous_ids']));
        }

        if ($execute) {
            $this->info('CXC eliminadas: ' . $summary['deleted']);
            $this->info('CXC actualizadas para conservar servicios activos: ' . $summary['updated']);
        } else {
            $this->warn('Modo de revisión: no se modificó ningún registro. Use --execute para confirmar.');
            $this->info('CXC que se eliminarían: ' . $summary['would_delete']);
            $this->info('CXC que se actualizarían: ' . $summary['would_update']);
        }

        return self::SUCCESS;
    }
}
