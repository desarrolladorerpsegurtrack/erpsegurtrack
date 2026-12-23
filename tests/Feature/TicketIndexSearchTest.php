<?php

namespace Tests\Feature;

use App\Http\Controllers\TicketsController;
use App\Services\TicketFuelCsvService;
use App\Services\TicketsService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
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
            $table->unsignedInteger('tipoOperacion_idtipoOperacion')->nullable();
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
            $table->unsignedInteger('contacto_idcontacto')->nullable();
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
        Schema::dropIfExists('evidencia');
        Schema::dropIfExists('detalleOperacion');
        Schema::dropIfExists('operacion');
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
            'nomenclatura' => 'NI',
            'detalle' => 'Nuevo Ingreso',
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
            $query = $applyFilters->invoke(
                $controller,
                Request::create('/', 'GET', ['q' => $term, 'pro_interno' => '0']),
                $query
            );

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
            Request::create('/', 'GET', ['q' => 'CLI-1', 'pro_interno' => '0']),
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
            'nomenclatura' => 'NI',
            'detalle' => 'Nuevo Ingreso',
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

    public function test_flow_viewer_sees_all_gestiones_and_all_stage_filters(): void
    {
        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NI',
            'detalle' => 'Nuevo Ingreso',
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
        ]);
        $firstViewId = DB::table('vista')->insertGetId(['nombre' => 'Primera etapa']);
        $secondViewId = DB::table('vista')->insertGetId(['nombre' => 'Segunda etapa']);
        DB::table('flujoregla')->insert([
            [
                'flujo_idflujo' => $flowId,
                'vista_idvista' => $firstViewId,
                'orden' => 1,
            ],
            [
                'flujo_idflujo' => $flowId,
                'vista_idvista' => $secondViewId,
                'orden' => 2,
            ],
        ]);
        $pendingTicketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'Pendiente',
        ]);
        $resolvedTicketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'Resuelto',
        ]);

        $context = [
            'currentUser' => 'supervisor',
            'isAdmin' => false,
            'canSeeFlow' => true,
            'canAttendTickets' => false,
            'allowedVistaIds' => [$firstViewId],
        ];
        $controller = app(TicketsController::class);
        $buildQuery = new \ReflectionMethod(TicketsController::class, 'buildTicketIndexQuery');
        $applyFilters = new \ReflectionMethod(TicketsController::class, 'applyTicketIndexFilters');
        $baseQuery = $buildQuery->invoke($controller, $context);
        $visibleTicketIds = $applyFilters->invoke(
            $controller,
            Request::create('/', 'GET', ['pro_interno' => '0']),
            $baseQuery,
            $context
        )
            ->pluck('t.idticket')
            ->all();

        $this->assertEqualsCanonicalizing(
            [$pendingTicketId, $resolvedTicketId],
            $visibleTicketIds
        );

        $buildFilters = new \ReflectionMethod(TicketsController::class, 'buildTicketIndexFilters');
        $filters = $buildFilters->invoke($controller, collect(), $context);
        $stageFilter = collect($filters)->firstWhere('name', 'etapa');

        $this->assertEqualsCanonicalizing(
            [(string) $firstViewId, (string) $secondViewId],
            array_column($stageFilter['options'], 'value')
        );
    }

    public function test_flow_viewer_can_open_every_stage_of_a_gestion(): void
    {
        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NI',
            'detalle' => 'Nuevo Ingreso',
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
        ]);
        $firstViewId = DB::table('vista')->insertGetId([
            'idvista' => 20,
            'nombre' => 'Primera etapa',
        ]);
        $secondViewId = DB::table('vista')->insertGetId([
            'idvista' => 21,
            'nombre' => 'Segunda etapa',
        ]);
        DB::table('flujoregla')->insert([
            [
                'flujo_idflujo' => $flowId,
                'vista_idvista' => $firstViewId,
                'orden' => 1,
            ],
            [
                'flujo_idflujo' => $flowId,
                'vista_idvista' => $secondViewId,
                'orden' => 2,
            ],
        ]);
        $ticketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'Pendiente',
        ]);

        $request = Request::create('/modulos/tickets/' . $ticketId . '/vistas-disponibles', 'GET');
        $session = app('session')->driver();
        $session->put('erp_auth', [
            'usuario' => 'supervisor',
            'roles' => ['supervisor'],
            'permissions' => ['tickets' => ['ver_flujo']],
            'allowed_vistas' => [$firstViewId],
        ]);
        $request->setLaravelSession($session);

        $response = app(TicketsController::class)->availableViews($request, $ticketId);
        $views = $response->getData(true)['vistas'];

        $this->assertSame([$firstViewId, $secondViewId], array_column($views, 'idvista'));
        $this->assertSame([true, true], array_column($views, 'disponible'));
        $this->assertStringContainsString('/vistas/' . $secondViewId, $views[1]['url']);
    }

    public function test_flow_viewer_opens_unassigned_view_without_creating_history_or_actions(): void
    {
        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NI',
            'detalle' => 'Nuevo Ingreso',
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
        ]);
        DB::table('vista')->insert([
            ['idvista' => 7, 'nombre' => 'Primera etapa'],
            ['idvista' => 8, 'nombre' => 'Segunda etapa'],
        ]);
        DB::table('flujoregla')->insert([
            ['flujo_idflujo' => $flowId, 'vista_idvista' => 7, 'orden' => 1],
            ['flujo_idflujo' => $flowId, 'vista_idvista' => 8, 'orden' => 2],
        ]);
        $ticketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'Pendiente',
        ]);

        $ticketsService = \Mockery::mock(TicketsService::class)->makePartial();
        $ticketsService->shouldReceive('buildShowExtraData')->andReturn([]);
        $this->app->instance(TicketsService::class, $ticketsService);

        $request = Request::create('/modulos/tickets/' . $ticketId . '/vistas/7', 'GET');
        $session = app('session')->driver();
        $session->put('erp_auth', [
            'usuario' => 'supervisor',
            'roles' => ['supervisor'],
            'permissions' => ['tickets' => ['ver_flujo']],
            'allowed_vistas' => [],
        ]);
        $request->setLaravelSession($session);

        $response = app(TicketsController::class)->showVista($request, $ticketId, 7);

        $this->assertInstanceOf(\Illuminate\View\View::class, $response);
        $this->assertTrue($response->getData()['readerMode']);
        $this->assertFalse($response->getData()['canEditCompletedView']);
        $this->assertFalse($response->getData()['canAddPartial']);
        $this->assertFalse($response->getData()['canAdvance']);
        $this->assertSame(0, DB::table('historialflujo')->where('ticket_idticket', $ticketId)->count());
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
        $session->put('erp_auth', [
            'usuario' => 'operador',
            'roles' => ['operador'],
            'permissions' => ['tickets' => ['ver', 'regresar']],
            'allowed_vistas' => [$thirdViewId],
        ]);
        $request->setLaravelSession($session);

        $response = app(TicketsController::class)->flowStatus($request, $ticketId);
        $vistas = $response->getData(true)['vistas'];
        $this->assertTrue($response->getData(true)['canRegresar']);
        $this->assertTrue($vistas[0]['puedeRegresar']);
        $this->assertStringContainsString('/vistas/1/regresar', $vistas[0]['regresarUrl']);
        foreach ($vistas as &$vista) {
            unset($vista['regresarUrl'], $vista['puedeRegresar'], $vista['motivoRegreso']);
        }
        unset($vista);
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
        ], $vistas);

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

    public function test_flow_status_reports_csv_pending_vista_five_as_partial_and_names_user(): void
    {
        Schema::table('ticket', function (Blueprint $table): void {
            $table->text('temp_data')->nullable();
        });
        $operationId = DB::table('tipooperacion')->insertGetId(['nomenclatura' => 'NI']);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
        ]);
        foreach (range(1, 6) as $vistaId) {
            DB::table('vista')->insert([
                'idvista' => $vistaId,
                'nombre' => 'Vista ' . $vistaId,
            ]);
            $ruleId = DB::table('flujoregla')->insertGetId([
                'flujo_idflujo' => $flowId,
                'vista_idvista' => $vistaId,
                'orden' => $vistaId,
            ]);
            if ($vistaId === 5) {
                $vistaFiveRuleId = $ruleId;
            }
        }
        $ticketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'COT-CSV',
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'En proceso',
            'temp_data' => json_encode([
                'row_completion' => [5 => []],
                'row_completion_saved' => [5 => true],
                'row_completion_users' => [5 => 'vista5-user'],
                'row_completion_pending' => [5 => ['100:0']],
            ]),
        ]);
        DB::table('historialflujo')->insert([
            'ticket_idticket' => $ticketId,
            'vista_idvista' => 5,
            'flujoregla_idflujoregla' => $vistaFiveRuleId,
            'detalle' => 'Avance parcial: 0 de 1 filas completadas',
            'resultado' => 'pendiente',
            'usuario_usuario' => 'vista5-user',
        ]);
        DB::table('usuario')->insert(['usuario' => 'vista5-user']);

        $viewData = [
            'equipamiento' => [
                (object) [
                    'iddetalleCotizacion' => 100,
                    'cantidad' => 1,
                    'placas_seleccionadas' => ['ABC-123'],
                ],
            ],
            'programmedAssignments' => [],
            'componentAssignments' => ['sensors' => [], 'accessories' => []],
            'tempData' => [],
        ];
        $ticketsService = \Mockery::mock(TicketsService::class)->makePartial();
        $ticketsService->shouldReceive('buildShowExtraData')->andReturn($viewData);
        $ticketsService->shouldReceive('completeEquipmentUnitKeys')->andReturn(['100:0']);
        $this->app->instance(TicketsService::class, $ticketsService);

        $request = Request::create('/modulos/tickets/' . $ticketId . '/flujo-estado', 'GET');
        $session = app('session')->driver();
        $session->put('erp_auth', ['usuario' => 'admin', 'roles' => ['admin']]);
        $request->setLaravelSession($session);

        $vistas = app(TicketsController::class)->flowStatus($request, $ticketId)->getData(true)['vistas'];
        $vistaFive = collect($vistas)->firstWhere('orden', 5);

        $this->assertSame('Parcial', $vistaFive['estado']);
        $this->assertFalse($vistaFive['resuelta']);
        $this->assertTrue($vistaFive['pendiente']);
        $this->assertSame('vista5-user', $vistaFive['usuario']);
        $this->assertSame(1, $vistaFive['faltan']);
    }

    public function test_later_regress_detection_uses_current_progress(): void
    {
        $controller = app(TicketsController::class);
        $method = new \ReflectionMethod(TicketsController::class, 'hasLaterTicketProgress');
        $method->setAccessible(true);
        $laterRules = collect([
            (object) ['idflujoregla' => 50, 'vista_idvista' => 5],
        ]);

        $this->assertTrue($method->invoke($controller, $laterRules, [50 => 'completado']));
        $this->assertTrue($method->invoke($controller, $laterRules, [50 => 'parcial']));
        $this->assertFalse($method->invoke($controller, $laterRules, [50 => 'pendiente']));
    }

    public function test_accessory_installation_view_eight_reports_partial_and_realizado_from_ready_vehicles(): void
    {
        Schema::table('ticket', function (Blueprint $table): void {
            $table->text('temp_data')->nullable();
        });

        DB::table('tipooperacion')->insert([
            'idtipoOperacion' => 13,
            'nomenclatura' => 'NIA',
            'detalle' => 'Instalación de nuevo accesorio en unidad existente',
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => 13,
        ]);
        foreach ([8 => 'Asignación por equipo', 9 => 'Despacho'] as $viewId => $viewName) {
            DB::table('vista')->insert(['idvista' => $viewId, 'nombre' => $viewName]);
            DB::table('flujoregla')->insert([
                'flujo_idflujo' => $flowId,
                'vista_idvista' => $viewId,
                'orden' => $viewId === 8 ? 1 : 2,
            ]);
        }
        $ticketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'PED-NIA-STATUS',
            'tipoOperacion_idtipoOperacion' => 13,
            'estado' => 'En proceso',
            'temp_data' => json_encode([
                'operation_13' => [
                    'view_8' => [
                        'assignments' => [
                            ['vehicle_plate' => 'ABC-123', 'ready' => true, 'processed' => false],
                            ['vehicle_plate' => 'XYZ-789', 'ready' => false, 'processed' => false],
                        ],
                    ],
                ],
            ], JSON_UNESCAPED_UNICODE),
        ]);

        $request = Request::create('/modulos/tickets/' . $ticketId . '/flujo-estado', 'GET');
        $session = app('session')->driver();
        $session->put('erp_auth', ['roles' => ['admin']]);
        $request->setLaravelSession($session);

        $controller = app(TicketsController::class);
        $partialVistas = $controller->flowStatus($request, $ticketId)->getData(true)['vistas'];
        $this->assertSame('Parcial', $partialVistas[0]['estado']);
        $this->assertTrue($partialVistas[0]['pendiente']);
        $partialAvailableViews = $controller->availableViews($request, $ticketId)->getData(true)['vistas'];
        $this->assertSame('Parcial', $partialAvailableViews[0]['estado']);
        $this->assertTrue($partialAvailableViews[0]['disponible']);

        DB::table('ticket')->where('idticket', $ticketId)->update([
            'temp_data' => json_encode([
                'operation_13' => [
                    'view_8' => [
                        'assignments' => [
                            ['vehicle_plate' => 'ABC-123', 'ready' => true, 'processed' => false],
                            ['vehicle_plate' => 'XYZ-789', 'ready' => true, 'processed' => false],
                        ],
                    ],
                ],
            ], JSON_UNESCAPED_UNICODE),
        ]);

        $completeVistas = $controller->flowStatus($request, $ticketId)->getData(true)['vistas'];
        $this->assertSame('Realizado', $completeVistas[0]['estado']);
        $this->assertTrue($completeVistas[0]['resuelta']);
        $completeAvailableViews = $controller->availableViews($request, $ticketId)->getData(true)['vistas'];
        $this->assertSame('Realizado', $completeAvailableViews[0]['estado']);
        $this->assertTrue($completeAvailableViews[0]['completada']);
    }

    public function test_nia_views_nine_and_eleven_offer_add_pending_mode_when_a_partial_batch_has_unselected_vehicles(): void
    {
        Schema::table('ticket', function (Blueprint $table): void {
            $table->text('temp_data')->nullable();
        });
        DB::table('tipooperacion')->insert([
            'idtipoOperacion' => 13,
            'nomenclatura' => 'NIA',
            'detalle' => 'Instalación de accesorios',
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => 13,
        ]);
        $rules = [];
        foreach ([8, 9, 10, 11, 12] as $index => $viewId) {
            DB::table('vista')->insert(['idvista' => $viewId, 'nombre' => 'Vista ' . $viewId]);
            $rules[$viewId] = DB::table('flujoregla')->insertGetId([
                'flujo_idflujo' => $flowId,
                'vista_idvista' => $viewId,
                'orden' => $index + 1,
            ]);
        }
        $ticketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'PED-NIA-PARTIAL',
            'tipoOperacion_idtipoOperacion' => 13,
            'estado' => 'En proceso',
            'temp_data' => json_encode([
                'operation_13' => [
                    'view_8' => [
                        'assignments' => [
                            ['vehicle_plate' => 'ABC-123', 'ready' => true, 'processed' => false],
                            ['vehicle_plate' => 'XYZ-789', 'ready' => true, 'processed' => false],
                        ],
                    ],
                    'view_9' => ['selected_vehicle_plates' => ['ABC-123']],
                    'view_11' => ['selected_vehicle_plates' => ['ABC-123']],
                ],
            ], JSON_UNESCAPED_UNICODE),
        ]);
        DB::table('historialflujo')->insert([
            [
                'ticket_idticket' => $ticketId,
                'vista_idvista' => 8,
                'flujoregla_idflujoregla' => $rules[8],
                'detalle' => 'Orden 1',
                'resultado' => 'completado',
            ],
            [
                'ticket_idticket' => $ticketId,
                'vista_idvista' => 9,
                'flujoregla_idflujoregla' => $rules[9],
                'detalle' => 'Avance parcial: lote de vehículos NIA',
                'resultado' => 'pendiente',
            ],
            [
                'ticket_idticket' => $ticketId,
                'vista_idvista' => 10,
                'flujoregla_idflujoregla' => $rules[10],
                'detalle' => 'Orden 3',
                'resultado' => 'completado',
            ],
            [
                'ticket_idticket' => $ticketId,
                'vista_idvista' => 11,
                'flujoregla_idflujoregla' => $rules[11],
                'detalle' => 'Avance parcial: lote de vehículos NIA',
                'resultado' => 'pendiente',
            ],
        ]);

        $extraData = [
            'operationFlow' => 'accessory_installation',
            'tempData' => json_decode((string) DB::table('ticket')->where('idticket', $ticketId)->value('temp_data'), true),
            'accessoryInstallationPendingCount' => 2,
            'accessoryInstallationDispatchRows' => [
                ['vehicle_plate' => 'ABC-123'],
                ['vehicle_plate' => 'XYZ-789'],
            ],
            'accessoryInstallationReviewRows' => [
                ['vehicle_plate' => 'ABC-123'],
                ['vehicle_plate' => 'XYZ-789'],
            ],
        ];
        $ticketsService = \Mockery::mock(TicketsService::class)->makePartial();
        $ticketsService->shouldReceive('buildShowExtraData')->andReturn($extraData);
        $ticketsService->shouldReceive('previousViewComments')->andReturn([]);
        $this->app->instance(TicketsService::class, $ticketsService);

        $session = app('session')->driver();
        $session->put('erp_auth', ['roles' => ['admin']]);
        foreach ([9, 11] as $viewId) {
            $request = Request::create('/modulos/tickets/' . $ticketId . '/vistas/' . $viewId, 'GET');
            $request->setLaravelSession($session);
            $response = app(TicketsController::class)->showVista($request, $ticketId, $viewId);

            $this->assertInstanceOf(\Illuminate\View\View::class, $response);
            $this->assertTrue($response->getData()['readerMode']);
            $this->assertTrue($response->getData()['canAddPartial']);
            $this->assertFalse($response->getData()['partialMode']);
        }
    }

    public function test_nia_view_eleven_is_available_in_parallel_with_view_nine_after_view_ten(): void
    {
        Schema::table('ticket', function (Blueprint $table): void {
            $table->text('temp_data')->nullable();
        });
        DB::table('tipooperacion')->insert([
            'idtipoOperacion' => 13,
            'nomenclatura' => 'NIA',
            'detalle' => 'Instalación de accesorios',
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => 13,
        ]);
        $rules = [];
        foreach ([8, 9, 10, 11] as $index => $viewId) {
            DB::table('vista')->insert(['idvista' => $viewId, 'nombre' => 'Vista ' . $viewId]);
            $rules[$viewId] = DB::table('flujoregla')->insertGetId([
                'flujo_idflujo' => $flowId,
                'vista_idvista' => $viewId,
                'orden' => $index + 1,
            ]);
        }
        $ticketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'PED-NIA-PARALLEL',
            'tipoOperacion_idtipoOperacion' => 13,
            'estado' => 'En proceso',
            'temp_data' => json_encode([
                'operation_13' => [
                    'view_8' => [
                        'assignments' => [
                            [
                                'vehicle_plate' => 'ABC-123',
                                'ready' => true,
                                'processed' => false,
                                'selected_items' => ['25_unit_1'],
                            ],
                            [
                                'vehicle_plate' => 'XYZ-789',
                                'ready' => true,
                                'processed' => false,
                                'selected_items' => ['25_unit_2'],
                            ],
                        ],
                    ],
                    'view_10' => ['selected_vehicle_plates' => ['ABC-123', 'XYZ-789']],
                    'view_11' => ['selected_vehicle_plates' => ['ABC-123']],
                ],
            ], JSON_UNESCAPED_UNICODE),
        ]);
        DB::table('historialflujo')->insert([
            [
                'ticket_idticket' => $ticketId,
                'vista_idvista' => 8,
                'flujoregla_idflujoregla' => $rules[8],
                'detalle' => 'Orden 1',
                'resultado' => 'completado',
            ],
            [
                'ticket_idticket' => $ticketId,
                'vista_idvista' => 9,
                'flujoregla_idflujoregla' => $rules[9],
                'detalle' => 'Pendiente',
                'resultado' => 'pendiente',
            ],
            [
                'ticket_idticket' => $ticketId,
                'vista_idvista' => 10,
                'flujoregla_idflujoregla' => $rules[10],
                'detalle' => 'Orden 3',
                'resultado' => 'completado',
            ],
            [
                'ticket_idticket' => $ticketId,
                'vista_idvista' => 11,
                'flujoregla_idflujoregla' => $rules[11],
                'detalle' => 'Orden 4',
                'resultado' => 'completado',
            ],
        ]);

        $request = Request::create('/modulos/tickets/' . $ticketId . '/vistas-disponibles', 'GET');
        $session = app('session')->driver();
        $session->put('erp_auth', [
            'roles' => [],
            'permissions' => ['tickets' => ['ver']],
            'allowed_vistas' => [8, 9, 10, 11],
        ]);
        $request->setLaravelSession($session);

        $views = app(TicketsController::class)->availableViews($request, $ticketId)->getData(true)['vistas'];
        $vista9 = collect($views)->firstWhere('idvista', 9);
        $vista11 = collect($views)->firstWhere('idvista', 11);
        $flowStatus = app(TicketsController::class)->flowStatus($request, $ticketId)->getData(true)['vistas'];
        $vista11Status = collect($flowStatus)->firstWhere('orden', 4);

        $this->assertTrue($vista9['disponible']);
        $this->assertTrue($vista11['disponible']);
        $this->assertSame('Parcial', $vista11Status['estado']);
    }

    public function test_nia_views_nine_and_eleven_are_entry_points_before_other_stages_are_completed(): void
    {
        Schema::table('ticket', function (Blueprint $table): void {
            $table->text('temp_data')->nullable();
        });
        DB::table('tipooperacion')->insert([
            'idtipoOperacion' => 13,
            'nomenclatura' => 'NIA',
            'detalle' => 'Instalación de accesorios',
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => 13,
        ]);
        foreach ([8, 9, 10, 11, 12, 13] as $index => $viewId) {
            DB::table('vista')->insert(['idvista' => $viewId, 'nombre' => 'Vista ' . $viewId]);
            DB::table('flujoregla')->insert([
                'flujo_idflujo' => $flowId,
                'vista_idvista' => $viewId,
                'orden' => $index + 1,
            ]);
        }
        $ticketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => 13,
            'estado' => 'Pendiente',
            'temp_data' => json_encode(['operation_13' => []]),
        ]);

        $request = Request::create('/modulos/tickets/' . $ticketId . '/vistas-disponibles', 'GET');
        $session = app('session')->driver();
        $session->put('erp_auth', [
            'roles' => [],
            'permissions' => ['tickets' => ['ver']],
            'allowed_vistas' => [8, 9, 10, 11, 12, 13],
        ]);
        $request->setLaravelSession($session);

        $availability = app(TicketsController::class)->availableViews($request, $ticketId)->getData(true);
        $views = $availability['vistas'];
        $vista9 = collect($views)->firstWhere('idvista', 9);
        $vista10 = collect($views)->firstWhere('idvista', 10);
        $vista11 = collect($views)->firstWhere('idvista', 11);

        $this->assertTrue($availability['isAccessoryInstallation']);
        $this->assertTrue($vista9['disponible']);
        $this->assertFalse($vista10['disponible']);
        $this->assertTrue($vista11['disponible']);
    }

    public function test_ticket_list_tracks_the_latest_cohort_stage_after_an_older_unit_completed_the_flow(): void
    {
        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NI',
            'detalle' => 'Nuevo Ingreso',
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
        ]);
        $viewNames = [
            1 => 'Asignación de placas y servicios',
            2 => 'Despacho',
            3 => 'Confirmación de equipamiento',
            4 => 'Confirmación de configuración de Equipo',
            5 => 'Confirmación de carga en sistema',
            6 => 'Confirmación de realización y pruebas',
            7 => 'Confirmación de información al cliente',
        ];
        $ruleIds = [];
        foreach ($viewNames as $vistaId => $name) {
            DB::table('vista')->insert([
                'idvista' => $vistaId,
                'nombre' => $name,
            ]);
            $ruleIds[$vistaId] = DB::table('flujoregla')->insertGetId([
                'flujo_idflujo' => $flowId,
                'vista_idvista' => $vistaId,
                'orden' => $vistaId,
            ]);
        }
        $ticketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'COT-COHORT',
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'En proceso',
        ]);
        foreach (range(1, 6) as $vistaId) {
            DB::table('historialflujo')->insert([
                'ticket_idticket' => $ticketId,
                'vista_idvista' => $vistaId,
                'flujoregla_idflujoregla' => $ruleIds[$vistaId],
                'resultado' => 'completado',
            ]);
        }
        DB::table('historialflujo')->insert([
            'ticket_idticket' => $ticketId,
            'vista_idvista' => 4,
            'flujoregla_idflujoregla' => $ruleIds[4],
            'resultado' => 'completado',
            'detalle' => 'Orden 4',
        ]);

        $displayInfo = app(TicketsService::class)->resolveTicketListDisplayInfo((object) [
            'idticket' => $ticketId,
            'tipo_operacion_id' => $operationId,
        ]);

        $this->assertSame('Confirmación de configuración de Equipo', $displayInfo['etapa_realizada']);
        $this->assertSame('Confirmación de carga en sistema', $displayInfo['etapa_pendiente']);
        $this->assertSame('Avance: 4 de 7', $displayInfo['fase_texto']);
    }

    public function test_ticket_list_marks_vista_six_partial_when_two_units_were_sent_and_three_remain(): void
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
            $table->string('usaRedMovil')->nullable();
        });
        Schema::create('detallecotizacion', function (Blueprint $table): void {
            $table->increments('iddetalleCotizacion');
            $table->string('cotizacion_nroCotizacion');
            $table->unsignedInteger('almacen_idalmacen');
            $table->unsignedInteger('cantidad');
        });

        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NI',
            'detalle' => 'Nuevo Ingreso',
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
        ]);
        $ruleIds = [];
        foreach ([
            1 => 'Asignación de placas y servicios',
            2 => 'Despacho',
            3 => 'Confirmación de equipamiento',
            4 => 'Confirmación de configuración de Equipo',
            5 => 'Confirmación de carga en sistema',
            6 => 'Confirmación de realización y pruebas',
            7 => 'Confirmación de información al cliente',
        ] as $vistaId => $name) {
            DB::table('vista')->insert(['idvista' => $vistaId, 'nombre' => $name]);
            $ruleIds[$vistaId] = DB::table('flujoregla')->insertGetId([
                'flujo_idflujo' => $flowId,
                'vista_idvista' => $vistaId,
                'orden' => $vistaId,
            ]);
        }

        DB::table('cotizacion')->insert([
            'nroCotizacion' => 'COT-PARTIAL',
            'batch_id' => 'GROUP-PARTIAL',
            'estado' => 'Pendiente',
        ]);
        $elementTypeId = DB::table('tipoelemento')->insertGetId(['nombre' => 'Equipo']);
        $warehouseId = DB::table('almacen')->insertGetId([
            'tipoElemento_idtipoElemento' => $elementTypeId,
            'usaRedMovil' => 'S',
        ]);
        $detailId = DB::table('detallecotizacion')->insertGetId([
            'cotizacion_nroCotizacion' => 'COT-PARTIAL',
            'almacen_idalmacen' => $warehouseId,
            'cantidad' => 5,
        ]);
        $ticketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'GROUP-PARTIAL',
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'En proceso',
            'temp_data' => json_encode([
                'persisted_units' => [
                    $detailId . ':0' => '2026-12-15 10:00:00',
                    $detailId . ':1' => '2026-12-15 10:00:00',
                ],
                'row_completion_users' => [6 => 'test-user'],
            ]),
        ]);
        foreach (range(1, 5) as $vistaId) {
            DB::table('historialflujo')->insert([
                'ticket_idticket' => $ticketId,
                'vista_idvista' => $vistaId,
                'flujoregla_idflujoregla' => $ruleIds[$vistaId],
                'resultado' => 'completado',
            ]);
        }

        $displayInfo = app(TicketsService::class)->resolveTicketListDisplayInfo((object) [
            'idticket' => $ticketId,
            'tipo_operacion_id' => $operationId,
        ]);

        $this->assertSame('Confirmación de realización y pruebas', $displayInfo['etapa_realizada']);
        $this->assertSame('Confirmación de información al cliente', $displayInfo['etapa_pendiente']);
        $this->assertSame('Avance: 6 de 7', $displayInfo['fase_texto']);
    }

    public function test_flow_status_marks_reentered_unit_partial_until_later_view_reconfirms_it(): void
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
            $table->string('usaRedMovil')->nullable();
        });
        Schema::create('detallecotizacion', function (Blueprint $table): void {
            $table->increments('iddetalleCotizacion');
            $table->string('cotizacion_nroCotizacion');
            $table->unsignedInteger('almacen_idalmacen');
            $table->unsignedInteger('cantidad');
        });

        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NI',
            'detalle' => 'Nuevo Ingreso',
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
                'persisted_units' => [
                    '100:0' => '2026-12-04 12:00:00',
                    '100:1' => '2026-12-04 12:00:00',
                    '100:2' => '2026-12-04 12:00:00',
                    '100:3' => '2026-12-04 12:00:00',
                    '100:4' => '2026-12-04 12:00:00',
                ],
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
            'usaRedMovil' => 'S',
        ]);
        $equipmentDetailId = DB::table('detallecotizacion')->insertGetId([
            'cotizacion_nroCotizacion' => 'COT-PARTIAL',
            'almacen_idalmacen' => $warehouseId,
            'cantidad' => 6,
        ]);
        DB::table('ticket')->where('idticket', $ticketId)->update([
            'temp_data' => json_encode([
                'persisted_units' => [
                    $equipmentDetailId . ':0' => '2026-12-04 12:00:00',
                    $equipmentDetailId . ':1' => '2026-12-04 12:00:00',
                    $equipmentDetailId . ':2' => '2026-12-04 12:00:00',
                    $equipmentDetailId . ':3' => '2026-12-04 12:00:00',
                    $equipmentDetailId . ':4' => '2026-12-04 12:00:00',
                ],
                'returned_equipment_units' => [
                    $equipmentDetailId . ':5' => ['status' => 'reingresado'],
                ],
            ]),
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
        $this->assertSame('Parcial', $vistas[2]['estado']);
        $this->assertSame(1, $vistas[2]['faltan']);
        $this->assertSame('test-user', $vistas[2]['usuario']);

        $availableViews = app(TicketsController::class)->availableViews($request, $ticketId)->getData(true)['vistas'];
        $this->assertSame('Parcial', $availableViews[2]['estado']);
        $this->assertFalse($availableViews[2]['completada']);
        $this->assertTrue($availableViews[2]['disponible']);
    }

    public function test_pending_unit_count_ignores_non_mobile_equipment_lines(): void
    {
        Schema::create('tipoelemento', function (Blueprint $table): void {
            $table->increments('idtipoElemento');
            $table->string('nombre');
        });
        Schema::create('almacen', function (Blueprint $table): void {
            $table->increments('idalmacen');
            $table->unsignedInteger('tipoElemento_idtipoElemento');
            $table->string('usaRedMovil')->nullable();
        });
        Schema::create('detallecotizacion', function (Blueprint $table): void {
            $table->increments('iddetalleCotizacion');
            $table->string('cotizacion_nroCotizacion');
            $table->unsignedInteger('almacen_idalmacen');
            $table->unsignedInteger('cantidad');
        });

        $operationId = DB::table('tipooperacion')->insertGetId(['nomenclatura' => 'NI']);
        $ticketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'COT-UNIT-COUNT',
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'En proceso',
        ]);
        DB::table('cotizacion')->insert([
            'nroCotizacion' => 'COT-UNIT-COUNT',
            'estado' => 'Pendiente',
        ]);
        $gpsTypeId = DB::table('tipoelemento')->insertGetId(['nombre' => 'Equipo GPS']);
        $videoTypeId = DB::table('tipoelemento')->insertGetId(['nombre' => 'Equipo Video']);
        $gpsWarehouseId = DB::table('almacen')->insertGetId([
            'tipoElemento_idtipoElemento' => $gpsTypeId,
            'usaRedMovil' => 'S',
        ]);
        $videoWarehouseId = DB::table('almacen')->insertGetId([
            'tipoElemento_idtipoElemento' => $videoTypeId,
            'usaRedMovil' => 'N',
        ]);
        $gpsDetailId = DB::table('detallecotizacion')->insertGetId([
            'cotizacion_nroCotizacion' => 'COT-UNIT-COUNT',
            'almacen_idalmacen' => $gpsWarehouseId,
            'cantidad' => 2,
        ]);
        foreach ([2, 2] as $quantity) {
            DB::table('detallecotizacion')->insert([
                'cotizacion_nroCotizacion' => 'COT-UNIT-COUNT',
                'almacen_idalmacen' => $videoWarehouseId,
                'cantidad' => $quantity,
            ]);
        }

        $ticket = (object) [
            'idticket' => $ticketId,
            'pedidoReferencia' => 'COT-UNIT-COUNT',
            'temp_data' => json_encode([
                'persisted_units' => [
                    $gpsDetailId . ':0' => '2026-12-10 10:00:00',
                    $gpsDetailId . ':1' => '2026-12-10 10:00:00',
                ],
            ]),
        ];
        $controller = app(TicketsController::class);
        $method = new \ReflectionMethod(TicketsController::class, 'pendingPartialEquipmentMissingCount');
        $method->setAccessible(true);

        $this->assertSame(0, $method->invoke($controller, $ticket));
    }

    public function test_flow_status_keeps_completed_vista_six_and_user_when_a_unit_is_excluded(): void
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
            $table->string('usaRedMovil')->nullable();
        });
        Schema::create('detallecotizacion', function (Blueprint $table): void {
            $table->increments('iddetalleCotizacion');
            $table->string('cotizacion_nroCotizacion');
            $table->unsignedInteger('almacen_idalmacen');
            $table->unsignedInteger('cantidad');
        });

        $operationId = DB::table('tipooperacion')->insertGetId(['nomenclatura' => 'NI']);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
        ]);
        DB::table('vista')->insert(['idvista' => 6, 'nombre' => 'Vista 6']);
        $ruleId = DB::table('flujoregla')->insertGetId([
            'flujo_idflujo' => $flowId,
            'vista_idvista' => 6,
            'orden' => 1,
        ]);
        $ticketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'COT-VISTA6-EXCLUSION',
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'En proceso',
        ]);
        DB::table('cotizacion')->insert([
            'nroCotizacion' => 'COT-VISTA6-EXCLUSION',
            'estado' => 'Pendiente',
        ]);
        DB::table('usuario')->insert(['usuario' => 'test-user']);
        $typeId = DB::table('tipoelemento')->insertGetId(['nombre' => 'Equipo']);
        $warehouseId = DB::table('almacen')->insertGetId([
            'tipoElemento_idtipoElemento' => $typeId,
            'usaRedMovil' => 'S',
        ]);
        $detailId = DB::table('detallecotizacion')->insertGetId([
            'cotizacion_nroCotizacion' => 'COT-VISTA6-EXCLUSION',
            'almacen_idalmacen' => $warehouseId,
            'cantidad' => 5,
        ]);
        $tempData = [
            'persisted_units' => [
                $detailId . ':0' => '2026-12-10 10:00:00',
                $detailId . ':1' => '2026-12-10 10:00:00',
                $detailId . ':2' => '2026-12-10 10:00:00',
                $detailId . ':3' => '2026-12-10 10:00:00',
            ],
            'vista6_excluded_assignments' => [
                'service|ABC-123' => [
                    'comment' => 'El cliente ya no requiere esta fila.',
                    'unit_keys' => [$detailId . ':4'],
                ],
            ],
        ];
        DB::table('ticket')->where('idticket', $ticketId)->update([
            'temp_data' => json_encode($tempData),
        ]);
        DB::table('historialflujo')->insert([
            'ticket_idticket' => $ticketId,
            'vista_idvista' => 6,
            'flujoregla_idflujoregla' => $ruleId,
            'resultado' => 'completado',
            'usuario_usuario' => 'test-user',
        ]);

        $ticketsService = \Mockery::mock(TicketsService::class)->makePartial();
        $ticketsService->shouldReceive('buildShowExtraData')->andReturn([]);
        $this->app->instance(TicketsService::class, $ticketsService);

        $request = Request::create('/modulos/tickets/' . $ticketId . '/flujo-estado', 'GET');
        $session = app('session')->driver();
        $session->put('erp_auth', ['roles' => ['admin']]);
        $request->setLaravelSession($session);

        $vista6 = app(TicketsController::class)->flowStatus($request, $ticketId)->getData(true)['vistas'][0];

        $this->assertSame('Realizado', $vista6['estado']);
        $this->assertTrue($vista6['resuelta']);
        $this->assertSame('test-user', $vista6['usuario']);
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

    public function test_persisted_completed_row_keeps_a_saved_view_partial(): void
    {
        $rule = (object) ['idflujoregla' => 10, 'vista_idvista' => 6];
        $method = new \ReflectionMethod(TicketsController::class, 'applyRowCompletionProgress');
        $method->setAccessible(true);

        $progress = $method->invoke(
            app(TicketsController::class),
            [10 => 'pendiente'],
            collect([$rule]),
            [6 => [
                'saved' => true,
                'total' => 1,
                'completed' => 0,
                'persistedCompleted' => 1,
                'missing' => 1,
            ]]
        );

        $this->assertSame('parcial', $progress[10]);
    }

    public function test_vista_five_with_only_csv_pending_rows_is_partial(): void
    {
        $rule = (object) ['idflujoregla' => 10, 'vista_idvista' => 5];
        $method = new \ReflectionMethod(TicketsController::class, 'applyRowCompletionProgress');
        $method->setAccessible(true);

        $progress = $method->invoke(
            app(TicketsController::class),
            [10 => 'pendiente'],
            collect([$rule]),
            [5 => [
                'saved' => true,
                'total' => 1,
                'completed' => 0,
                'missing' => 1,
                'pending' => 1,
            ]]
        );

        $this->assertSame('parcial', $progress[10]);
    }

    public function test_view_five_csv_only_confirmation_saves_partial_and_returns_to_ticket_list(): void
    {
        Schema::table('ticket', function (Blueprint $table): void {
            $table->text('temp_data')->nullable();
        });
        config(['locks.enabled' => false]);

        $operationId = DB::table('tipooperacion')->insertGetId(['nomenclatura' => 'NI']);
        $ticketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'COT-CSV',
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'En proceso',
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
        ]);
        foreach ([5, 6] as $vistaId) {
            DB::table('vista')->insert([
                'idvista' => $vistaId,
                'nombre' => 'Vista ' . $vistaId,
            ]);
            DB::table('flujoregla')->insert([
                'flujo_idflujo' => $flowId,
                'vista_idvista' => $vistaId,
                'orden' => $vistaId,
            ]);
        }

        $viewData = [
            'equipamiento' => [
                (object) [
                    'iddetalleCotizacion' => 100,
                    'cantidad' => 1,
                    'placas_seleccionadas' => ['ABC-123'],
                ],
            ],
            'componentAssignments' => [
                'products' => [],
                'sensors' => [[
                    'tipo_nombre' => 'Combustible',
                    'detailId' => '200',
                    'unitIndex' => 0,
                    'equipmentDetailId' => '100',
                    'equipmentIndex' => 0,
                    'key' => '200_0',
                    'producto' => 'Sensor de combustible',
                ]],
                'accessories' => [],
            ],
            'tempData' => [],
        ];
        $ticketsService = \Mockery::mock(TicketsService::class)->makePartial();
        $ticketsService->shouldReceive('buildShowExtraData')->andReturn($viewData);
        $ticketsService->shouldReceive('completeEquipmentUnitKeys')->andReturn(['100:0']);
        $this->app->instance(TicketsService::class, $ticketsService);

        $request = Request::create('/modulos/tickets/' . $ticketId . '/avanzar', 'POST', [
            'action' => 'complete',
            'current_vista_id' => 5,
            'row_completion_present' => '1',
            'row_completion' => [5 => ['100:0']],
            'comentario' => 'Pendiente el archivo CSV.',
        ]);
        $session = app('session')->driver();
        $session->put('erp_auth', [
            'usuario' => 'test-user',
            'roles' => ['admin'],
            'allowed_vistas' => [5, 6],
        ]);
        $request->setLaravelSession($session);
        $this->app->instance('request', $request);

        $programacionService = \Mockery::mock(\App\Services\OperacionesProgramacionService::class);
        $programacionService->shouldReceive('refreshPendingAssignmentStatus')->once()->with($ticketId);

        $response = app(TicketsController::class)->advance(
            $request,
            $ticketId,
            $programacionService
        );

        $this->assertSame(route('modules.tickets'), $response->getTargetUrl());
        $this->assertSame(
            'Avance parcial guardado. Las filas con combustible siguen pendientes hasta cargar sus archivos CSV.',
            $response->getSession()->get('success')
        );
        $this->assertSame(
            'Las filas con combustible permanecen pendientes hasta cargar sus archivos CSV.',
            $response->getSession()->get('warning')
        );
        $tempData = json_decode((string) DB::table('ticket')->where('idticket', $ticketId)->value('temp_data'), true);
        $this->assertSame([], $tempData['row_completion'][5]);
        $this->assertSame(['100:0'], $tempData['row_completion_pending'][5]);
        $this->assertTrue($tempData['row_completion_saved'][5]);
    }

    public function test_uploaded_fuel_csv_does_not_count_as_a_missing_file(): void
    {
        $fuelCsvService = app(\App\Services\TicketFuelCsvService::class);
        $requirements = [[
            'key' => '200_0',
            'equipmentUnitKey' => '100:0',
        ]];
        $files = $fuelCsvService->availableFiles(1, $requirements, [
            'combustible_csv' => [
                '200_0' => [
                    'path' => 'fc/fuel-table.csv',
                    'name' => 'fuel-table.csv',
                ],
            ],
        ]);

        $this->assertSame([], $fuelCsvService->missingEquipmentUnitKeys($requirements, $files));
    }


    public function test_unconfirmed_later_view_uses_default_completed_rows_to_detect_partial_progress(): void
    {
        $rule = (object) ['idflujoregla' => 10, 'vista_idvista' => 3];
        $method = new \ReflectionMethod(TicketsController::class, 'applyRowCompletionProgress');
        $method->setAccessible(true);

        $progress = $method->invoke(
            app(TicketsController::class),
            [10 => 'completado'],
            collect([$rule]),
            [3 => ['saved' => false, 'total' => 5, 'completed' => 3, 'missing' => 2]]
        );

        $this->assertSame('parcial', $progress[10]);
    }

    public function test_unconfirmed_views_reopen_for_an_unpersisted_equipment_cohort(): void
    {
        $rules = collect([
            (object) ['idflujoregla' => 1, 'vista_idvista' => 1, 'orden' => 1],
            (object) ['idflujoregla' => 2, 'vista_idvista' => 2, 'orden' => 2],
            (object) ['idflujoregla' => 3, 'vista_idvista' => 3, 'orden' => 3],
            (object) ['idflujoregla' => 4, 'vista_idvista' => 4, 'orden' => 4],
            (object) ['idflujoregla' => 5, 'vista_idvista' => 5, 'orden' => 5],
            (object) ['idflujoregla' => 6, 'vista_idvista' => 6, 'orden' => 6],
        ]);
        $snapshots = [
            1 => ['saved' => true, 'total' => 1, 'completed' => 1, 'missing' => 0],
            2 => ['saved' => true, 'total' => 1, 'completed' => 1, 'missing' => 0],
            3 => ['saved' => true, 'total' => 1, 'completed' => 1, 'missing' => 0],
            4 => ['saved' => false, 'total' => 1, 'completed' => 1, 'missing' => 0],
            5 => ['saved' => false, 'total' => 1, 'completed' => 1, 'missing' => 0],
            6 => ['saved' => false, 'total' => 1, 'completed' => 1, 'missing' => 0],
        ];
        $controller = app(TicketsController::class);
        $progressMethod = new \ReflectionMethod(TicketsController::class, 'applyRowCompletionProgress');
        $progressMethod->setAccessible(true);
        $progress = $progressMethod->invoke(
            $controller,
            array_fill_keys(range(1, 6), 'completado'),
            $rules,
            $snapshots,
            1
        );

        $this->assertSame('completado', $progress[3]);
        $this->assertSame('pendiente', $progress[4]);
        $this->assertSame('pendiente', $progress[5]);
        $this->assertSame('pendiente', $progress[6]);

        $nextRuleMethod = new \ReflectionMethod(TicketsController::class, 'resolveNextAvailableRule');
        $nextRuleMethod->setAccessible(true);
        $nextRule = $nextRuleMethod->invoke(
            $controller,
            $rules[2],
            $rules,
            $progress,
            [1, 2, 3, 4, 5, 6],
            true,
            42,
            'admin'
        );

        $this->assertSame(4, (int) $nextRule->vista_idvista);
    }

    public function test_vista_six_and_seven_remain_available_for_a_partial_unit_cohort(): void
    {
        $rules = collect([
            (object) ['idflujoregla' => 40, 'vista_idvista' => 4],
            (object) ['idflujoregla' => 50, 'vista_idvista' => 5],
            (object) ['idflujoregla' => 60, 'vista_idvista' => 6],
            (object) ['idflujoregla' => 70, 'vista_idvista' => 7],
        ]);
        $method = new \ReflectionMethod(TicketsController::class, 'isViewEligibleForTicket');
        $method->setAccessible(true);
        $controller = app(TicketsController::class);
        $progress = [40 => 'parcial', 50 => 'completado', 60 => 'pendiente', 70 => 'pendiente'];
        $ticket = (object) [
            'temp_data' => json_encode([
                'row_completion_saved' => [5 => true],
                'row_completion' => [5 => ['100:0']],
            ]),
        ];

        $this->assertTrue($method->invoke($controller, $rules[2], $rules, $progress, $ticket, 1));

        $progress[50] = 'parcial';
        $this->assertFalse($method->invoke($controller, $rules[2], $rules, $progress, $ticket, 1));

        $progress[40] = 'completado';
        $this->assertTrue($method->invoke($controller, $rules[2], $rules, $progress, $ticket, 1));

        $progress[50] = 'completado';
        $progress[40] = 'pendiente';
        $this->assertFalse($method->invoke($controller, $rules[2], $rules, $progress, $ticket, 1));

        $progress[40] = 'parcial';
        $this->assertTrue($method->invoke($controller, $rules[2], $rules, $progress, $ticket, 1));

        $ticket->temp_data = json_encode([
            'persisted_units' => ['100:0' => '2026-12-10 10:00:00'],
        ]);
        $this->assertTrue($method->invoke($controller, $rules[3], $rules, $progress, $ticket, 1));
    }

    public function test_saving_row_progress_persists_the_checked_rows_per_view(): void
    {
        Schema::table('ticket', function (Blueprint $table): void {
            $table->text('temp_data')->nullable();
        });
        $operationId = DB::table('tipooperacion')->insertGetId(['nomenclatura' => 'NI']);
        $ticketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'En proceso',
        ]);
        $request = Request::create('/modulos/tickets/' . $ticketId . '/avanzar?return_to=dispatch', 'POST', [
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
        Schema::create('contacto', function (Blueprint $table): void {
            $table->increments('idcontacto');
            $table->string('cliente_idcliente');
            $table->unsignedInteger('tipoContacto_idtipoContacto');
        });
        Schema::create('operacion', function (Blueprint $table): void {
            $table->increments('idoperacion');
            $table->unsignedInteger('ticket_idticket');
            $table->string('estado')->nullable();
        });
        config(['locks.enabled' => false]);

        $operationId = DB::table('tipooperacion')->insertGetId(['nomenclatura' => 'NI']);
        $ticketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'COT-PARTIAL',
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'Pendiente',
        ]);
        DB::table('cotizacion')->insert([
            'nroCotizacion' => 'COT-PARTIAL',
            'estado' => 'Pendiente',
            'cliente_idcliente' => 'CLIENTE-1',
        ]);
        DB::table('contacto')->insert([
            'idcontacto' => 42,
            'cliente_idcliente' => 'CLIENTE-1',
            'tipoContacto_idtipoContacto' => 1,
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
        $nextViewId = $viewId + 1;
        DB::table('vista')->insert([
            'idvista' => $nextViewId,
            'nombre' => 'Despacho',
        ]);
        DB::table('flujoregla')->insert([
            'flujo_idflujo' => $flowId,
            'vista_idvista' => $nextViewId,
            'orden' => 2,
        ]);
        $viewData = [
            'equipamiento' => [
                (object) [
                    'iddetalleCotizacion' => 100,
                    'cantidad' => 2,
                    'availableImeis' => ['IMEI-1', 'IMEI-2'],
                    'placas_seleccionadas' => ['ABC-123', ''],
                    'operadores_seleccionados' => ['7', ''],
                ],
            ],
            'vehiculosExistentes' => [
                (object) ['placa' => 'ABC-123'],
                (object) ['placa' => 'XYZ-456'],
            ],
        ];
        $ticketsService = \Mockery::mock(TicketsService::class)->makePartial();
        $ticketsService->shouldReceive('buildShowExtraData')->andReturn($viewData);
        $ticketsService->shouldReceive('completeEquipmentUnitKeys')->andReturn(['100:0', '100:1']);
        $ticketsService->shouldReceive('ensureOperationForCompletedVista1')->times(3)->with($ticketId)->andReturn(1);
        $this->app->instance(TicketsService::class, $ticketsService);
        $clienteService = \Mockery::mock(\App\Services\ClienteService::class);
        $clienteService->shouldReceive('getAllowedContactTypes')->andReturn(['*']);
        $this->app->instance(\App\Services\ClienteService::class, $clienteService);

        $request = Request::create('/modulos/tickets/' . $ticketId . '/avanzar?return_to=dispatch', 'POST', [
            'action' => 'complete',
            'current_vista_id' => $viewId,
            'row_completion_present' => '1',
            'row_completion' => [$viewId => ['100:0']],
            'placas' => ['100' => [0 => 'ABC-123']],
            'operadores' => ['100' => [0 => '7']],
        ]);
        $session = app('session')->driver();
        $session->put('erp_auth', [
            'usuario' => 'test-user',
            'roles' => [],
            'permissions' => ['tickets' => ['ver']],
            'allowed_vistas' => [$viewId],
        ]);
        $request->setLaravelSession($session);
        $this->app->instance('request', $request);

        $firstResponse = app(TicketsController::class)->advance(
            $request,
            $ticketId,
            app(\App\Services\OperacionesProgramacionService::class)
        );

        $this->assertSame(
            route('modules.almacen.despacho.index'),
            $firstResponse->getTargetUrl()
        );
        $this->assertSame('En proceso', DB::table('ticket')->where('idticket', $ticketId)->value('estado'));
        $this->assertSame('completado', DB::table('historialflujo')
            ->where('ticket_idticket', $ticketId)
            ->where('flujoregla_idflujoregla', $ruleId)
            ->value('resultado'));
        $tempData = json_decode((string) DB::table('ticket')->where('idticket', $ticketId)->value('temp_data'), true);
        $this->assertSame(['100:0'], $tempData['row_completion'][1]);

        $pendingRequest = Request::create('/modulos/tickets/' . $ticketId . '/avanzar', 'POST', [
            'action' => 'partial_save',
            'current_vista_id' => $viewId,
            'row_completion_present' => '1',
            'row_completion' => [$viewId => ['100:0']],
            'imeis' => [100 => [1 => 'IMEI-2']],
            'placas' => [100 => [1 => 'XYZ-456']],
            'operadores' => [100 => [1 => '7']],
            'contacto_idcontacto' => 42,
            'referencia_cliente' => [
                'fecha_inicio' => '',
                'fecha_fin' => '',
                'ubicacion' => '',
                'latitud' => '',
                'longitud' => '',
            ],
        ]);
        $pendingRequest->setLaravelSession($session);
        $this->app->instance('request', $pendingRequest);

        $pendingResponse = app(TicketsController::class)->advance(
            $pendingRequest,
            $ticketId,
            app(\App\Services\OperacionesProgramacionService::class)
        );

        $this->assertSame(route('modules.tickets'), $pendingResponse->getTargetUrl(), (string) session('error'));
        $this->assertSame(42, DB::table('ticket')->where('idticket', $ticketId)->value('contacto_idcontacto'));
        $tempData = json_decode((string) DB::table('ticket')->where('idticket', $ticketId)->value('temp_data'), true);
        $this->assertSame('IMEI-2', $tempData['imeis'][100][1]);

        $session->put('erp_auth.allowed_vistas', [$viewId, $nextViewId]);
        $continuationRequest = Request::create('/modulos/tickets/' . $ticketId . '/avanzar?return_to=dispatch', 'POST', [
            'action' => 'partial_save',
            'current_vista_id' => $viewId,
            'row_completion_present' => '1',
            'row_completion' => [$viewId => ['100:0', '100:1']],
            'imeis' => [100 => [1 => 'IMEI-2']],
            'placas' => [100 => [1 => 'XYZ-456']],
            'operadores' => [100 => [1 => '7']],
        ]);
        $continuationRequest->setLaravelSession($session);
        $this->app->instance('request', $continuationRequest);

        $continuationResponse = app(TicketsController::class)->advance(
            $continuationRequest,
            $ticketId,
            app(\App\Services\OperacionesProgramacionService::class)
        );

        $this->assertSame(route('modules.almacen.despacho.index'), $continuationResponse->getTargetUrl(), (string) session('error'));
    }

    public function test_confirming_a_view_persists_its_checked_rows(): void
    {
        Schema::table('ticket', function (Blueprint $table): void {
            $table->text('temp_data')->nullable();
        });
        $operationId = DB::table('tipooperacion')->insertGetId(['nomenclatura' => 'NI']);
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

    public function test_vista_four_confirmation_keeps_unchecked_rows_partial_instead_of_returning_them(): void
    {
        Schema::table('ticket', function (Blueprint $table): void {
            $table->text('temp_data')->nullable();
        });
        config(['locks.enabled' => false]);

        $operationId = DB::table('tipooperacion')->insertGetId(['nomenclatura' => 'NI']);
        $ticketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'COT-RETURN',
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'En proceso',
            'temp_data' => json_encode([
                'imeis' => ['100' => [0 => 'IMEI-1', 1 => 'IMEI-2']],
                'placas' => ['100' => [0 => 'PLATE-1', 1 => 'PLATE-2']],
                'numeros' => ['100' => [0 => '555000001', 1 => '555000002']],
                'operadores' => ['100' => [0 => '1', 1 => '1']],
                'row_completion' => [
                    1 => ['100:0', '100:1'],
                    2 => ['100:0', '100:1'],
                    3 => ['100:0', '100:1'],
                    4 => ['100:0'],
                ],
                'row_completion_saved' => [1 => true, 2 => true, 3 => true, 4 => true],
                'row_completion_users' => [
                    1 => 'view-one-user',
                    2 => 'view-two-user',
                    3 => 'view-three-user',
                    4 => 'view-four-user',
                ],
                'comentario_vista4' => 'Comentario previo',
            ]),
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
        ]);
        foreach ([
            1 => 'Asignación',
            2 => 'Despacho',
            3 => 'Equipamiento',
            4 => 'Recepción',
        ] as $vistaId => $name) {
            DB::table('vista')->insert([
                'idvista' => $vistaId,
                'nombre' => $name,
            ]);
            $ruleIds[$vistaId] = DB::table('flujoregla')->insertGetId([
                'flujo_idflujo' => $flowId,
                'vista_idvista' => $vistaId,
                'orden' => $vistaId,
            ]);
            if ($vistaId < 4) {
                DB::table('historialflujo')->insert([
                    'ticket_idticket' => $ticketId,
                    'vista_idvista' => $vistaId,
                    'flujoregla_idflujoregla' => $ruleIds[$vistaId],
                    'resultado' => 'completado',
                    'usuario_usuario' => 'test-user',
                ]);
            }
        }

        $viewData = [
            'equipamiento' => [
                (object) [
                    'iddetalleCotizacion' => 100,
                    'cantidad' => 2,
                    'availableImeis' => ['IMEI-1', 'IMEI-2'],
                ],
            ],
            'tempData' => [],
            'componentAssignments' => ['products' => [], 'sensors' => [], 'accessories' => []],
            'vehiculosExistentes' => [
                ['placa' => 'PLATE-1'],
                ['placa' => 'PLATE-2'],
            ],
            'numerosTelefonicos' => [
                ['numeroTelefonico' => '555000001'],
                ['numeroTelefonico' => '555000002'],
            ],
        ];
        $ticketsService = \Mockery::mock(TicketsService::class)->makePartial();
        $ticketsService->shouldReceive('buildShowExtraData')->andReturn($viewData);
        $ticketsService->shouldReceive('completeEquipmentUnitKeys')->andReturn(['100:0', '100:1']);
        $this->app->instance(TicketsService::class, $ticketsService);

        $request = Request::create('/modulos/tickets/' . $ticketId . '/avanzar', 'POST', [
            'action' => 'complete',
            'current_vista_id' => 4,
            'row_completion_present' => '1',
            'row_completion' => [4 => ['100:0']],
            'comentario' => 'La fila 2 requiere corregir el IMEI.',
        ]);
        $session = app('session')->driver();
        $session->put('erp_auth', [
            'usuario' => 'test-user',
            'roles' => ['admin'],
        ]);
        $request->setLaravelSession($session);
        $this->app->instance('request', $request);

        $response = app(TicketsController::class)->advance(
            $request,
            $ticketId,
            app(\App\Services\OperacionesProgramacionService::class)
        );

        $this->assertSame(
            route('modules.tickets'),
            $response->getTargetUrl()
        );
        $tempData = json_decode((string) DB::table('ticket')->where('idticket', $ticketId)->value('temp_data'), true);
        $this->assertSame(['100:0'], $tempData['row_completion'][4]);
        $this->assertSame('test-user', $tempData['row_completion_users'][4]);
        $this->assertSame('La fila 2 requiere corregir el IMEI.', $tempData['comentario_vista4']);
        $this->assertArrayNotHasKey('100:1', $tempData['returned_equipment_units'] ?? []);
        $this->assertSame('completado', DB::table('historialflujo')
            ->where('ticket_idticket', $ticketId)
            ->where('flujoregla_idflujoregla', $ruleIds[2])
            ->orderByDesc('idhistorialflujo')
            ->value('resultado'));

        $session->flush();
        $session->put('erp_auth', [
            'usuario' => 'test-user',
            'roles' => ['admin'],
        ]);
        $vista5Id = DB::table('vista')->insertGetId(['nombre' => 'Carga en sistema']);
        DB::table('flujoregla')->insert([
            'flujo_idflujo' => $flowId,
            'vista_idvista' => $vista5Id,
            'orden' => 5,
        ]);
        $completeRequest = Request::create('/modulos/tickets/' . $ticketId . '/avanzar', 'POST', [
            'action' => 'partial_save',
            'current_vista_id' => 4,
            'row_completion_present' => '1',
            'row_completion' => [4 => ['100:0', '100:1']],
            'comentario' => 'Completar el segundo vehículo.',
        ]);
        $completeRequest->setLaravelSession($session);
        $this->app->instance('request', $completeRequest);
        $this->assertSame('partial_save', $completeRequest->input('action'));
        $completeResponse = app(TicketsController::class)->advance(
            $completeRequest,
            $ticketId,
            app(\App\Services\OperacionesProgramacionService::class)
        );
        $this->assertSame(
            route('modules.tickets'),
            $completeResponse->getTargetUrl(),
            (string) session('error')
        );
        $this->assertSame(
            'Todas las filas quedaron confirmadas.',
            $completeResponse->getSession()->get('success')
        );

        $returnRequest = Request::create('/modulos/tickets/' . $ticketId . '/avanzar', 'POST', [
            'action' => 'back_to_2',
            'current_vista_id' => 4,
            'row_completion_present' => '1',
            'row_completion' => [4 => ['100:0']],
            'return_rows' => ['100:1'],
            'comentario' => 'La segunda fila requiere corrección.',
        ]);
        $returnRequest->setLaravelSession($session);
        $this->app->instance('request', $returnRequest);
        $returnResponse = app(TicketsController::class)->advance(
            $returnRequest,
            $ticketId,
            app(\App\Services\OperacionesProgramacionService::class)
        );
        $this->assertSame(
            route('modules.tickets.show.vista', [
                'ticketId' => $ticketId,
                'vistaId' => 3,
                'partial' => '1',
            ]),
            $returnResponse->getTargetUrl()
        );
        $tempData = json_decode((string) DB::table('ticket')->where('idticket', $ticketId)->value('temp_data'), true);
        $this->assertSame(
            'La segunda fila requiere corrección.',
            $tempData['comentario_devolucion_vista4']
        );

        $vista3ReturnRequest = Request::create('/modulos/tickets/' . $ticketId . '/avanzar', 'POST', [
            'action' => 'back_to_2',
            'current_vista_id' => 3,
            'row_completion_present' => '1',
            'row_completion' => [3 => ['100:0']],
            'return_rows' => ['100:0'],
            'comentario' => 'Enviar la fila corregida a Despacho.',
        ]);
        $vista3ReturnRequest->setLaravelSession($session);
        $this->app->instance('request', $vista3ReturnRequest);
        $vista3ReturnResponse = app(TicketsController::class)->advance(
            $vista3ReturnRequest,
            $ticketId,
            app(\App\Services\OperacionesProgramacionService::class)
        );
        $this->assertSame(
            route('modules.tickets.show.vista', [
                'ticketId' => $ticketId,
                'vistaId' => 2,
                'partial' => '1',
            ]),
            $vista3ReturnResponse->getTargetUrl()
        );
        $tempData = json_decode((string) DB::table('ticket')->where('idticket', $ticketId)->value('temp_data'), true);
        $this->assertSame(
            'Enviar la fila corregida a Despacho.',
            $tempData['comentario_devolucion_vista3']
        );
        $this->assertSame(
            'La segunda fila requiere corrección.',
            $tempData['comentario_devolucion_vista4']
        );
    }

    public function test_partial_progress_is_shown_as_the_last_stage_without_counting_as_completed(): void
    {
        $operationId = DB::table('tipooperacion')->insertGetId(['nomenclatura' => 'NI']);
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
            'nomenclatura' => 'NI',
            'detalle' => 'Nuevo Ingreso',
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

    public function test_regressing_to_a_completed_stage_clears_later_progress_and_preserves_audit_history(): void
    {
        Schema::table('ticket', function (Blueprint $table): void {
            $table->text('temp_data')->nullable();
        });

        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NI',
            'detalle' => 'Nuevo Ingreso',
        ]);
        $ticketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'En proceso',
            'temp_data' => json_encode([
                'row_completion' => [2 => ['unit-2'], 3 => ['unit-3'], 5 => ['unit-5']],
                'row_completion_saved' => [2 => true, 3 => true, 5 => true],
                'row_completion_users' => [2 => 'operador', 3 => 'operador', 5 => 'operador'],
                'comentario' => 'Comentario de vista 2',
                'comentarios' => [1 => 'Vista 2', 2 => 'Vista 5', 3 => 'Vista 6'],
                'comentario_vista3' => 'Vista 3',
                'comentario_vista4' => 'Vista 4',
                'credenciales' => ['10' => ['usuario' => 'cliente']],
                'returned_equipment_units' => ['10:0' => ['status' => 'returned']],
            ]),
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
        ]);

        $ruleIds = [];
        foreach (range(1, 6) as $viewId) {
            DB::table('vista')->insert(['idvista' => $viewId, 'nombre' => 'Vista ' . $viewId]);
            $ruleIds[$viewId] = DB::table('flujoregla')->insertGetId([
                'flujo_idflujo' => $flowId,
                'vista_idvista' => $viewId,
                'orden' => $viewId,
            ]);
        }
        foreach ([2, 3, 4, 5] as $viewId) {
            DB::table('historialflujo')->insert([
                'ticket_idticket' => $ticketId,
                'vista_idvista' => $viewId,
                'flujoregla_idflujoregla' => $ruleIds[$viewId],
                'usuario_usuario' => 'operador',
                'resultado' => 'completado',
            ]);
        }

        $request = Request::create('/modulos/tickets/' . $ticketId . '/vistas/2/regresar', 'POST');
        $session = app('session')->driver();
        $session->put('erp_auth', [
            'usuario' => 'operador',
            'roles' => ['operador'],
            'permissions' => ['tickets' => ['ver', 'regresar']],
            'allowed_vistas' => [5],
        ]);
        $request->setLaravelSession($session);
        app()->instance('request', $request);
        config(['locks.enabled' => false]);

        $response = app(TicketsController::class)->regressToView($request, $ticketId, 2);

        $this->assertSame(route('modules.tickets'), $response->getData(true)['url']);
        $this->assertSame('Se regresó correctamente.', $request->session()->get('success'));
        $savedData = json_decode((string) DB::table('ticket')->where('idticket', $ticketId)->value('temp_data'), true);
        $this->assertSame(['unit-2'], $savedData['row_completion'][2]);
        $this->assertArrayNotHasKey(3, $savedData['row_completion']);
        $this->assertArrayNotHasKey(5, $savedData['row_completion_saved']);
        $this->assertSame('Comentario de vista 2', $savedData['comentario']);
        $this->assertSame([1 => 'Vista 2'], $savedData['comentarios']);
        $this->assertArrayNotHasKey('comentario_vista3', $savedData);
        $this->assertArrayNotHasKey('comentario_vista4', $savedData);
        $this->assertArrayNotHasKey('credenciales', $savedData);
        $this->assertArrayNotHasKey('returned_equipment_units', $savedData);
        $this->assertSame(8, DB::table('historialflujo')->where('ticket_idticket', $ticketId)->count());
        foreach ([3, 4, 5, 6] as $viewId) {
            $this->assertDatabaseHas('historialflujo', [
                'ticket_idticket' => $ticketId,
                'vista_idvista' => $viewId,
                'resultado' => 'pendiente',
                'detalle' => 'Etapa reiniciada desde Vista 2',
            ]);
        }

        try {
            app(TicketsController::class)->regressToView($request, $ticketId, 2);
            $this->fail('A second regression should not be available without new later progress.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->assertSame(8, DB::table('historialflujo')->where('ticket_idticket', $ticketId)->count());
    }

    public function test_regression_clears_only_pending_units_and_preserves_units_already_sent(): void
    {
        Storage::fake('local');
        Schema::create('evidencia', function (Blueprint $table): void {
            $table->increments('iddetTecnicoInstalacion');
            $table->string('csv')->nullable();
        });

        Schema::table('ticket', function (Blueprint $table): void {
            $table->text('temp_data')->nullable();
        });

        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NI',
            'detalle' => 'Nuevo Ingreso',
        ]);
        $ticketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'En proceso',
            'temp_data' => json_encode([
                'persisted_pedido_id' => 'PED-1',
                'persisted_units' => ['10:0' => '2026-12-11 12:00:00'],
                'row_completion' => [
                    2 => ['10:0', '10:1'],
                    3 => ['10:0', '10:1'],
                    4 => ['10:0', '10:1'],
                    5 => ['10:0', '10:1'],
                    6 => ['service-20|PLATE-0', 'service-21|PLATE-1'],
                ],
                'row_completion_saved' => [2 => true, 3 => true, 4 => true, 5 => true, 6 => true],
                'row_completion_users' => [2 => 'operador', 3 => 'operador', 4 => 'operador', 5 => 'operador', 6 => 'operador'],
                'imeis' => [10 => [0 => 'IMEI-0', 1 => 'IMEI-1']],
                'component_imeis' => [20 => [0 => 'COMP-IMEI-0'], 21 => [0 => 'COMP-IMEI-1']],
                'placas' => [10 => [0 => 'PLATE-0', 1 => 'PLATE-1']],
                'numeros' => [10 => [0 => '555-0', 1 => '555-1']],
                'operadores' => [10 => [0 => 'OP-0', 1 => 'OP-1']],
                'planes' => [10 => [0 => ['20_0'], 1 => ['21_0']]],
                'returned_equipment_units' => [
                    '10:0' => ['status' => 'aprobado'],
                    '10:1' => ['status' => 'returned'],
                ],
                'credenciales' => [
                    '20' => ['usuario' => 'persistida'],
                    '21' => ['usuario' => 'pendiente'],
                ],
                'combustible_csv' => [
                    '20_0' => ['path' => 'fc/persisted.csv'],
                    '21_0' => ['path' => 'fc/pending.csv'],
                ],
                'comentario' => 'Comentario de Vista 2',
                'comentarios' => [1 => 'Comentario de Vista 2', 2 => 'Vista 5', 3 => 'Vista 6'],
                'comentario_vista3' => 'Vista 3',
                'comentario_vista4' => 'Vista 4',
            ]),
        ]);
        Storage::disk('local')->put('fc/persisted.csv', 'persisted');
        Storage::disk('local')->put('fc/pending.csv', 'pending');
        DB::table('evidencia')->insert([
            ['csv' => 'fc/persisted.csv'],
            ['csv' => 'fc/pending.csv'],
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
        ]);
        $ruleIds = [];
        foreach (range(2, 6) as $viewId) {
            DB::table('vista')->insert(['idvista' => $viewId, 'nombre' => 'Vista ' . $viewId]);
            $ruleIds[$viewId] = DB::table('flujoregla')->insertGetId([
                'flujo_idflujo' => $flowId,
                'vista_idvista' => $viewId,
                'orden' => $viewId,
            ]);
            DB::table('historialflujo')->insert([
                'ticket_idticket' => $ticketId,
                'vista_idvista' => $viewId,
                'flujoregla_idflujoregla' => $ruleIds[$viewId],
                'usuario_usuario' => 'operador',
                'resultado' => 'completado',
            ]);
        }

        $request = Request::create('/modulos/tickets/' . $ticketId . '/vistas/2/regresar', 'POST');
        $session = app('session')->driver();
        $session->put('erp_auth', [
            'usuario' => 'operador',
            'roles' => ['operador'],
            'permissions' => ['tickets' => ['ver', 'regresar']],
            'allowed_vistas' => [2, 3],
        ]);
        $request->setLaravelSession($session);
        app()->instance('request', $request);
        config(['locks.enabled' => false]);

        $response = app(TicketsController::class)->regressToView($request, $ticketId, 2);
        $this->assertSame(route('modules.tickets'), $response->getData(true)['url']);

        $savedData = json_decode((string) DB::table('ticket')->where('idticket', $ticketId)->value('temp_data'), true);
        $this->assertSame('PED-1', $savedData['persisted_pedido_id']);
        $this->assertSame(['10:0' => '2026-12-11 12:00:00'], $savedData['persisted_units']);
        $this->assertSame(['10:0', '10:1'], $savedData['row_completion'][2]);
        foreach ([3, 4, 5, 6] as $viewId) {
            $this->assertArrayNotHasKey($viewId, $savedData['row_completion']);
            $this->assertArrayNotHasKey($viewId, $savedData['row_completion_saved']);
        }
        $this->assertSame([0 => 'IMEI-0', 1 => 'IMEI-1'], $savedData['imeis'][10]);
        $this->assertSame([
            20 => [0 => 'COMP-IMEI-0'],
            21 => [0 => 'COMP-IMEI-1'],
        ], $savedData['component_imeis']);
        $this->assertSame([0 => 'PLATE-0', 1 => 'PLATE-1'], $savedData['placas'][10]);
        $this->assertSame(['10:0' => ['status' => 'aprobado']], $savedData['returned_equipment_units']);
        $this->assertSame(['20' => ['usuario' => 'persistida']], $savedData['credenciales']);
        $this->assertSame([
            '20_0' => ['path' => 'fc/persisted.csv'],
        ], $savedData['combustible_csv']);
        $this->assertSame('Comentario de Vista 2', $savedData['comentario']);
        $this->assertSame([1 => 'Comentario de Vista 2'], $savedData['comentarios']);
        $this->assertArrayNotHasKey('comentario_vista3', $savedData);
        $this->assertArrayNotHasKey('comentario_vista4', $savedData);
        Storage::disk('local')->assertExists('fc/persisted.csv');
        Storage::disk('local')->assertMissing('fc/pending.csv');
        $this->assertSame('fc/persisted.csv', DB::table('evidencia')->where('csv', 'fc/persisted.csv')->value('csv'));
        $this->assertSame(1, DB::table('evidencia')->whereNull('csv')->count());
        $this->assertSame(9, DB::table('historialflujo')->where('ticket_idticket', $ticketId)->count());
        foreach ([3, 4, 5, 6] as $viewId) {
            $this->assertDatabaseHas('historialflujo', [
                'ticket_idticket' => $ticketId,
                'vista_idvista' => $viewId,
                'resultado' => 'pendiente',
                'detalle' => 'Etapa reiniciada desde Vista 2',
            ]);
        }
    }

    public function test_fuel_csv_sync_uses_programmed_detail_id_for_sensor_requirement(): void
    {
        Schema::create('operacion', function (Blueprint $table): void {
            $table->increments('idoperacion');
            $table->unsignedInteger('ticket_idticket');
        });
        Schema::create('detalleOperacion', function (Blueprint $table): void {
            $table->increments('iddetalleOperacion');
            $table->unsignedInteger('operacion_idoperacion');
            $table->unsignedInteger('detalleCotizacion_iddetalleCotizacion');
            $table->string('vehiculo_placa');
        });
        Schema::create('evidencia', function (Blueprint $table): void {
            $table->increments('iddetTecnicoInstalacion');
            $table->unsignedInteger('detalleOperacion_iddetalleOperacion');
            $table->string('descripcion');
            $table->string('csv')->nullable();
        });

        $ticketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => 1,
            'estado' => 'En proceso',
        ]);
        $operationId = DB::table('operacion')->insertGetId([
            'ticket_idticket' => $ticketId,
        ]);
        DB::table('detalleOperacion')->insert([
            'iddetalleOperacion' => 39,
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 3245,
            'vehiculo_placa' => 'C1E939',
        ]);

        $viewData = [
            'equipamiento' => [
                (object) [
                    'iddetalleCotizacion' => 3243,
                    'placas_seleccionadas' => ['C1E939'],
                ],
            ],
            'tempData' => [
                'placas' => [3243 => [0 => 'C1E939']],
            ],
            'componentAssignments' => [
                'sensors' => [
                    [
                        'key' => '3244_1',
                        'detailId' => '3244',
                        'unitIndex' => 1,
                        'equipmentDetailId' => '3243',
                        'equipmentIndex' => 0,
                        'producto' => 'SENSOR DE COMBUSTIBLE',
                        'tipo_nombre' => 'Sensor de Combustible',
                    ],
                ],
                'accessories' => [],
            ],
            'programmedAssignments' => [
                [
                    'completion_key' => '3243:0',
                    'unit_key' => '3243:0',
                    'detail_ids' => [39],
                    'service_ids' => [3245],
                    'plate' => 'C1E939',
                ],
            ],
        ];

        $fuelCsvService = app(TicketFuelCsvService::class);
        $requirements = $fuelCsvService->requirements($viewData);
        $this->assertSame([39], $requirements[0]['detailIds']);

        $fuelCsvService->syncPendingEvidence($ticketId, $requirements, [
            'combustible_csv' => [
                '3244_1' => ['path' => 'fc/CEI-939.csv'],
            ],
        ]);

        $this->assertDatabaseHas('evidencia', [
            'detalleOperacion_iddetalleOperacion' => 39,
            'descripcion' => 'Tabla combustible 3244_1',
            'csv' => 'fc/CEI-939.csv',
        ]);
    }

    public function test_regression_is_blocked_when_all_units_have_already_been_sent(): void
    {
        Schema::table('ticket', function (Blueprint $table): void {
            $table->text('temp_data')->nullable();
        });

        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NI',
            'detalle' => 'Nuevo Ingreso',
        ]);
        $ticketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'En proceso',
            'temp_data' => json_encode([
                'persisted_units' => ['10:0' => 'now', '10:1' => 'now'],
                'row_completion' => [2 => ['10:0', '10:1']],
            ]),
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
        ]);
        foreach ([2, 3] as $viewId) {
            DB::table('vista')->insert(['idvista' => $viewId, 'nombre' => 'Vista ' . $viewId]);
            $ruleId = DB::table('flujoregla')->insertGetId([
                'flujo_idflujo' => $flowId,
                'vista_idvista' => $viewId,
                'orden' => $viewId,
            ]);
            DB::table('historialflujo')->insert([
                'ticket_idticket' => $ticketId,
                'vista_idvista' => $viewId,
                'flujoregla_idflujoregla' => $ruleId,
                'resultado' => 'completado',
            ]);
        }

        $request = Request::create('/modulos/tickets/' . $ticketId . '/vistas/2/regresar', 'POST');
        $session = app('session')->driver();
        $session->put('erp_auth', [
            'usuario' => 'operador',
            'roles' => ['operador'],
            'permissions' => ['tickets' => ['ver', 'regresar']],
            'allowed_vistas' => [2, 3],
        ]);
        $request->setLaravelSession($session);
        app()->instance('request', $request);
        config(['locks.enabled' => false]);

        try {
            app(TicketsController::class)->regressToView($request, $ticketId, 2);
            $this->fail('Expected regression to be blocked when no pending units remain.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }

        $this->assertSame(2, DB::table('historialflujo')->where('ticket_idticket', $ticketId)->count());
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

    public function test_each_view_only_receives_unpersisted_units_selected_in_the_previous_view(): void
    {
        $viewData = [
            'equipamiento' => [(object) [
                'iddetalleCotizacion' => 100,
                'cantidad' => 5,
            ]],
        ];
        $ticketsService = \Mockery::mock(TicketsService::class)->makePartial();
        $ticketsService->shouldReceive('buildShowExtraData')->once()->andReturn($viewData);
        $ticketsService->shouldReceive('completeEquipmentUnitKeys')
            ->once()
            ->andReturn(['100:0', '100:1', '100:2', '100:3', '100:4']);
        $this->app->instance(TicketsService::class, $ticketsService);

        $rules = new \Illuminate\Support\Collection();
        foreach (range(1, 5) as $vistaId) {
            $rules->push((object) [
                'idflujoregla' => $vistaId,
                'vista_idvista' => $vistaId,
            ]);
        }
        $tempData = [
            'persisted_units' => [
                '100:0' => '2026-12-10 10:00:00',
                '100:1' => '2026-12-10 10:01:00',
                '100:2' => '2026-12-10 10:02:00',
            ],
            'row_completion' => [
                1 => ['100:0', '100:1', '100:2', '100:3', '100:4'],
                2 => ['100:0', '100:1', '100:2', '100:3'],
                3 => ['100:0', '100:1', '100:2', '100:3'],
                4 => ['100:0', '100:1', '100:2', '100:3'],
                5 => ['100:3'],
            ],
            'row_completion_pending' => [5 => ['100:4']],
            'row_completion_saved' => [1 => true, 2 => true, 3 => true, 4 => true, 5 => true],
        ];
        $controller = app(TicketsController::class);
        $snapshotsMethod = new \ReflectionMethod(TicketsController::class, 'rowCompletionSnapshots');
        $snapshotsMethod->setAccessible(true);
        $snapshots = $snapshotsMethod->invoke(
            $controller,
            (object) [
                'pedidoReferencia' => 'COT-UNIT-FLOW',
                'temp_data' => json_encode($tempData),
            ],
            1,
            $rules,
            true
        );

        $this->assertSame(['100:3', '100:4'], $snapshots[1]['keys']);
        $this->assertSame(['100:3', '100:4'], $snapshots[2]['keys']);
        $this->assertSame(['100:3'], $snapshots[2]['selected']);
        $this->assertSame(3, $snapshots[2]['persistedCompleted']);
        $this->assertSame(['100:3', '100:4'], $snapshots[3]['keys']);
        $this->assertSame(['100:3', '100:4'], $snapshots[4]['keys']);
        $this->assertSame(['100:3', '100:4'], $snapshots[5]['keys']);
        $this->assertSame(1, $snapshots[5]['pending']);

        $applyProgressMethod = new \ReflectionMethod(TicketsController::class, 'applyRowCompletionProgress');
        $applyProgressMethod->setAccessible(true);
        $progress = $applyProgressMethod->invoke(
            $controller,
            [1 => 'pendiente', 2 => 'pendiente', 3 => 'pendiente', 4 => 'pendiente', 5 => 'pendiente'],
            $rules,
            $snapshots
        );
        $this->assertSame('parcial', $progress[2]);
        $this->assertSame('parcial', $progress[3]);
        $this->assertSame('parcial', $progress[4]);
        $this->assertSame('parcial', $progress[5]);
    }

    public function test_partial_save_accepts_a_new_row_selection_without_new_assignment_values(): void
    {
        $method = new \ReflectionMethod(TicketsController::class, 'hasPartialSaveChanges');
        $method->setAccessible(true);

        $hasNewPartialData = $method->invoke(
            app(TicketsController::class),
            Request::create('/', 'POST', [
                'row_completion' => [1 => ['100:0', '100:1']],
            ]),
            [
                'row_completion' => [1 => ['100:0']],
                'row_completion_saved' => [1 => true],
            ]
        );

        $this->assertTrue($hasNewPartialData);
    }

    public function test_nia_partial_save_only_accepts_new_vehicle_selections_in_views_nine_and_eleven(): void
    {
        $method = new \ReflectionMethod(TicketsController::class, 'hasPartialSaveChanges');
        $method->setAccessible(true);
        $storedTempData = [
            'operation_13' => [
                'view_11' => ['selected_vehicle_plates' => ['ABC-123']],
            ],
        ];

        $hasNewVehicle = $method->invoke(
            app(TicketsController::class),
            Request::create('/', 'POST', [
                'current_vista_id' => 11,
                'operation_13_selected_plates' => ['abc-123', 'XYZ-789'],
            ]),
            $storedTempData
        );
        $hasOnlyExistingVehicle = $method->invoke(
            app(TicketsController::class),
            Request::create('/', 'POST', [
                'current_vista_id' => 9,
                'operation_13_selected_plates' => ['abc-123'],
            ]),
            [
                'operation_13' => [
                    'view_9' => ['selected_vehicle_plates' => ['ABC-123']],
                ],
            ]
        );

        $this->assertTrue($hasNewVehicle);
        $this->assertFalse($hasOnlyExistingVehicle);
    }

    public function test_partial_save_accepts_vista_one_comment_and_reference_changes(): void
    {
        $method = new \ReflectionMethod(TicketsController::class, 'hasPartialSaveChanges');
        $method->setAccessible(true);
        $storedTempData = [
            'comentario_vista1' => 'Comentario anterior',
            'referencia_cliente' => [
                'fecha_inicio' => '2026-12-10T08:00',
                'fecha_fin' => '2026-12-10T16:00',
                'ubicacion' => 'Ubicación anterior',
                'latitud' => '-12.0464',
                'longitud' => '-77.0428',
            ],
        ];

        $this->assertTrue($method->invoke(
            app(TicketsController::class),
            Request::create('/', 'POST', [
                'current_vista_id' => 1,
                'comentario' => 'Comentario actualizado',
            ]),
            $storedTempData,
            [],
            null,
            true
        ));
        $this->assertTrue($method->invoke(
            app(TicketsController::class),
            Request::create('/', 'POST', [
                'current_vista_id' => 1,
                'referencia_cliente' => array_merge($storedTempData['referencia_cliente'], [
                    'ubicacion' => 'Nueva ubicación',
                ]),
            ]),
            $storedTempData,
            [],
            null,
            true
        ));
        $this->assertFalse($method->invoke(
            app(TicketsController::class),
            Request::create('/', 'POST', [
                'current_vista_id' => 1,
                'comentario' => 'Comentario anterior',
                'referencia_cliente' => $storedTempData['referencia_cliente'],
            ]),
            $storedTempData,
            [],
            null,
            true
        ));
    }

    public function test_partial_save_recognizes_new_contact_and_only_allows_changing_an_existing_one_in_window(): void
    {
        $method = new \ReflectionMethod(TicketsController::class, 'hasPartialSaveChanges');
        $method->setAccessible(true);
        $controller = app(TicketsController::class);
        $request = Request::create('/', 'POST', [
            'current_vista_id' => 1,
            'contacto_idcontacto' => '42',
        ]);

        $this->assertTrue($method->invoke($controller, $request, [], [], null, false));
        $this->assertFalse($method->invoke($controller, $request, [], [], '41', false));
        $this->assertTrue($method->invoke($controller, $request, [], ['contacto_idcontacto'], '41', false));
    }

    public function test_partial_save_rejects_changes_to_confirmed_values_outside_the_edit_window(): void
    {
        $method = new \ReflectionMethod(TicketsController::class, 'hasPartialEditsOutsideEditWindow');
        $method->setAccessible(true);
        $controller = app(TicketsController::class);
        $request = Request::create('/', 'POST', [
            'current_vista_id' => 3,
            'imeis' => ['100' => [0 => 'IMEI-CORRECTO']],
        ]);
        $storedTempData = ['imeis' => ['100' => [0 => 'IMEI-INCORRECTO']]];

        $this->assertTrue($method->invoke($controller, $request, $storedTempData, [], false, null));
        $this->assertFalse($method->invoke($controller, $request, $storedTempData, ['imeis'], false, null));

        $vistaTwoPlateRequest = Request::create('/', 'POST', [
            'current_vista_id' => 2,
            'placas' => ['100' => [0 => 'PLACA-NO-PERMITIDA']],
        ]);
        $this->assertTrue($method->invoke(
            $controller,
            $vistaTwoPlateRequest,
            ['placas' => ['100' => [0 => 'PLACA-ORIGINAL']]],
            ['placas'],
            true,
            null
        ));
    }

    public function test_partial_assignment_edit_fields_follow_each_source_views_edit_window(): void
    {
        $method = new \ReflectionMethod(TicketsController::class, 'partialEditableAssignmentFields');
        $method->setAccessible(true);
        $rules = new \Illuminate\Support\Collection([
            (object) ['idflujoregla' => 1, 'vista_idvista' => 1],
            (object) ['idflujoregla' => 2, 'vista_idvista' => 2],
            (object) ['idflujoregla' => 3, 'vista_idvista' => 3],
        ]);
        $controller = app(TicketsController::class);

        $editableFields = $method->invoke($controller, $rules, [
            1 => 'parcial',
            2 => 'completado',
            3 => 'atendiendo',
        ]);
        $this->assertContains('contacto_idcontacto', $editableFields);
        $this->assertContains('imeis', $editableFields);

        $editableFields = $method->invoke($controller, $rules, [
            1 => 'parcial',
            2 => 'completado',
            3 => 'completado',
        ]);
        $this->assertNotContains('contacto_idcontacto', $editableFields);
        $this->assertContains('imeis', $editableFields);

        $viewFieldsMethod = new \ReflectionMethod(TicketsController::class, 'partialEditableFieldsForVista');
        $viewFieldsMethod->setAccessible(true);
        $progress = [
            1 => 'parcial',
            2 => 'completado',
            3 => 'atendiendo',
        ];
        $this->assertContains('placas', $viewFieldsMethod->invoke($controller, 1, $rules, $progress));
        $this->assertNotContains('placas', $viewFieldsMethod->invoke($controller, 2, $rules, $progress));
        $this->assertContains('placas', $viewFieldsMethod->invoke($controller, 3, $rules, $progress));
    }

    public function test_returned_rows_enable_corrections_in_the_current_partial_view(): void
    {
        $method = new \ReflectionMethod(TicketsController::class, 'partialEditableFieldsForVista');
        $method->setAccessible(true);
        $rules = new \Illuminate\Support\Collection([
            (object) ['idflujoregla' => 1, 'vista_idvista' => 1],
            (object) ['idflujoregla' => 2, 'vista_idvista' => 2],
            (object) ['idflujoregla' => 3, 'vista_idvista' => 3],
        ]);
        $tempData = [
            'returned_equipment_units' => [
                '100:3' => ['status' => 'returned'],
                '100:4' => ['status' => 'returned'],
            ],
        ];

        $fields = $method->invoke(
            app(TicketsController::class),
            2,
            $rules,
            [1 => 'completado', 2 => 'parcial', 3 => 'completado'],
            $tempData
        );

        $this->assertContains('imeis', $fields);
        $this->assertContains('numeros', $fields);
        $this->assertContains('operadores', $fields);
        $this->assertNotContains('placas', $fields);
    }

    public function test_vista_six_partial_save_only_includes_selected_ready_units_and_skips_persisted_units(): void
    {
        $controller = app(TicketsController::class);
        $viewData = [
            'equipamiento' => [
                (object) [
                    'iddetalleCotizacion' => 100,
                    'cantidad' => 2,
                    'imeis_seleccionados' => ['IMEI-1', 'IMEI-2'],
                    'placas_seleccionadas' => ['PLATE-1', 'PLATE-1'],
                    'numeros_seleccionados' => ['555-1', '555-2'],
                ],
            ],
            'tempData' => [],
            'componentAssignments' => ['products' => [], 'sensors' => [], 'accessories' => []],
            'programmedAssignments' => [
                ['completion_key' => 'service-1|PLATE-1', 'unit_key' => '100:0', 'plate' => 'PLATE-1'],
                ['completion_key' => 'service-2|PLATE-1', 'unit_key' => '100:1', 'plate' => 'PLATE-1'],
            ],
        ];
        $selectedUnitsMethod = new \ReflectionMethod(TicketsController::class, 'selectedProgrammedAssignmentUnitKeys');
        $selectedUnitsMethod->setAccessible(true);
        $readyUnitsMethod = new \ReflectionMethod(TicketsController::class, 'readyUnpersistedEquipmentUnitKeys');
        $readyUnitsMethod->setAccessible(true);
        $readyPlates = ['PLATE-1' => true];

        $selectedUnitKeys = $selectedUnitsMethod->invoke(
            $controller,
            $viewData,
            ['service-1|PLATE-1']
        );
        $this->assertSame(
            ['100:0'],
            $readyUnitsMethod->invoke($controller, $viewData, [], $readyPlates, $selectedUnitKeys)
        );

        $remainingSelectedUnits = $selectedUnitsMethod->invoke(
            $controller,
            $viewData,
            ['service-1|PLATE-1', 'service-2|PLATE-1']
        );
        $this->assertSame(
            ['100:1'],
            $readyUnitsMethod->invoke($controller, $viewData, ['100:0' => true], $readyPlates, $remainingSelectedUnits)
        );
    }

    public function test_vista_six_shows_assignments_already_persisted_as_read_only_rows(): void
    {
        $method = new \ReflectionMethod(TicketsController::class, 'activeProgrammedAssignmentKeys');
        $method->setAccessible(true);

        $this->assertSame(
            ['401|FF36X1', '401|XP1M3'],
            $method->invoke(
                app(TicketsController::class),
                [
                    'keys' => ['401|XP1M3'],
                    'displayKeys' => ['401|FF36X1', '401|XP1M3'],
                ],
                ['401|FF36X1']
            )
        );
    }

    public function test_vista_six_with_sent_and_pending_rows_is_partial(): void
    {
        $controller = app(TicketsController::class);
        $rules = collect([
            (object) ['idflujoregla' => 60, 'vista_idvista' => 6],
        ]);
        $method = new \ReflectionMethod(TicketsController::class, 'applyRowCompletionProgress');
        $method->setAccessible(true);

        $progress = $method->invoke(
            $controller,
            [60 => 'pendiente'],
            $rules,
            [
                6 => [
                    'total' => 1,
                    'completed' => 0,
                    'persistedCompleted' => 1,
                    'missing' => 1,
                    'saved' => false,
                ],
            ]
        );

        $this->assertSame('parcial', $progress[60]);
    }

    public function test_vista_six_snapshot_counts_sent_assignments_as_completed(): void
    {
        $ticket = (object) [
            'pedidoReferencia' => 'GROUP-PARTIAL',
            'temp_data' => json_encode([
                'persisted_units' => [
                    '100:0' => '2026-12-15 10:00:00',
                    '100:2' => '2026-12-15 10:00:00',
                ],
                'placas' => [
                    100 => ['CPC768', 'CPA938', 'KUNTUR3', 'KUNTUR4', 'KUNTUR5'],
                ],
                'planes' => [
                    100 => [
                        ['2982_1'],
                        ['2982_2'],
                        ['2982_3'],
                        ['2982_4'],
                        ['2982_5'],
                    ],
                ],
                'row_completion' => [
                    6 => ['2982|CPC768', '2982|KUNTUR3'],
                ],
                'row_completion_saved' => [6 => true],
            ]),
        ];
        $ticketsService = \Mockery::mock(TicketsService::class)->makePartial();
        $ticketsService->shouldReceive('buildShowExtraData')
            ->once()
            ->with($ticket, 6, 99)
            ->andReturn([
                'programmedAssignments' => [
                    ['completion_key' => '2982|CPC768', 'status' => 'Finalizado'],
                    ['completion_key' => '2982|CPA938', 'status' => 'Finalizado'],
                    ['completion_key' => '2982|KUNTUR3', 'status' => 'Finalizado'],
                    ['completion_key' => '2982|KUNTUR4', 'status' => 'Finalizado'],
                    ['completion_key' => '2982|KUNTUR5', 'status' => 'Finalizado'],
                ],
            ]);
        $this->app->instance(TicketsService::class, $ticketsService);

        $method = new \ReflectionMethod(TicketsController::class, 'rowCompletionSnapshots');
        $method->setAccessible(true);
        $snapshots = $method->invoke(
            app(TicketsController::class),
            $ticket,
            99,
            collect([(object) ['vista_idvista' => 6]])
        );

        $this->assertSame(2, $snapshots[6]['persistedCompleted']);
        $this->assertSame(3, $snapshots[6]['missing']);
        $this->assertSame(5, count($snapshots[6]['displayKeys']));
    }

    public function test_user_with_only_view_one_sees_the_active_ticket_after_completing_it(): void
    {
        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NI',
            'detalle' => 'Nuevo Ingreso',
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
            'nomenclatura' => 'NI',
            'detalle' => 'Nuevo Ingreso',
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
            'canSeeFlow' => false,
            'canAttendTickets' => true,
            'allowedVistaIds' => [2, 3],
        ]);

        $this->assertSame(
            [$pendingTicketId, $completedTicketId, $reopenedTicketId],
            $query->orderBy('t.idticket')->pluck('t.idticket')->all()
        );
    }

    public function test_default_pro_interno_filter_shows_tickets_with_an_unresolved_authorized_view(): void
    {
        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NI',
            'detalle' => 'Nuevo Ingreso',
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
        ]);
        $allowedViewOne = DB::table('vista')->insertGetId(['nombre' => 'Vista permitida 1']);
        $otherView = DB::table('vista')->insertGetId(['nombre' => 'Vista no permitida']);
        $allowedViewThree = DB::table('vista')->insertGetId(['nombre' => 'Vista permitida 3']);
        $rules = [];
        foreach ([$allowedViewOne, $otherView, $allowedViewThree] as $index => $viewId) {
            $rules[$viewId] = DB::table('flujoregla')->insertGetId([
                'flujo_idflujo' => $flowId,
                'vista_idvista' => $viewId,
                'orden' => $index + 1,
            ]);
        }

        $pendingTicketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'En proceso',
        ]);
        $completedTicketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'En proceso',
        ]);
        $partialTicketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'En proceso',
        ]);
        $annulledTicketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $operationId,
            'estado' => 'Anulado',
        ]);

        DB::table('historialflujo')->insert([
            [
                'ticket_idticket' => $pendingTicketId,
                'vista_idvista' => $allowedViewOne,
                'flujoregla_idflujoregla' => $rules[$allowedViewOne],
                'resultado' => 'completado',
                'detalle' => null,
                'usuario_usuario' => 'ana',
            ],
            [
                'ticket_idticket' => $completedTicketId,
                'vista_idvista' => $allowedViewOne,
                'flujoregla_idflujoregla' => $rules[$allowedViewOne],
                'resultado' => 'completado',
                'detalle' => null,
                'usuario_usuario' => 'ana',
            ],
            [
                'ticket_idticket' => $completedTicketId,
                'vista_idvista' => $allowedViewThree,
                'flujoregla_idflujoregla' => $rules[$allowedViewThree],
                'resultado' => 'finalizado',
                'detalle' => null,
                'usuario_usuario' => 'ana',
            ],
            [
                'ticket_idticket' => $partialTicketId,
                'vista_idvista' => $allowedViewOne,
                'flujoregla_idflujoregla' => $rules[$allowedViewOne],
                'resultado' => 'completado',
                'detalle' => null,
                'usuario_usuario' => 'ana',
            ],
            [
                'ticket_idticket' => $partialTicketId,
                'vista_idvista' => $allowedViewThree,
                'flujoregla_idflujaregla' => $rules[$allowedViewThree],
                'resultado' => 'pendiente',
                'detalle' => 'Avance parcial: 1 de 2',
                'usuario_usuario' => 'ana',
            ],
            [
                'ticket_idticket' => $annulledTicketId,
                'vista_idvista' => $allowedViewOne,
                'flujoregla_idflujoregla' => $rules[$allowedViewOne],
                'resultado' => 'completado',
                'detalle' => null,
                'usuario_usuario' => 'ana',
            ],
            [
                'ticket_idticket' => $annulledTicketId,
                'vista_idvista' => $allowedViewThree,
                'flujoregla_idflujoregla' => $rules[$allowedViewThree],
                'resultado' => 'finalizado',
                'detalle' => null,
                'usuario_usuario' => 'ana',
            ],
        ]);

        $context = [
            'currentUser' => 'ana',
            'isAdmin' => false,
            'allowedVistaIds' => [$allowedViewOne, $allowedViewThree],
        ];
        $controller = app(TicketsController::class);
        $buildQuery = new \ReflectionMethod(TicketsController::class, 'buildTicketIndexQuery');
        $applyFilters = new \ReflectionMethod(TicketsController::class, 'applyTicketIndexFilters');
        $baseQuery = $buildQuery->invoke($controller, $context, true);

        $pendingOnlyQuery = $applyFilters->invoke(
            $controller,
            Request::create('/', 'GET'),
            clone $baseQuery,
            $context
        );
        $this->assertSame(
            [$pendingTicketId, $partialTicketId],
            $pendingOnlyQuery->orderBy('t.idticket')->pluck('t.idticket')->all()
        );

        $annulledFilterQuery = $applyFilters->invoke(
            $controller,
            Request::create('/', 'GET', ['estado' => 'Anulado', 'pro_interno' => '1']),
            clone $baseQuery,
            $context
        );
        $this->assertSame(
            [$annulledTicketId],
            $annulledFilterQuery->orderBy('t.idticket')->pluck('t.idticket')->all()
        );

        $allViewsQuery = $applyFilters->invoke(
            $controller,
            Request::create('/', 'GET', ['pro_interno' => '0']),
            clone $baseQuery,
            $context
        );
        $this->assertSame(
            [$pendingTicketId, $completedTicketId, $partialTicketId, $annulledTicketId],
            $allViewsQuery->orderBy('t.idticket')->pluck('t.idticket')->all()
        );
    }

    public function test_filters_include_closed_tickets_when_user_completed_an_authorized_stage(): void
    {
        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NI',
            'detalle' => 'Nuevo Ingreso',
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

        $defaultRequest = Request::create('/', 'GET', ['pro_interno' => '0']);
        $this->assertTrue($shouldIncludeCompletedStages->invoke($controller, $defaultRequest));
        $defaultQuery = $buildQuery->invoke(
            $controller,
            $context,
            $shouldIncludeCompletedStages->invoke($controller, $defaultRequest)
        );
        $this->assertSame([$completedByUserId], $defaultQuery->pluck('t.idticket')->all());

        $stageRequest = Request::create('/', 'GET', [
            'etapa' => (string) $allowedViewId,
            'pro_interno' => '0',
        ]);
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

        $resolvedRequest = Request::create('/', 'GET', ['estado' => 'Resuelto', 'pro_interno' => '0']);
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
            'nomenclatura' => 'NI',
            'detalle' => 'Nuevo Ingreso',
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
            'nomenclatura' => 'NI',
            'detalle' => 'Nuevo Ingreso',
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

        $this->assertSame('NI', $row->tipo_operacion);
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
                'pro_interno' => '0',
                'unexpected' => 'ignored',
            ])
        );

        $this->assertSame(
            ['q' => 'cliente', 'estado' => 'Pendiente', 'pro_interno' => '0'],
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
            'nomenclatura' => 'NI',
            'detalle' => 'Nuevo Ingreso',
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

    public function test_fourth_stage_visual_state_requires_the_third_stage_to_be_completed_or_partial(): void
    {
        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NI',
            'detalle' => 'Nuevo Ingreso',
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

        $this->assertFalse($controller->availableViews($request, $ticketId)->getData(true)['vista3RealizadaOParcial']);

        DB::table('historialflujo')->insert([
            'ticket_idticket' => $ticketId,
            'vista_idvista' => $thirdViewId,
            'flujoregla_idflujoregla' => $thirdRuleId,
            'resultado' => 'atendiendo',
        ]);

        $this->assertFalse($controller->availableViews($request, $ticketId)->getData(true)['vista3RealizadaOParcial']);

        DB::table('historialflujo')
            ->where('ticket_idticket', $ticketId)
            ->where('flujoregla_idflujoregla', $thirdRuleId)
            ->update(['resultado' => 'parcial']);

        $this->assertTrue($controller->availableViews($request, $ticketId)->getData(true)['vista3RealizadaOParcial']);

        DB::table('historialflujo')
            ->where('ticket_idticket', $ticketId)
            ->where('flujoregla_idflujoregla', $thirdRuleId)
            ->update(['resultado' => 'completado']);

        $this->assertTrue($controller->availableViews($request, $ticketId)->getData(true)['vista3RealizadaOParcial']);
    }

    public function test_ticket_show_returns_to_the_list_with_the_active_filters(): void
    {
        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NI',
            'detalle' => 'Nuevo Ingreso',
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
