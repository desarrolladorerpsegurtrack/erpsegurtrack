<?php

namespace Tests\Feature;

use App\Http\Controllers\CuentasPorCobrarController;
use App\Services\CuentasPorCobrarService;
use App\Services\CxcService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CxcActiveTabResponseTest extends TestCase
{
    use RefreshDatabase;

    public function test_ajax_cotizaciones_response_contains_only_the_active_tab(): void
    {
        $this->createSchema();
        $this->withViewErrors([]);
        DB::table('cotizacion')->insert([
            [
                'nroCotizacion' => 'Q-GENERATED',
                'batch_id' => 'B-GENERATED',
                'cliente_idcliente' => 'CLI-1',
                'moneda_idmoneda' => 1,
                'formaPago_idformaPago' => 1,
                'vigenciaOferta_idvigenciaOferta' => 1,
                'total' => 50,
                'estado' => '0',
                'fechaHoraEmision' => '2026-10-31 10:00:00',
            ],
            [
                'nroCotizacion' => 'Q-1',
                'batch_id' => 'B-1',
                'cliente_idcliente' => 'CLI-1',
                'moneda_idmoneda' => 1,
                'formaPago_idformaPago' => 1,
                'vigenciaOferta_idvigenciaOferta' => 1,
                'total' => 100,
                'estado' => '2',
                'fechaHoraEmision' => '2026-11-01 10:00:00',
            ],
            [
                'nroCotizacion' => 'Q-EXECUTED',
                'batch_id' => 'B-EXECUTED',
                'cliente_idcliente' => 'CLI-1',
                'moneda_idmoneda' => 1,
                'formaPago_idformaPago' => 1,
                'vigenciaOferta_idvigenciaOferta' => 1,
                'total' => 200,
                'estado' => '3',
                'fechaHoraEmision' => '2026-11-02 10:00:00',
            ],
            [
                'nroCotizacion' => 'Q-FINALIZED',
                'batch_id' => 'B-FINALIZED',
                'cliente_idcliente' => 'CLI-1',
                'moneda_idmoneda' => 1,
                'formaPago_idformaPago' => 1,
                'vigenciaOferta_idvigenciaOferta' => 1,
                'total' => 300,
                'estado' => '4',
                'fechaHoraEmision' => '2026-11-03 10:00:00',
            ],
            [
                'nroCotizacion' => 'Q-VOID',
                'batch_id' => 'B-VOID',
                'cliente_idcliente' => 'CLI-1',
                'moneda_idmoneda' => 1,
                'formaPago_idformaPago' => 1,
                'vigenciaOferta_idvigenciaOferta' => 1,
                'total' => 400,
                'estado' => '5',
                'fechaHoraEmision' => '2026-11-04 10:00:00',
            ],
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
            ->assertSee('Q-EXECUTED')
            ->assertSee('Q-FINALIZED')
            ->assertDontSee('Q-GENERATED')
            ->assertDontSee('Q-VOID')
            ->assertDontSee('id="service-stats"', false)
            ->assertDontSee('id="service-results"', false)
            ->assertDontSee('loadCxcResults', false);
        $this->assertSame(0, $paginationCountQueries);
        $this->assertSame(0, $serviceTableQueries);
    }

    public function test_zero_value_quotation_receipt_shows_invoice_date_amount_and_comment(): void
    {
        $this->createSchema();
        $this->withViewErrors([]);
        DB::table('cliente')->insert([
            'idcliente' => 'CLI-ZERO',
            'razonSocial' => 'Cliente demo',
        ]);
        DB::table('moneda')->insert([
            'idmoneda' => 1,
            'detalle' => 'Soles',
            'simbolo' => 'S/',
        ]);
        DB::table('cotizacion')->insert([
            'nroCotizacion' => 'Q-ZERO',
            'batch_id' => 'B-ZERO',
            'cliente_idcliente' => 'CLI-ZERO',
            'moneda_idmoneda' => 1,
            'formaPago_idformaPago' => 1,
            'total' => 0,
            'estado' => '2',
            'fechaHoraEmision' => '2026-12-01 10:00:00',
        ]);
        $cxcId = DB::table('cuentasporcobrar')->insertGetId([
            'descripcion' => 'COTIZACION:Q-ZERO',
            'estado' => 'CANCELADO',
            'cliente_idcliente' => 'CLI-ZERO',
            'moneda_idmoneda' => 1,
            'montoActual' => 0,
            'montoOriginal' => 0,
            'fechaRegistro' => '2026-12-01 10:00:00',
            'fechaCancelacion' => '2026-12-04 10:00:00',
            'docReferencia' => 'F00-841697',
        ]);
        $bankId = DB::table('bancos')->insertGetId([
            'monto' => 0,
            'tipoMov' => 'I',
            'informacion' => 'Pago Q-ZERO (Demo no se cobra)',
        ]);
        DB::table('detallecxc')->insert([
            'cuentasPorCobrar_idcuentasPorCobrar' => $cxcId,
            'bancos_idbancos' => $bankId,
            'moneda_idmoneda' => 1,
            'formaPago_idformaPago' => 1,
            'descripcion' => 'Registro de cotización sin importe: Demo no se cobra',
            'estado' => '1',
            'fechaPago' => '2026-12-04 10:00:00',
        ]);
        Schema::create('evidenciapago', function (Blueprint $table): void {
            $table->increments('idevidenciaPago');
            $table->integer('bancos_idbancos');
            $table->string('archivo');
        });

        $response = $this->withoutMiddleware()->get(
            route('modules.cuentasporcobrar', ['tab' => 'cotizaciones']),
            ['X-Requested-With' => 'XMLHttpRequest']
        );

        $response->assertOk()
            ->assertSee('data-invoice-number="F00-841697"', false)
            ->assertSee('data-payment-date="04/12/2026"', false)
            ->assertSee('data-payment-amount="S/ 0.00"', false)
            ->assertSee('data-payment-comment="Demo no se cobra"', false);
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

    public function test_pending_quotes_stay_before_approved_then_sort_by_date_and_status(): void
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
            [
                'nroCotizacion' => 'Q-3',
                'batch_id' => 'B-3',
                'cliente_idcliente' => 'CLI-3',
                'moneda_idmoneda' => 1,
                'total' => 300,
                'estado' => '2',
                'fechaHoraEmision' => '2026-11-03 10:00:00',
            ],
            [
                'nroCotizacion' => 'Q-4',
                'batch_id' => 'B-4',
                'cliente_idcliente' => 'CLI-4',
                'moneda_idmoneda' => 1,
                'total' => 400,
                'estado' => '2',
                'fechaHoraEmision' => '2026-11-04 10:00:00',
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
                'fechaRegistro' => '2026-11-04 10:00:00',
            ],
            [
                'descripcion' => 'COTIZACION:Q-2',
                'estado' => 'Pendiente a Detracción',
                'cliente_idcliente' => 'CLI-2',
                'moneda_idmoneda' => 1,
                'montoActual' => 200,
                'montoOriginal' => 200,
                'fechaRegistro' => '2026-11-03 08:00:00',
            ],
            [
                'descripcion' => 'COTIZACION:Q-2',
                'estado' => 'NUEVO',
                'cliente_idcliente' => 'CLI-2',
                'moneda_idmoneda' => 1,
                'montoActual' => 200,
                'montoOriginal' => 200,
                'fechaRegistro' => '2026-11-03 08:00:00',
            ],
            [
                'descripcion' => 'COTIZACION:Q-3',
                'estado' => 'Pendiente a Detracción',
                'cliente_idcliente' => 'CLI-3',
                'moneda_idmoneda' => 1,
                'montoActual' => 300,
                'montoOriginal' => 300,
                'fechaRegistro' => '2026-11-03 15:00:00',
            ],
            [
                'descripcion' => 'COTIZACION:Q-4',
                'estado' => 'CANCELADO',
                'cliente_idcliente' => 'CLI-4',
                'moneda_idmoneda' => 1,
                'montoActual' => 0,
                'montoOriginal' => 400,
                'fechaRegistro' => '2026-11-01 10:00:00',
            ],
        ]);

        $response = $this->withoutMiddleware()->get(
            route('modules.cuentasporcobrar', ['tab' => 'cotizaciones']),
            ['X-Requested-With' => 'XMLHttpRequest']
        );

        $response->assertOk();
        $this->assertLessThan(
            strpos($response->getContent(), 'Q-3'),
            strpos($response->getContent(), 'Q-1')
        );
        $this->assertLessThan(
            strpos($response->getContent(), 'Q-2'),
            strpos($response->getContent(), 'Q-3')
        );
        $this->assertLessThan(
            strpos($response->getContent(), 'Q-4'),
            strpos($response->getContent(), 'Q-2')
        );
        $response->assertSee('Fecha de pago');
        $response->assertDontSee('03/11/2026');
        $response->assertDontSee('04/11/2026');
    }

    public function test_quote_date_filter_uses_payment_date_not_receivable_creation_date(): void
    {
        $this->createSchema();
        $this->withViewErrors([]);
        DB::table('cotizacion')->insert([
            [
                'nroCotizacion' => 'Q-PAYMENT-DATE',
                'batch_id' => 'B-PAYMENT-DATE',
                'cliente_idcliente' => 'CLI-1',
                'moneda_idmoneda' => 1,
                'total' => 100,
                'estado' => '1',
                'fechaHoraEmision' => '2026-11-01 10:00:00',
            ],
            [
                'nroCotizacion' => 'Q-CXC-CREATION-DATE',
                'batch_id' => 'B-CXC-CREATION-DATE',
                'cliente_idcliente' => 'CLI-2',
                'moneda_idmoneda' => 1,
                'total' => 200,
                'estado' => '1',
                'fechaHoraEmision' => '2026-11-02 10:00:00',
            ],
        ]);
        $paymentCxcId = DB::table('cuentasporcobrar')->insertGetId([
            'descripcion' => 'COTIZACION:Q-PAYMENT-DATE',
            'estado' => 'CANCELADO',
            'fechaRegistro' => '2026-11-06 10:00:00',
            'fechaCancelacion' => null,
        ]);
        DB::table('cuentasporcobrar')->insert([
            'descripcion' => 'COTIZACION:Q-CXC-CREATION-DATE',
            'estado' => 'NUEVO',
            'fechaRegistro' => '2026-11-07 10:00:00',
        ]);
        DB::table('bancos')->insert([
            'idbancos' => 1,
            'monto' => 100,
            'tipoMov' => 'I',
            'informacion' => 'Pago cotización Q-PAYMENT-DATE',
        ]);
        DB::table('detallecxc')->insert([
            'cuentasPorCobrar_idcuentasPorCobrar' => $paymentCxcId,
            'bancos_idbancos' => 1,
            'moneda_idmoneda' => 1,
            'descripcion' => 'Pago de cotización',
            'estado' => '1',
            'fechaPago' => '2026-11-07 10:00:00',
        ]);
        Schema::create('evidenciapago', function (Blueprint $table): void {
            $table->increments('idevidenciaPago');
            $table->integer('bancos_idbancos');
            $table->string('archivo');
        });

        $response = $this->withoutMiddleware()->get(
            route('modules.cuentasporcobrar', [
                'tab' => 'cotizaciones',
                'quote_date' => '2026-11-07',
            ]),
            ['X-Requested-With' => 'XMLHttpRequest']
        );

        $response->assertOk()
            ->assertSee('Q-PAYMENT-DATE')
            ->assertSee('07/11/2026')
            ->assertDontSee('Q-CXC-CREATION-DATE');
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

    public function test_quote_reference_document_url_is_available_for_cxc(): void
    {
        $this->createSchema();
        $this->withViewErrors([]);
        Storage::fake('public');
        $referencePath = 'comprobante-cot/' . hash('sha256', 'B-REF') . '/referencia.pdf';
        $secondReferencePath = 'comprobante-cot/' . hash('sha256', 'B-REF') . '/z-referencia.png';
        Storage::disk('public')->put($referencePath, '%PDF-1.4 test document');
        Storage::disk('public')->put($secondReferencePath, 'test image');
        DB::table('cotizacion')->insert([
            'nroCotizacion' => 'Q-REF',
            'batch_id' => 'B-REF',
            'cliente_idcliente' => 'CLI-1',
            'moneda_idmoneda' => 1,
            'formaPago_idformaPago' => 1,
            'vigenciaOferta_idvigenciaOferta' => 1,
            'total' => 100,
            'estado' => '1',
            'fechaHoraEmision' => '2026-11-01 10:00:00',
        ]);

        $response = $this->withoutMiddleware()
            ->withSession(['erp_auth' => ['permissions' => ['cuentasporcobrar' => ['aprobar']]]])
            ->get(route('modules.cuentasporcobrar', ['tab' => 'cotizaciones']), [
                'X-Requested-With' => 'XMLHttpRequest',
            ]);

        $response->assertOk()
            ->assertSee('Q-REF')
            ->assertSee('data-cotizacion-reference-file-url="' . asset('storage/' . $referencePath) . '"', false)
            ->assertSee('data-cotizacion-reference-file-urls=', false)
            ->assertSee(str_replace('/', '\\/', asset('storage/' . $secondReferencePath)), false);
    }

    public function test_group_reference_document_is_kept_until_all_quotes_are_paid(): void
    {
        $this->createSchema();
        Storage::fake('public');
        $referencePath = 'comprobante-cot/' . hash('sha256', 'B-GROUP') . '/referencia.pdf';
        Storage::disk('public')->put($referencePath, '%PDF-1.4 test document');
        foreach ([
            ['nroCotizacion' => 'Q-GROUP-1', 'estado' => '2'],
            ['nroCotizacion' => 'Q-GROUP-2', 'estado' => '1'],
        ] as $quote) {
            DB::table('cotizacion')->insert([
                'nroCotizacion' => $quote['nroCotizacion'],
                'batch_id' => 'B-GROUP',
                'cliente_idcliente' => 'CLI-1',
                'moneda_idmoneda' => 1,
                'formaPago_idformaPago' => 1,
                'vigenciaOferta_idvigenciaOferta' => 1,
                'total' => 100,
                'estado' => $quote['estado'],
                'fechaHoraEmision' => '2026-11-01 10:00:00',
            ]);
        }

        $cleanup = new \ReflectionMethod(CuentasPorCobrarController::class, 'cleanupQuotationReferenceDocumentIfGroupPaid');
        $cleanup->setAccessible(true);
        $cleanup->invoke(app(CuentasPorCobrarController::class), 'Q-GROUP-1', 'B-GROUP');
        Storage::disk('public')->assertExists($referencePath);

        DB::table('cotizacion')->where('nroCotizacion', 'Q-GROUP-2')->update(['estado' => '2']);
        $cleanup->invoke(app(CuentasPorCobrarController::class), 'Q-GROUP-2', 'B-GROUP');
        Storage::disk('public')->assertMissing($referencePath);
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
