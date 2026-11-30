<?php

namespace Tests\Feature;

use App\Services\CxcService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Mockery\MockInterface;
use Tests\TestCase;

class ReceivablesCommandsTest extends TestCase
{
    public function test_generar_periodos_command_keeps_its_current_month_default(): void
    {
        $this->mock(CxcService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('generarPeriodosAutomaticos')
                ->once()
                ->with(null, true, null)
                ->andReturn(2);
        });

        $this->artisan('cxc:generar-periodos')
            ->expectsOutput('Se generaron 2 periodos de cuentas por cobrar.')
            ->assertExitCode(Command::SUCCESS);
    }

    public function test_generar_periodos_command_accepts_a_historical_reference_month(): void
    {
        Carbon::setTestNow('2026-11-04 10:00:00');

        try {
            $this->mock(CxcService::class, function (MockInterface $mock): void {
                $mock->shouldReceive('generarPeriodosAutomaticos')
                    ->once()
                    ->withArgs(static function (?Carbon $period, bool $verificarVencidos, ?int $clienteId): bool {
                        return $period?->format('Y-m-d') === '2026-10-01'
                            && !$verificarVencidos
                            && $clienteId === null;
                    })
                    ->andReturn(12);
            });

            $this->artisan('cxc:generar-periodos', ['--periodo' => '2026-10'])
                ->expectsOutput('Periodo de referencia: octubre 2026. Se generará el periodo siguiente para los servicios elegibles.')
                ->expectsOutput('Esta ejecución manual no verificará vencimientos ni cambiará el estado de las CXC origen.')
                ->expectsOutput('Se generaron 12 periodos de cuentas por cobrar.')
                ->assertExitCode(Command::SUCCESS);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_generar_periodos_command_filters_by_client(): void
    {
        $this->mock(CxcService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('generarPeriodosAutomaticos')
                ->once()
                ->withArgs(static function (?Carbon $period, bool $verificarVencidos, ?int $clienteId): bool {
                    return $period?->format('Y-m-d') === '2026-09-01'
                        && !$verificarVencidos
                        && $clienteId === 20508027100;
                })
                ->andReturn(1);
        });

        $this->artisan('cxc:generar-periodos', [
            '--periodo' => '2026-09',
            '--cliente-id' => '20508027100',
        ])
            ->expectsOutput('Cliente filtrado: 20508027100')
            ->expectsOutput('Se generaron 1 periodos de cuentas por cobrar.')
            ->assertExitCode(Command::SUCCESS);
    }

    public function test_generar_periodos_command_rejects_an_invalid_client_id(): void
    {
        $this->mock(CxcService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('generarPeriodosAutomaticos');
        });

        $this->artisan('cxc:generar-periodos', ['--cliente-id' => '0'])
            ->expectsOutput('El parámetro --cliente-id debe ser un entero positivo.')
            ->assertExitCode(Command::FAILURE);
    }

    public function test_generar_periodos_command_rejects_an_invalid_reference_month(): void
    {
        $this->mock(CxcService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('generarPeriodosAutomaticos');
        });

        $this->artisan('cxc:generar-periodos', ['--periodo' => '2026-13'])
            ->expectsOutput('El parámetro --periodo debe tener el formato YYYY-MM y ser una fecha válida.')
            ->assertExitCode(Command::FAILURE);
    }

    public function test_cancelled_period_recovery_command_requires_a_valid_reference_month(): void
    {
        $this->mock(CxcService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('recuperarPeriodosDesdeCxcCanceladas');
        });

        $this->artisan('cxc:recuperar-periodos-cancelados')
            ->expectsOutput('El parámetro --periodo es obligatorio y debe tener el formato YYYY-MM.')
            ->assertExitCode(Command::FAILURE);
    }

    public function test_cancelled_period_recovery_command_previews_candidates_without_executing(): void
    {
        $this->mock(CxcService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('recuperarPeriodosDesdeCxcCanceladas')
                ->once()
                ->withArgs(static function (Carbon $period, bool $execute, ?int $serviceId): bool {
                    return $period->format('Y-m-d') === '2026-10-01'
                        && !$execute
                        && $serviceId === null;
                })
                ->andReturn([
                    'reviewed' => 2,
                    'eligible' => 1,
                    'existing' => 0,
                    'ambiguous' => 0,
                    'skipped' => 0,
                    'to_create' => 1,
                    'created' => 0,
                    'candidates' => [[
                        'service_id' => 41,
                        'source_cxc_id' => 500,
                        'source_end' => '2026-10-31',
                        'service_end' => '2026-10-31',
                        'next_end' => '2026-11-30',
                        'status' => 'missing',
                        'existing_cxc_id' => null,
                    ]],
                    'created_cxc_ids' => [],
                    'ambiguous_service_ids' => [],
                ]);
        });

        $this->artisan('cxc:recuperar-periodos-cancelados', ['--periodo' => '2026-10'])
            ->expectsOutput('Servicios activos revisados: 2')
            ->expectsOutput('Servicios con CxC origen cancelada: 1')
            ->expectsOutput('Periodos siguientes que ya existen: 0')
            ->expectsOutput('Servicios ambiguos no procesados: 0')
            ->expectsOutput('Servicio #41 | CxC origen #500 | origen vence 2026-10-31 | servicio termina 2026-10-31 | siguiente vencimiento 2026-11-30 | faltante')
            ->expectsOutput('Modo de revisión: no se insertó ningún registro. Use --execute para confirmar.')
            ->expectsOutput('CxC que se crearían: 1')
            ->assertExitCode(Command::SUCCESS);
    }

    public function test_cancelled_period_recovery_command_reports_created_cxc_ids(): void
    {
        $this->mock(CxcService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('recuperarPeriodosDesdeCxcCanceladas')
                ->once()
                ->withArgs(static function (Carbon $period, bool $execute, ?int $serviceId): bool {
                    return $period->format('Y-m-d') === '2026-10-01'
                        && $execute
                        && $serviceId === 41;
                })
                ->andReturn([
                    'reviewed' => 1,
                    'eligible' => 1,
                    'existing' => 0,
                    'ambiguous' => 0,
                    'skipped' => 0,
                    'to_create' => 1,
                    'created' => 1,
                    'candidates' => [[
                        'service_id' => 41,
                        'source_cxc_id' => 500,
                        'source_end' => '2026-10-31',
                        'service_end' => '2026-10-31',
                        'next_end' => '2026-11-30',
                        'status' => 'created',
                        'existing_cxc_id' => null,
                        'created_cxc_id' => 700,
                    ]],
                    'created_cxc_ids' => [700],
                    'ambiguous_service_ids' => [],
                ]);
        });

        $this->artisan('cxc:recuperar-periodos-cancelados', [
            '--periodo' => '2026-10',
            '--service-id' => '41',
            '--execute' => true,
        ])
            ->expectsOutput('Candidatos omitidos porque cambiaron durante la ejecución: 0')
            ->expectsOutput('Servicio #41 | CxC origen #500 | origen vence 2026-10-31 | servicio termina 2026-10-31 | siguiente vencimiento 2026-11-30 | creado CxC #700')
            ->expectsOutput('CxC recuperadas: 1')
            ->expectsOutput('IDs de CxC recuperadas: 700')
            ->assertExitCode(Command::SUCCESS);
    }

    public function test_verificar_vencidos_command_reports_the_updated_count(): void
    {
        $this->mock(CxcService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('verificarYActualizarVencidos')
                ->once()
                ->andReturn(3);
        });

        $this->artisan('cxc:verificar-vencidos')
            ->expectsOutput('Iniciando verificación de Cuentas por Cobrar vencidas...')
            ->expectsOutput("Verificación completada. Se actualizaron 3 cuentas a estado 'VENCIDO'.")
            ->assertExitCode(Command::SUCCESS);
    }

    public function test_verificar_vencidos_command_reports_service_errors(): void
    {
        $this->mock(CxcService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('verificarYActualizarVencidos')
                ->once()
                ->andThrow(new \RuntimeException('fallo de base de datos'));
        });

        $this->artisan('cxc:verificar-vencidos')
            ->expectsOutput('Ocurrió un error al verificar vencidos: fallo de base de datos')
            ->assertExitCode(Command::FAILURE);
    }

    public function test_registrar_faltantes_command_rejects_non_positive_service_ids(): void
    {
        $this->mock(CxcService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('registrarCxcsFaltantesServicios');
        });

        $this->artisan('cxc:registrar-faltantes-servicios', ['--service-id' => '0'])
            ->expectsOutput('El parámetro --service-id debe ser un entero positivo.')
            ->assertExitCode(Command::FAILURE);
    }

    public function test_registrar_faltantes_command_reports_preview_without_executing(): void
    {
        $this->mock(CxcService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('registrarCxcsFaltantesServicios')
                ->once()
                ->with(null, false, null)
                ->andReturn($this->summary());
        });

        $this->artisan('cxc:registrar-faltantes-servicios')
            ->expectsOutput('Servicios activos con fechas revisados: 2')
            ->expectsOutput('CxC ya existentes: 1')
            ->expectsOutput('CxC ambiguas no procesadas: 0')
            ->expectsOutput('Modo de revisión: no se insertó ningún registro. Use --execute para confirmar.')
            ->expectsOutput('CxC que se crearían: 1')
            ->expectsOutput('CxC existentes que se actualizarían: 0')
            ->expectsOutput('Servicios candidatos: 41')
            ->assertExitCode(Command::SUCCESS);
    }

    public function test_registrar_faltantes_command_filters_by_client(): void
    {
        $this->mock(CxcService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('registrarCxcsFaltantesServicios')
                ->once()
                ->with(null, false, 20508027100)
                ->andReturn($this->summary());
        });

        $this->artisan('cxc:registrar-faltantes-servicios', ['--cliente-id' => '20508027100'])
            ->expectsOutput('Servicios activos con fechas revisados: 2')
            ->expectsOutput('Cliente filtrado: 20508027100')
            ->assertExitCode(Command::SUCCESS);
    }

    public function test_registrar_faltantes_command_rejects_an_invalid_client_id(): void
    {
        $this->mock(CxcService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('registrarCxcsFaltantesServicios');
        });

        $this->artisan('cxc:registrar-faltantes-servicios', ['--cliente-id' => '-1'])
            ->expectsOutput('El parámetro --cliente-id debe ser un entero positivo.')
            ->assertExitCode(Command::FAILURE);
    }

    public function test_registrar_faltantes_command_executes_for_a_selected_service(): void
    {
        $summary = $this->summary();
        $summary['created'] = 1;

        $this->mock(CxcService::class, function (MockInterface $mock) use ($summary): void {
            $mock->shouldReceive('registrarCxcsFaltantesServicios')
                ->once()
                ->with(41, true, null)
                ->andReturn($summary);
        });

        $this->artisan('cxc:registrar-faltantes-servicios', [
            '--service-id' => '41',
            '--execute' => true,
        ])
            ->expectsOutput('CxC iniciales creadas: 1')
            ->expectsOutput('CxC existentes actualizadas: 0')
            ->assertExitCode(Command::SUCCESS);
    }

    public function test_registrar_faltantes_command_reports_service_errors(): void
    {
        $this->mock(CxcService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('registrarCxcsFaltantesServicios')
                ->once()
                ->andThrow(new \RuntimeException('servicio no disponible'));
        });

        $this->artisan('cxc:registrar-faltantes-servicios')
            ->expectsOutput('No se pudieron revisar los servicios: servicio no disponible')
            ->assertExitCode(Command::FAILURE);
    }

    public function test_limpiar_servicios_inactivos_command_defaults_to_preview(): void
    {
        $summary = [
            'inactive_services' => 3,
            'reviewed' => 2,
            'protected' => 1,
            'ambiguous' => 2,
            'ambiguous_ids' => [127, 128],
            'would_delete' => 1,
            'would_update' => 1,
            'deleted' => 0,
            'updated' => 0,
        ];
        $this->mock(CxcService::class, function (MockInterface $mock) use ($summary): void {
            $mock->shouldReceive('limpiarCxcsServiciosInactivos')
                ->once()
                ->with(false)
                ->andReturn($summary);
        });

        $this->artisan('cxc:limpiar-servicios-inactivos')
            ->expectsOutput('Servicios inactivos encontrados: 3')
            ->expectsOutput('CXC revisadas: 2')
            ->expectsOutput('CXC protegidas por documento o actividad de pago: 1')
            ->expectsOutput('CXC ambiguas no procesadas: 2')
            ->expectsOutput('IDs CXC ambiguas: 127, 128')
            ->expectsOutput('Modo de revisión: no se modificó ningún registro. Use --execute para confirmar.')
            ->expectsOutput('CXC que se eliminarían: 1')
            ->expectsOutput('CXC que se actualizarían: 1')
            ->assertExitCode(Command::SUCCESS);
    }

    public function test_limpiar_servicios_inactivos_command_executes_when_confirmed(): void
    {
        $summary = [
            'inactive_services' => 3,
            'reviewed' => 2,
            'protected' => 1,
            'ambiguous' => 0,
            'ambiguous_ids' => [],
            'would_delete' => 1,
            'would_update' => 1,
            'deleted' => 1,
            'updated' => 1,
        ];
        $this->mock(CxcService::class, function (MockInterface $mock) use ($summary): void {
            $mock->shouldReceive('limpiarCxcsServiciosInactivos')
                ->once()
                ->with(true)
                ->andReturn($summary);
        });

        $this->artisan('cxc:limpiar-servicios-inactivos', ['--execute' => true])
            ->expectsOutput('CXC eliminadas: 1')
            ->expectsOutput('CXC actualizadas para conservar servicios activos: 1')
            ->assertExitCode(Command::SUCCESS);
    }

    private function summary(): array
    {
        return [
            'eligible' => 2,
            'skipped_reason' => null,
            'existing' => 1,
            'ambiguous' => 0,
            'created' => 0,
            'updated' => 0,
            'to_create' => 1,
            'to_update' => 0,
            'service_ids' => [41],
            'ambiguous_service_ids' => [],
        ];
    }
}
