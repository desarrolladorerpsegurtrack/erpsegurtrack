<?php

namespace Tests\Feature;

use App\Http\Controllers\TicketsController;
use App\Services\TicketsService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TicketIndexSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        Schema::create('cotizacion', function (Blueprint $table): void {
            $table->string('nroCotizacion')->primary();
            $table->string('batch_id')->nullable();
            $table->string('estado');
            $table->string('cliente_idcliente')->nullable();
        });
        Schema::create('cliente', function (Blueprint $table): void {
            $table->string('idcliente')->primary();
            $table->string('razonSocial')->nullable();
            $table->string('nombreComercial')->nullable();
        });
        Schema::create('usuario', function (Blueprint $table): void {
            $table->string('usuario')->primary();
            $table->string('personal_dniPersonal')->nullable();
        });
        Schema::create('personal', function (Blueprint $table): void {
            $table->string('dniPersonal')->primary();
            $table->string('nombre')->nullable();
            $table->string('apellido')->nullable();
        });
        Schema::create('tipooperacion', function (Blueprint $table): void {
            $table->increments('idtipoOperacion');
            $table->string('nomenclatura')->nullable();
            $table->string('detalle')->nullable();
        });
        Schema::create('ticket', function (Blueprint $table): void {
            $table->increments('idticket');
            $table->string('pedidoReferencia')->nullable();
            $table->string('usuarioEmisor')->nullable();
            $table->string('usuarioReceptor')->nullable();
            $table->unsignedInteger('tipoOperacion_idtipoOperacion');
            $table->dateTime('fechaHoraRegistro')->nullable();
            $table->dateTime('fechaHoraCierre')->nullable();
            $table->text('detalle')->nullable();
            $table->string('estado');
        });
        Schema::create('historialflujo', function (Blueprint $table): void {
            $table->increments('idhistorialflujo');
            $table->unsignedInteger('ticket_idticket');
            $table->unsignedInteger('vista_idvista');
            $table->string('detalle')->nullable();
            $table->string('resultado')->nullable();
            $table->string('usuario_usuario')->nullable();
            $table->unsignedInteger('flujoregla_idflujoregla')->nullable();
            $table->dateTime('fechaejecucion')->nullable();
        });
        Schema::create('vista', function (Blueprint $table): void {
            $table->increments('idvista');
            $table->string('nombre');
            $table->string('detalle')->nullable();
        });
        Schema::create('flujo', function (Blueprint $table): void {
            $table->increments('idflujo');
            $table->unsignedInteger('tipoOperacion_idtipoOperacion');
        });
        Schema::create('flujoregla', function (Blueprint $table): void {
            $table->increments('idflujoregla');
            $table->unsignedInteger('flujo_idflujo');
            $table->unsignedInteger('vista_idvista');
            $table->unsignedInteger('orden')->default(1);
            $table->string('estado', 1)->default('1');
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('flujoregla');
        Schema::dropIfExists('flujo');
        Schema::dropIfExists('vista');
        Schema::dropIfExists('historialflujo');
        Schema::dropIfExists('ticket');
        Schema::dropIfExists('tipooperacion');
        Schema::dropIfExists('personal');
        Schema::dropIfExists('usuario');
        Schema::dropIfExists('cliente');
        Schema::dropIfExists('cotizacion');

        parent::tearDown();
    }

    public function test_search_matches_ticket_detail_client_id_and_current_stage(): void
    {
        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NP',
            'detalle' => 'Nuevo Pedido',
        ]);
        $ticketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'GRUPO-1',
            'tipoOperacion_idtipoOperacion' => $operationId,
            'detalle' => 'Revisión del módem',
            'estado' => 'En proceso',
        ]);
        DB::table('cotizacion')->insert([
            'nroCotizacion' => 'COT-101',
            'batch_id' => 'GRUPO-1',
            'estado' => 'Pendiente',
            'cliente_idcliente' => 'CLI-1',
        ]);
        DB::table('cliente')->insert([
            'idcliente' => 'CLI-1',
            'razonSocial' => 'Cliente de prueba',
            'nombreComercial' => 'Cliente de prueba',
        ]);
        $vistaId = DB::table('vista')->insertGetId([
            'nombre' => 'Despacho de mercadería',
            'detalle' => 'Preparación del envío',
        ]);
        DB::table('historialflujo')->insert([
            'ticket_idticket' => $ticketId,
            'vista_idvista' => $vistaId,
            'resultado' => 'completado',
        ]);

        $controller = app(TicketsController::class);
        $buildQuery = new \ReflectionMethod(TicketsController::class, 'buildTicketIndexQuery');
        $applyFilters = new \ReflectionMethod(TicketsController::class, 'applyTicketIndexFilters');
        $baseQuery = $buildQuery->invoke($controller, [
            'isAdmin' => true,
            'canSeeFlow' => true,
            'canAttendTickets' => true,
            'allowedVistaIds' => [],
        ]);

        foreach (['Despacho', 'módem', 'Cliente de prueba', 'CLI-1', 'COT-101'] as $term) {
            $query = clone $baseQuery;
            $query = $applyFilters->invoke($controller, Request::create('/', 'GET', ['q' => $term]), $query);

            $this->assertSame([$ticketId], $query->pluck('t.idticket')->all());
        }

        $individualTicketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'COT-101',
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'Pendiente',
        ]);
        $clientIdSearch = clone $baseQuery;
        $clientIdSearch = $applyFilters->invoke(
            $controller,
            Request::create('/', 'GET', ['q' => 'CLI-1']),
            $clientIdSearch
        );
        $this->assertEqualsCanonicalizing(
            [$ticketId, $individualTicketId],
            $clientIdSearch->pluck('t.idticket')->all()
        );

        $individualQuote = $buildQuery->invoke($controller, [
            'isAdmin' => true,
            'canSeeFlow' => true,
            'canAttendTickets' => true,
            'allowedVistaIds' => [],
        ])->where('t.idticket', $individualTicketId)
            ->first(['ticket_quote.doc_referencia', 'ticket_quote.cliente']);

        $this->assertSame('COT-101', $individualQuote->doc_referencia);
        $this->assertSame('Cliente de prueba', $individualQuote->cliente);
    }

    public function test_emitter_filter_only_includes_emitters_used_by_tickets(): void
    {
        DB::table('personal')->insert([
            ['dniPersonal' => '1', 'nombre' => 'Ana', 'apellido' => 'Personal'],
            ['dniPersonal' => '2', 'nombre' => 'Sin', 'apellido' => 'Ticket'],
        ]);
        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NP',
            'detalle' => 'Nuevo Pedido',
        ]);
        DB::table('ticket')->insert([
            [
                'tipoOperacion_idtipoOperacion' => $operationId,
                'usuarioEmisor' => 'Ana Personal',
                'estado' => 'Pendiente',
            ],
            [
                'tipoOperacion_idtipoOperacion' => $operationId,
                'usuarioEmisor' => 'Carlos Ticket',
                'estado' => 'Pendiente',
            ],
            [
                'tipoOperacion_idtipoOperacion' => $operationId,
                'usuarioEmisor' => 'Ana Personal',
                'estado' => 'Pendiente',
            ],
            [
                'tipoOperacion_idtipoOperacion' => $operationId,
                'usuarioEmisor' => '   ',
                'estado' => 'Pendiente',
            ],
        ]);

        $controller = app(TicketsController::class);
        $buildFilters = new \ReflectionMethod(TicketsController::class, 'buildTicketIndexFilters');
        $filters = $buildFilters->invoke($controller, collect(), [
            'isAdmin' => true,
            'allowedVistaIds' => [],
        ]);
        $emitterFilter = collect($filters)->firstWhere('name', 'emisor');

        $this->assertSame(
            ['Ana Personal', 'Carlos Ticket'],
            array_column($emitterFilter['options'], 'value')
        );
    }

    public function test_flow_status_reports_all_views_and_list_display_stages(): void
    {
        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'IND',
            'detalle' => 'Operación individual',
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
        ]);
        $firstViewId = DB::table('vista')->insertGetId(['nombre' => 'Vista 1']);
        $secondViewId = DB::table('vista')->insertGetId(['nombre' => 'Vista 2']);
        $thirdViewId = DB::table('vista')->insertGetId(['nombre' => 'Vista 3']);
        $firstRuleId = DB::table('flujoregla')->insertGetId([
            'flujo_idflujo' => $flowId,
            'vista_idvista' => $firstViewId,
            'orden' => 1,
        ]);
        $secondRuleId = DB::table('flujoregla')->insertGetId([
            'flujo_idflujo' => $flowId,
            'vista_idvista' => $secondViewId,
            'orden' => 2,
        ]);
        $thirdRuleId = DB::table('flujoregla')->insertGetId([
            'flujo_idflujo' => $flowId,
            'vista_idvista' => $thirdViewId,
            'orden' => 3,
        ]);
        $ticketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'COT-200',
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'En proceso',
        ]);
        DB::table('historialflujo')->insert([
            [
                'ticket_idticket' => $ticketId,
                'vista_idvista' => $firstViewId,
                'flujoregla_idflujoregla' => $firstRuleId,
                'resultado' => 'completado',
                'usuario_usuario' => 'usuario-vista-1',
            ],
            [
                'ticket_idticket' => $ticketId,
                'vista_idvista' => $secondViewId,
                'flujoregla_idflujoregla' => $secondRuleId,
                'resultado' => 'completado',
                'usuario_usuario' => 'ultimo-usuario',
            ],
            [
                'ticket_idticket' => $ticketId,
                'vista_idvista' => $thirdViewId,
                'flujoregla_idflujoregla' => $thirdRuleId,
                'resultado' => 'pendiente',
                'usuario_usuario' => null,
            ],
        ]);
        DB::table('usuario')->insert([
            ['usuario' => 'usuario-vista-1'],
            ['usuario' => 'ultimo-usuario'],
        ]);

        $request = Request::create('/modulos/tickets/' . $ticketId . '/flujo-estado', 'GET');
        $session = app('session')->driver();
        $session->put('erp_auth', ['roles' => ['admin']]);
        $request->setLaravelSession($session);

        $response = app(TicketsController::class)->flowStatus($request, $ticketId);
        $this->assertSame([
            [
                'orden' => 1,
                'nombre' => 'Vista 1',
                'resuelta' => true,
                'pendiente' => false,
                'estado' => 'Realizado',
                'usuario' => 'usuario-vista-1',
            ],
            [
                'orden' => 2,
                'nombre' => 'Vista 2',
                'resuelta' => true,
                'pendiente' => false,
                'estado' => 'Realizado',
                'usuario' => 'ultimo-usuario',
            ],
            [
                'orden' => 3,
                'nombre' => 'Vista 3',
                'resuelta' => false,
                'pendiente' => false,
                'estado' => 'No resuelto',
                'usuario' => null,
            ],
        ], $response->getData(true)['vistas']);

        $displayInfo = app(\App\Services\TicketsService::class)->resolveTicketListDisplayInfo((object) [
            'idticket' => $ticketId,
            'tipo_operacion_id' => $operationId,
            'usuarioReceptor' => null,
            'historial_usuario' => null,
            'historial_resultado' => 'pendiente',
        ]);
        $this->assertSame('Vista 3', $displayInfo['etapa_pendiente']);
        $this->assertSame('Vista 2', $displayInfo['etapa_realizada']);
        $this->assertSame('ultimo-usuario', $displayInfo['etapa_realizada_usuario']);
    }

    public function test_flow_status_marks_partially_completed_equipment_stages_unresolved_until_every_unit_is_saved(): void
    {
        Schema::table('ticket', function (Blueprint $table): void {
            $table->text('temp_data')->nullable();
        });
        Schema::create('tipoelemento', function (Blueprint $table): void {
            $table->increments('idtipoElemento');
            $table->string('nombre');
        });
        Schema::create('almacen', function (Blueprint $table): void {
            $table->increments('idalmacen');
            $table->unsignedInteger('tipoElemento_idtipoElemento');
        });
        Schema::create('detallecotizacion', function (Blueprint $table): void {
            $table->increments('iddetalleCotizacion');
            $table->string('cotizacion_nroCotizacion');
            $table->unsignedInteger('almacen_idalmacen');
            $table->unsignedInteger('cantidad');
        });

        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NP',
            'detalle' => 'Nuevo Pedido',
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
        ]);
        $viewIds = [];
        $ruleIds = [];
        foreach (['Vista 1', 'Vista 2', 'Vista 3'] as $index => $name) {
            $viewIds[] = DB::table('vista')->insertGetId(['nombre' => $name]);
            $ruleIds[] = DB::table('flujoregla')->insertGetId([
                'flujo_idflujo' => $flowId,
                'vista_idvista' => end($viewIds),
                'orden' => $index + 1,
            ]);
        }

        $ticketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'GROUP-PARTIAL',
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'En proceso',
            'temp_data' => json_encode([
                'persisted_units' => ['100:0' => '2026-12-04 12:00:00'],
            ]),
        ]);
        DB::table('cotizacion')->insert([
            'nroCotizacion' => 'COT-PARTIAL',
            'batch_id' => 'GROUP-PARTIAL',
            'estado' => 'Pendiente',
            'cliente_idcliente' => 'CLI-1',
        ]);
        $elementTypeId = DB::table('tipoelemento')->insertGetId(['nombre' => 'Equipo']);
        $warehouseId = DB::table('almacen')->insertGetId([
            'tipoElemento_idtipoElemento' => $elementTypeId,
        ]);
        DB::table('detallecotizacion')->insert([
            'cotizacion_nroCotizacion' => 'COT-PARTIAL',
            'almacen_idalmacen' => $warehouseId,
            'cantidad' => 2,
        ]);
        foreach ($ruleIds as $index => $ruleId) {
            DB::table('historialflujo')->insert([
                'ticket_idticket' => $ticketId,
                'vista_idvista' => $viewIds[$index],
                'flujoregla_idflujoregla' => $ruleId,
                'resultado' => 'completado',
                'usuario_usuario' => 'test-user',
            ]);
        }

        $request = Request::create('/modulos/tickets/' . $ticketId . '/flujo-estado', 'GET');
        $session = app('session')->driver();
        $session->put('erp_auth', ['roles' => ['admin']]);
        $request->setLaravelSession($session);

        $response = app(TicketsController::class)->flowStatus($request, $ticketId);
        $vistas = $response->getData(true)['vistas'];

        $this->assertSame('Realizado', $vistas[0]['estado']);
        $this->assertSame('Realizado', $vistas[1]['estado']);
        $this->assertFalse($vistas[2]['resuelta']);
        $this->assertTrue($vistas[2]['pendiente']);
        $this->assertSame('Pendiente', $vistas[2]['estado']);
        $this->assertSame(1, $vistas[2]['faltan']);
        $this->assertSame('test-user', $vistas[2]['usuario']);
    }

    public function test_saved_partial_row_completion_overrides_a_completed_history_record(): void
    {
        $rule = (object) ['idflujoregla' => 10, 'vista_idvista' => 3];
        $method = new \ReflectionMethod(TicketsController::class, 'applyRowCompletionProgress');
        $method->setAccessible(true);

        $progress = $method->invoke(
            app(TicketsController::class),
            [10 => 'completado'],
            collect([$rule]),
            [3 => ['saved' => true, 'total' => 3, 'completed' => 1, 'missing' => 2]]
        );

        $this->assertSame('parcial', $progress[10]);
    }

    public function test_saving_row_progress_persists_the_checked_rows_per_view(): void
    {
        Schema::table('ticket', function (Blueprint $table): void {
            $table->text('temp_data')->nullable();
        });
        $operationId = DB::table('tipooperacion')->insertGetId(['nomenclatura' => 'NP']);
        $ticketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'En proceso',
        ]);
        $request = Request::create('/modulos/tickets/' . $ticketId . '/avanzar', 'POST', [
            'action' => 'save_progress',
            'row_completion_present' => '1',
            'row_completion' => [3 => ['100:0']],
        ]);

        $tempData = app(\App\Services\TicketsService::class)->persistTempSession(
            $request,
            3,
            'ticket_temp_' . $ticketId,
            $ticketId,
            'test-user'
        );

        $this->assertSame(['100:0'], $tempData['row_completion'][3]);
        $this->assertTrue($tempData['row_completion_saved'][3]);
        $this->assertSame('test-user', $tempData['row_completion_users'][3]);
    }

    public function test_partial_view_progress_changes_ticket_state_to_in_progress(): void
    {
        Schema::table('ticket', function (Blueprint $table): void {
            $table->text('temp_data')->nullable();
        });
        config(['locks.enabled' => false]);

        $operationId = DB::table('tipooperacion')->insertGetId(['nomenclatura' => 'NP']);
        $ticketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'COT-PARTIAL',
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'Pendiente',
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
        ]);
        $viewId = DB::table('vista')->insertGetId(['nombre' => 'Asignación por placas']);
        $ruleId = DB::table('flujoregla')->insertGetId([
            'flujo_idflujo' => $flowId,
            'vista_idvista' => $viewId,
            'orden' => 1,
        ]);
        $viewData = [
            'equipamiento' => [
                (object) ['iddetalleCotizacion' => 100, 'cantidad' => 2],
            ],
        ];
        $ticketsService = \Mockery::mock(TicketsService::class)->makePartial();
        $ticketsService->shouldReceive('buildShowExtraData')->andReturn($viewData);
        $ticketsService->shouldReceive('completeEquipmentUnitKeys')->andReturn([]);
        $this->app->instance(TicketsService::class, $ticketsService);

        $request = Request::create('/modulos/tickets/' . $ticketId . '/avanzar', 'POST', [
            'action' => 'complete',
            'current_vista_id' => 1,
            'row_completion_present' => '1',
            'row_completion' => [1 => ['100:0']],
        ]);
        $session = app('session')->driver();
        $session->put('erp_auth', [
            'usuario' => 'test-user',
            'roles' => ['admin'],
        ]);
        $request->setLaravelSession($session);
        $this->app->instance('request', $request);

        app(TicketsController::class)->advance(
            $request,
            $ticketId,
            app(\App\Services\OperacionesProgramacionService::class)
        );

        $this->assertSame('En proceso', DB::table('ticket')->where('idticket', $ticketId)->value('estado'));
        $this->assertSame('pendiente', DB::table('historialflujo')
            ->where('ticket_idticket', $ticketId)
            ->where('flujoregla_idflujoregla', $ruleId)
            ->value('resultado'));
        $tempData = json_decode((string) DB::table('ticket')->where('idticket', $ticketId)->value('temp_data'), true);
        $this->assertSame(['100:0'], $tempData['row_completion'][1]);
    }

    public function test_confirming_a_view_persists_its_checked_rows(): void
    {
        Schema::table('ticket', function (Blueprint $table): void {
            $table->text('temp_data')->nullable();
        });
        $operationId = DB::table('tipooperacion')->insertGetId(['nomenclatura' => 'NP']);
        $ticketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'En proceso',
        ]);
        $request = Request::create('/modulos/tickets/' . $ticketId . '/avanzar', 'POST', [
            'action' => 'complete',
            'row_completion_present' => '1',
            'row_completion' => [3 => ['100:0', '101:0']],
        ]);

        $tempData = app(\App\Services\TicketsService::class)->persistTempSession(
            $request,
            3,
            'ticket_temp_' . $ticketId,
            $ticketId,
            'test-user'
        );

        $this->assertSame(['100:0', '101:0'], $tempData['row_completion'][3]);
        $this->assertTrue($tempData['row_completion_saved'][3]);
        $this->assertSame('test-user', $tempData['row_completion_users'][3]);
    }

    public function test_partial_progress_is_shown_as_the_last_stage_without_counting_as_completed(): void
    {
        $operationId = DB::table('tipooperacion')->insertGetId(['nomenclatura' => 'NP']);
        $ticketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'En proceso',
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
        ]);
        $vistaId = DB::table('vista')->insertGetId(['nombre' => 'Asignación por placas']);
        $secondVistaId = DB::table('vista')->insertGetId(['nombre' => 'Despacho']);
        $ruleId = DB::table('flujoregla')->insertGetId([
            'flujo_idflujo' => $flowId,
            'vista_idvista' => $vistaId,
            'orden' => 1,
        ]);
        DB::table('flujoregla')->insert([
            'flujo_idflujo' => $flowId,
            'vista_idvista' => $secondVistaId,
            'orden' => 2,
        ]);
        DB::table('historialflujo')->insert([
            'ticket_idticket' => $ticketId,
            'vista_idvista' => $vistaId,
            'flujoregla_idflujoregla' => $ruleId,
            'usuario_usuario' => 'test-user',
            'detalle' => 'Avance parcial: 1 de 2 filas completadas',
            'resultado' => 'pendiente',
            'fechaejecucion' => now()->format('Y-m-d H:i:s'),
        ]);

        $displayInfo = app(\App\Services\TicketsService::class)->resolveTicketListDisplayInfo((object) [
            'idticket' => $ticketId,
            'tipo_operacion_id' => $operationId,
        ]);

        $this->assertSame('Asignación por placas', $displayInfo['etapa_realizada']);
        $this->assertSame('Avance: 1 de 2', $displayInfo['fase_texto']);
    }

    public function test_opening_a_stage_without_saving_keeps_it_unresolved(): void
    {
        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NP',
            'detalle' => 'Nuevo Pedido',
        ]);
        $ticketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'En proceso',
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
        ]);

        foreach (['Sin iniciar', 'Incompleta', 'Completa'] as $index => $name) {
            $viewId = DB::table('vista')->insertGetId(['nombre' => $name]);
            $ruleId = DB::table('flujoregla')->insertGetId([
                'flujo_idflujo' => $flowId,
                'vista_idvista' => $viewId,
                'orden' => $index + 1,
            ]);
            $result = ['creado', 'atendiendo', 'completado'][$index];
            DB::table('historialflujo')->insert([
                'ticket_idticket' => $ticketId,
                'vista_idvista' => $viewId,
                'flujoregla_idflujoregla' => $ruleId,
                'resultado' => $result,
            ]);
        }

        $request = Request::create('/modulos/tickets/' . $ticketId . '/flujo-estado', 'GET');
        $session = app('session')->driver();
        $session->put('erp_auth', ['roles' => ['admin']]);
        $request->setLaravelSession($session);

        $vistas = app(TicketsController::class)->flowStatus($request, $ticketId)->getData(true)['vistas'];

        $this->assertSame(['No resuelto', 'No resuelto', 'Realizado'], array_column($vistas, 'estado'));
        $this->assertSame([false, false, false], array_column($vistas, 'pendiente'));
        $this->assertSame([false, false, true], array_column($vistas, 'resuelta'));
    }

    public function test_partial_button_only_checks_assignments_belonging_to_the_current_view(): void
    {
        $controller = app(TicketsController::class);
        $method = new \ReflectionMethod(TicketsController::class, 'hasIncompleteUnpersistedEquipmentUnits');
        $method->setAccessible(true);
        $viewData = [
            'equipamiento' => [
                (object) [
                    'iddetalleCotizacion' => 10,
                    'cantidad' => 1,
                    'placas_seleccionadas' => ['ABC-123'],
                    'operadores_seleccionados' => ['1'],
                    'imeis_seleccionados' => [''],
                    'numeros_seleccionados' => [''],
                ],
            ],
            'tempData' => [],
            'componentAssignments' => ['products' => [], 'sensors' => [], 'accessories' => []],
        ];

        $this->assertFalse($method->invoke($controller, $viewData, [], 1));
        $this->assertTrue($method->invoke($controller, $viewData, [], 2));

        $viewData['equipamiento'][0]->operadores_seleccionados = [''];
        $this->assertTrue($method->invoke($controller, $viewData, [], 1));
    }

    public function test_user_with_only_view_one_sees_the_active_ticket_after_completing_it(): void
    {
        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NP',
            'detalle' => 'Nuevo Pedido',
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
        ]);
        $viewOneRuleId = DB::table('flujoregla')->insertGetId([
            'flujo_idflujo' => $flowId,
            'vista_idvista' => 1,
            'orden' => 1,
        ]);
        $ticketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'En proceso',
        ]);
        DB::table('historialflujo')->insert([
            'ticket_idticket' => $ticketId,
            'vista_idvista' => 1,
            'flujoregla_idflujoregla' => $viewOneRuleId,
            'resultado' => 'completado',
            'usuario_usuario' => 'ana',
        ]);

        $query = (new \ReflectionMethod(TicketsController::class, 'buildTicketIndexQuery'))
            ->invoke(app(TicketsController::class), [
                'currentUser' => 'ana',
                'isAdmin' => false,
                'canSeeFlow' => true,
                'canAttendTickets' => true,
                'allowedVistaIds' => [1],
            ]);

        $this->assertSame([$ticketId], $query->pluck('t.idticket')->all());
    }

    public function test_user_sees_tickets_with_an_unresolved_or_completed_authorized_view(): void
    {
        $allowedOperationType = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NP',
            'detalle' => 'Nuevo Pedido',
        ]);
        $otherOperationType = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'CT',
            'detalle' => 'Cotización',
        ]);
        $allowedFlow = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $allowedOperationType,
        ]);
        $otherFlow = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $otherOperationType,
        ]);
        $vistaTwoRule = DB::table('flujoregla')->insertGetId([
            'flujo_idflujo' => $allowedFlow,
            'vista_idvista' => 2,
            'orden' => 1,
        ]);
        $vistaThreeRule = DB::table('flujoregla')->insertGetId([
            'flujo_idflujo' => $allowedFlow,
            'vista_idvista' => 3,
            'orden' => 2,
        ]);
        DB::table('flujoregla')->insert([
            'flujo_idflujo' => $otherFlow,
            'vista_idvista' => 4,
            'orden' => 1,
        ]);

        $pendingTicketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $allowedOperationType,
            'estado' => 'En proceso',
        ]);
        $completedTicketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $allowedOperationType,
            'estado' => 'En proceso',
        ]);
        $reopenedTicketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $allowedOperationType,
            'estado' => 'En proceso',
        ]);
        $unauthorizedTicketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $otherOperationType,
            'estado' => 'En proceso',
        ]);
        $completedByOtherTicketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $allowedOperationType,
            'estado' => 'En proceso',
        ]);

        DB::table('historialflujo')->insert([
            [
                'ticket_idticket' => $completedTicketId,
                'vista_idvista' => 2,
                'flujoregla_idflujoregla' => $vistaTwoRule,
                'resultado' => 'completado',
                'usuario_usuario' => 'ana',
            ],
            [
                'ticket_idticket' => $completedTicketId,
                'vista_idvista' => 3,
                'flujoregla_idflujoregla' => $vistaThreeRule,
                'resultado' => 'finalizado',
                'usuario_usuario' => 'ana',
            ],
            [
                'ticket_idticket' => $completedByOtherTicketId,
                'vista_idvista' => 2,
                'flujoregla_idflujoregla' => $vistaTwoRule,
                'resultado' => 'completado',
                'usuario_usuario' => 'otro-usuario',
            ],
            [
                'ticket_idticket' => $completedByOtherTicketId,
                'vista_idvista' => 3,
                'flujoregla_idflujoregla' => $vistaThreeRule,
                'resultado' => 'finalizado',
                'usuario_usuario' => 'otro-usuario',
            ],
            [
                'ticket_idticket' => $reopenedTicketId,
                'vista_idvista' => 2,
                'flujoregla_idflujoregla' => $vistaTwoRule,
                'resultado' => 'completado',
                'usuario_usuario' => 'ana',
            ],
            [
                'ticket_idticket' => $reopenedTicketId,
                'vista_idvista' => 3,
                'flujoregla_idflujoregla' => $vistaThreeRule,
                'resultado' => 'completado',
                'usuario_usuario' => 'ana',
            ],
            [
                'ticket_idticket' => $reopenedTicketId,
                'vista_idvista' => 3,
                'flujoregla_idflujoregla' => $vistaThreeRule,
                'resultado' => 'pendiente',
                'usuario_usuario' => 'ana',
            ],
        ]);

        $buildQuery = new \ReflectionMethod(TicketsController::class, 'buildTicketIndexQuery');
        $query = $buildQuery->invoke(app(TicketsController::class), [
            'currentUser' => 'ana',
            'isAdmin' => false,
            'canSeeFlow' => true,
            'canAttendTickets' => true,
            'allowedVistaIds' => [2, 3],
        ]);

        $this->assertSame(
            [$pendingTicketId, $completedTicketId, $reopenedTicketId],
            $query->orderBy('t.idticket')->pluck('t.idticket')->all()
        );
    }

    public function test_filters_include_closed_tickets_when_user_completed_an_authorized_stage(): void
    {
        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NP',
            'detalle' => 'Nuevo Pedido',
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
        ]);
        $allowedViewId = DB::table('vista')->insertGetId(['nombre' => 'Despacho']);
        $otherViewId = DB::table('vista')->insertGetId(['nombre' => 'Facturación']);
        $allowedRuleId = DB::table('flujoregla')->insertGetId([
            'flujo_idflujo' => $flowId,
            'vista_idvista' => $allowedViewId,
            'orden' => 1,
        ]);
        $otherRuleId = DB::table('flujoregla')->insertGetId([
            'flujo_idflujo' => $flowId,
            'vista_idvista' => $otherViewId,
            'orden' => 2,
        ]);
        $completedByUserId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
            'usuarioEmisor' => 'Ana Personal',
            'estado' => 'Resuelto',
        ]);
        $completedByOtherId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
            'usuarioEmisor' => 'Ana Personal',
            'estado' => 'Resuelto',
        ]);
        DB::table('historialflujo')->insert([
            [
                'ticket_idticket' => $completedByUserId,
                'vista_idvista' => $allowedViewId,
                'flujoregla_idflujoregla' => $allowedRuleId,
                'resultado' => 'finalizado',
                'usuario_usuario' => 'ana',
            ],
            [
                'ticket_idticket' => $completedByOtherId,
                'vista_idvista' => $allowedViewId,
                'flujoregla_idflujoregla' => $allowedRuleId,
                'resultado' => 'completado',
                'usuario_usuario' => 'otro-usuario',
            ],
        ]);

        $context = [
            'currentUser' => 'ana',
            'isAdmin' => false,
            'allowedVistaIds' => [$allowedViewId],
        ];
        $controller = app(TicketsController::class);
        $buildQuery = new \ReflectionMethod(TicketsController::class, 'buildTicketIndexQuery');
        $applyFilters = new \ReflectionMethod(TicketsController::class, 'applyTicketIndexFilters');
        $shouldIncludeCompletedStages = new \ReflectionMethod(TicketsController::class, 'shouldIncludeCompletedStages');

        $defaultRequest = Request::create('/', 'GET');
        $this->assertFalse($shouldIncludeCompletedStages->invoke($controller, $defaultRequest));
        $defaultQuery = $buildQuery->invoke(
            $controller,
            $context,
            $shouldIncludeCompletedStages->invoke($controller, $defaultRequest)
        );
        $this->assertSame([], $defaultQuery->pluck('t.idticket')->all());

        $stageRequest = Request::create('/', 'GET', ['etapa' => (string) $allowedViewId]);
        $this->assertTrue($shouldIncludeCompletedStages->invoke($controller, $stageRequest));
        $filteredQuery = $buildQuery->invoke(
            $controller,
            $context,
            $shouldIncludeCompletedStages->invoke($controller, $stageRequest)
        );
        $filteredQuery = $applyFilters->invoke(
            $controller,
            $stageRequest,
            $filteredQuery,
            $context
        );

        $this->assertSame([$completedByUserId], $filteredQuery->pluck('t.idticket')->all());

        $resolvedRequest = Request::create('/', 'GET', ['estado' => 'Resuelto']);
        $this->assertTrue($shouldIncludeCompletedStages->invoke($controller, $resolvedRequest));
        $resolvedQuery = $buildQuery->invoke(
            $controller,
            $context,
            $shouldIncludeCompletedStages->invoke($controller, $resolvedRequest)
        );
        $resolvedQuery = $applyFilters->invoke($controller, $resolvedRequest, $resolvedQuery, $context);

        $this->assertSame([$completedByUserId], $resolvedQuery->pluck('t.idticket')->all());
    }

    public function test_emitter_and_stage_filter_options_are_limited_as_requested(): void
    {
        DB::table('personal')->insert([
            ['dniPersonal' => '100', 'nombre' => 'Ana', 'apellido' => 'Personal'],
            ['dniPersonal' => '200', 'nombre' => 'Beto', 'apellido' => 'Personal'],
        ]);
        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NP',
            'detalle' => 'Nuevo Pedido',
        ]);
        DB::table('ticket')->insert([
            [
                'tipoOperacion_idtipoOperacion' => $operationId,
                'usuarioEmisor' => 'Ana Personal',
                'estado' => 'Pendiente',
            ],
            [
                'tipoOperacion_idtipoOperacion' => $operationId,
                'usuarioEmisor' => 'Beto Personal',
                'estado' => 'Pendiente',
            ],
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
        ]);
        $allowedViewId = DB::table('vista')->insertGetId(['nombre' => 'Despacho']);
        $otherViewId = DB::table('vista')->insertGetId(['nombre' => 'Facturación']);
        DB::table('flujoregla')->insert([
            ['flujo_idflujo' => $flowId, 'vista_idvista' => $allowedViewId, 'orden' => 1],
            ['flujo_idflujo' => $flowId, 'vista_idvista' => $otherViewId, 'orden' => 2],
        ]);

        $buildFilters = new \ReflectionMethod(TicketsController::class, 'buildTicketIndexFilters');
        $filters = $buildFilters->invoke(app(TicketsController::class), collect(), [
            'isAdmin' => false,
            'allowedVistaIds' => [$allowedViewId],
        ]);
        $filterByName = collect($filters)->keyBy('name');

        $this->assertSame('select', $filterByName['emisor']['type']);
        $this->assertSame(
            ['Ana Personal', 'Beto Personal'],
            array_column($filterByName['emisor']['options'], 'value')
        );
        $this->assertSame('select', $filterByName['etapa']['type']);
        $this->assertSame([(string) $allowedViewId], array_column($filterByName['etapa']['options'], 'value'));
    }

    public function test_ticket_index_includes_operation_nomenclature_and_detail_column(): void
    {
        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NP',
            'detalle' => 'Nuevo Pedido',
        ]);
        $ticketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'Pendiente',
        ]);

        $query = new \ReflectionMethod(TicketsController::class, 'buildTicketIndexQuery');
        $row = $query->invoke(app(TicketsController::class), [
            'isAdmin' => true,
            'canSeeFlow' => true,
            'canAttendTickets' => true,
            'allowedVistaIds' => [],
        ])->where('t.idticket', $ticketId)->first();

        $controller = app(TicketsController::class);
        $decorateRow = new \ReflectionMethod(TicketsController::class, 'decorateTicketIndexRow');
        $row = $decorateRow->invoke($controller, $row, '');
        $columnsMethod = new \ReflectionMethod(TicketsController::class, 'getTicketIndexColumns');
        $columns = $columnsMethod->invoke($controller);

        $this->assertSame('NP', $row->tipo_operacion);
        $this->assertContains(
            ['key' => 'tipo_operacion', 'label' => 'Tipo Op.', 'type' => 'text'],
            $columns
        );
    }

    public function test_ticket_creation_return_url_preserves_allowed_filters_only(): void
    {
        $controller = app(TicketsController::class);
        $resolveReturnUrl = new \ReflectionMethod(TicketsController::class, 'resolveTicketIndexReturnUrl');
        $returnUrl = $resolveReturnUrl->invoke(
            $controller,
            route('modules.tickets', [
                'q' => 'cliente',
                'estado' => 'Pendiente',
                'unexpected' => 'ignored',
            ])
        );

        $this->assertSame(
            ['q' => 'cliente', 'estado' => 'Pendiente'],
            (function () use ($returnUrl): array {
                parse_str((string) parse_url($returnUrl, PHP_URL_QUERY), $query);
                return $query;
            })()
        );
        $this->assertSame(
            route('modules.tickets'),
            $resolveReturnUrl->invoke($controller, 'https://example.com/other-page')
        );
    }

    public function test_ticket_view_links_keep_the_active_list_filters(): void
    {
        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NP',
            'detalle' => 'Nuevo Pedido',
        ]);
        $ticketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'En proceso',
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
        ]);
        $viewId = DB::table('vista')->insertGetId(['nombre' => 'Vista inicial']);
        DB::table('flujoregla')->insert([
            'flujo_idflujo' => $flowId,
            'vista_idvista' => $viewId,
            'orden' => 1,
        ]);

        $request = Request::create(
            '/modulos/tickets/' . $ticketId . '/vistas-disponibles?estado=En%20proceso&q=cliente',
            'GET'
        );
        $session = app('session')->driver();
        $session->put('erp_auth', ['roles' => ['admin']]);
        $request->setLaravelSession($session);

        $response = app(TicketsController::class)->availableViews($request, $ticketId);
        $viewUrl = $response->getData(true)['vistas'][0]['url'];
        parse_str((string) parse_url($viewUrl, PHP_URL_QUERY), $query);

        $this->assertSame(['q' => 'cliente', 'estado' => 'En proceso'], $query);
    }

    public function test_fourth_stage_visual_state_uses_whether_the_third_stage_was_started(): void
    {
        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NP',
            'detalle' => 'Nuevo Pedido',
        ]);
        $ticketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'En proceso',
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
        ]);

        $thirdRuleId = null;
        $thirdViewId = null;
        foreach (range(1, 4) as $order) {
            $viewId = DB::table('vista')->insertGetId(['nombre' => 'Vista ' . $order]);
            $ruleId = DB::table('flujoregla')->insertGetId([
                'flujo_idflujo' => $flowId,
                'vista_idvista' => $viewId,
                'orden' => $order,
            ]);
            if ($order === 3) {
                $thirdRuleId = $ruleId;
                $thirdViewId = $viewId;
            }
        }

        $request = Request::create('/modulos/tickets/' . $ticketId . '/vistas-disponibles', 'GET');
        $session = app('session')->driver();
        $session->put('erp_auth', ['roles' => ['admin']]);
        $request->setLaravelSession($session);
        $controller = app(TicketsController::class);

        $this->assertFalse($controller->availableViews($request, $ticketId)->getData(true)['vista3Iniciada']);

        DB::table('historialflujo')->insert([
            'ticket_idticket' => $ticketId,
            'vista_idvista' => $thirdViewId,
            'flujoregla_idflujoregla' => $thirdRuleId,
            'resultado' => 'atendiendo',
        ]);

        $this->assertTrue($controller->availableViews($request, $ticketId)->getData(true)['vista3Iniciada']);
    }

    public function test_ticket_show_returns_to_the_list_with_the_active_filters(): void
    {
        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NP',
            'detalle' => 'Nuevo Pedido',
        ]);
        $ticketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'En proceso',
        ]);
        $request = Request::create(
            '/modulos/tickets/' . $ticketId . '?estado=En%20proceso&q=cliente',
            'GET'
        );

        $response = app(TicketsController::class)->show($request, $ticketId);

        $this->assertSame(
            route('modules.tickets', ['q' => 'cliente', 'estado' => 'En proceso']),
            $response->getTargetUrl()
        );
    }
}
