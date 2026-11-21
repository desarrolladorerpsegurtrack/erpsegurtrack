<?php

namespace Tests\Feature;

use App\Services\CuentasPorCobrarService;
use App\Services\CxcService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CxcActiveTabResponseTest extends TestCase
{
    use RefreshDatabase;

    public function test_ajax_cotizaciones_response_contains_only_the_active_tab(): void
    {
        $this->createSchema();
        $this->withViewErrors([]);
        DB::table('cotizacion')->insert([
            'nroCotizacion' => 'Q-1',
            'batch_id' => 'B-1',
            'cliente_idcliente' => 'CLI-1',
            'moneda_idmoneda' => 1,
            'formaPago_idformaPago' => 1,
            'vigenciaOferta_idvigenciaOferta' => 1,
            'total' => 100,
            'estado' => '2',
            'fechaHoraEmision' => '2026-11-01 10:00:00',
        ]);
        $paginationCountQueries = 0;
        $serviceTableQueries = 0;
        DB::listen(function (QueryExecuted $query) use (&$paginationCountQueries, &$serviceTableQueries): void {
            $sql = strtolower($query->sql);
            if (str_contains($sql, 'count(*) as aggregate') && str_contains($sql, 'cotizacion')) {
                $paginationCountQueries++;
            }
            if (str_contains($sql, 'serviciocliente')) {
                $serviceTableQueries++;
            }
        });

        $response = $this->withoutMiddleware()->get(
            route('modules.cuentasporcobrar', ['tab' => 'cotizaciones']),
            ['X-Requested-With' => 'XMLHttpRequest']
        );

        $response->assertOk()
            ->assertSee('id="quote-stats"', false)
            ->assertSee('id="quote-results"', false)
            ->assertSee('Q-1')
            ->assertDontSee('id="service-stats"', false)
            ->assertDontSee('id="service-results"', false)
            ->assertDontSee('loadCxcResults', false);
        $this->assertSame(0, $paginationCountQueries);
        $this->assertSame(0, $serviceTableQueries);
    }

    public function test_ajax_services_response_contains_only_the_active_tab(): void
    {
        $this->createSchema();
        $this->withViewErrors([]);

        $this->mock(CuentasPorCobrarService::class, function ($mock): void {
            $mock->shouldReceive('prepareServicesIndex')
                ->once()
                ->with(\Mockery::any(), \Mockery::any())
                ->andReturn([
                    'serviciosPorVencer' => collect(),
                    'serviciosPorVencerGrouped' => [],
                ]);
        });
        $inactiveTabQueries = 0;
        DB::listen(static function (QueryExecuted $query) use (&$inactiveTabQueries): void {
            $sql = strtolower($query->sql);
            foreach (['cotizacion', 'vigenciaoferta', 'formapago', 'entidadbancaria', 'moneda'] as $table) {
                if (str_contains($sql, $table)) {
                    $inactiveTabQueries++;
                    break;
                }
            }
        });

        $response = $this->withoutMiddleware()->get(
            route('modules.cuentasporcobrar', ['tab' => 'servicios']),
            ['X-Requested-With' => 'XMLHttpRequest']
        );

        $response->assertOk()
            ->assertSee('id="service-stats"', false)
            ->assertSee('id="service-results"', false)
            ->assertDontSee('id="quote-stats"', false)
            ->assertDontSee('id="quote-results"', false)
            ->assertDontSee('loadCxcResults', false);
        $this->assertSame(0, $inactiveTabQueries);
    }

    public function test_quote_order_uses_the_latest_matching_receivable_without_a_per_quote_subquery(): void
    {
        $this->createSchema();
        $this->withViewErrors([]);
        DB::table('cotizacion')->insert([
            [
                'nroCotizacion' => 'Q-1',
                'batch_id' => 'B-1',
                'cliente_idcliente' => 'CLI-1',
                'moneda_idmoneda' => 1,
                'total' => 100,
                'estado' => '2',
                'fechaHoraEmision' => '2026-11-01 10:00:00',
            ],
            [
                'nroCotizacion' => 'Q-2',
                'batch_id' => 'B-2',
                'cliente_idcliente' => 'CLI-2',
                'moneda_idmoneda' => 1,
                'total' => 200,
                'estado' => '2',
                'fechaHoraEmision' => '2026-11-02 10:00:00',
            ],
        ]);
        DB::table('cuentasporcobrar')->insert([
            [
                'descripcion' => 'Legacy Q-1',
                'estado' => 'Pendiente Pago parcial',
                'cliente_idcliente' => 'CLI-1',
                'moneda_idmoneda' => 1,
                'montoActual' => 100,
                'montoOriginal' => 100,
            ],
            [
                'descripcion' => 'COTIZACION:Q-2',
                'estado' => 'Pendiente a Detracción',
                'cliente_idcliente' => 'CLI-2',
                'moneda_idmoneda' => 1,
                'montoActual' => 200,
                'montoOriginal' => 200,
            ],
            [
                'descripcion' => 'COTIZACION:Q-2',
                'estado' => 'NUEVO',
                'cliente_idcliente' => 'CLI-2',
                'moneda_idmoneda' => 1,
                'montoActual' => 200,
                'montoOriginal' => 200,
            ],
        ]);

        $response = $this->withoutMiddleware()->get(
            route('modules.cuentasporcobrar', ['tab' => 'cotizaciones']),
            ['X-Requested-With' => 'XMLHttpRequest']
        );

        $response->assertOk();
        $this->assertLessThan(
            strpos($response->getContent(), 'Q-2'),
            strpos($response->getContent(), 'Q-1')
        );
    }

    public function test_regular_page_keeps_both_tabs_available(): void
    {
        $this->createSchema();
        $this->withViewErrors([]);

        $this->withoutMiddleware()
            ->get(route('modules.cuentasporcobrar'))
            ->assertOk()
            ->assertSee('id="tab-cotizaciones"', false)
            ->assertSee('id="tab-servicios"', false)
            ->assertSee('aria-label="Cargando cotizaciones"', false)
            ->assertSee('aria-label="Cargando servicios"', false);
    }

    public function test_approved_quotation_receivables_are_synced_in_bulk_and_reuse_legacy_rows(): void
    {
        $this->createSchema();
        DB::table('cotizacion')->insert([
            [
                'nroCotizacion' => 'Q-1',
                'cliente_idcliente' => 'CLI-1',
                'moneda_idmoneda' => 1,
                'total' => 100,
                'estado' => '1',
                'fechaHoraEmision' => '2026-11-01 10:00:00',
            ],
            [
                'nroCotizacion' => 'Q-2',
                'cliente_idcliente' => 'CLI-1',
                'moneda_idmoneda' => 1,
                'total' => 200,
                'estado' => '1',
                'fechaHoraEmision' => '2026-11-02 10:00:00',
            ],
        ]);
        DB::table('cuentasporcobrar')->insert([
            'descripcion' => 'Factura anterior Q-1',
            'estado' => 'NUEVO',
            'cliente_idcliente' => 'CLI-1',
            'moneda_idmoneda' => 1,
            'montoActual' => 100,
            'montoOriginal' => 100,
        ]);
        $queries = 0;
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            if (str_contains(strtolower($query->sql), 'cuentasporcobrar')) {
                $queries++;
            }
        });

        app(CxcService::class)->ensureQuotationReceivables(['Q-1', 'Q-2']);
        $queriesAfterSync = $queries;

        $this->assertSame(
            ['COTIZACION:Q-1', 'COTIZACION:Q-2'],
            DB::table('cuentasporcobrar')
                ->whereIn('descripcion', ['COTIZACION:Q-1', 'COTIZACION:Q-2'])
                ->orderBy('descripcion')
                ->pluck('descripcion')
                ->all()
        );
        $this->assertLessThanOrEqual(6, $queriesAfterSync);
    }

    private function createSchema(): void
    {
        Schema::create('entidadbancaria', function (Blueprint $table): void {
            $table->increments('identidadBancaria');
            $table->string('razonSocial')->nullable();
            $table->string('descripcion')->nullable();
        });
        Schema::create('vigenciaoferta', function (Blueprint $table): void {
            $table->increments('idvigenciaOferta');
            $table->string('detalle')->nullable();
        });
        Schema::create('formapago', function (Blueprint $table): void {
            $table->increments('idformaPago');
            $table->string('detalle')->nullable();
            $table->integer('tiempo')->nullable();
        });
        Schema::create('moneda', function (Blueprint $table): void {
            $table->increments('idmoneda');
            $table->string('detalle')->nullable();
            $table->string('simbolo')->nullable();
        });
        Schema::create('cliente', function (Blueprint $table): void {
            $table->string('idcliente')->primary();
            $table->string('razonSocial')->nullable();
            $table->string('nombreComercial')->nullable();
            $table->string('flag_integrador')->nullable();
            $table->string('detraccion')->nullable();
        });
        Schema::create('cotizacion', function (Blueprint $table): void {
            $table->string('nroCotizacion')->primary();
            $table->string('batch_id')->nullable();
            $table->string('cliente_idcliente')->nullable();
            $table->integer('moneda_idmoneda')->nullable();
            $table->integer('formaPago_idformaPago')->nullable();
            $table->integer('vigenciaOferta_idvigenciaOferta')->nullable();
            $table->decimal('total', 15, 2)->nullable();
            $table->string('estado')->nullable();
            $table->dateTime('fechaHoraEmision')->nullable();
            $table->string('archivoPago')->nullable();
        });
        Schema::create('cuentasporcobrar', function (Blueprint $table): void {
            $table->increments('idcuentasPorCobrar');
            $table->string('descripcion')->nullable();
            $table->string('estado')->nullable();
            $table->string('cliente_idcliente')->nullable();
            $table->integer('moneda_idmoneda')->nullable();
            $table->integer('tipoCobro_idtipoCobros')->nullable();
            $table->integer('canCuotas')->nullable();
            $table->decimal('montoActual', 15, 2)->nullable();
            $table->decimal('montoOriginal', 15, 2)->nullable();
            $table->dateTime('fechaRegistro')->nullable();
            $table->dateTime('fechaCancelacion')->nullable();
            $table->string('docReferencia')->nullable();
        });
        Schema::create('detallecxc', function (Blueprint $table): void {
            $table->increments('iddetalleCXC');
            $table->integer('cuentasPorCobrar_idcuentasPorCobrar')->nullable();
            $table->integer('bancos_idbancos')->nullable();
            $table->integer('moneda_idmoneda')->nullable();
            $table->integer('nCuota')->nullable();
            $table->integer('formaPago_idformaPago')->nullable();
            $table->string('descripcion')->nullable();
            $table->string('estado')->nullable();
            $table->dateTime('fechaPago')->nullable();
            $table->dateTime('fechaPagoProgramada')->nullable();
        });
        Schema::create('bancos', function (Blueprint $table): void {
            $table->increments('idbancos');
            $table->decimal('monto', 15, 2)->nullable();
            $table->string('tipoMov')->nullable();
            $table->string('informacion')->nullable();
        });
        Schema::create('detallecotizacion', function (Blueprint $table): void {
            $table->increments('iddetalleCotizacion');
            $table->string('cotizacion_nroCotizacion')->nullable();
            $table->integer('almacen_idalmacen')->nullable();
        });
        Schema::create('almacen', function (Blueprint $table): void {
            $table->increments('idalmacen');
            $table->integer('tipoElemento_idtipoElemento')->nullable();
        });
        Schema::create('tipoelemento', function (Blueprint $table): void {
            $table->increments('idtipoElemento');
            $table->string('nombre')->nullable();
        });
    }
}
