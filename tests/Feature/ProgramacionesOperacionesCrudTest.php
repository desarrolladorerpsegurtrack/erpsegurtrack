<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureErpAuthenticated;
use App\Services\OperacionesProgramacionService;
use App\Services\TicketsService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProgramacionesOperacionesCrudTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('ticket', function (Blueprint $table): void {
            $table->increments('idticket');
            $table->string('pedidoReferencia', 45)->nullable();
            $table->longText('temp_data')->nullable();
            $table->unsignedInteger('contacto_idcontacto')->nullable();
        });
        Schema::create('operacion', function (Blueprint $table): void {
            $table->increments('idoperacion');
            $table->unsignedInteger('ticket_idticket');
            $table->string('pedidoReferencia', 15)->nullable();
            $table->string('coordinador', 50)->nullable();
            $table->dateTime('fechaHoraInicio')->nullable();
            $table->dateTime('fechaHoraFin')->nullable();
            $table->string('estado', 1)->nullable();
            $table->string('detalle', 200)->nullable();
        });
        Schema::create('detalleOperacion', function (Blueprint $table): void {
            $table->increments('iddetalleOperacion');
            $table->unsignedInteger('operacion_idoperacion');
            $table->unsignedInteger('detalleCotizacion_iddetalleCotizacion')->nullable();
            $table->string('vehiculo_placa', 20)->nullable();
            $table->string('locacion', 200)->nullable();
            $table->string('tecnico', 20)->nullable();
            $table->unsignedInteger('detNumerosDispositivo_iddetNumerosDispositivo')->nullable();
            $table->string('ubicacionDispositivo', 50)->nullable();
            $table->dateTime('fechaHoraProgramada')->nullable();
            $table->dateTime('fechaHoraInicio')->nullable();
            $table->dateTime('fechaHoraFin')->nullable();
            $table->string('estado', 1)->nullable();
            $table->string('observacion', 200)->nullable();
        });
        Schema::create('complementoOperacion', function (Blueprint $table): void {
            $table->increments('idcomplementoOperacion');
            $table->unsignedInteger('detalleOperacion_iddetalleOperacion');
            $table->string('marca', 50)->nullable();
            $table->string('modelo', 50)->nullable();
            $table->string('identificador', 50)->nullable();
        });
        Schema::create('historialflujo', function (Blueprint $table): void {
            $table->increments('idhistorialflujo');
            $table->unsignedInteger('ticket_idticket');
            $table->unsignedInteger('vista_idvista');
            $table->string('resultado', 20);
        });
        Schema::create('cliente', function (Blueprint $table): void {
            $table->string('idcliente', 20)->primary();
            $table->string('razonSocial', 100)->nullable();
            $table->string('nombreComercial', 100)->nullable();
        });
        Schema::create('tipocontacto', function (Blueprint $table): void {
            $table->increments('idtipoContacto');
            $table->string('detalle', 50)->nullable();
        });
        Schema::create('contacto', function (Blueprint $table): void {
            $table->increments('idcontacto');
            $table->unsignedInteger('tipoContacto_idtipoContacto')->nullable();
            $table->string('nombreApellido', 100)->nullable();
            $table->string('numero', 20)->nullable();
            $table->string('correo', 100)->nullable();
        });
        Schema::create('cotizacion', function (Blueprint $table): void {
            $table->string('nroCotizacion', 15)->primary();
            $table->string('batch_id', 45)->nullable();
            $table->string('cliente_idcliente', 20)->nullable();
        });
        Schema::create('cargopersonal', function (Blueprint $table): void {
            $table->increments('idcargoPersonal');
            $table->string('descripcion', 50)->nullable();
        });
        Schema::create('personal', function (Blueprint $table): void {
            $table->string('dniPersonal', 20)->primary();
            $table->string('apellido', 50)->nullable();
            $table->string('nombre', 50)->nullable();
            $table->unsignedInteger('cargoPersonal_idcargoPersonal');
            $table->string('estado', 1)->nullable();
        });
        Schema::create('usuario', function (Blueprint $table): void {
            $table->string('usuario', 50)->primary();
            $table->string('personal_dniPersonal', 20)->nullable();
        });
        Schema::create('tipoelemento', function (Blueprint $table): void {
            $table->increments('idtipoElemento');
            $table->string('nombre', 50)->nullable();
        });
        Schema::create('almacen', function (Blueprint $table): void {
            $table->increments('idalmacen');
            $table->unsignedInteger('tipoElemento_idtipoElemento');
            $table->unsignedInteger('modelo_idmodelo')->nullable();
            $table->string('detalle', 200)->nullable();
        });
        Schema::create('elementoalmacen', function (Blueprint $table): void {
            $table->string('imei', 50)->primary();
            $table->unsignedInteger('dispositivo_iddispositivo');
        });
        Schema::create('marca', function (Blueprint $table): void {
            $table->increments('idmarca');
            $table->string('nombreMarca', 50)->nullable();
        });
        Schema::create('modelo', function (Blueprint $table): void {
            $table->increments('idmodelo');
            $table->unsignedInteger('marca_idmarca');
            $table->string('nombreModelo', 100)->nullable();
        });
        Schema::create('vehiculo', function (Blueprint $table): void {
            $table->string('placa', 20)->primary();
            $table->string('marca', 50)->nullable();
            $table->string('modelo', 50)->nullable();
        });
        Schema::create('detallecotizacion', function (Blueprint $table): void {
            $table->increments('iddetalleCotizacion');
            $table->string('cotizacion_nroCotizacion', 15);
            $table->unsignedInteger('almacen_idalmacen');
            $table->decimal('cantidad', 10, 2)->nullable();
        });
        Schema::create('pedido', function (Blueprint $table): void {
            $table->string('idpedido', 15)->primary();
            $table->string('documentoReferencia', 15)->nullable();
        });
        Schema::create('detallepedido', function (Blueprint $table): void {
            $table->increments('iddetallePedido');
            $table->string('pedido_idpedido', 15);
            $table->unsignedInteger('almacen_idalmacen');
        });
        Schema::create('ordenpedidoalmacen', function (Blueprint $table): void {
            $table->increments('idordenPedido');
            $table->unsignedInteger('detallePedido_iddetallePedido');
            $table->string('elementoAlmacen_imei', 30);
        });
        Schema::create('notificaciones', function (Blueprint $table): void {
            $table->string('notifiable_id');
            $table->string('type');
            $table->text('data')->nullable();
        });
        DB::table('ticket')->insert(['idticket' => 1, 'pedidoReferencia' => 'PED-1']);

        config(['locks.enabled' => false]);
        $this->withoutMiddleware(EnsureErpAuthenticated::class);
        $this->withSession([
            'erp_auth' => [
                'usuario' => 'operador.programaciones',
                'roles' => ['operador'],
                'modules' => ['programaciones.operaciones'],
                'permissions' => ['programaciones.operaciones' => ['ver']],
            ],
        ]);
    }

    public function test_completed_vista_three_creates_one_pending_operation_per_ticket(): void
    {
        DB::table('historialflujo')->insert([
            'ticket_idticket' => 1,
            'vista_idvista' => 3,
            'resultado' => 'completado',
        ]);
        DB::table('ticket')->insert(['idticket' => 2, 'pedidoReferencia' => 'PED-2']);
        DB::table('historialflujo')->insert([
            'ticket_idticket' => 2,
            'vista_idvista' => 2,
            'resultado' => 'completado',
        ]);

        $service = app(TicketsService::class);
        $operationId = $service->ensureOperationForCompletedVista3(1);

        $this->assertNotNull($operationId);
        $this->assertSame($operationId, $service->ensureOperationForCompletedVista3(1));
        $this->assertNull($service->ensureOperationForCompletedVista3(2));
        $this->assertDatabaseCount('operacion', 1);
        $this->assertDatabaseHas('operacion', [
            'idoperacion' => $operationId,
            'ticket_idticket' => 1,
            'pedidoReferencia' => 'PED-1',
            'coordinador' => null,
            'fechaHoraInicio' => null,
            'fechaHoraFin' => null,
            'estado' => '0',
        ]);
    }

    public function test_operations_list_shows_gestion_quote_customer_and_pending_status(): void
    {
        DB::table('cliente')->insert([
            'idcliente' => 'CLIENTE-1',
            'razonSocial' => 'Cliente Demo',
        ]);
        DB::table('cotizacion')->insert([
            'nroCotizacion' => 'COT-1',
            'batch_id' => 'PED-1',
            'cliente_idcliente' => 'CLIENTE-1',
        ]);
        $operationId = DB::table('operacion')->insertGetId([
            'ticket_idticket' => 1,
            'coordinador' => 'Ana Coordinadora',
            'estado' => '0',
        ]);
        DB::table('detalleOperacion')->insert([
            [
                'operacion_idoperacion' => $operationId,
                'fechaHoraInicio' => '2026-11-18 10:00:00',
                'fechaHoraFin' => '2026-11-18 11:00:00',
            ],
            [
                'operacion_idoperacion' => $operationId,
                'fechaHoraInicio' => '2026-11-18 08:00:00',
                'fechaHoraFin' => '2026-11-18 12:00:00',
            ],
        ]);

        $this->get(route('modules.programaciones.operaciones.index').'?q=Cliente%20Demo')
            ->assertOk()
            ->assertSee('Gestión')
            ->assertSee('#1')
            ->assertSee('Cliente Demo · Cotización: COT-1')
            ->assertSee('2026-11-18 08:00:00')
            ->assertSee('2026-11-18 12:00:00')
            ->assertSee('Sin programar')
            ->assertSee('Filtro')
            ->assertSee('Acciones')
            ->assertSee('Atender')
            ->assertSee('data-operation-attend="1"', false)
            ->assertSee('class="programaciones-operation-action"', false)
            ->assertSee('Atender programaciones')
            ->assertSee('programaciones-operaciones-table')
            ->assertSee('background-color:#fef3c7;color:#b45309', false)
            ->assertDontSee('Nueva Gestión')
            ->assertDontSee('Nueva operación');

        $this->get(route('modules.programaciones.operaciones.index').'?estado=1')
            ->assertOk()
            ->assertSee('No hay registros.');

        $this->get(route('modules.programaciones.operaciones.index').'?coordinador=Ana')
            ->assertOk()
            ->assertSee('Ana Coordinadora')
            ->assertSee('value="Ana"', false);

        $this->get(route('modules.programaciones.operaciones.index').'?coordinador=Luis')
            ->assertOk()
            ->assertSee('No hay registros.');

        DB::table('operacion')->where('idoperacion', $operationId)->update(['estado' => '1']);
        $this->get(route('modules.programaciones.operaciones.index').'?q=Cliente%20Demo')
            ->assertOk()
            ->assertSee('background-color:#dcfce7;color:#166534', false)
            ->assertSee('Programado')
            ->assertSee('Reprogramar')
            ->assertSee('data-operation-reprogram="1"', false);

        DB::table('operacion')->where('idoperacion', $operationId)->update(['estado' => '2']);
        $this->get(route('modules.programaciones.operaciones.index').'?q=Cliente%20Demo')
            ->assertOk()
            ->assertSee('Ver')
            ->assertSee('data-operation-view="1"', false);

        $this->assertFalse(Route::has('modules.programaciones.operaciones.create'));
        $this->assertFalse(Route::has('modules.programaciones.operaciones.store'));
    }

    public function test_operations_and_empty_calendar_pages_render(): void
    {
        $this->get(route('modules.programaciones.operaciones.index'))
            ->assertOk()
            ->assertSee('Programación: Operaciones');

        $this->withSession([
            'erp_auth' => [
                'usuario' => 'operador.programaciones',
                'roles' => ['operador'],
                'modules' => ['programaciones.calendario'],
                'permissions' => ['programaciones.calendario' => ['ver']],
            ],
        ])->get(route('modules.programaciones.calendario.index'))
            ->assertOk()
            ->assertSee('Programacion: Calendario')
            ->assertSee(route('modules.programaciones.operaciones.index'), false)
            ->assertSee('data-programaciones-calendar')
            ->assertSee('Sin programaciones');
    }

    public function test_unattended_operation_fields_render_as_dashes(): void
    {
        DB::table('operacion')->insert([
            'ticket_idticket' => 1,
            'coordinador' => null,
            'estado' => '0',
        ]);

        $this->get(route('modules.programaciones.operaciones.index'))
            ->assertOk()
            ->assertSeeInOrder([
                '#1',
                'Pedido: PED-1',
                '-',
                '-',
                '-',
                'Sin programar',
            ], false);
    }

    public function test_attendance_data_comes_from_ticket_services_devices_and_technical_staff(): void
    {
        $operationId = $this->seedAttendanceOperation();
        DB::table('tipocontacto')->insert([
            'idtipoContacto' => 1,
            'detalle' => 'Coordinador',
        ]);
        DB::table('contacto')->insert([
            'idcontacto' => 9,
            'tipoContacto_idtipoContacto' => 1,
            'nombreApellido' => 'María López',
            'numero' => '995890371',
            'correo' => 'maria@example.test',
        ]);
        DB::table('ticket')->where('idticket', 1)->update(['contacto_idcontacto' => 9]);

        $this->getJson(route('modules.programaciones.operaciones.attendance.show', $operationId))
            ->assertOk()
            ->assertJsonPath('operation.ticket', 1)
            ->assertJsonPath('operation.client', 'Cliente Programaciones')
            ->assertJsonPath('operation.contact.name', 'María López')
            ->assertJsonPath('operation.contact.phone', '995890371')
            ->assertJsonPath('operation.contact.type', 'Coordinador')
            ->assertJsonPath('assignments.0.service_name', 'SERVICIO TECNICO: Instalación GPS')
            ->assertJsonPath('assignments.0.service_id', 401)
            ->assertJsonPath('assignments.0.plate', 'ABC-123')
            ->assertJsonPath('assignments.0.devices.0.identifier', 'IMEI-TEST-1')
            ->assertJsonPath('assignments.0.components.0.product', 'Sensor de combustible')
            ->assertJsonPath('assignments.0.components.0.identifier', 'SENSOR-TEST-1')
            ->assertJsonPath('assignments.0.vehicle_brand', 'Toyota')
            ->assertJsonPath('assignments.0.vehicle_model', 'Corolla')
            ->assertJsonPath('assignments.1.service_name', 'SERVICIO TECNICO: Instalación MDVR')
            ->assertJsonPath('assignments.1.service_id', 403)
            ->assertJsonCount(2, 'assignments')
            ->assertJsonPath('technicians.0.name', 'Carlos Técnico')
            ->assertJsonPath('devices.0.product', 'Equipo GPS')
            ->assertJsonPath('devices.0.brand', 'Marca GPS')
            ->assertJsonPath('devices.0.model', 'Modelo X')
            ->assertJsonPath('devices.0.identifier', 'IMEI-TEST-1')
            ->assertJsonPath('devices.0.vehicle', 'ABC-123')
            ->assertJsonPath('devices.1.identifier', 'SENSOR-TEST-1')
            ->assertJsonPath('devices.1.vehicle', 'ABC-123');
    }

    public function test_reprogramming_updates_existing_services_without_duplicates_and_rejects_finalized_services(): void
    {
        $operationId = $this->seedAttendanceOperation();
        $this->withSession([
            'erp_auth' => [
                'usuario' => 'operador.programaciones',
                'roles' => ['operador'],
                'modules' => ['programaciones.operaciones'],
                'permissions' => ['programaciones.operaciones' => ['ver', 'atender']],
            ],
        ]);
        $schedule = [
            'latitude' => -12.1234567,
            'longitude' => -77.1234567,
            'location_name' => 'Av. Lima 123, Lima',
            'fechaHoraInicio' => '2026-11-27T08:00',
            'fechaHoraFin' => '2026-11-27T17:00',
            'observacion' => 'Programación original.',
        ];

        $this->postJson(route('modules.programaciones.operaciones.attend'), $schedule + [
            'operation_id' => $operationId,
            'services' => [
                ['service_id' => 401, 'vehicle_plate' => 'ABC-123', 'technicians' => ['22222222']],
                ['service_id' => 403, 'vehicle_plate' => 'ABC-123', 'technicians' => ['22222222']],
            ],
        ])->assertOk();

        $this->postJson(route('modules.programaciones.operaciones.attend'), [
            'mode' => 'reprogram',
            'operation_id' => $operationId,
            'services' => [
                ['service_id' => 401, 'vehicle_plate' => 'ABC-123', 'technicians' => ['44444444']],
            ],
            'latitude' => -12.2234567,
            'longitude' => -77.2234567,
            'location_name' => 'Av. Arequipa 456, Lima',
            'fechaHoraInicio' => '2026-11-28T09:00',
            'fechaHoraFin' => '2026-11-28T18:00',
            'observacion' => 'Nueva programación.',
        ])
            ->assertOk()
            ->assertJsonPath('message', 'Se actualizaron los servicios reprogramados.')
            ->assertJsonPath('assignments.0.schedule.location', 'Av. Arequipa 456, Lima')
            ->assertJsonPath('assignments.0.technicians.0.dni', '44444444');

        $this->assertDatabaseCount('detalleOperacion', 2);
        $this->assertDatabaseHas('detalleOperacion', [
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 401,
            'tecnico' => '44444444',
            'locacion' => 'Av. Arequipa 456, Lima',
            'fechaHoraInicio' => '2026-11-28 09:00:00',
            'observacion' => 'Nueva programación.',
        ]);
        $this->assertDatabaseHas('detalleOperacion', [
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 403,
            'tecnico' => '22222222',
            'locacion' => 'Av. Lima 123, Lima',
        ]);

        DB::table('detalleOperacion')
            ->where('operacion_idoperacion', $operationId)
            ->where('detalleCotizacion_iddetalleCotizacion', 403)
            ->update(['estado' => '1']);
        $this->postJson(route('modules.programaciones.operaciones.attend'), [
            'mode' => 'reprogram',
            'operation_id' => $operationId,
            'services' => [
                ['service_id' => 403, 'vehicle_plate' => 'ABC-123', 'technicians' => ['22222222']],
            ],
        ] + $schedule)
            ->assertStatus(422)
            ->assertJsonValidationErrors('services');
        $this->assertDatabaseCount('detalleOperacion', 2);
    }

    public function test_attendance_data_can_be_opened_for_scheduled_and_completed_operations(): void
    {
        $operationId = $this->seedAttendanceOperation();

        DB::table('operacion')->where('idoperacion', $operationId)->update(['estado' => '1']);
        $this->getJson(route('modules.programaciones.operaciones.attendance.show', $operationId))
            ->assertOk()
            ->assertJsonPath('operation.status', '1');

        DB::table('operacion')->where('idoperacion', $operationId)->update(['estado' => '2']);
        $this->getJson(route('modules.programaciones.operaciones.attendance.show', $operationId))
            ->assertOk()
            ->assertJsonPath('operation.status', '2');
    }

    public function test_registering_selected_services_saves_details_immediately_and_completes_the_operation(): void
    {
        $operationId = $this->seedAttendanceOperation();
        DB::table('personal')->where('dniPersonal', '11111111')->update([
            'nombre' => str_repeat('A', 35),
            'apellido' => str_repeat('B', 30),
        ]);
        $this->withSession([
            'erp_auth' => [
                'usuario' => 'operador.programaciones',
                'roles' => ['operador'],
                'modules' => ['programaciones.operaciones'],
                'permissions' => ['programaciones.operaciones' => ['ver', 'atender']],
            ],
        ]);

        $this->postJson(route('modules.programaciones.operaciones.attend'), [
            'operation_id' => $operationId,
            'services' => [
                ['service_id' => 401, 'vehicle_plate' => 'ABC-123', 'technicians' => ['22222222', '44444444']],
                ['service_id' => 403, 'vehicle_plate' => 'ABC-123', 'technicians' => ['22222222']],
            ],
            'latitude' => -12.1234567,
            'longitude' => -77.1234567,
            'location_name' => 'Av. Lima 123, Lima',
            'fechaHoraInicio' => '2026-11-27T08:00',
            'fechaHoraFin' => '2026-11-27T17:00',
            'observacion' => 'Instalar y probar los dispositivos.',
        ])
            ->assertOk()
            ->assertJsonPath('completed', true)
            ->assertJsonPath('assignments.0.registered', true)
            ->assertJsonPath('registered.0.plate', 'ABC-123')
            ->assertJsonCount(2, 'registered')
            ->assertJsonCount(2, 'registered.0.technicians');

        $this->assertDatabaseHas('operacion', [
            'idoperacion' => $operationId,
            'coordinador' => str_repeat('A', 35).' '.str_repeat('B', 14),
            'fechaHoraInicio' => '2026-11-27 08:00:00',
            'fechaHoraFin' => '2026-11-27 17:00:00',
            'estado' => '1',
        ]);
        $this->assertDatabaseCount('detalleOperacion', 3);
        $this->assertDatabaseHas('detalleOperacion', [
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 401,
            'vehiculo_placa' => 'ABC-123',
            'tecnico' => '22222222',
            'locacion' => 'Av. Lima 123, Lima',
            'ubicacionDispositivo' => '-12.1234567 , -77.1234567',
            'fechaHoraInicio' => '2026-11-27 08:00:00',
            'fechaHoraFin' => '2026-11-27 17:00:00',
            'estado' => '0',
            'observacion' => 'Instalar y probar los dispositivos.',
        ]);
        $this->assertDatabaseHas('detalleOperacion', [
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 401,
            'vehiculo_placa' => 'ABC-123',
            'tecnico' => '44444444',
            'locacion' => 'Av. Lima 123, Lima',
            'ubicacionDispositivo' => '-12.1234567 , -77.1234567',
        ]);
        $this->assertDatabaseCount('complementoOperacion', 6);
        $this->assertTrue(Schema::hasColumn('detalleOperacion', 'detalleCotizacion_iddetalleCotizacion'));
        $this->assertTrue(Schema::hasColumn('detalleOperacion', 'vehiculo_placa'));
        $this->assertFalse(Schema::hasTable('detalleoperacion_tecnico'));
        $this->assertDatabaseHas('complementoOperacion', [
            'marca' => 'Marca GPS',
            'modelo' => 'Modelo X',
            'identificador' => 'IMEI-TEST-1',
        ]);
        $this->assertDatabaseHas('complementoOperacion', [
            'identificador' => 'SENSOR-TEST-1',
        ]);
        $this->assertNotNull(DB::table('detalleOperacion')->value('fechaHoraProgramada'));

        $firstDetailId = (int) DB::table('detalleOperacion')
            ->where('operacion_idoperacion', $operationId)
            ->where('detalleCotizacion_iddetalleCotizacion', 401)
            ->value('iddetalleOperacion');
        DB::table('complementoOperacion')->insert([
            'detalleOperacion_iddetalleOperacion' => $firstDetailId,
            'marca' => 'Marca accesorio',
            'modelo' => 'Modelo accesorio',
            'identificador' => 'ACC-TEST-1',
        ]);

        $vistaData = app(TicketsService::class)->programmedAssignmentsForTicket(1);
        $this->assertSame('1', $vistaData['programmedOperation']['status']);
        $this->assertCount(2, $vistaData['programmedAssignments']);
        $this->assertSame('En proceso', $vistaData['programmedAssignments'][0]['status']);
        $this->assertSame('Instalar y probar los dispositivos.', $vistaData['programmedAssignments'][0]['observation']);
        $this->assertContains('Carlos Técnico', array_column($vistaData['programmedAssignments'][0]['technicians'], 'name'));
        $this->assertContains('IMEI-TEST-1', array_column($vistaData['programmedAssignments'][0]['devices'], 'identifier'));
        $programmedDevices = collect($vistaData['programmedAssignments'][0]['devices'])->keyBy('identifier');
        $this->assertSame('Equipo GPS', $programmedDevices->get('IMEI-TEST-1')['type']);
        $this->assertSame('Sensor de combustible', $programmedDevices->get('SENSOR-TEST-1')['type']);
        $this->assertSame('Sensor de combustible', $programmedDevices->get('SENSOR-TEST-1')['product']);
        $this->assertSame('Accesorio', $programmedDevices->get('ACC-TEST-1')['type']);
        $this->assertSame('Accesorio de prueba', $programmedDevices->get('ACC-TEST-1')['product']);

        $programmingService = app(OperacionesProgramacionService::class);
        $firstFinalization = $programmingService->finalizeTicketAssignment(1, $firstDetailId);
        $this->assertFalse($firstFinalization['operationFinalized']);
        $this->assertSame('1', (string) DB::table('operacion')->where('idoperacion', $operationId)->value('estado'));
        $this->assertSame(2, DB::table('detalleOperacion')
            ->where('operacion_idoperacion', $operationId)
            ->where('detalleCotizacion_iddetalleCotizacion', 401)
            ->where('estado', '1')
            ->count());

        $secondDetailId = (int) DB::table('detalleOperacion')
            ->where('operacion_idoperacion', $operationId)
            ->where('detalleCotizacion_iddetalleCotizacion', 403)
            ->value('iddetalleOperacion');
        $secondFinalization = $programmingService->finalizeTicketAssignment(1, $secondDetailId);
        $this->assertTrue($secondFinalization['operationFinalized']);
        $this->assertSame('2', (string) DB::table('operacion')->where('idoperacion', $operationId)->value('estado'));

        DB::table('detalleOperacion')
            ->where('operacion_idoperacion', $operationId)
            ->where('detalleCotizacion_iddetalleCotizacion', 401)
            ->update(['fechaHoraFin' => '2026-11-28 17:00:00']);
        DB::table('tipocontacto')->insert([
            'idtipoContacto' => 1,
            'detalle' => 'Administrativo',
        ]);
        DB::table('contacto')->insert([
            'idcontacto' => 9,
            'tipoContacto_idtipoContacto' => 1,
            'nombreApellido' => 'Carlos Mollapaza',
            'numero' => '995890371',
        ]);
        DB::table('ticket')->where('idticket', 1)->update(['contacto_idcontacto' => 9]);
        \Illuminate\Support\Carbon::setTestNow('2026-11-26 12:00:00');
        try {
            $calendarResponse = $this->withSession([
                'erp_auth' => [
                    'usuario' => 'operador.programaciones',
                    'roles' => ['operador'],
                    'modules' => ['programaciones.calendario'],
                    'permissions' => ['programaciones.calendario' => ['ver']],
                ],
            ])->get(route('modules.programaciones.calendario.index'));
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }

        $calendarResponse->assertOk()
            ->assertSee('ABC-123')
            ->assertSee('SERVICIO TECNICO')
            ->assertSee('MDVR')
            ->assertSee('Av. Lima 123, Lima')
            ->assertSee('Equipo GPS')
            ->assertSee('IMEI-TEST-1')
            ->assertSee('Toyota')
            ->assertSee('Corolla')
            ->assertSee('Sensor de combustible')
            ->assertSee('SENSOR-TEST-1')
            ->assertSee('Carlos Mollapaza')
            ->assertSee('995890371')
            ->assertSee('Administrativo')
            ->assertSee('27/11/2026 08:00 – 28/11/2026 17:00')
            ->assertSee('27/11/2026 08:00 – 17:00')
            ->assertSee('data-upcoming-event=', false)
            ->assertSee('data-programaciones-event-modal', false)
            ->assertSee('data-event-detail-components', false)
            ->assertDontSee('Coordenadas')
            ->assertSee('data-events=', false);
    }

    public function test_partial_registration_keeps_operation_open_and_rejects_duplicate_service_plate(): void
    {
        $operationId = $this->seedAttendanceOperation();
        $this->withSession([
            'erp_auth' => [
                'usuario' => 'operador.programaciones',
                'roles' => ['operador'],
                'modules' => ['programaciones.operaciones'],
                'permissions' => ['programaciones.operaciones' => ['ver', 'atender']],
            ],
        ]);
        $payload = [
            'operation_id' => $operationId,
            'services' => [
                ['service_id' => 401, 'vehicle_plate' => 'ABC-123', 'technicians' => ['22222222']],
            ],
            'latitude' => -12.1234567,
            'longitude' => -77.1234567,
            'location_name' => 'Av. Lima 123, Lima',
            'fechaHoraInicio' => '2026-11-27T08:00',
            'fechaHoraFin' => '2026-11-27T17:00',
            'observacion' => 'Instalar el GPS.',
        ];

        $this->postJson(route('modules.programaciones.operaciones.attend'), $payload)
            ->assertOk()
            ->assertJsonPath('completed', false)
            ->assertJsonPath('assignments.0.registered', true)
            ->assertJsonPath('assignments.1.registered', false)
            ->assertJsonCount(1, 'registered');

        $this->assertDatabaseHas('operacion', [
            'idoperacion' => $operationId,
            'estado' => '0',
        ]);
        $this->assertDatabaseHas('detalleOperacion', [
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 401,
            'observacion' => 'Instalar el GPS.',
        ]);
        $this->assertDatabaseCount('detalleOperacion', 1);

        $this->postJson(route('modules.programaciones.operaciones.attend'), $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('services');
        $this->assertDatabaseCount('detalleOperacion', 1);

        $payload['services'] = [
            ['service_id' => 403, 'vehicle_plate' => 'ABC-123', 'technicians' => ['22222222']],
        ];
        $this->postJson(route('modules.programaciones.operaciones.attend'), $payload)
            ->assertOk()
            ->assertJsonPath('completed', true);
        $this->assertDatabaseHas('operacion', [
            'idoperacion' => $operationId,
            'estado' => '1',
        ]);
        $this->assertDatabaseCount('detalleOperacion', 2);
    }

    public function test_attendance_requires_the_specific_permission(): void
    {
        $this->seedAttendanceOperation();

        $this->postJson(route('modules.programaciones.operaciones.attend'), [])
            ->assertForbidden();
    }

    public function test_location_search_and_reverse_geocoding_use_the_configured_provider(): void
    {
        RateLimiter::clear('programaciones-nominatim');
        Http::fake([
            'https://nominatim.openstreetmap.org/search*' => Http::response([
                ['lat' => '-12.0464', 'lon' => '-77.0428', 'display_name' => 'Lima, Perú'],
            ]),
        ]);

        $this->getJson(route('modules.programaciones.operaciones.location.search', ['q' => 'Lima']))
            ->assertOk()
            ->assertJsonPath('0.display_name', 'Lima, Perú');
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/search')
            && $request->hasHeader('User-Agent')
            && $request->hasHeader('Accept-Language', 'es'));

        RateLimiter::clear('programaciones-nominatim');
        Http::fake([
            'https://nominatim.openstreetmap.org/reverse*' => Http::response([
                'display_name' => 'Av. Lima 123, Lima, Perú',
            ]),
        ]);
        $this->getJson(route('modules.programaciones.operaciones.location.reverse', [
            'lat' => '-12.0464',
            'lon' => '-77.0428',
        ]))
            ->assertOk()
            ->assertJsonPath('display_name', 'Av. Lima 123, Lima, Perú');
    }

    private function seedAttendanceOperation(): int
    {
        DB::table('vehiculo')->insert([
            'placa' => 'ABC-123',
            'marca' => 'Toyota',
            'modelo' => 'Corolla',
        ]);
        DB::table('cliente')->insert([
            'idcliente' => 'CLIENTE-2',
            'razonSocial' => 'Cliente Programaciones',
        ]);
        DB::table('cotizacion')->insert([
            'nroCotizacion' => 'COT-2',
            'batch_id' => 'PED-1',
            'cliente_idcliente' => 'CLIENTE-2',
        ]);
        DB::table('cargopersonal')->insert([
            ['idcargoPersonal' => 1, 'descripcion' => 'Área técnica'],
            ['idcargoPersonal' => 2, 'descripcion' => 'Coordinación'],
        ]);
        DB::table('personal')->insert([
            [
                'dniPersonal' => '11111111',
                'nombre' => 'Ana',
                'apellido' => 'Coordinadora',
                'cargoPersonal_idcargoPersonal' => 2,
                'estado' => '1',
            ],
            [
                'dniPersonal' => '22222222',
                'nombre' => 'Carlos',
                'apellido' => 'Técnico',
                'cargoPersonal_idcargoPersonal' => 1,
                'estado' => '1',
            ],
            [
                'dniPersonal' => '44444444',
                'nombre' => 'Isabel',
                'apellido' => 'Técnica',
                'cargoPersonal_idcargoPersonal' => 1,
                'estado' => '1',
            ],
        ]);
        DB::table('usuario')->insert([
            'usuario' => 'operador.programaciones',
            'personal_dniPersonal' => '11111111',
        ]);
        DB::table('tipoelemento')->insert([
            ['idtipoElemento' => 1, 'nombre' => 'Servicio técnico'],
            ['idtipoElemento' => 2, 'nombre' => 'Equipo GPS'],
            ['idtipoElemento' => 3, 'nombre' => 'Sensor de combustible'],
            ['idtipoElemento' => 4, 'nombre' => 'Servicio'],
            ['idtipoElemento' => 5, 'nombre' => 'Accesorio'],
        ]);
        DB::table('marca')->insert(['idmarca' => 1, 'nombreMarca' => 'Marca GPS']);
        DB::table('modelo')->insert([
            'idmodelo' => 1,
            'marca_idmarca' => 1,
            'nombreModelo' => 'Modelo X',
        ]);
        DB::table('almacen')->insert([
            [
                'idalmacen' => 1,
                'tipoElemento_idtipoElemento' => 1,
                'modelo_idmodelo' => null,
                'detalle' => 'SERVICIO TECNICO: Instalación GPS',
            ],
            [
                'idalmacen' => 2,
                'tipoElemento_idtipoElemento' => 2,
                'modelo_idmodelo' => 1,
                'detalle' => 'Equipo GPS',
            ],
            [
                'idalmacen' => 3,
                'tipoElemento_idtipoElemento' => 1,
                'modelo_idmodelo' => null,
                'detalle' => 'SERVICIO TECNICO: Instalación MDVR',
            ],
            [
                'idalmacen' => 4,
                'tipoElemento_idtipoElemento' => 3,
                'modelo_idmodelo' => null,
                'detalle' => 'Sensor de combustible',
            ],
            [
                'idalmacen' => 5,
                'tipoElemento_idtipoElemento' => 4,
                'modelo_idmodelo' => null,
                'detalle' => 'Servicio preventivo',
            ],
            [
                'idalmacen' => 6,
                'tipoElemento_idtipoElemento' => 5,
                'modelo_idmodelo' => null,
                'detalle' => 'Accesorio de prueba',
            ],
        ]);
        DB::table('elementoalmacen')->insert([
            ['imei' => 'IMEI-TEST-1', 'dispositivo_iddispositivo' => 2],
            ['imei' => 'SENSOR-TEST-1', 'dispositivo_iddispositivo' => 4],
            ['imei' => 'ACC-TEST-1', 'dispositivo_iddispositivo' => 6],
        ]);
        DB::table('detallecotizacion')->insert([
            [
                'iddetalleCotizacion' => 401,
                'cotizacion_nroCotizacion' => 'COT-2',
                'almacen_idalmacen' => 1,
                'cantidad' => 1,
            ],
            [
                'iddetalleCotizacion' => 402,
                'cotizacion_nroCotizacion' => 'COT-2',
                'almacen_idalmacen' => 2,
                'cantidad' => 1,
            ],
            [
                'iddetalleCotizacion' => 403,
                'cotizacion_nroCotizacion' => 'COT-2',
                'almacen_idalmacen' => 3,
                'cantidad' => 1,
            ],
            [
                'iddetalleCotizacion' => 404,
                'cotizacion_nroCotizacion' => 'COT-2',
                'almacen_idalmacen' => 4,
                'cantidad' => 1,
            ],
            [
                'iddetalleCotizacion' => 405,
                'cotizacion_nroCotizacion' => 'COT-2',
                'almacen_idalmacen' => 5,
                'cantidad' => 1,
            ],
        ]);
        DB::table('ticket')->where('idticket', 1)->update([
            'temp_data' => json_encode([
                'imeis' => ['402' => ['IMEI-TEST-1']],
                'component_imeis' => ['404' => [1 => 'SENSOR-TEST-1']],
                'placas' => ['402' => [0 => 'ABC-123']],
                'planes' => ['402' => [0 => ['401_1', '403_1', '404_1']]],
            ]),
        ]);

        return (int) DB::table('operacion')->insertGetId([
            'ticket_idticket' => 1,
            'pedidoReferencia' => 'PED-1',
            'estado' => '0',
        ]);
    }
}
