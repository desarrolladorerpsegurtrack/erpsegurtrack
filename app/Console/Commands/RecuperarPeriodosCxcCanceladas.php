<?php

namespace App\Console\Commands;

use App\Services\CxcService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class RecuperarPeriodosCxcCanceladas extends Command
{
    protected $signature = 'cxc:recuperar-periodos-cancelados
        {--periodo= : Mes de vencimiento de la CxC origen (formato YYYY-MM)}
        {--execute : Crear los periodos faltantes}
        {--service-id= : Revisar solo el servicio indicado}';

    protected $description = 'Detecta o recupera periodos faltantes cuyo CxC de origen fue cancelado.';

    public function handle(CxcService $cxcService): int
    {
        $periodo = (string) $this->option('periodo');
        $fechaPeriodo = $this->parsePeriod($periodo);
        if ($fechaPeriodo === null) {
            $this->error('El parámetro --periodo es obligatorio y debe tener el formato YYYY-MM.');

            return self::FAILURE;
        }

        $serviceId = $this->option('service-id');
        if ($serviceId !== null && (!ctype_digit((string) $serviceId) || (int) $serviceId <= 0)) {
            $this->error('El parámetro --service-id debe ser un entero positivo.');

            return self::FAILURE;
        }

        try {
            $execute = (bool) $this->option('execute');
            $summary = $cxcService->recuperarPeriodosDesdeCxcCanceladas(
                $fechaPeriodo,
                $execute,
                $serviceId !== null ? (int) $serviceId : null
            );
        } catch (\Throwable $exception) {
            report($exception);
            $this->error('No se pudieron revisar los periodos cancelados: ' . $exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Servicios activos revisados: ' . $summary['reviewed']);
        $this->info('Servicios con CxC origen cancelada: ' . $summary['eligible']);
        $this->info('Periodos siguientes que ya existen: ' . $summary['existing']);
        $this->info('Servicios ambiguos no procesados: ' . $summary['ambiguous']);
        if ($execute) {
            $this->info('Candidatos omitidos porque cambiaron durante la ejecución: ' . $summary['skipped']);
        }

        foreach ($summary['candidates'] as $candidate) {
            $status = $candidate['status'] === 'exists'
                ? 'ya existe CxC #' . $candidate['existing_cxc_id']
                : match ($candidate['status']) {
                    'created' => 'creado CxC #' . $candidate['created_cxc_id'],
                    'skipped' => 'omitido; revisar elegibilidad actual',
                    default => ($execute ? 'pendiente de confirmación' : 'faltante'),
                };
            $this->line(
                'Servicio #' . $candidate['service_id']
                . ' | CxC origen #' . $candidate['source_cxc_id']
                    . ' | origen vence ' . $candidate['source_end']
                    . ' | servicio termina ' . $candidate['service_end']
                . ' | siguiente vencimiento ' . $candidate['next_end']
                . ' | ' . $status
            );
        }

        if ($execute) {
            $this->info('CxC recuperadas: ' . $summary['created']);
            $this->info(
                'IDs de CxC recuperadas: '
                . ($summary['created_cxc_ids'] === [] ? 'ninguno' : implode(', ', $summary['created_cxc_ids']))
            );
        } else {
            $this->warn('Modo de revisión: no se insertó ningún registro. Use --execute para confirmar.');
            $this->info('CxC que se crearían: ' . $summary['to_create']);
        }

        if ($summary['ambiguous_service_ids'] !== []) {
            $this->warn('Revisar manualmente los servicios ambiguos: ' . implode(', ', $summary['ambiguous_service_ids']));
        }

        return self::SUCCESS;
    }

    private function parsePeriod(string $period): ?Carbon
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $period) !== 1 || (int) substr($period, 0, 4) < 1) {
            return null;
        }

        try {
            $date = Carbon::createFromFormat('!Y-m', $period);
        } catch (\InvalidArgumentException) {
            return null;
        }

        return $date && $date->format('Y-m') === $period ? $date : null;
    }
}
