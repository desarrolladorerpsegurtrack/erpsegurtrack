<?php

namespace Tests\Feature;

use App\Http\Controllers\ProgramacionesController;
use App\Http\Controllers\TicketsController;
use App\Http\Middleware\EnsureErpAuthenticated;
use App\Services\OperacionesProgramacionService;
use App\Services\TicketsService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ProgramacionesOperacionesCrudTest extends TestCase
{
    use RefreshDatabase;

    private int $newOrderTypeId;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('tipooperacion', function (Blueprint $table): void {
            $table->increments('idtipoOperacion');
            $table->string('nomenclatura', 10)->nullable();
            $table->string('detalle', 100)->nullable();
        });
        $this->newOrderTypeId = (int) DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NI',
            'detalle' => 'Nuevo ingreso',
        ]);
        Schema::create('ticket', function (Blueprint $table): void {
            $table->increments('idticket');
            $table->string('pedidoReferencia', 45)->nullable();
            $table->string('estado', 30)->nullable();
            $table->unsignedInteger('tipoOperacion_idtipoOperacion')->nullable();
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
            $table->string('assignment', 64)->nullable();
            $table->string('vehiculo_placa', 20)->nullable();
            $table->string('locacion', 200)->nullable();
            $table->string('tecnico', 20)->nullable();
            $table->unsignedInteger('detNumerosDispositivo_iddetNumerosDispositivo')->nullable();
            $table->string('ubicacionDispositivo', 50)->nullable();
            $table->dateTime('fechaHoraInicioProgramada')->nullable();
            $table->dateTime('fechaHoraFinProgramadada')->nullable();
            $table->dateTime('fechaHoraFinProgramada')->nullable();
            $table->dateTime('fechaHoraInicio')->nullable();
            $table->dateTime('fechaHoraFin')->nullable();
            $table->string('coordenadas', 25)->nullable();
            $table->string('estado', 1)->nullable();
            $table->string('observacion', 200)->nullable();
            $table->string('imagen', 50)->nullable();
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
            $table->string('detalle')->nullable();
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
            $table->string('usaRedMovil', 3)->nullable();
        });
        Schema::create('elementoalmacen', function (Blueprint $table): void {
            $table->string('imei', 50)->primary();
            $table->unsignedInteger('dispositivo_iddispositivo');
        });
        Schema::create('operador', function (Blueprint $table): void {
            $table->increments('idoperador');
            $table->string('nombre', 50);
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
        DB::table('ticket')->insert([
            'idticket' => 1,
            'pedidoReferencia' => 'PED-1',
            'tipoOperacion_idtipoOperacion' => $this->newOrderTypeId,
        ]);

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

    public function test_completed_vista_one_creates_one_pending_operation_per_ticket(): void
    {
        DB::table('historialflujo')->insert([
            'ticket_idticket' => 1,
            'vista_idvista' => 1,
            'resultado' => 'completado',
        ]);
        DB::table('ticket')->insert(['idticket' => 2, 'pedidoReferencia' => 'PED-2']);
        DB::table('historialflujo')->insert([
            'ticket_idticket' => 2,
            'vista_idvista' => 2,
            'resultado' => 'completado',
        ]);
        DB::table('ticket')->insert([
            'idticket' => 3,
            'pedidoReferencia' => 'PED-3',
        ]);
        DB::table('historialflujo')->insert([
            'ticket_idticket' => 3,
            'vista_idvista' => 1,
            'detalle' => 'Avance parcial: 1 de 2 filas completadas',
            'resultado' => 'pendiente',
        ]);

        $service = app(TicketsService::class);
        $operationId = $service->ensureOperationForCompletedVista1(1);
        $partialOperationId = $service->ensureOperationForCompletedVista1(3);

        $this->assertNotNull($operationId);
        $this->assertSame($operationId, $service->ensureOperationForCompletedVista1(1));
        DB::table('ticket')->where('idticket', 1)->update([
            'temp_data' => json_encode(['placas' => ['402' => [0 => 'ABC-123']]]),
        ]);
        $service->ensureOperationForCompletedVista1(1);
        $this->assertDatabaseHas('operacion', [
            'idoperacion' => $operationId,
            'detalle' => 'ABC-123',
        ]);
        $this->assertNotNull($partialOperationId);
        $this->assertSame($partialOperationId, $service->ensureOperationForCompletedVista1(3));
        $this->assertNull($service->ensureOperationForCompletedVista1(2));
        $this->assertDatabaseCount('operacion', 2);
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

    public function test_completed_accessory_installation_view_eight_creates_one_pending_operation(): void
    {
        DB::table('tipooperacion')->insert([
            'idtipoOperacion' => TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID,
            'nomenclatura' => 'NIA',
            'detalle' => 'Instalación de accesorios',
        ]);
        DB::table('ticket')->insert([
            'idticket' => 13,
            'pedidoReferencia' => 'PED-NIA-13',
            'tipoOperacion_idtipoOperacion' => TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID,
            'temp_data' => json_encode([
                'operation_13' => [
                    'view_8' => [
                        'assignments' => [
                            [
                                'vehicle_plate' => 'ABC-123',
                                'ready' => true,
                                'selected_items' => ['10_unit_1'],
                            ],
                            [
                                'vehicle_plate' => 'XYZ-789',
                                'ready' => true,
                                'selected_items' => ['11_unit_1'],
                            ],
                        ],
                        'vehicle_configurations' => [
                            [
                                'vehicle_plate' => 'ABC-123',
                                'ready' => true,
                                'selected_items' => ['10_unit_1'],
                                'fecha_inicio' => '2026-12-17T08:00',
                                'fecha_fin' => '2026-12-17T18:00',
                                'ubicacion' => 'Ubicación por vehículo',
                                'latitud' => '-12.04',
                                'longitud' => '-77.03',
                                'contacto_idcontacto' => '22',
                            ],
                            [
                                'vehicle_plate' => 'XYZ-789',
                                'ready' => true,
                                'selected_items' => ['11_unit_1'],
                                'fecha_inicio' => '2026-12-18T08:00',
                                'fecha_fin' => '2026-12-18T18:00',
                                'ubicacion' => 'Ubicación general',
                                'latitud' => '-12.05',
                                'longitud' => '-77.04',
                                'contacto_idcontacto' => '11',
                            ],
                        ],
                    ],
                ],
            ], JSON_UNESCAPED_UNICODE),
        ]);
        DB::table('historialflujo')->insert([
            'ticket_idticket' => 13,
            'vista_idvista' => 8,
            'resultado' => 'completado',
        ]);

        $service = app(TicketsService::class);
        $operationId = $service->ensureOperationForCompletedAccessoryInstallationView8(13);

        $this->assertNotNull($operationId);
        $this->assertSame(
            $operationId,
            $service->ensureOperationForCompletedAccessoryInstallationView8(13)
        );
        $service->ensureOperationForCompletedAccessoryInstallationView8(13);

        $this->assertDatabaseCount('operacion', 1);
        $this->assertDatabaseHas('operacion', [
            'idoperacion' => $operationId,
            'ticket_idticket' => 13,
            'pedidoReferencia' => 'PED-NIA-13',
            'estado' => '0',
            'detalle' => 'Instalación de accesorio en unidad existente: ABC-123, XYZ-789',
        ]);
        $this->assertDatabaseCount('detalleOperacion', 0);
    }

    public function test_accessory_installation_view_eight_saves_comment_author(): void
    {
        DB::table('ticket')->insert([
            'idticket' => 13,
            'pedidoReferencia' => 'PED-NIA-13',
            'tipoOperacion_idtipoOperacion' => TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID,
            'temp_data' => json_encode([]),
        ]);

        $savedData = app(TicketsService::class)->persistTempSession(
            Request::create('/', 'POST', [
                'action' => 'save_progress',
                'comentario' => 'Comentario de Vista 8',
                'assignments' => [[
                    'vehicle_plate' => 'ABC-123',
                    'ready' => true,
                    'selected_items' => [],
                ]],
            ]),
            8,
            'ticket_temp_13',
            13,
            'coordinador.nia'
        );

        $this->assertSame(
            'Comentario de Vista 8',
            $savedData['operation_13']['view_8']['comment']
        );
        $this->assertSame(
            'coordinador.nia',
            $savedData['operation_13']['view_8']['comment_user']
        );
    }

    public function test_partial_accessory_installation_view_eight_creates_operation_without_details(): void
    {
        DB::table('tipooperacion')->insert([
            'idtipoOperacion' => TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID,
            'nomenclatura' => 'NIA',
            'detalle' => 'Instalación de accesorios',
        ]);
        DB::table('ticket')->insert([
            'idticket' => 13,
            'pedidoReferencia' => 'PED-NIA-13',
            'tipoOperacion_idtipoOperacion' => TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID,
            'temp_data' => json_encode([
                'operation_13' => [
                    'view_8' => [
                        'assignments' => [
                            ['vehicle_plate' => 'ABC-123', 'ready' => true, 'selected_items' => ['10_unit_1']],
                            ['vehicle_plate' => 'XYZ-789', 'ready' => false, 'selected_items' => ['11_unit_1']],
                        ],
                        'vehicle_configurations' => [
                            [
                                'vehicle_plate' => 'ABC-123',
                                'ready' => true,
                                'selected_items' => ['10_unit_1'],
                                'fecha_inicio' => '2026-12-17T08:00',
                                'fecha_fin' => '2026-12-17T18:00',
                                'ubicacion' => 'Lima',
                                'latitud' => '-12.04',
                                'longitud' => '-77.03',
                                'contacto_idcontacto' => '22',
                            ],
                            [
                                'vehicle_plate' => 'XYZ-789',
                                'ready' => false,
                                'selected_items' => ['11_unit_1'],
                                'fecha_inicio' => '2026-12-18T08:00',
                                'fecha_fin' => '2026-12-18T18:00',
                                'ubicacion' => 'Lima',
                                'latitud' => '-12.05',
                                'longitud' => '-77.04',
                                'contacto_idcontacto' => '11',
                            ],
                        ],
                    ],
                ],
            ], JSON_UNESCAPED_UNICODE),
        ]);
        DB::table('historialflujo')->insert([
            'ticket_idticket' => 13,
            'vista_idvista' => 8,
            'detalle' => 'Avance parcial: lote de vehículos NIA',
            'resultado' => 'pendiente',
        ]);

        $operationId = app(TicketsService::class)->ensureOperationForCompletedAccessoryInstallationView8(13);

        $this->assertNotNull($operationId);
        $this->assertDatabaseCount('detalleOperacion', 0);
        $this->assertDatabaseMissing('detalleOperacion', [
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 11,
            'vehiculo_placa' => 'XYZ-789',
        ]);
    }

    public function test_accessory_installation_view_twelve_finalizes_devices_and_marks_vehicle_processed(): void
    {
        Schema::table('elementoalmacen', function (Blueprint $table): void {
            $table->string('estado', 1)->nullable();
        });
        Schema::create('dispositivocliente', function (Blueprint $table): void {
            $table->string('iddispositivoCliente', 50)->primary();
            $table->string('vehiculo_placa', 20)->nullable();
            $table->string('marcaDispositivo', 50)->nullable();
            $table->string('modeloDispositivo', 100)->nullable();
            $table->dateTime('fechaInstalacion')->nullable();
            $table->string('estado', 1)->nullable();
        });
        DB::table('tipooperacion')->insert([
            'idtipoOperacion' => TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID,
            'nomenclatura' => 'NIA',
            'detalle' => 'Instalación de accesorios',
        ]);
        DB::table('vehiculo')->insert(['placa' => 'ABC-123']);
        DB::table('ticket')->insert([
            'idticket' => 13,
            'pedidoReferencia' => 'PED-NIA-13',
            'tipoOperacion_idtipoOperacion' => TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID,
            'temp_data' => json_encode([
                'operation_13' => [
                    'view_8' => [
                        'assignments' => [[
                            'vehicle_plate' => 'ABC-123',
                            'ready' => true,
                            'processed' => false,
                            'selected_items' => ['21_unit_1'],
                        ], [
                            'vehicle_plate' => 'XYZ-789',
                            'ready' => true,
                            'processed' => false,
                            'selected_items' => ['22_unit_1'],
                        ]],
                    ],
                ],
            ], JSON_UNESCAPED_UNICODE),
        ]);
        $operationId = (int) DB::table('operacion')->insertGetId([
            'ticket_idticket' => 13,
            'pedidoReferencia' => 'PED-NIA-13',
            'estado' => '0',
        ]);
        $detailOperationId = (int) DB::table('detalleOperacion')->insertGetId([
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 21,
            'vehiculo_placa' => 'ABC-123',
            'estado' => '0',
        ]);
        DB::table('complementoOperacion')->insert([
            'detalleOperacion_iddetalleOperacion' => $detailOperationId,
            'marca' => 'Marca test',
            'modelo' => 'Modelo test',
            'identificador' => 'IMEI-NIA-21',
        ]);
        DB::table('elementoalmacen')->insert([
            'imei' => 'IMEI-NIA-21',
            'dispositivo_iddispositivo' => 31,
            'estado' => '2',
        ]);
        $nextDetailId = (int) DB::table('detalleOperacion')->insertGetId([
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 22,
            'vehiculo_placa' => 'XYZ-789',
            'estado' => '0',
        ]);

        app(TicketsService::class)->persistAccessoryInstallationView12Statuses(
            13,
            [[
                'completion_key' => '21|ABC-123',
                'service_id' => 21,
                'plate' => 'ABC-123',
                'detail_operation_ids' => [$detailOperationId],
            ], [
                'completion_key' => '22|XYZ-789',
                'service_id' => 22,
                'plate' => 'XYZ-789',
                'detail_operation_ids' => [$nextDetailId],
            ]],
            ['21|ABC-123' => '1'],
            'En proceso',
            []
        );
        $this->assertDatabaseHas('detalleOperacion', [
            'iddetalleOperacion' => $detailOperationId,
            'estado' => '1',
            'observacion' => 'En proceso',
        ]);
        $pendingTempData = json_decode((string) DB::table('ticket')->where('idticket', 13)->value('temp_data'), true);
        $this->assertFalse(data_get($pendingTempData, 'operation_13.view_8.assignments.0.processed'));
        $this->assertSame(
            [],
            data_get($pendingTempData, 'operation_13.view_12.selected_vehicle_plates')
        );

        app(TicketsService::class)->persistAccessoryInstallationView12Statuses(
            13,
            [[
                'completion_key' => '21|ABC-123',
                'service_id' => 21,
                'plate' => 'ABC-123',
                'detail_operation_ids' => [$detailOperationId],
            ], [
                'completion_key' => '22|XYZ-789',
                'service_id' => 22,
                'plate' => 'XYZ-789',
                'detail_operation_ids' => [$nextDetailId],
            ]],
            ['21|ABC-123' => '2'],
            'Instalado correctamente'
        );

        $storedTempData = json_decode((string) DB::table('ticket')->where('idticket', 13)->value('temp_data'), true);
        $this->assertTrue(data_get($storedTempData, 'operation_13.view_8.assignments.0.processed'));
        $this->assertFalse(data_get($storedTempData, 'operation_13.view_8.assignments.1.processed'));
        $this->assertSame(
            ['ABC-123'],
            data_get($storedTempData, 'operation_13.view_12.selected_vehicle_plates')
        );
        $this->assertDatabaseHas('detalleOperacion', [
            'iddetalleOperacion' => $detailOperationId,
            'estado' => '2',
            'observacion' => 'Instalado correctamente',
        ]);
        $this->assertDatabaseHas('detalleOperacion', [
            'iddetalleOperacion' => $nextDetailId,
            'estado' => '0',
        ]);
        $this->assertDatabaseHas('dispositivocliente', [
            'iddispositivoCliente' => 'IMEI-NIA-21',
            'vehiculo_placa' => 'ABC-123',
            'estado' => '1',
        ]);
        $this->assertDatabaseHas('elementoalmacen', [
            'imei' => 'IMEI-NIA-21',
            'estado' => '2',
        ]);
        $this->assertDatabaseHas('operacion', [
            'idoperacion' => $operationId,
            'estado' => '1',
        ]);

        app(TicketsService::class)->persistAccessoryInstallationView12Statuses(
            13,
            [[
                'completion_key' => '21|ABC-123',
                'service_id' => 21,
                'plate' => 'ABC-123',
                'detail_operation_ids' => [$detailOperationId],
            ]],
            ['21|ABC-123' => '2'],
            'Instalado correctamente'
        );

        app(TicketsService::class)->persistAccessoryInstallationView12Statuses(
            13,
            [[
                'completion_key' => '22|XYZ-789',
                'service_id' => 22,
                'plate' => 'XYZ-789',
                'detail_operation_ids' => [$nextDetailId],
            ]],
            ['22|XYZ-789' => '2'],
            'Instalado correctamente'
        );

        $storedTempData = json_decode((string) DB::table('ticket')->where('idticket', 13)->value('temp_data'), true);
        $this->assertTrue(data_get($storedTempData, 'operation_13.view_8.assignments.1.processed'));
        $this->assertDatabaseHas('operacion', [
            'idoperacion' => $operationId,
            'estado' => '2',
        ]);
    }

    public function test_accessory_installation_view_nine_persists_component_imeis_without_operation_details(): void
    {
        DB::table('tipooperacion')->insert([
            'idtipoOperacion' => TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID,
            'nomenclatura' => 'NIA',
            'detalle' => 'Instalación de accesorios',
        ]);
        DB::table('ticket')->insert([
            'idticket' => 13,
            'pedidoReferencia' => 'PED-NIA-13',
            'tipoOperacion_idtipoOperacion' => TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID,
            'temp_data' => json_encode(['operation_13' => ['view_8' => []]], JSON_UNESCAPED_UNICODE),
        ]);
        $components = [
            [
                'detailId' => 21,
                'unitIndex' => 1,
                'almacenId' => 31,
                'vehicle_plate' => 'ABC-123',
                'selectedImei' => 'SENSOR-IMEI-21',
                'availableImeis' => ['SENSOR-IMEI-21'],
            ],
            [
                'detailId' => 22,
                'unitIndex' => 1,
                'almacenId' => 32,
                'vehicle_plate' => 'XYZ-789',
            ],
        ];
        $imeis = [
            '21' => ['1' => 'SENSOR-IMEI-21'],
            '22' => ['1' => 'ACCESSORY-IMEI-22'],
        ];

        app(TicketsService::class)->persistAccessoryInstallationView9Imeis(
            13,
            ['accessoryInstallationDispatchComponents' => $components],
            $imeis,
            ['ABC-123']
        );
        $this->assertNull(app(TicketsService::class)->accessoryInstallationView9Error(
            ['accessoryInstallationDispatchComponents' => $components],
            [],
            ['ABC-123']
        ));
        app(TicketsService::class)->persistAccessoryInstallationView9Imeis(
            13,
            ['accessoryInstallationDispatchComponents' => $components],
            [],
            ['ABC-123']
        );

        $this->assertDatabaseCount('detalleOperacion', 0);
        $this->assertDatabaseCount('complementoOperacion', 0);
        $storedTempData = json_decode((string) DB::table('ticket')->where('idticket', 13)->value('temp_data'), true);
        $this->assertSame(
            'SENSOR-IMEI-21',
            data_get($storedTempData, 'operation_13.view_9.component_imeis.21.1')
        );
        $this->assertNull(data_get($storedTempData, 'operation_13.view_9.component_imeis.22.1'));
        $this->assertSame(
            ['ABC-123'],
            data_get($storedTempData, 'operation_13.view_9.selected_vehicle_plates')
        );
    }

    public function test_accessory_installation_views_ten_and_eleven_persist_selected_plates_for_next_stage(): void
    {
        DB::table('tipooperacion')->insert([
            'idtipoOperacion' => TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID,
            'nomenclatura' => 'NIA',
            'detalle' => 'Instalación de accesorios',
        ]);
        DB::table('ticket')->insert([
            'idticket' => 13,
            'pedidoReferencia' => 'PED-NIA-13',
            'tipoOperacion_idtipoOperacion' => TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID,
            'temp_data' => json_encode(['operation_13' => ['view_8' => []]], JSON_UNESCAPED_UNICODE),
        ]);

        $service = app(TicketsService::class);
        $service->persistAccessoryInstallationViewSelectedPlates(13, 10, ['abc-123', 'ABC-123']);
        $service->persistAccessoryInstallationViewSelectedPlates(13, 11, ['XYZ-789']);

        $storedTempData = json_decode((string) DB::table('ticket')->where('idticket', 13)->value('temp_data'), true);
        $this->assertSame(
            ['ABC-123'],
            data_get($storedTempData, 'operation_13.view_10.selected_vehicle_plates')
        );
        $this->assertSame(
            ['XYZ-789'],
            data_get($storedTempData, 'operation_13.view_11.selected_vehicle_plates')
        );
    }

    public function test_accessory_installation_view_nine_loads_component_imeis_for_each_vehicle(): void
    {
        Schema::table('elementoalmacen', function (Blueprint $table): void {
            $table->string('estado', 1)->nullable();
        });
        Schema::create('dispositivocliente', function (Blueprint $table): void {
            $table->string('iddispositivoCliente', 50)->primary();
            $table->string('estado', 1)->nullable();
        });
        Schema::create('serviciocliente', function (Blueprint $table): void {
            $table->increments('idservicioCliente');
            $table->string('estado', 20)->nullable();
        });
        Schema::create('detalle_serviciodispositivo', function (Blueprint $table): void {
            $table->increments('iddetalleServicioDispositivo');
            $table->string('dispositivoCliente_iddispositivoCliente', 50);
            $table->unsignedInteger('servicioCliente_idservicioCliente');
            $table->unsignedInteger('estado')->nullable();
        });
        DB::table('tipooperacion')->insert([
            'idtipoOperacion' => TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID,
            'nomenclatura' => 'NIA',
            'detalle' => 'Instalación de accesorios',
        ]);
        DB::table('ticket')->insert([
            'idticket' => 13,
            'pedidoReferencia' => 'PED-NIA-13',
            'tipoOperacion_idtipoOperacion' => TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID,
            'temp_data' => json_encode(['operation_13' => ['view_8' => []]], JSON_UNESCAPED_UNICODE),
        ]);
        $operationId = (int) DB::table('operacion')->insertGetId([
            'ticket_idticket' => 13,
            'pedidoReferencia' => 'PED-NIA-13',
            'estado' => '0',
        ]);
        DB::table('elementoalmacen')->insert([
            ['imei' => 'SENSOR-IMEI-21', 'dispositivo_iddispositivo' => 31, 'estado' => '1'],
            ['imei' => 'ACCESSORY-IMEI-22', 'dispositivo_iddispositivo' => 32, 'estado' => '1'],
        ]);

        $categorizedItems = [
            'sensors' => [(object) [
                'assignment_key' => '21_unit_1',
                'iddetalleCotizacion' => 21,
                'almacen_idalmacen' => 31,
                'producto' => 'Sensor',
            ]],
            'accessories' => [(object) [
                'assignment_key' => '22_unit_1',
                'iddetalleCotizacion' => 22,
                'almacen_idalmacen' => 32,
                'producto' => 'Accesorio',
            ]],
        ];
        $assignments = [[
            'vehicle_plate' => 'ABC-123',
            'ready' => true,
            'selected_items' => ['21_unit_1', '22_unit_1'],
        ]];
        $service = app(TicketsService::class);
        $builder = new \ReflectionMethod($service, 'buildAccessoryInstallationDispatchData');
        $dispatchData = $builder->invoke(
            $service,
            13,
            $categorizedItems,
            $assignments,
            collect([(object) ['placa' => 'ABC-123', 'plataforma' => 'GPS']]),
            ['operation_13' => ['view_9' => []]]
        );

        $this->assertNull($dispatchData['error']);
        $this->assertSame('GPS', $dispatchData['rows'][0]['platform']);
        $this->assertSame('SENSOR-IMEI-21', $dispatchData['rows'][0]['sensors'][0]['availableImeis'][0]);
        $this->assertSame('ACCESSORY-IMEI-22', $dispatchData['rows'][0]['accessories'][0]['availableImeis'][0]);
        $this->assertCount(2, $dispatchData['components']);
    }

    public function test_accessory_installation_operation_attendance_exposes_selected_vehicle_items(): void
    {
        Schema::create('dispositivocliente', function (Blueprint $table): void {
            $table->string('iddispositivoCliente', 50)->primary();
            $table->string('vehiculo_placa', 20)->nullable();
            $table->string('marcaDispositivo', 50)->nullable();
            $table->string('modeloDispositivo', 100)->nullable();
            $table->dateTime('fechaInstalacion')->nullable();
            $table->string('estado', 1)->nullable();
        });
        Schema::create('detnumerosdispositivo', function (Blueprint $table): void {
            $table->increments('iddetNumerosDispositivo');
            $table->string('dispositivoCliente_iddispositivoCliente', 50);
            $table->string('numeroTelefonico_numeroTelefonico', 20);
            $table->dateTime('fechaAsignacion')->nullable();
        });
        Schema::create('simcard', function (Blueprint $table): void {
            $table->increments('idsimCard');
            $table->unsignedInteger('operador_idoperador');
        });
        Schema::create('detallesimcard', function (Blueprint $table): void {
            $table->increments('iddetalleSimCard');
            $table->string('numeroTelefonico_numeroTelefonico', 20);
            $table->unsignedInteger('simCard_idsimCard');
            $table->string('estado', 1)->nullable();
        });
        DB::table('tipooperacion')->insert([
            'idtipoOperacion' => TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID,
            'nomenclatura' => 'NIA',
            'detalle' => 'Instalación de accesorios',
        ]);
        DB::table('cotizacion')->insert([
            'nroCotizacion' => 'COT-NIA',
        ]);
        DB::table('tipoelemento')->insert([
            ['idtipoElemento' => 1, 'nombre' => 'Servicio técnico'],
            ['idtipoElemento' => 5, 'nombre' => 'Accesorio'],
        ]);
        DB::table('almacen')->insert([
            [
                'idalmacen' => 30,
                'tipoElemento_idtipoElemento' => 1,
                'detalle' => 'SERVICIO TECNICO: Instalación de accesorio',
            ],
            [
                'idalmacen' => 31,
                'tipoElemento_idtipoElemento' => 5,
                'detalle' => 'Memoria SSD',
            ],
            [
                'idalmacen' => 32,
                'tipoElemento_idtipoElemento' => 1,
                'detalle' => 'Equipo GPS existente',
            ],
        ]);
        DB::table('elementoalmacen')->insert([
            'imei' => 'IMEI-GPS-ABC',
            'dispositivo_iddispositivo' => 32,
        ]);
        DB::table('vehiculo')->insert([
            'placa' => 'ABC-123',
            'marca' => 'HINO',
            'modelo' => 'DUTRO',
        ]);
        DB::table('dispositivocliente')->insert([
            'iddispositivoCliente' => 'IMEI-GPS-ABC',
            'vehiculo_placa' => 'ABC-123',
            'marcaDispositivo' => 'Marca GPS',
            'modeloDispositivo' => 'Modelo GPS',
            'fechaInstalacion' => '2026-01-01 08:00:00',
            'estado' => '1',
        ]);
        DB::table('detnumerosdispositivo')->insert([
            'dispositivoCliente_iddispositivoCliente' => 'IMEI-GPS-ABC',
            'numeroTelefonico_numeroTelefonico' => '999111222',
            'fechaAsignacion' => '2026-01-01 08:00:00',
        ]);
        DB::table('operador')->insert([
            'idoperador' => 1,
            'nombre' => 'Movistar',
        ]);
        DB::table('simcard')->insert([
            'idsimCard' => 1,
            'operador_idoperador' => 1,
        ]);
        DB::table('detallesimcard')->insert([
            'numeroTelefonico_numeroTelefonico' => '999111222',
            'simCard_idsimCard' => 1,
            'estado' => '0',
        ]);
        DB::table('detallecotizacion')->insert([
            [
                'iddetalleCotizacion' => 20,
                'cotizacion_nroCotizacion' => 'COT-NIA',
                'almacen_idalmacen' => 30,
                'cantidad' => 1,
            ],
            [
                'iddetalleCotizacion' => 21,
                'cotizacion_nroCotizacion' => 'COT-NIA',
                'almacen_idalmacen' => 31,
                'cantidad' => 1,
            ],
        ]);
        DB::table('ticket')->insert([
            'idticket' => 13,
            'pedidoReferencia' => 'COT-NIA',
            'tipoOperacion_idtipoOperacion' => TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID,
            'estado' => 'En proceso',
            'temp_data' => json_encode([
                'operation_13' => [
                    'view_8' => [
                        'comment' => 'Comentario de Vista 8',
                        'comment_user' => 'coordinador.nia',
                        'location' => [
                            'fecha_inicio' => '2026-12-17T08:00',
                            'fecha_fin' => '2026-12-17T18:00',
                            'ubicacion' => 'Lima',
                            'latitud' => '-12.04',
                            'longitud' => '-77.03',
                        ],
                        'assignments' => [[
                            'vehicle_plate' => 'ABC-123',
                            'ready' => true,
                            'selected_items' => ['20_unit_1', '21_unit_1'],
                        ]],
                        'vehicle_configurations' => [[
                            'vehicle_plate' => 'ABC-123',
                            'fecha_inicio' => '2026-12-17T08:00',
                            'fecha_fin' => '2026-12-17T18:00',
                            'ubicacion' => 'Lima',
                            'latitud' => '-12.04',
                            'longitud' => '-77.03',
                        ]],
                    ],
                    'view_9' => [
                        'component_imeis' => [
                            21 => [1 => 'IMEI-NIA-21'],
                        ],
                    ],
                ],
            ], JSON_UNESCAPED_UNICODE),
        ]);
        $operationId = (int) DB::table('operacion')->insertGetId([
            'ticket_idticket' => 13,
            'pedidoReferencia' => 'COT-NIA',
            'estado' => '0',
        ]);
        $cargoId = (int) DB::table('cargopersonal')->insertGetId([
            'descripcion' => 'Area tecnica',
        ]);
        DB::table('personal')->insert([
            'dniPersonal' => '22222222',
            'nombre' => 'Técnico',
            'apellido' => 'NIA',
            'cargoPersonal_idcargoPersonal' => $cargoId,
            'estado' => '1',
        ]);
        DB::table('usuario')->insert([
            'usuario' => 'coordinador.nia',
            'personal_dniPersonal' => '22222222',
        ]);

        $data = app(OperacionesProgramacionService::class)->attendanceData($operationId);

        $this->assertSame('Vista 8', $data['operation']['source_view_name']);
        $this->assertSame('Técnico NIA', $data['operation']['source_view_author_name']);
        $this->assertSame('Comentario de Vista 8', $data['operation']['source_view_comment']);
        $this->assertCount(1, $data['assignments']);
        $this->assertSame('SERVICIO TECNICO: Instalación de accesorio', $data['assignments'][0]['service_name']);
        $this->assertSame('ABC-123', $data['assignments'][0]['plate']);
        $this->assertSame('Equipo GPS existente', $data['assignments'][0]['equipment']);
        $this->assertSame('IMEI-GPS-ABC', $data['assignments'][0]['imei']);
        $this->assertSame('999111222', $data['assignments'][0]['phone_number']);
        $this->assertSame('Movistar', $data['assignments'][0]['operator']);
        $this->assertSame('Memoria SSD', $data['assignments'][0]['components'][0]['product']);
        $this->assertSame('IMEI-NIA-21', $data['assignments'][0]['components'][0]['identifier']);
        $this->assertSame('accesorio', $data['assignments'][0]['components'][0]['category']);
        $this->assertSame('HINO', $data['assignments'][0]['vehicle_brand']);
        $this->assertSame('DUTRO', $data['assignments'][0]['vehicle_model']);
        $this->assertFalse($data['assignments'][0]['registered']);
        $this->assertSame('Lima', $data['assignments'][0]['suggested_schedule']['location']);
        $this->assertSame([], $data['registered']);
        $this->assertDatabaseCount('detalleOperacion', 0);

        $registration = app(OperacionesProgramacionService::class)->registerServices(
            $operationId,
            [
                'services' => [[
                    'service_id' => 20,
                    'vehicle_plate' => 'ABC-123',
                    'technicians' => ['22222222'],
                ]],
                'latitude' => -12.04,
                'longitude' => -77.03,
                'location_name' => 'Lima',
                'fechaHoraInicio' => '2026-12-17T08:00',
                'fechaHoraFin' => '2026-12-17T18:00',
                'observacion' => 'Instalación NIA',
            ],
            'coordinador.nia'
        );

        $this->assertTrue($registration['completed']);
        $this->assertSame('1', $registration['operation_status']);
        $this->assertTrue($registration['assignments'][0]['registered']);
        $this->assertDatabaseHas('detalleOperacion', [
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 20,
            'vehiculo_placa' => 'ABC-123',
            'tecnico' => '22222222',
            'estado' => '1',
        ]);
        $detailId = DB::table('detalleOperacion')
            ->where('operacion_idoperacion', $operationId)
            ->where('detalleCotizacion_iddetalleCotizacion', 20)
            ->value('iddetalleOperacion');
        $this->assertDatabaseHas('complementoOperacion', [
            'detalleOperacion_iddetalleOperacion' => $detailId,
            'identificador' => 'IMEI-NIA-21',
        ]);
    }

    public function test_accessory_installation_imeis_are_reserved_from_other_ticket_flows(): void
    {
        DB::table('ticket')->insert([
            'idticket' => 13,
            'pedidoReferencia' => 'PED-NIA-13',
            'tipoOperacion_idtipoOperacion' => TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID,
            'estado' => 'En proceso',
            'temp_data' => json_encode([
                'operation_13' => [
                    'view_9' => [
                        'component_imeis' => [
                            21 => [1 => 'SENSOR-IMEI-21'],
                            22 => [1 => 'ACCESSORY-IMEI-22'],
                        ],
                    ],
                ],
            ], JSON_UNESCAPED_UNICODE),
        ]);

        $service = app(TicketsService::class);
        $reservations = (new \ReflectionMethod($service, 'getReservedTempResources'))
            ->invoke($service, 1);

        $this->assertTrue($reservations['imeis']['SENSOR-IMEI-21']);
        $this->assertTrue($reservations['imeis']['ACCESSORY-IMEI-22']);
    }

    public function test_operation_detail_saves_customer_and_complete_vehicle_plates_within_limit(): void
    {
        DB::table('cliente')->insert([
            'idcliente' => 'CLIENTE-OP',
            'razonSocial' => 'Cliente Programaciones',
        ]);
        DB::table('cotizacion')->insert([
            'nroCotizacion' => 'COT-OP',
            'batch_id' => 'PED-1',
            'cliente_idcliente' => 'CLIENTE-OP',
        ]);

        $plates = [];
        for ($index = 1; $index <= 12; $index++) {
            $plates[] = \sprintf('PLACA%015d', $index);
        }
        DB::table('ticket')->where('idticket', 1)->update([
            'temp_data' => json_encode([
                'placas' => [
                    401 => \array_slice($plates, 0, 2),
                ],
            ], JSON_UNESCAPED_UNICODE),
        ]);
        DB::table('historialflujo')->insert([
            'ticket_idticket' => 1,
            'vista_idvista' => 1,
            'detalle' => 'Avance parcial: 1 de 2 filas completadas',
            'resultado' => 'pendiente',
        ]);

        $service = app(TicketsService::class);
        $operationId = $service->ensureOperationForCompletedVista1(1);
        DB::table('ticket')->where('idticket', 1)->update([
            'temp_data' => json_encode([
                'placas' => [
                    401 => $plates,
                ],
            ], JSON_UNESCAPED_UNICODE),
        ]);
        $this->assertSame($operationId, $service->ensureOperationForCompletedVista1(1));

        $detail = (string) DB::table('operacion')
            ->where('idoperacion', $operationId)
            ->value('detalle');
        $expectedDetail = 'Cliente Programaciones, '.implode(', ', \array_slice($plates, 0, 8));

        $this->assertSame($expectedDetail, $detail);
        $this->assertLessThanOrEqual(200, mb_strlen($detail));
        $this->assertStringNotContainsString($plates[8], $detail);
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
                'fechaHoraInicioProgramada' => '2026-11-18 10:00:00',
                'fechaHoraFinProgramadada' => '2026-11-18 11:00:00',
            ],
            [
                'operacion_idoperacion' => $operationId,
                'fechaHoraInicioProgramada' => '2026-11-18 08:00:00',
                'fechaHoraFinProgramadada' => '2026-11-18 12:00:00',
            ],
        ]);
        DB::table('ticket')->insert([
            'idticket' => 2,
            'pedidoReferencia' => 'PED-2',
            'estado' => 'Anulado',
        ]);
        DB::table('operacion')->insert([
            'ticket_idticket' => 2,
            'estado' => '0',
        ]);

        $this->get(route('modules.programaciones.operaciones.index').'?q=Cliente%20Demo')
            ->assertOk()
            ->assertSee('Gestión')
            ->assertSee('Operación')
            ->assertSee('Nuevo ingreso')
            ->assertDontSee('NI - Nuevo ingreso')
            ->assertSee('#1')
            ->assertDontSee('#2')
            ->assertSee('Cliente Demo · Cotización: COT-1')
            ->assertSee('2026-11-18 08:00:00')
            ->assertSee('2026-11-18 12:00:00')
            ->assertSee('Sin programar')
            ->assertSee('Filtro')
            ->assertSee('Acciones')
            ->assertDontSee('Atender')
            ->assertDontSee('data-operation-attend="1"', false)
            ->assertDontSee('class="programaciones-operation-action"', false)
            ->assertDontSee('Atender programaciones')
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
            ->assertDontSee('Atender')
            ->assertDontSee('data-operation-attend="1"', false)
            ->assertDontSee('data-operation-reprogram="1"', false);

        $this->withSession([
            'erp_auth' => [
                'usuario' => 'operador.programaciones',
                'roles' => ['operador'],
                'modules' => ['programaciones.operaciones'],
                'permissions' => ['programaciones.operaciones' => ['ver', 'atender']],
            ],
        ])->get(route('modules.programaciones.operaciones.index').'?q=Cliente%20Demo')
            ->assertOk()
            ->assertSee('Atender')
            ->assertSee('data-operation-attend="1"', false)
            ->assertSee('Atender programaciones');

        DB::table('operacion')->where('idoperacion', $operationId)->update(['estado' => '2']);
        $this->get(route('modules.programaciones.operaciones.index').'?q=Cliente%20Demo')
            ->assertOk()
            ->assertSee('Ver')
            ->assertSee('data-operation-view="1"', false);

        $this->assertFalse(Route::has('modules.programaciones.operaciones.create'));
        $this->assertFalse(Route::has('modules.programaciones.operaciones.store'));
        $this->assertFalse(Route::has('modules.tickets.programaciones.finalize'));
    }

    public function test_operations_status_action_column_uses_the_granular_edit_permission(): void
    {
        $operationId = (int) DB::table('operacion')->insertGetId([
            'ticket_idticket' => 1,
            'estado' => '0',
        ]);

        $this->withSession([
            'erp_auth' => [
                'usuario' => 'operador.programaciones',
                'roles' => ['operador'],
                'modules' => ['programaciones.operaciones'],
                'permissions' => [
                    'programaciones.operaciones' => ['ver', 'editar'],
                ],
            ],
        ])->get(route('modules.programaciones.operaciones.index'))
            ->assertOk()
            ->assertSee('canEditServiceStatus: true', false)
            ->assertDontSee('data-operation-attend="'.$operationId.'"', false)
            ->assertDontSee('Atender programaciones');

        $this->withSession([
            'erp_auth' => [
                'usuario' => 'operador.programaciones',
                'roles' => ['operador'],
                'modules' => ['programaciones.operaciones'],
                'permissions' => [
                    'programaciones.operaciones' => ['ver'],
                ],
            ],
        ])->get(route('modules.programaciones.operaciones.index'))
            ->assertOk()
            ->assertSee('canEditServiceStatus: false', false)
            ->assertDontSee('data-operation-attend="'.$operationId.'"', false)
            ->assertDontSee('Atender programaciones');

        $this->withSession([
            'erp_auth' => [
                'usuario' => 'operador.programaciones',
                'roles' => ['operador'],
                'modules' => ['programaciones.operaciones'],
                'permissions' => [
                    'programaciones.operaciones' => ['ver', 'atender'],
                ],
            ],
        ])->get(route('modules.programaciones.operaciones.index'))
            ->assertOk()
            ->assertSee('data-operation-attend="'.$operationId.'"', false)
            ->assertSee('Atender programaciones');
    }

    public function test_operations_filter_lists_and_filters_by_existing_operation_type(): void
    {
        $maintenanceTypeId = (int) DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'MT',
            'detalle' => 'Mantenimiento',
        ]);
        DB::table('ticket')->insert([
            'idticket' => 2,
            'pedidoReferencia' => 'PED-2',
            'tipoOperacion_idtipoOperacion' => $maintenanceTypeId,
        ]);
        DB::table('operacion')->insert([
            ['ticket_idticket' => 1, 'estado' => '0'],
            ['ticket_idticket' => 2, 'estado' => '0'],
        ]);

        $this->get(route('modules.programaciones.operaciones.index').'?operacion='.$this->newOrderTypeId)
            ->assertOk()
            ->assertSee('<option value="'.$this->newOrderTypeId.'" selected>', false)
            ->assertSee('<option value="'.$maintenanceTypeId.'"', false)
            ->assertSee('Nuevo ingreso')
            ->assertSee('Mantenimiento')
            ->assertDontSee('#2');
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
            ->assertDontSee('title="Ir a Operaciones"', false)
            ->assertSee('data-programaciones-calendar')
            ->assertSee('Filtro')
            ->assertSee('Selecciona un filtro')
            ->assertSee('data-calendar-filter-apply', false)
            ->assertSee('data-calendar-filter', false)
            ->assertSee('<select data-calendar-filter', false)
            ->assertSeeInOrder(['programaciones-calendar-filters', 'data-programaciones-calendar'], false)
            ->assertDontSee('Próximas programaciones');

        $this->withSession([
            'erp_auth' => [
                'usuario' => 'operador.programaciones',
                'roles' => ['operador'],
                'modules' => ['programaciones.calendario'],
                'permissions' => ['programaciones.calendario' => ['ver', 'crear']],
            ],
        ])->get(route('modules.programaciones.calendario.index'))
            ->assertOk()
            ->assertSee('title="Ir a Operaciones"', false)
            ->assertSee('Programar');
    }

    public function test_operations_list_counts_scheduled_services_before_they_are_finalized(): void
    {
        $operationId = $this->seedAttendanceOperation();
        DB::table('detalleOperacion')->insert([
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 401,
                'vehiculo_placa' => 'ABC-123',
                'estado' => '1',
            ],
        ]);

        $this->get(route('modules.programaciones.operaciones.index'))
            ->assertOk()
            ->assertSee('Avance')
            ->assertSee('1 de 2');
    }

    public function test_cancelled_gestion_is_hidden_from_operations_list(): void
    {
        DB::table('ticket')->insert([
            'idticket' => 2,
            'pedidoReferencia' => 'PED-2',
            'estado' => 'Anulado',
        ]);
        DB::table('operacion')->insert([
            ['ticket_idticket' => 1, 'estado' => '0'],
            ['ticket_idticket' => 2, 'estado' => '0'],
        ]);

        $this->get(route('modules.programaciones.operaciones.index'))
            ->assertOk()
            ->assertSee('#1')
            ->assertDontSee('#2');
    }

    public function test_cancelled_gestion_is_hidden_from_programming_calendar(): void
    {
        DB::table('ticket')->insert([
            'idticket' => 2,
            'pedidoReferencia' => 'PED-2',
            'estado' => 'Anulado',
        ]);
        $operationIds = [
            1 => (int) DB::table('operacion')->insertGetId([
                'ticket_idticket' => 1,
                'estado' => '0',
            ]),
            2 => (int) DB::table('operacion')->insertGetId([
                'ticket_idticket' => 2,
                'estado' => '0',
            ]),
        ];
        DB::table('detalleOperacion')->insert([
            [
                'operacion_idoperacion' => $operationIds[1],
                'fechaHoraInicioProgramada' => '2026-12-20 10:00:00',
                'fechaHoraFinProgramada' => '2026-12-20 11:00:00',
                'estado' => '0',
            ],
            [
                'operacion_idoperacion' => $operationIds[2],
                'fechaHoraInicioProgramada' => '2026-12-20 10:00:00',
                'fechaHoraFinProgramada' => '2026-12-20 11:00:00',
                'estado' => '0',
            ],
        ]);

        $response = $this->withSession([
            'erp_auth' => [
                'usuario' => 'operador.programaciones',
                'roles' => ['operador'],
                'modules' => ['programaciones.calendario'],
                'permissions' => ['programaciones.calendario' => ['ver']],
            ],
        ])->get(route('modules.programaciones.calendario.index'));

        $response->assertOk();
        preg_match("/data-events='([^']+)'/", $response->getContent(), $eventDataMatch);
        $events = json_decode($eventDataMatch[1] ?? '', true);
        $this->assertCount(1, $events);
        $this->assertSame(1, $events[0]['extendedProps']['ticket'] ?? null);
    }

    public function test_calendar_filter_lists_only_display_categories_and_event_details(): void
    {
        DB::table('cliente')->insert([
            'idcliente' => 'CLIENTE-CAL',
            'razonSocial' => 'Cliente Calendario',
        ]);
        DB::table('cotizacion')->insert([
            'nroCotizacion' => 'COT-CAL',
            'batch_id' => 'PED-1',
            'cliente_idcliente' => 'CLIENTE-CAL',
        ]);
        DB::table('cargopersonal')->insert([
            'idcargoPersonal' => 1,
            'descripcion' => 'Área técnica',
        ]);
        DB::table('personal')->insert([
            'dniPersonal' => '22222222',
            'nombre' => 'Carlos',
            'apellido' => 'Técnico',
            'cargoPersonal_idcargoPersonal' => 1,
            'estado' => '1',
        ]);
        $operationId = (int) DB::table('operacion')->insertGetId([
            'ticket_idticket' => 1,
            'estado' => '0',
        ]);
        DB::table('ticket')->insert([
            'idticket' => 2,
            'pedidoReferencia' => 'PED-2',
            'estado' => 'Anulado',
        ]);
        $cancelledOperationId = (int) DB::table('operacion')->insertGetId([
            'ticket_idticket' => 2,
            'estado' => '0',
        ]);
        DB::table('detalleOperacion')->insert([
            [
                'operacion_idoperacion' => $operationId,
                'tecnico' => '22222222',
                'fechaHoraInicioProgramada' => '2026-12-03 10:00:00',
                'fechaHoraFinProgramada' => '2026-12-03 11:00:00',
                'estado' => '0',
            ],
            [
                'operacion_idoperacion' => $cancelledOperationId,
                'tecnico' => '22222222',
                'fechaHoraInicioProgramada' => '2026-12-03 10:00:00',
                'fechaHoraFinProgramada' => '2026-12-03 11:00:00',
                'estado' => '0',
            ],
        ]);

        $calendarResponse = $this->withSession([
            'erp_auth' => [
                'usuario' => 'operador.programaciones',
                'roles' => ['operador'],
                'modules' => ['programaciones.calendario', 'programaciones.operaciones'],
                'permissions' => [
                    'programaciones.calendario' => ['ver', 'editar'],
                    'programaciones.operaciones' => ['ver', 'atender', 'editar'],
                ],
            ],
        ])->get(route('modules.programaciones.calendario.index'));

        $calendarResponse->assertOk()
            ->assertSeeInOrder([
                '<option value="">Selecciona un filtro</option>',
                '<option value="technician">Técnico</option>',
                '<option value="company">Empresa</option>',
                '<option value="time">Hora</option>',
                '<option value="operationType">Tipo de operación</option>',
            ], false)
            ->assertSee('data-calendar-filter-apply', false)
            ->assertDontSee('<option value="technician:22222222"', false)
            ->assertDontSee('<option value="company:CLIENTE-CAL"', false)
            ->assertSee('Carlos T\u00e9cnico')
            ->assertSee('Cliente Calendario')
            ->assertSee('timeLabel')
            ->assertSee('NI - Nuevo ingreso')
            ->assertSee('<select data-calendar-filter', false);

        preg_match("/data-events='([^']+)'/", $calendarResponse->getContent(), $eventDataMatch);
        $calendarEvents = json_decode($eventDataMatch[1] ?? '', true);
        $this->assertSame(
            1,
            count($calendarEvents),
        );
        $this->assertSame(
            1,
            $calendarEvents[0]['extendedProps']['ticket'] ?? null,
        );
        $this->assertSame(
            ['programaciones-event--in-progress'],
            $calendarEvents[0]['classNames'] ?? null
        );
        $this->assertSame('in-progress', $calendarEvents[0]['extendedProps']['status'] ?? null);
        $this->assertSame('En proceso', $calendarEvents[0]['extendedProps']['statusLabel'] ?? null);
        $this->assertSame('10:00 – 11:00', $calendarEvents[0]['extendedProps']['timeLabel'] ?? null);
        $this->assertSame(
            '2026-12-03 10:00',
            Carbon::parse($calendarEvents[0]['extendedProps']['startDateTime'])->format('Y-m-d H:i')
        );
        $this->assertSame(
            '2026-12-03 11:00',
            Carbon::parse($calendarEvents[0]['extendedProps']['endDateTime'])->format('Y-m-d H:i')
        );
        $this->assertSame('Cliente Calendario', $calendarEvents[0]['extendedProps']['company'] ?? null);
        $this->assertTrue($calendarEvents[0]['extendedProps']['canReprogram'] ?? false);
        $this->assertArrayNotHasKey('canReopenStatus', $calendarEvents[0]['extendedProps'] ?? []);

        foreach ([
            'data-event-detail-company',
            'data-event-detail-ticket',
            'data-event-detail-actions',
            'data-event-detail-reprogram',
            'data-event-detail-copy',
            'data-event-detail-components',
            'data-event-detail-plate',
            'data-event-detail-vehicle',
            'data-event-detail-start',
            'data-event-detail-end',
            'data-event-detail-service',
            'data-event-detail-technicians',
            'data-event-detail-equipment',
            'data-event-detail-imei',
            'data-event-detail-phone-number',
            'data-event-detail-operator',
            'data-event-detail-location',
            'data-event-detail-contact-name',
            'data-event-detail-contact-phone',
            'data-event-detail-contact-type',
            'data-event-detail-observation',
        ] as $modalElement) {
            $calendarResponse->assertSee($modalElement, false);
        }
        $calendarResponse->assertDontSee('Editar estado')
            ->assertDontSee('Confirmar cambio de estado')
            ->assertDontSee('data-programaciones-status-confirm');

        DB::table('operacion')->where('idoperacion', $operationId)->update(['estado' => '2']);
        DB::table('detalleOperacion')->where('operacion_idoperacion', $operationId)->update(['estado' => '2']);
        $finalizedEvents = $this->get(route('modules.programaciones.calendario.index'));
        preg_match("/data-events='([^']+)'/", $finalizedEvents->getContent(), $finalizedEventDataMatch);
        $finalizedCalendarEvents = json_decode($finalizedEventDataMatch[1] ?? '', true);
        $this->assertFalse($finalizedCalendarEvents[0]['extendedProps']['canReprogram'] ?? true);

        DB::table('historialflujo')->insert([
            'ticket_idticket' => 1,
            'vista_idvista' => 6,
            'resultado' => 'finalizado',
        ]);
    }

    public function test_coordinator_can_reopen_finalized_operation_before_ticket_view_six(): void
    {
        $operationId = (int) DB::table('operacion')->insertGetId([
            'ticket_idticket' => 1,
            'estado' => '2',
        ]);
        DB::table('detalleOperacion')->insert([
            'operacion_idoperacion' => $operationId,
            'estado' => '1',
        ]);

        $response = $this->withSession([
            'erp_auth' => [
                'usuario' => 'coordinador.programaciones',
                'roles' => ['operador'],
                'modules' => ['programaciones.operaciones'],
                'permissions' => ['programaciones.operaciones' => ['ver', 'atender', 'editar']],
            ],
        ])->postJson(route('modules.programaciones.operaciones.reopen.update', $operationId));

        $response->assertOk()
            ->assertJsonPath('message', 'La operación volvió al estado En proceso.');
        $this->assertDatabaseHas('operacion', [
            'idoperacion' => $operationId,
            'estado' => '1',
        ]);
        $this->assertDatabaseHas('detalleOperacion', [
            'operacion_idoperacion' => $operationId,
            'estado' => '1',
        ]);
    }

    public function test_finalized_operation_cannot_be_reopened_after_ticket_view_six(): void
    {
        $operationId = (int) DB::table('operacion')->insertGetId([
            'ticket_idticket' => 1,
            'estado' => '2',
        ]);
        DB::table('detalleOperacion')->insert([
            'operacion_idoperacion' => $operationId,
            'estado' => '2',
        ]);
        DB::table('historialflujo')->insert([
            'ticket_idticket' => 1,
            'vista_idvista' => 6,
            'resultado' => 'completado',
        ]);

        $response = $this->withSession([
            'erp_auth' => [
                'usuario' => 'coordinador.programaciones',
                'roles' => ['operador'],
                'modules' => ['programaciones.operaciones'],
                'permissions' => ['programaciones.operaciones' => ['ver', 'atender', 'editar']],
            ],
        ])->postJson(route('modules.programaciones.operaciones.reopen.update', $operationId));

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('operation_id');
        $this->assertDatabaseHas('operacion', [
            'idoperacion' => $operationId,
            'estado' => '2',
        ]);
        $this->assertDatabaseHas('detalleOperacion', [
            'operacion_idoperacion' => $operationId,
            'estado' => '2',
        ]);
    }

    public function test_reopening_finalized_operation_requires_edit_permission(): void
    {
        $operationId = (int) DB::table('operacion')->insertGetId([
            'ticket_idticket' => 1,
            'estado' => '2',
        ]);

        $this->withSession([
            'erp_auth' => [
                'usuario' => 'tecnico.programaciones',
                'roles' => ['operador'],
                'modules' => ['programaciones.operaciones'],
                'permissions' => ['programaciones.operaciones' => ['ver', 'atender']],
            ],
        ])->postJson(route('modules.programaciones.operaciones.reopen.update', $operationId))
            ->assertForbidden();

        $this->assertDatabaseHas('operacion', [
            'idoperacion' => $operationId,
            'estado' => '2',
        ]);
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

    public function test_individual_vehicle_programming_is_saved_and_used_by_programaciones(): void
    {
        $this->seedAttendanceOperation();
        $programming = [
            'fecha_inicio' => '2026-12-15T09:00',
            'fecha_fin' => '2026-12-15T11:00',
            'ubicacion' => 'Av. Particular 123',
            'latitud' => '-12.1',
            'longitud' => '-77.1',
            'contacto_idcontacto' => '',
        ];

        $savedData = app(TicketsService::class)->persistTempSession(
            Request::create('/', 'POST', [
                'action' => 'save_progress',
                'comentario' => 'Comentario de Vista 1',
                'vehiculo_programacion' => ['402' => ['0' => $programming]],
            ]),
            1,
            'ticket_temp_1',
            1,
            'operador.programaciones'
        );

        $this->assertSame($programming, $savedData['vehiculo_programacion']['402'][0]);
        $this->assertSame('Comentario de Vista 1', $savedData['comentario_vista1']);
        $this->assertSame('operador.programaciones', $savedData['comentario_vista1_usuario']);

        $operationId = (int) DB::table('operacion')->where('ticket_idticket', 1)->value('idoperacion');
        $savedData['referencia_cliente'] = [
            'fecha_inicio' => '2026-12-16T08:00',
            'fecha_fin' => '2026-12-16T17:00',
            'ubicacion' => 'Av. General 456',
            'latitud' => '-12.2',
            'longitud' => '-77.2',
        ];
        $savedData['vehiculo_programacion']['402'][0] = array_merge($programming, [
            'contacto_idcontacto' => '10',
        ]);
        $savedData['placas']['402'][1] = 'XYZ-789';
        $savedData['planes']['402'][1] = ['401_1', '403_1'];
        DB::table('detallecotizacion')->where('iddetalleCotizacion', 402)->update(['cantidad' => 2]);
        DB::table('vehiculo')->insert([
            'placa' => 'XYZ-789',
            'marca' => 'Toyota',
            'modelo' => 'Yaris',
        ]);
        DB::table('tipocontacto')->insert([
            'idtipoContacto' => 1,
            'detalle' => 'Coordinador',
        ]);
        DB::table('contacto')->insert([
            [
                'idcontacto' => 9,
                'tipoContacto_idtipoContacto' => 1,
                'nombreApellido' => 'Contacto General',
                'numero' => '995890371',
            ],
            [
                'idcontacto' => 10,
                'tipoContacto_idtipoContacto' => 1,
                'nombreApellido' => 'Contacto del Vehículo',
                'numero' => '999111222',
            ],
        ]);
        DB::table('ticket')->where('idticket', 1)->update([
            'contacto_idcontacto' => 9,
            'temp_data' => json_encode($savedData),
        ]);

        $assignments = collect(app(OperacionesProgramacionService::class)->attendanceData($operationId)['assignments'])
            ->keyBy(fn (array $assignment): string => $assignment['service_id'].'|'.$assignment['plate']);

        $this->assertSame('2026-12-15T09:00', $assignments->get('401|ABC-123')['suggested_schedule']['start']);
        $this->assertSame('Av. Particular 123', $assignments->get('401|ABC-123')['suggested_schedule']['location']);
        $this->assertSame('Contacto del Vehículo', $assignments->get('401|ABC-123')['contact']['name']);
        $this->assertSame('2026-12-16T08:00', $assignments->get('401|XYZ-789')['suggested_schedule']['start']);
        $this->assertSame('Contacto General', $assignments->get('401|XYZ-789')['contact']['name']);

        DB::table('detalleOperacion')->insert([
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 401,
                'vehiculo_placa' => 'ABC-123',
                'tecnico' => '22222222',
                'locacion' => 'Av. Particular 123',
                'coordenadas' => '-12.1, -77.1',
                'fechaHoraInicioProgramada' => '2026-12-15 09:00:00',
                'fechaHoraFinProgramada' => '2026-12-15 11:00:00',
                'estado' => '0',
            ],
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 401,
                'vehiculo_placa' => 'XYZ-789',
                'tecnico' => '22222222',
                'locacion' => 'Av. General 456',
                'coordenadas' => '-12.2, -77.2',
                'fechaHoraInicioProgramada' => '2026-12-16 08:00:00',
                'fechaHoraFinProgramada' => '2026-12-16 17:00:00',
                'estado' => '0',
            ],
        ]);
        $calendarRequest = Request::create('/programaciones/calendario', 'GET');
        $calendarSession = app('session')->driver();
        $calendarRequest->setLaravelSession($calendarSession);
        $calendarEvents = collect(app(ProgramacionesController::class)
            ->calendario($calendarRequest, app(OperacionesProgramacionService::class))
            ->getData()['events'])
            ->keyBy(fn (array $event): string => $event['extendedProps']['plate']);

        $this->assertSame('Contacto del Vehículo', $calendarEvents->get('ABC-123')['extendedProps']['contactName']);
        $this->assertSame('Contacto General', $calendarEvents->get('XYZ-789')['extendedProps']['contactName']);
    }

    public function test_attendance_data_comes_from_ticket_services_devices_and_technical_staff(): void
    {
        $operationId = $this->seedAttendanceOperation();
        $tempData = json_decode((string) DB::table('ticket')->where('idticket', 1)->value('temp_data'), true);
        DB::table('vehiculo')->where('placa', 'ABC-123')->delete();
        $tempData['vehiculos'] = [
            [
                'placa' => 'ABC-123',
                'marca' => 'Toyota',
                'modelo' => 'Corolla',
            ],
        ];
        $tempData['referencia_cliente'] = [
            'fecha_inicio' => '2026-12-03T08:30',
            'fecha_fin' => '2026-12-03T10:30',
            'ubicacion' => 'Av. Lima 123',
            'latitud' => '-12.0464',
            'longitud' => '-77.0428',
        ];
        $tempData['comentario_vista1'] = 'Comentario de Vista 1';
        $tempData['comentario_vista1_usuario'] = 'operador.programaciones';
        DB::table('ticket')->where('idticket', 1)->update([
            'temp_data' => json_encode($tempData),
        ]);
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
            ->assertJsonPath('operation.source_view_name', 'Vista 1')
            ->assertJsonPath('operation.source_view_author_name', 'Ana Coordinadora')
            ->assertJsonPath('operation.source_view_comment', 'Comentario de Vista 1')
            ->assertJsonPath('operation.companies.0.id', 'CLIENTE-2')
            ->assertJsonPath('operation.companies.0.name', 'Cliente Programaciones')
            ->assertJsonPath('operation.contact.name', 'María López')
            ->assertJsonPath('operation.contact.phone', '995890371')
            ->assertJsonPath('operation.contact.type', 'Coordinador')
            ->assertJsonPath('operation.client_reference.start', '2026-12-03T08:30')
            ->assertJsonPath('operation.client_reference.end', '2026-12-03T10:30')
            ->assertJsonPath('operation.client_reference.location', 'Av. Lima 123')
            ->assertJsonPath('operation.client_reference.latitude', '-12.0464')
            ->assertJsonPath('operation.client_reference.longitude', '-77.0428')
            ->assertJsonPath('assignments.0.service_name', 'SERVICIO TECNICO: Instalación GPS')
            ->assertJsonPath('assignments.0.service_id', 401)
            ->assertJsonPath('assignments.0.plate', 'ABC-123')
            ->assertJsonPath('assignments.0.phone_number', '913025619')
            ->assertJsonPath('assignments.0.operator', 'Movistar')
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

    public function test_programming_keeps_repeated_service_units_as_independent_assignments(): void
    {
        $operationId = $this->seedAttendanceOperation();
        DB::table('detallecotizacion')
            ->where('iddetalleCotizacion', 401)
            ->update(['cantidad' => 2]);
        $tempData = json_decode((string) DB::table('ticket')->where('idticket', 1)->value('temp_data'), true);
        $tempData['planes']['402'][0] = ['401_1', '401_2', '403_1'];
        DB::table('ticket')->where('idticket', 1)->update([
            'temp_data' => json_encode($tempData),
        ]);
        $this->withSession([
            'erp_auth' => [
                'usuario' => 'operador.programaciones',
                'roles' => ['operador'],
                'modules' => ['programaciones.operaciones'],
                'permissions' => ['programaciones.operaciones' => ['ver', 'atender']],
            ],
        ]);

        $attendance = $this->getJson(route(
            'modules.programaciones.operaciones.attendance.show',
            $operationId
        ))
            ->assertOk()
            ->assertJsonCount(3, 'assignments')
            ->assertJsonPath('assignments.0.service_id', 401)
            ->assertJsonPath('assignments.1.service_id', 401)
            ->assertJsonPath('assignments.2.service_id', 403)
            ->assertJsonPath('assignments.0.registered', false)
            ->assertJsonPath('assignments.1.registered', false);

        $assignments = $attendance->getData(true)['assignments'];
        $this->assertNotSame(
            $assignments[0]['assignment_key'],
            $assignments[1]['assignment_key']
        );
        $payload = [
            'operation_id' => $operationId,
            'services' => [
                [
                    'service_id' => 401,
                    'vehicle_plate' => 'ABC-123',
                    'assignment_key' => $assignments[0]['assignment_key'],
                    'technicians' => ['22222222'],
                ],
                [
                    'service_id' => 401,
                    'vehicle_plate' => 'ABC-123',
                    'assignment_key' => $assignments[1]['assignment_key'],
                    'technicians' => ['22222222'],
                ],
            ],
            'latitude' => -12.1234567,
            'longitude' => -77.1234567,
            'location_name' => 'Av. Lima 123, Lima',
            'fechaHoraInicio' => '2027-01-15T08:00',
            'fechaHoraFin' => '2027-01-15T17:00',
            'observacion' => 'Programación de instalaciones repetidas.',
        ];

        $this->postJson(route('modules.programaciones.operaciones.attend'), $payload)
            ->assertOk()
            ->assertJsonPath('completed', false)
            ->assertJsonCount(2, 'registered')
            ->assertJsonPath('assignments.0.registered', true)
            ->assertJsonPath('assignments.1.registered', true)
            ->assertJsonPath('assignments.2.registered', false);
        $this->assertDatabaseCount('detalleOperacion', 2);
        $this->assertSame(
            2,
            DB::table('detalleOperacion')
                ->where('detalleCotizacion_iddetalleCotizacion', 401)
                ->where('vehiculo_placa', 'ABC-123')
                ->distinct()
                ->count('assignment')
        );
    }

    public function test_edit_permission_enables_service_schedule_deletion_in_the_interface(): void
    {
        $this->seedAttendanceOperation();
        $this->withSession([
            'erp_auth' => [
                'usuario' => 'coordinador.programaciones',
                'roles' => ['coordinador'],
                'modules' => ['programaciones.operaciones'],
                'permissions' => ['programaciones.operaciones' => ['ver', 'editar']],
            ],
        ]);

        $this->get(route('modules.programaciones.operaciones.index'))
            ->assertOk()
            ->assertSee('canDeleteServiceSchedule: true', false);
    }

    public function test_deleting_a_programming_requires_the_edit_permission(): void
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

        $this->deleteJson(route(
            'modules.programaciones.operaciones.services.destroy',
            $operationId
        ), [
            'service_id' => 401,
            'plate' => 'ABC-123',
        ])->assertForbidden();
    }

    public function test_deleting_a_programming_removes_only_the_selected_repeated_assignment(): void
    {
        $operationId = $this->seedAttendanceOperation();
        DB::table('detallecotizacion')
            ->where('iddetalleCotizacion', 401)
            ->update(['cantidad' => 2]);
        $tempData = json_decode((string) DB::table('ticket')->where('idticket', 1)->value('temp_data'), true);
        $tempData['planes']['402'][0] = ['401_1', '401_2', '403_1'];
        DB::table('ticket')->where('idticket', 1)->update([
            'temp_data' => json_encode($tempData),
        ]);
        $this->withSession([
            'erp_auth' => [
                'usuario' => 'operador.programaciones',
                'roles' => ['operador'],
                'modules' => ['programaciones.operaciones'],
                'permissions' => ['programaciones.operaciones' => ['ver', 'atender', 'editar']],
            ],
        ]);

        $assignments = $this->getJson(route(
            'modules.programaciones.operaciones.attendance.show',
            $operationId
        ))
            ->assertOk()
            ->getData(true)['assignments'];
        $services = array_map(fn (array $assignment): array => [
            'service_id' => $assignment['service_id'],
            'vehicle_plate' => $assignment['plate'],
            'assignment_key' => $assignment['assignment_key'],
            'technicians' => ['22222222'],
        ], array_slice($assignments, 0, 2));
        $this->postJson(route('modules.programaciones.operaciones.attend'), [
            'operation_id' => $operationId,
            'services' => $services,
            'latitude' => -12.1234567,
            'longitude' => -77.1234567,
            'location_name' => 'Av. Lima 123, Lima',
            'fechaHoraInicio' => '2027-01-15T08:00',
            'fechaHoraFin' => '2027-01-15T17:00',
            'observacion' => 'Programación de instalaciones repetidas.',
        ])->assertOk();

        $selectedDetail = DB::table('detalleOperacion')
            ->where('operacion_idoperacion', $operationId)
            ->where('assignment', $assignments[0]['assignment_key'])
            ->first(['iddetalleOperacion']);
        DB::table('detalleOperacion')
            ->where('iddetalleOperacion', $selectedDetail->iddetalleOperacion)
            ->update([
                'estado' => '1',
                'fechaHoraInicio' => '2027-01-15 08:15:00',
                'imagen' => 'tickets/in-progress.png',
            ]);
        Schema::create('evidencia', function (Blueprint $table): void {
            $table->increments('iddetTecnicoInstalacion');
            $table->unsignedInteger('detalleOperacion_iddetalleOperacion');
            $table->string('descripcion')->nullable();
            $table->string('csv')->nullable();
        });
        DB::table('evidencia')->insert([
            'detalleOperacion_iddetalleOperacion' => $selectedDetail->iddetalleOperacion,
            'descripcion' => 'Evidencia de prueba',
            'csv' => 'tickets/prueba.csv',
        ]);
        DB::table('complementoOperacion')->insert([
            'detalleOperacion_iddetalleOperacion' => $selectedDetail->iddetalleOperacion,
            'marca' => 'Marca',
            'modelo' => 'Modelo',
            'identificador' => 'IMEI-DELETE-TEST',
        ]);

        $this->deleteJson(route(
            'modules.programaciones.operaciones.services.destroy',
            $operationId
        ), [
            'service_id' => $assignments[0]['service_id'],
            'plate' => $assignments[0]['plate'],
            'assignment_key' => $assignments[0]['assignment_key'],
        ])
            ->assertOk()
            ->assertJsonPath('message', 'Se eliminó la programación y el servicio volvió a quedar pendiente.')
            ->assertJsonPath('schedule.start', '2027-01-15 08:00:00')
            ->assertJsonPath('schedule.end', '2027-01-15 17:00:00')
            ->assertJsonPath('assignments.0.registered', false)
            ->assertJsonPath('assignments.1.registered', true);

        $this->assertDatabaseMissing('detalleOperacion', [
            'iddetalleOperacion' => $selectedDetail->iddetalleOperacion,
        ]);
        $this->assertDatabaseHas('detalleOperacion', [
            'operacion_idoperacion' => $operationId,
            'assignment' => $assignments[1]['assignment_key'],
        ]);
        $this->assertDatabaseMissing('complementoOperacion', [
            'detalleOperacion_iddetalleOperacion' => $selectedDetail->iddetalleOperacion,
        ]);
        $this->assertDatabaseMissing('evidencia', [
            'detalleOperacion_iddetalleOperacion' => $selectedDetail->iddetalleOperacion,
        ]);
        $this->assertDatabaseHas('operacion', [
            'idoperacion' => $operationId,
            'estado' => '1',
        ]);
    }

    public function test_reprogramming_can_claim_a_legacy_registration_for_repeated_services(): void
    {
        $operationId = $this->seedAttendanceOperation();
        DB::table('detallecotizacion')
            ->where('iddetalleCotizacion', 401)
            ->update(['cantidad' => 2]);
        $tempData = json_decode((string) DB::table('ticket')->where('idticket', 1)->value('temp_data'), true);
        $tempData['planes']['402'][0] = ['401_1', '401_2', '403_1'];
        DB::table('ticket')->where('idticket', 1)->update([
            'temp_data' => json_encode($tempData),
        ]);
        $this->withSession([
            'erp_auth' => [
                'usuario' => 'operador.programaciones',
                'roles' => ['operador'],
                'modules' => ['programaciones.operaciones'],
                'permissions' => ['programaciones.operaciones' => ['ver', 'atender']],
            ],
        ]);

        $assignments = $this->getJson(route(
            'modules.programaciones.operaciones.attendance.show',
            $operationId
        ))
            ->assertOk()
            ->getData(true)['assignments'];
        $firstAssignment = $assignments[0];
        $this->postJson(route('modules.programaciones.operaciones.attend'), [
            'operation_id' => $operationId,
            'services' => [[
                'service_id' => $firstAssignment['service_id'],
                'vehicle_plate' => $firstAssignment['plate'],
                'assignment_key' => $firstAssignment['assignment_key'],
                'technicians' => ['22222222'],
            ]],
            'latitude' => -12.1234567,
            'longitude' => -77.1234567,
            'location_name' => 'Av. Lima 123, Lima',
            'fechaHoraInicio' => '2027-01-15T08:00',
            'fechaHoraFin' => '2027-01-15T17:00',
            'observacion' => 'Programación original.',
        ])->assertOk();

        DB::table('detalleOperacion')
            ->where('operacion_idoperacion', $operationId)
            ->update(['assignment' => null]);

        $legacyAttendance = $this->getJson(route(
            'modules.programaciones.operaciones.attendance.show',
            $operationId
        ))
            ->assertOk()
            ->assertJsonPath('assignments.0.registered', true)
            ->assertJsonPath('assignments.1.registered', false)
            ->getData(true);
        $legacyAssignment = $legacyAttendance['assignments'][0];

        $this->postJson(route('modules.programaciones.operaciones.attend'), [
            'mode' => 'reprogram',
            'operation_id' => $operationId,
            'services' => [[
                'service_id' => $legacyAssignment['service_id'],
                'vehicle_plate' => $legacyAssignment['plate'],
                'assignment_key' => $legacyAssignment['assignment_key'],
                'technicians' => ['44444444'],
            ]],
            'latitude' => -12.2234567,
            'longitude' => -77.2234567,
            'location_name' => 'Av. Arequipa 456, Lima',
            'fechaHoraInicio' => '2027-01-16T09:00',
            'fechaHoraFin' => '2027-01-16T18:00',
            'observacion' => 'Nueva programación.',
        ])
            ->assertOk()
            ->assertJsonPath('message', 'Se actualizaron los servicios reprogramados.')
            ->assertJsonPath('assignments.0.registered', true)
            ->assertJsonPath('assignments.1.registered', false);

        $this->assertDatabaseHas('detalleOperacion', [
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 401,
            'assignment' => $legacyAssignment['assignment_key'],
            'tecnico' => '44444444',
            'locacion' => 'Av. Arequipa 456, Lima',
        ]);
    }

    public function test_same_service_can_be_registered_for_a_different_vehicle(): void
    {
        $operationId = $this->seedAttendanceOperation();
        DB::table('detallecotizacion')
            ->where('iddetalleCotizacion', 401)
            ->update(['cantidad' => 2]);
        DB::table('detallecotizacion')
            ->where('iddetalleCotizacion', 402)
            ->update(['cantidad' => 2]);
        DB::table('vehiculo')->insert([
            'placa' => 'XYZ-789',
            'marca' => 'Toyota',
            'modelo' => 'Yaris',
        ]);
        $tempData = json_decode((string) DB::table('ticket')->where('idticket', 1)->value('temp_data'), true);
        $tempData['placas']['402'][1] = 'XYZ-789';
        $tempData['planes']['402'][0] = ['401_1', '403_1', '404_1'];
        $tempData['planes']['402'][1] = ['401_2'];
        DB::table('ticket')->where('idticket', 1)->update([
            'temp_data' => json_encode($tempData),
        ]);
        $this->withSession([
            'erp_auth' => [
                'usuario' => 'operador.programaciones',
                'roles' => ['operador'],
                'modules' => ['programaciones.operaciones'],
                'permissions' => ['programaciones.operaciones' => ['ver', 'atender']],
            ],
        ]);

        $attendance = $this->getJson(route(
            'modules.programaciones.operaciones.attendance.show',
            $operationId
        ))
            ->assertOk()
            ->assertJsonCount(3, 'assignments');
        $newVehicleAssignment = collect($attendance->getData(true)['assignments'])
            ->first(fn (array $assignment): bool => $assignment['plate'] === 'XYZ-789');

        $this->assertNotNull($newVehicleAssignment);
        $this->assertSame(401, $newVehicleAssignment['service_id']);
        $this->assertNotEmpty($newVehicleAssignment['assignment_key']);
        $this->postJson(route('modules.programaciones.operaciones.attend'), [
            'operation_id' => $operationId,
            'services' => [[
                'service_id' => 401,
                'vehicle_plate' => 'XYZ-789',
                'assignment_key' => $newVehicleAssignment['assignment_key'],
                'technicians' => ['22222222'],
            ]],
            'latitude' => -12.1234567,
            'longitude' => -77.1234567,
            'location_name' => 'Av. Lima 123, Lima',
            'fechaHoraInicio' => '2027-01-15T08:00',
            'fechaHoraFin' => '2027-01-15T17:00',
            'observacion' => 'Instalación en otro vehículo.',
        ])
            ->assertOk()
            ->assertJsonPath('registered.0.plate', 'XYZ-789')
            ->assertJsonPath('registered.0.service_id', 401);
    }

    public function test_attendance_data_shows_all_non_mobile_components_even_when_type_name_is_generic(): void
    {
        $operationId = $this->seedAttendanceOperation();
        DB::table('tipoelemento')->insert(['idtipoElemento' => 6, 'nombre' => 'Dispositivo']);
        DB::table('almacen')->insert([
            [
                'idalmacen' => 7,
                'tipoElemento_idtipoElemento' => 6,
                'detalle' => 'Memoria SSD 256GB',
                'usaRedMovil' => 'N',
            ],
            [
                'idalmacen' => 8,
                'tipoElemento_idtipoElemento' => 6,
                'detalle' => 'Sensor auxiliar',
                'usaRedMovil' => 'N',
            ],
            [
                'idalmacen' => 9,
                'tipoElemento_idtipoElemento' => 6,
                'detalle' => 'Cámara lateral',
                'usaRedMovil' => 'N',
            ],
        ]);
        DB::table('detallecotizacion')->insert([
            [
                'iddetalleCotizacion' => 406,
                'cotizacion_nroCotizacion' => 'COT-2',
                'almacen_idalmacen' => 7,
                'cantidad' => 1,
            ],
            [
                'iddetalleCotizacion' => 407,
                'cotizacion_nroCotizacion' => 'COT-2',
                'almacen_idalmacen' => 8,
                'cantidad' => 1,
            ],
            [
                'iddetalleCotizacion' => 408,
                'cotizacion_nroCotizacion' => 'COT-2',
                'almacen_idalmacen' => 9,
                'cantidad' => 1,
            ],
        ]);

        $tempData = json_decode((string) DB::table('ticket')->where('idticket', 1)->value('temp_data'), true);
        $tempData['component_imeis'] += [
            '406' => [1 => 'ACC-GENERIC-1'],
            '407' => [1 => 'ACC-GENERIC-2'],
            '408' => [1 => 'ACC-GENERIC-3'],
        ];
        $tempData['planes']['402'][0] = array_merge(
            $tempData['planes']['402'][0],
            ['406_1', '407_1', '408_1']
        );
        DB::table('ticket')->where('idticket', 1)->update(['temp_data' => json_encode($tempData)]);

        $assignments = app(OperacionesProgramacionService::class)->attendanceData($operationId)['assignments'];

        $this->assertCount(4, $assignments[0]['components']);
        $this->assertSame(
            ['sensor', 'accesorio', 'accesorio', 'accesorio'],
            array_column($assignments[0]['components'], 'category')
        );
        $this->assertSame(
            ['SENSOR-TEST-1', 'ACC-GENERIC-1', 'ACC-GENERIC-2', 'ACC-GENERIC-3'],
            array_column($assignments[0]['components'], 'identifier')
        );
    }

    public function test_ticket_view_six_prefers_complete_actual_schedule_and_falls_back_to_programmed_schedule(): void
    {
        $operationId = $this->seedAttendanceOperation();

        DB::table('detalleOperacion')->insert([
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 401,
                'vehiculo_placa' => 'ABC-123',
                'tecnico' => '22222222',
                'imagen' => 'gestion/vehiculo_prueba.jpg',
                'fechaHoraInicioProgramada' => '2026-12-04 09:00:00',
                'fechaHoraFinProgramada' => '2026-12-04 11:00:00',
                'estado' => '2',
            ],
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 403,
                'vehiculo_placa' => 'ABC-123',
                'tecnico' => '22222222',
                'imagen' => null,
                'fechaHoraInicioProgramada' => '2026-12-04 12:00:00',
                'fechaHoraFinProgramada' => '2026-12-04 14:00:00',
                'estado' => '2',
            ],
        ]);

        DB::table('detalleOperacion')
            ->where('detalleCotizacion_iddetalleCotizacion', 401)
            ->update([
                'fechaHoraInicio' => '2026-12-12 10:00:00',
                'fechaHoraFin' => '2026-12-12 12:00:00',
            ]);
        DB::table('detalleOperacion')
            ->where('detalleCotizacion_iddetalleCotizacion', 403)
            ->update([
                'fechaHoraInicio' => '2026-12-13 10:00:00',
                'fechaHoraFin' => null,
            ]);

        $assignments = collect(app(TicketsService::class)->programmedAssignmentsForTicket(1)['programmedAssignments'])
            ->keyBy('service_id');

        $this->assertSame('2026-12-12 10:00:00', $assignments->get(401)['start']);
        $this->assertSame('2026-12-12 12:00:00', $assignments->get(401)['end']);
        $this->assertSame('2026-12-04 12:00:00', $assignments->get(403)['start']);
        $this->assertSame('2026-12-04 14:00:00', $assignments->get(403)['end']);
        $this->assertSame('gestion/vehiculo_prueba.jpg', $assignments->get(401)['image_path']);
    }

    public function test_ticket_view_six_uses_ticket_equipment_imei_when_operation_detail_has_no_equipment(): void
    {
        $operationId = $this->seedAttendanceOperation();
        DB::table('detalleOperacion')->insert([
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 401,
            'vehiculo_placa' => 'ABC-123',
            'estado' => '1',
        ]);
        $tempData = json_decode((string) DB::table('ticket')->where('idticket', 1)->value('temp_data'), true);
        unset($tempData['planes']);

        $assignment = collect(app(TicketsService::class)
            ->programmedAssignmentsForTicket(1, $tempData)['programmedAssignments'])
            ->firstWhere('service_id', 401);

        $this->assertSame(
            ['IMEI-TEST-1'],
            array_column($assignment['devices'], 'identifier')
        );
        $this->assertSame('Equipo GPS', $assignment['devices'][0]['product']);
        $this->assertSame('Equipo GPS', $assignment['devices'][0]['type']);
        $this->assertSame('Marca GPS', $assignment['devices'][0]['brand']);
        $this->assertSame('Modelo X', $assignment['devices'][0]['model']);
    }

    public function test_ticket_view_six_coordinates_persisted_and_temporary_vehicle_data(): void
    {
        $operationId = $this->seedAttendanceOperation();
        DB::table('detalleOperacion')->insert([
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 401,
            'vehiculo_placa' => 'ABC-123',
            'fechaHoraInicioProgramada' => '2026-12-04 09:00:00',
            'fechaHoraFinProgramada' => '2026-12-04 11:00:00',
            'estado' => '2',
        ]);
        $temporaryVehicleData = [
            'vehiculos' => [[
                'placa' => 'ABC-123',
                'marca' => 'Ford',
                'modelo' => 'Fiesta',
            ]],
        ];

        $persistedAssignment = collect(app(TicketsService::class)
            ->programmedAssignmentsForTicket(1, $temporaryVehicleData)['programmedAssignments'])
            ->firstWhere('service_id', 401);

        $this->assertSame('Toyota', $persistedAssignment['vehicle_brand']);
        $this->assertSame('Corolla', $persistedAssignment['vehicle_model']);

        DB::table('vehiculo')->where('placa', 'ABC-123')->delete();

        $temporaryAssignment = collect(app(TicketsService::class)
            ->programmedAssignmentsForTicket(1, $temporaryVehicleData)['programmedAssignments'])
            ->firstWhere('service_id', 401);

        $this->assertSame('Ford', $temporaryAssignment['vehicle_brand']);
        $this->assertSame('Fiesta', $temporaryAssignment['vehicle_model']);
    }

    public function test_vista_six_separates_same_temporary_plate_by_equipment_unit(): void
    {
        $operationId = $this->seedAttendanceOperation();
        $tempData = json_decode((string) DB::table('ticket')->where('idticket', 1)->value('temp_data'), true);
        $tempData['vehiculos'] = [[
            'placa' => 'TEMP-100',
            'marca' => 'Ford',
            'modelo' => 'Transit',
        ]];
        $tempData['placas']['402'] = [0 => 'TEMP-100', 1 => 'TEMP-100'];
        $tempData['planes']['402'][1] = ['401_2'];
        DB::table('ticket')->where('idticket', 1)->update([
            'temp_data' => json_encode($tempData),
        ]);
        DB::table('detalleOperacion')->insert([
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 401,
                'vehiculo_placa' => 'TEMP-100',
                'estado' => '1',
            ],
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 403,
                'vehiculo_placa' => 'TEMP-100',
                'estado' => '1',
            ],
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 404,
                'vehiculo_placa' => 'TEMP-100',
                'estado' => '1',
            ],
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 401,
                'vehiculo_placa' => 'TEMP-100',
                'estado' => '1',
            ],
        ]);

        $assignments = collect(app(TicketsService::class)
            ->programmedAssignmentsForTicket(1, $tempData, true)['programmedAssignments'])
            ->keyBy('unit_key');

        $this->assertCount(2, $assignments);
        $this->assertSame([1, 2, 3], $assignments->get('402:0')['detail_ids']);
        $this->assertSame([4], $assignments->get('402:1')['detail_ids']);
        $this->assertSame('402:0', $assignments->get('402:0')['completion_key']);
        $this->assertSame('402:1', $assignments->get('402:1')['completion_key']);
        $this->assertSame('TEMP-100', $assignments->get('402:0')['plate']);
        $this->assertSame('TEMP-100', $assignments->get('402:1')['plate']);
    }

    public function test_vista_six_exposes_repeated_service_quantity_per_equipment_unit(): void
    {
        $operationId = $this->seedAttendanceOperation();
        $tempData = [
            'imeis' => ['402' => [0 => 'IMEI-TEST-1']],
            'placas' => ['402' => [0 => 'ABC-123']],
            'planes' => ['402' => [0 => ['401_1', '401_2']]],
            'numeros' => ['402' => [0 => '913025619']],
        ];
        DB::table('ticket')->where('idticket', 1)->update([
            'temp_data' => json_encode($tempData),
        ]);
        foreach (['401_1', '401_2'] as $assignedService) {
            $assignmentKey = hash('sha256', implode('|', [
                'vista1',
                '402',
                '0',
                $assignedService,
                '0',
            ]));
            DB::table('detalleOperacion')->insert([
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 401,
                'vehiculo_placa' => 'ABC-123',
                'assignment' => $assignmentKey,
                'estado' => '1',
            ]);
        }

        $assignment = collect(app(TicketsService::class)
            ->programmedAssignmentsForTicket(1, $tempData, true)['programmedAssignments'])
            ->first();

        $this->assertSame('402:0', $assignment['unit_key']);
        $this->assertSame([[
            'name' => 'SERVICIO TECNICO: Instalación GPS',
            'quantity' => 2,
        ]], $assignment['services_with_quantity']);
    }

    public function test_new_pending_unit_reopens_finalized_operation_without_unlocking_registered_services(): void
    {
        $operationId = $this->seedAttendanceOperation();
        $tempData = json_decode((string) DB::table('ticket')->where('idticket', 1)->value('temp_data'), true);
        $tempData['placas']['402'][1] = 'XYZ-789';
        $tempData['planes']['402'][1] = ['401_1', '403_1'];
        $tempData['imeis']['402'][1] = 'IMEI-SECOND';
        DB::table('ticket')->where('idticket', 1)->update([
            'temp_data' => json_encode($tempData),
        ]);
        DB::table('detallecotizacion')->where('iddetalleCotizacion', 402)->update(['cantidad' => 2]);
        DB::table('operacion')->where('idoperacion', $operationId)->update(['estado' => '2']);
        DB::table('detalleOperacion')->insert([
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 401,
                'vehiculo_placa' => 'ABC-123',
                'estado' => '2',
            ],
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 403,
                'vehiculo_placa' => 'ABC-123',
                'estado' => '2',
            ],
        ]);

        $service = app(OperacionesProgramacionService::class);
        $service->refreshPendingAssignmentStatus(1);

        $this->assertDatabaseHas('operacion', [
            'idoperacion' => $operationId,
            'estado' => '1',
        ]);
        $this->assertSame(
            ['2', '2'],
            DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->orderBy('iddetalleOperacion')
                ->pluck('estado')
                ->all()
        );
        $assignments = collect($service->attendanceData($operationId)['assignments'])
            ->keyBy(fn (array $assignment): string => $assignment['service_id'].'|'.$assignment['plate']);
        $this->assertTrue($assignments->get('401|ABC-123')['registered']);
        $this->assertFalse($assignments->get('401|XYZ-789')['registered']);

        $tempData['persisted_units'] = [
            '402:0' => '2026-12-10 10:00:00',
            '402:1' => '2026-12-10 11:00:00',
        ];
        DB::table('ticket')->where('idticket', 1)->update([
            'temp_data' => json_encode($tempData),
        ]);
        DB::table('detalleOperacion')->insert([
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 401,
                'vehiculo_placa' => 'XYZ-789',
                'estado' => '2',
            ],
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 403,
                'vehiculo_placa' => 'XYZ-789',
                'estado' => '2',
            ],
        ]);
        $service->refreshPendingAssignmentStatus(1);

        $this->assertDatabaseHas('operacion', [
            'idoperacion' => $operationId,
            'estado' => '2',
        ]);
    }

    public function test_vista_one_selection_reopens_operation_before_pending_unit_has_a_plate(): void
    {
        $operationId = $this->seedAttendanceOperation();
        $tempData = json_decode((string) DB::table('ticket')->where('idticket', 1)->value('temp_data'), true);
        $tempData['row_completion_saved'][1] = true;
        $tempData['row_completion'][1] = ['402:0', '402:1'];
        $tempData['persisted_units'] = ['402:0' => '2026-12-10 10:00:00'];
        DB::table('ticket')->where('idticket', 1)->update([
            'temp_data' => json_encode($tempData),
        ]);
        DB::table('detallecotizacion')->where('iddetalleCotizacion', 402)->update(['cantidad' => 2]);
        DB::table('operacion')->where('idoperacion', $operationId)->update(['estado' => '2']);
        DB::table('detalleOperacion')->insert([
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 401,
                'vehiculo_placa' => 'ABC-123',
                'estado' => '2',
            ],
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 403,
                'vehiculo_placa' => 'ABC-123',
                'estado' => '2',
            ],
        ]);

        $this->get(route('modules.programaciones.operaciones.index'))
            ->assertOk()
            ->assertSee('data-operation-status="1"', false)
            ->assertSee('data-operation-attend="'.$operationId.'"', false)
            ->assertSee('Programado');
        $this->assertDatabaseHas('operacion', [
            'idoperacion' => $operationId,
            'estado' => '1',
        ]);
        $this->assertSame(
            ['2', '2'],
            DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->orderBy('iddetalleOperacion')
                ->pluck('estado')
                ->all()
        );
    }

    public function test_registered_services_for_unpersisted_unit_set_operation_to_programmed(): void
    {
        $operationId = $this->seedAttendanceOperation();
        $tempData = json_decode((string) DB::table('ticket')->where('idticket', 1)->value('temp_data'), true);
        $tempData['placas']['402'][1] = 'XYZ-789';
        $tempData['planes']['402'][1] = ['401_1', '403_1'];
        $tempData['row_completion_saved'][1] = true;
        $tempData['row_completion'][1] = ['402:0', '402:1'];
        $tempData['persisted_units'] = ['402:0' => '2026-12-10 10:00:00'];
        DB::table('ticket')->where('idticket', 1)->update([
            'temp_data' => json_encode($tempData),
        ]);
        DB::table('detallecotizacion')->where('iddetalleCotizacion', 402)->update(['cantidad' => 2]);
        DB::table('operacion')->where('idoperacion', $operationId)->update(['estado' => '0']);
        DB::table('detalleOperacion')->insert([
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 401,
                'vehiculo_placa' => 'ABC-123',
                'estado' => '2',
            ],
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 403,
                'vehiculo_placa' => 'ABC-123',
                'estado' => '2',
            ],
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 401,
                'vehiculo_placa' => 'XYZ-789',
                'estado' => '1',
            ],
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 403,
                'vehiculo_placa' => 'XYZ-789',
                'estado' => '1',
            ],
        ]);
        $this->withSession([
            'erp_auth' => [
                'usuario' => 'coordinador.programaciones',
                'roles' => ['coordinador'],
                'modules' => ['programaciones.operaciones'],
                'permissions' => ['programaciones.operaciones' => ['ver', 'editar']],
            ],
        ]);

        $this->get(route('modules.programaciones.operaciones.index'))
            ->assertOk()
            ->assertSee('data-operation-status="1"', false)
            ->assertSee('Programado')
            ->assertSee('data-operation-attend="'.$operationId.'"', false);
        $this->assertDatabaseHas('operacion', [
            'idoperacion' => $operationId,
            'estado' => '1',
        ]);

        $statusRoute = route('modules.programaciones.operaciones.service-status.update', $operationId);
        $this->postJson($statusRoute, [
            'service_id' => 401,
            'plate' => 'XYZ-789',
            'status' => '2',
        ])->assertOk()->assertJsonPath('operation_status', '1');
        $this->postJson($statusRoute, [
            'service_id' => 403,
            'plate' => 'XYZ-789',
            'status' => '2',
        ])->assertOk()->assertJsonPath('operation_status', '2');

        $this->get(route('modules.programaciones.operaciones.index'))
            ->assertOk()
            ->assertSee('data-operation-status="2"', false)
            ->assertSee('Finalizado')
            ->assertSee('data-operation-view="'.$operationId.'"', false);
    }

    public function test_persisted_units_are_not_editable_from_registered_service_list(): void
    {
        $operationId = $this->seedAttendanceOperation();
        $tempData = json_decode((string) DB::table('ticket')->where('idticket', 1)->value('temp_data'), true);
        $tempData['persisted_units'] = ['402:0' => '2026-12-10 10:00:00'];
        DB::table('ticket')->where('idticket', 1)->update([
            'temp_data' => json_encode($tempData),
        ]);
        DB::table('detalleOperacion')->insert([
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 401,
            'vehiculo_placa' => 'ABC-123',
            'estado' => '2',
        ]);

        $this->getJson(route('modules.programaciones.operaciones.attendance.show', $operationId))
            ->assertOk()
            ->assertJsonPath('registered.0.status', 'Finalizado')
            ->assertJsonPath('registered.0.editable', false);
    }

    public function test_technician_availability_blocks_overlapping_assignments_regardless_of_plate(): void
    {
        $operationId = $this->seedAttendanceOperation();
        $otherTicketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'PED-2',
        ]);
        $otherOperationId = (int) DB::table('operacion')->insertGetId([
            'ticket_idticket' => $otherTicketId,
            'estado' => '1',
        ]);
        DB::table('detalleOperacion')->insert([
            [
                'operacion_idoperacion' => $otherOperationId,
                'detalleCotizacion_iddetalleCotizacion' => 401,
                'vehiculo_placa' => 'XYZ-999',
                'tecnico' => '22222222',
                'fechaHoraInicioProgramada' => '2026-12-04 12:00:00',
                'fechaHoraFinProgramada' => '2026-12-04 18:00:00',
                'locacion' => 'Av. Arequipa 100',
                'estado' => '0',
            ],
            [
                'operacion_idoperacion' => $otherOperationId,
                'detalleCotizacion_iddetalleCotizacion' => 403,
                'vehiculo_placa' => 'ABC-123',
                'tecnico' => '44444444',
                'fechaHoraInicioProgramada' => '2026-12-04 12:00:00',
                'fechaHoraFinProgramada' => '2026-12-04 18:00:00',
                'locacion' => 'Av. Arequipa 100',
                'estado' => '0',
            ],
        ]);
        $availabilityUrl = route('modules.programaciones.operaciones.technicians.availability');

        $this->getJson($availabilityUrl.'?'.http_build_query([
            'fechaHoraInicio' => '2026-12-04T12:00',
            'fechaHoraFin' => '2026-12-04T14:00',
        ]))
            ->assertOk()
            ->assertJsonCount(2, 'unavailable')
            ->assertJsonPath('unavailable.0.dni', '22222222')
            ->assertJsonFragment([
                'dni' => '44444444',
                'reason' => 'Ocupado: placa ABC-123 (04/12 12:00–04/12 18:00)',
            ]);

        $this->getJson($availabilityUrl.'?'.http_build_query([
            'fechaHoraInicio' => '2026-12-04T18:00',
            'fechaHoraFin' => '2026-12-04T20:00',
        ]))
            ->assertOk()
            ->assertJsonCount(0, 'unavailable');

        $this->getJson($availabilityUrl.'?'.http_build_query([
            'fechaHoraInicio' => '2026-12-04T12:00',
            'fechaHoraFin' => '2026-12-04T14:00',
            'mode' => 'reprogram',
            'operation_id' => $otherOperationId,
        ]))
            ->assertOk()
            ->assertJsonCount(0, 'unavailable');
    }

    public function test_technician_availability_ignores_assignment_from_annulled_ticket(): void
    {
        $operationId = $this->seedAttendanceOperation();
        DB::table('ticket')->where('idticket', 1)->update(['estado' => 'Anulado']);
        DB::table('detalleOperacion')->insert([
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 401,
            'vehiculo_placa' => 'ABC-123',
            'tecnico' => '22222222',
            'fechaHoraInicioProgramada' => '2026-12-04 12:00:00',
            'fechaHoraFinProgramada' => '2026-12-04 18:00:00',
            'estado' => '0',
        ]);

        $availabilityUrl = route('modules.programaciones.operaciones.technicians.availability');

        $this->getJson($availabilityUrl.'?'.http_build_query([
            'fechaHoraInicio' => '2026-12-04T12:00',
            'fechaHoraFin' => '2026-12-04T14:00',
        ]))
            ->assertOk()
            ->assertJsonCount(0, 'unavailable');
    }

    public function test_registering_rejects_a_technician_already_scheduled_in_another_operation(): void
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
        $otherTicketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'PED-2',
        ]);
        $otherOperationId = (int) DB::table('operacion')->insertGetId([
            'ticket_idticket' => $otherTicketId,
            'estado' => '1',
        ]);
        DB::table('detalleOperacion')->insert([
            [
                'operacion_idoperacion' => $otherOperationId,
                'detalleCotizacion_iddetalleCotizacion' => 401,
                'vehiculo_placa' => 'XYZ-999',
                'tecnico' => '22222222',
                'fechaHoraInicioProgramada' => '2026-12-04 12:00:00',
                'fechaHoraFinProgramadada' => '2026-12-04 18:00:00',
                'locacion' => 'Av. Arequipa 100',
                'estado' => '0',
            ],
            [
                'operacion_idoperacion' => $otherOperationId,
                'detalleCotizacion_iddetalleCotizacion' => 403,
                'vehiculo_placa' => 'ABC-123',
                'tecnico' => '44444444',
                'fechaHoraInicioProgramada' => '2026-12-04 12:00:00',
                'fechaHoraFinProgramadada' => '2026-12-04 18:00:00',
                'locacion' => 'Av. Arequipa 100',
                'estado' => '0',
            ],
        ]);

        $this->postJson(route('modules.programaciones.operaciones.attend'), [
            'operation_id' => $operationId,
            'services' => [
                ['service_id' => 401, 'vehicle_plate' => 'ABC-123', 'technicians' => ['22222222']],
            ],
            'latitude' => -12.1234567,
            'longitude' => -77.1234567,
            'location_name' => 'Av. Lima 123, Lima',
            'fechaHoraInicio' => '2026-12-04T12:00',
            'fechaHoraFin' => '2026-12-04T14:00',
            'observacion' => 'Instalar los dispositivos.',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('services')
            ->assertJsonPath('errors.services.0', 'No se puede asignar a Carlos Técnico porque ya tiene otra programación en ese horario.');

        $this->postJson(route('modules.programaciones.operaciones.attend'), [
            'operation_id' => $operationId,
            'services' => [
                ['service_id' => 401, 'vehicle_plate' => 'ABC-123', 'technicians' => ['44444444']],
            ],
            'latitude' => -12.1234567,
            'longitude' => -77.1234567,
            'location_name' => 'Av. Lima 123, Lima',
            'fechaHoraInicio' => '2026-12-04T12:00',
            'fechaHoraFin' => '2026-12-04T14:00',
            'observacion' => 'Instalar los dispositivos.',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('services')
            ->assertJsonPath('errors.services.0', 'No se puede asignar a Isabel Técnica porque ya tiene otra programación en ese horario.');

        $this->assertSame(
            2,
            DB::table('detalleOperacion')->where('operacion_idoperacion', $otherOperationId)->count()
        );
        $this->assertSame(
            0,
            DB::table('detalleOperacion')->where('operacion_idoperacion', $operationId)->count()
        );
    }

    public function test_same_technician_can_be_assigned_to_multiple_vehicles_in_one_operation(): void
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
        DB::table('vehiculo')->insert([
            'placa' => 'XYZ-123',
            'marca' => 'Toyota',
            'modelo' => 'Corolla',
        ]);
        DB::table('vehiculo')->insert([
            'placa' => 'QWE-123',
            'marca' => 'Toyota',
            'modelo' => 'Corolla',
        ]);
        $ticket = DB::table('ticket')->where('idticket', 1)->first(['temp_data']);
        $tempData = json_decode((string) $ticket->temp_data, true);
        $tempData['placas']['402'][1] = 'XYZ-123';
        $tempData['planes']['402'][1] = ['401_1'];
        $tempData['placas']['402'][2] = 'QWE-123';
        $tempData['planes']['402'][2] = ['401_1'];
        DB::table('ticket')->where('idticket', 1)->update([
            'temp_data' => json_encode($tempData),
        ]);

        $this->postJson(route('modules.programaciones.operaciones.attend'), [
            'operation_id' => $operationId,
            'services' => [
                ['service_id' => 401, 'vehicle_plate' => 'ABC-123', 'technicians' => ['22222222']],
                ['service_id' => 401, 'vehicle_plate' => 'XYZ-123', 'technicians' => ['22222222']],
            ],
            'latitude' => -12.1234567,
            'longitude' => -77.1234567,
            'location_name' => 'Av. Lima 123, Lima',
            'fechaHoraInicio' => '2026-12-04T12:00',
            'fechaHoraFin' => '2026-12-04T14:00',
            'observacion' => 'Instalar los dispositivos.',
        ])->assertOk();

        $this->assertSame(
            2,
            DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->where('tecnico', '22222222')
                ->count()
        );

        $availabilityUrl = route('modules.programaciones.operaciones.technicians.availability');
        $this->getJson($availabilityUrl.'?'.http_build_query([
            'fechaHoraInicio' => '2026-12-04T12:00',
            'fechaHoraFin' => '2026-12-04T14:00',
            'mode' => 'attend',
            'operation_id' => $operationId,
        ]))
            ->assertOk()
            ->assertJsonCount(1, 'unavailable')
            ->assertJsonPath('unavailable.0.dni', '22222222');

        $this->postJson(route('modules.programaciones.operaciones.attend'), [
            'operation_id' => $operationId,
            'services' => [
                ['service_id' => 401, 'vehicle_plate' => 'QWE-123', 'technicians' => ['22222222']],
            ],
            'latitude' => -12.1234567,
            'longitude' => -77.1234567,
            'location_name' => 'Av. Lima 123, Lima',
            'fechaHoraInicio' => '2026-12-04T12:00',
            'fechaHoraFin' => '2026-12-04T14:00',
            'observacion' => 'Instalar los dispositivos.',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('services');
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
        $this->get(route('modules.programaciones.operaciones.index'))
            ->assertOk()
            ->assertSee('data-operation-attend="'.$operationId.'"', false)
            ->assertDontSee('data-operation-reprogram="'.$operationId.'"', false);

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
            ->assertJsonPath('assignments.0.schedule.coordinates', '-12.2234567 , -77.2234567')
            ->assertJsonPath('assignments.0.technicians.0.dni', '44444444');

        $this->assertDatabaseCount('detalleOperacion', 2);
        $this->assertDatabaseHas('detalleOperacion', [
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 401,
            'tecnico' => '44444444',
            'locacion' => 'Av. Arequipa 456, Lima',
            'coordenadas' => '-12.2234567 , -77.2234567',
            'fechaHoraInicioProgramada' => '2026-11-28 09:00:00',
            'fechaHoraFinProgramadada' => '2026-11-28 18:00:00',
            'fechaHoraInicio' => null,
            'fechaHoraFin' => null,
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
            ->update(['estado' => '2']);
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

    public function test_coordinator_can_toggle_status_for_all_technicians_of_a_service(): void
    {
        $operationId = $this->seedAttendanceOperation();
        DB::table('detalleOperacion')->insert([
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 401,
                'vehiculo_placa' => 'ABC-123',
                'tecnico' => '22222222',
                'estado' => '1',
                'fechaHoraInicioProgramada' => '2026-11-27 08:00:00',
                'fechaHoraFinProgramadada' => '2026-11-27 17:00:00',
                'fechaHoraFinProgramadada' => '2026-11-27 17:00:00',
                'fechaHoraInicio' => '2026-11-27 09:00:00',
                'fechaHoraFin' => '2026-11-27 13:00:00',
            ],
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 401,
                'vehiculo_placa' => 'ABC-123',
                'tecnico' => '44444444',
                'estado' => '1',
                'fechaHoraInicioProgramada' => '2026-11-27 08:00:00',
                'fechaHoraFinProgramadada' => '2026-11-27 17:00:00',
                'fechaHoraFinProgramada' => '2026-11-27 17:00:00',
                'fechaHoraInicio' => '2026-11-27 09:15:00',
                'fechaHoraFin' => '2026-11-27 13:00:00',
            ],
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 403,
                'vehiculo_placa' => 'ABC-123',
                'tecnico' => '22222222',
                'estado' => '2',
                'fechaHoraInicioProgramada' => '2026-11-27 08:00:00',
                'fechaHoraFinProgramadada' => '2026-11-27 17:00:00',
                'fechaHoraFinProgramada' => '2026-11-27 17:00:00',
                'fechaHoraInicio' => null,
                'fechaHoraFin' => null,
            ],
        ]);
        $this->withSession([
            'erp_auth' => [
                'usuario' => 'coordinador.programaciones',
                'roles' => ['coordinador'],
                'modules' => ['programaciones.operaciones'],
                'permissions' => ['programaciones.operaciones' => ['ver', 'editar']],
            ],
        ]);

        Carbon::setTestNow('2026-11-27 15:00:00');
        $this->postJson(route('modules.programaciones.operaciones.service-status.update', $operationId), [
            'service_id' => 401,
            'plate' => 'ABC-123',
            'status' => '2',
        ])
            ->assertOk()
            ->assertJsonPath('operation_status', '2')
            ->assertJsonPath('registered.0.status', 'Finalizado')
            ->assertJsonPath('registered.0.end', '2026-11-27 15:00:00');

        $this->assertDatabaseHas('operacion', [
            'idoperacion' => $operationId,
            'estado' => '2',
        ]);
        $this->assertSame(2, DB::table('detalleOperacion')
            ->where('operacion_idoperacion', $operationId)
            ->where('detalleCotizacion_iddetalleCotizacion', 401)
            ->where('estado', '2')
            ->count());
        $this->assertSame(
            ['2026-11-27 09:00:00', '2026-11-27 09:15:00'],
            DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->where('detalleCotizacion_iddetalleCotizacion', 401)
                ->orderBy('iddetalleOperacion')
                ->pluck('fechaHoraInicio')
                ->all()
        );
        $this->assertSame(
            ['2026-11-27 15:00:00', '2026-11-27 15:00:00'],
            DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->where('detalleCotizacion_iddetalleCotizacion', 401)
                ->orderBy('iddetalleOperacion')
                ->pluck('fechaHoraFin')
                ->all()
        );

        $this->postJson(route('modules.programaciones.operaciones.service-status.update', $operationId), [
            'service_id' => 401,
            'plate' => 'ABC-123',
            'status' => '1',
        ])
            ->assertOk()
            ->assertJsonPath('operation_status', '1')
            ->assertJsonPath('registered.0.status', 'En proceso');
        $this->assertDatabaseHas('operacion', [
            'idoperacion' => $operationId,
            'estado' => '1',
        ]);
        $this->assertSame(2, DB::table('detalleOperacion')
            ->where('operacion_idoperacion', $operationId)
            ->where('detalleCotizacion_iddetalleCotizacion', 401)
            ->where('estado', '1')
            ->count());
        $this->assertSame(
            [null, null],
            DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->where('detalleCotizacion_iddetalleCotizacion', 401)
                ->orderBy('iddetalleOperacion')
                ->pluck('fechaHoraFin')
                ->all()
        );

        Carbon::setTestNow('2026-11-27 18:00:00');
        $this->postJson(route('modules.programaciones.operaciones.service-status.update', $operationId), [
            'service_id' => 401,
            'plate' => 'ABC-123',
            'status' => '2',
        ])->assertOk()
            ->assertJsonPath('registered.0.end', '2026-11-27 18:00:00');
        $this->assertSame(
            ['2026-11-27 18:00:00', '2026-11-27 18:00:00'],
            DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->where('detalleCotizacion_iddetalleCotizacion', 401)
                ->orderBy('iddetalleOperacion')
                ->pluck('fechaHoraFin')
                ->all()
        );
        $this->assertSame(
            ['2026-11-27 09:00:00', '2026-11-27 09:15:00'],
            DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->where('detalleCotizacion_iddetalleCotizacion', 401)
                ->orderBy('iddetalleOperacion')
                ->pluck('fechaHoraInicio')
                ->all()
        );
        Carbon::setTestNow();
    }

    public function test_reopening_a_service_checks_technician_availability(): void
    {
        $operationId = $this->seedAttendanceOperation();
        DB::table('operacion')->where('idoperacion', $operationId)->update(['estado' => '2']);
        DB::table('detalleOperacion')->insert([
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 401,
            'vehiculo_placa' => 'ABC-123',
            'tecnico' => '22222222',
            'fechaHoraInicioProgramada' => '2026-11-27 08:00:00',
            'fechaHoraFinProgramada' => '2026-11-27 17:00:00',
            'estado' => '2',
        ]);
        DB::table('ticket')->insert([
            'idticket' => 2,
            'pedidoReferencia' => 'PED-2',
        ]);
        $otherOperationId = (int) DB::table('operacion')->insertGetId([
            'ticket_idticket' => 2,
            'estado' => '1',
        ]);
        DB::table('detalleOperacion')->insert([
            'operacion_idoperacion' => $otherOperationId,
            'detalleCotizacion_iddetalleCotizacion' => 999,
            'vehiculo_placa' => 'XYZ-999',
            'tecnico' => '22222222',
            'fechaHoraInicioProgramada' => '2026-11-27 10:00:00',
            'fechaHoraFinProgramada' => '2026-11-27 12:00:00',
            'estado' => '0',
        ]);
        $this->withSession([
            'erp_auth' => [
                'usuario' => 'coordinador.programaciones',
                'roles' => ['coordinador'],
                'modules' => ['programaciones.operaciones'],
                'permissions' => ['programaciones.operaciones' => ['ver', 'editar']],
            ],
        ]);

        $this->postJson(route('modules.programaciones.operaciones.service-status.update', $operationId), [
            'service_id' => 401,
            'plate' => 'ABC-123',
            'status' => '1',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('services');

        $this->assertDatabaseHas('detalleOperacion', [
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 401,
            'estado' => '2',
        ]);

        app(OperacionesProgramacionService::class)->updateServiceAssignmentStatus(
            $operationId,
            401,
            'ABC-123',
            '1',
            false
        );

        $this->assertDatabaseHas('detalleOperacion', [
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 401,
            'estado' => '1',
            'fechaHoraFin' => null,
        ]);
    }

    public function test_service_status_edit_requires_the_edit_permission(): void
    {
        $operationId = $this->seedAttendanceOperation();

        $this->postJson(route('modules.programaciones.operaciones.service-status.update', $operationId), [
            'service_id' => 401,
            'plate' => 'ABC-123',
            'status' => '1',
        ])->assertForbidden();
    }

    public function test_vista_six_rejects_unregistered_services_without_finalizing_details(): void
    {
        $operationId = $this->seedAttendanceOperation();
        DB::table('detalleOperacion')->insert([
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 401,
            'vehiculo_placa' => 'ABC-123',
            'tecnico' => '22222222',
            'estado' => '0',
        ]);

        try {
            app(OperacionesProgramacionService::class)->validateTicketAssignmentsFinalized(1);
            $this->fail('Vista 6 debe rechazar servicios pendientes de programar.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'No puedes completar la Vista 6: todavía hay servicios sin programar.',
                collect($exception->errors())->flatten()->first()
            );
        }

        $this->assertDatabaseHas('detalleOperacion', [
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 401,
            'estado' => '0',
        ]);
        $this->assertDatabaseHas('operacion', [
            'idoperacion' => $operationId,
            'estado' => '0',
        ]);
    }

    public function test_vista_six_rejects_in_process_services_until_they_are_finalized(): void
    {
        $operationId = $this->seedAttendanceOperation();
        DB::table('detalleOperacion')->insert([
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 401,
                'vehiculo_placa' => 'ABC-123',
                'tecnico' => '22222222',
                'estado' => '2',
            ],
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 403,
                'vehiculo_placa' => 'ABC-123',
                'tecnico' => '22222222',
                'estado' => '0',
            ],
        ]);

        try {
            app(OperacionesProgramacionService::class)->validateTicketAssignmentsFinalized(1);
            $this->fail('Vista 6 debe rechazar servicios que siguen En proceso.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'No puedes completar la Vista 6: finaliza todos los servicios programados.',
                collect($exception->errors())->flatten()->first()
            );
        }

        $this->assertDatabaseHas('detalleOperacion', [
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 403,
            'estado' => '0',
        ]);
        DB::table('detalleOperacion')
            ->where('operacion_idoperacion', $operationId)
            ->where('detalleCotizacion_iddetalleCotizacion', 403)
            ->update(['estado' => '2']);

        app(OperacionesProgramacionService::class)->validateTicketAssignmentsFinalized(1);
    }

    public function test_vista_seven_ignores_service_rows_excluded_with_a_vista_six_comment(): void
    {
        $operationId = $this->seedAttendanceOperation();
        DB::table('ticket')->where('idticket', 1)->update([
            'temp_data' => json_encode([
                'placas' => ['402' => [0 => 'ABC-123']],
                'vista6_excluded_assignments' => [
                    'ABC-123' => [
                        'comment' => 'El cliente ya no requiere este servicio.',
                        'plate' => 'ABC-123',
                        'unit_keys' => ['402:0'],
                    ],
                ],
            ]),
        ]);
        DB::table('detalleOperacion')->insert([
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 401,
            'vehiculo_placa' => 'ABC-123',
            'estado' => '0',
        ]);

        app(OperacionesProgramacionService::class)->validateTicketAssignmentsFinalized(1);
        $this->assertSame([], app(OperacionesProgramacionService::class)->finalizedAssignmentPlates(1));
    }

    public function test_vista_six_exclusion_marks_service_excluded_and_frees_its_technician(): void
    {
        $operationId = $this->seedAttendanceOperation();
        $startAt = Carbon::now()->addHour()->startOfHour();
        $endAt = $startAt->copy()->addHour();
        $exclusions = [
            '401|ABC-123' => [
                'comment' => 'El cliente ya no requiere este servicio.',
                'plate' => 'ABC-123',
                'unit_keys' => ['402:0'],
            ],
        ];
        $tempData = json_decode((string) DB::table('ticket')->where('idticket', 1)->value('temp_data'), true);
        $tempData['vista6_excluded_assignments'] = $exclusions;
        DB::table('ticket')->where('idticket', 1)->update([
            'temp_data' => json_encode($tempData),
        ]);
        DB::table('detalleOperacion')->insert([
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 401,
            'vehiculo_placa' => 'ABC-123',
            'tecnico' => '22222222',
            'fechaHoraInicioProgramada' => $startAt->format('Y-m-d H:i:s'),
            'fechaHoraFinProgramada' => $endAt->format('Y-m-d H:i:s'),
            'estado' => '1',
        ]);

        $service = app(OperacionesProgramacionService::class);
        $this->assertSame(
            ['22222222'],
            array_column($service->unavailableTechnicians($startAt, $endAt), 'dni')
        );

        $service->excludeVista6Assignments(1, $exclusions);

        $this->assertDatabaseHas('detalleOperacion', [
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 401,
            'vehiculo_placa' => 'ABC-123',
            'estado' => '3',
        ]);
        $this->assertDatabaseHas('operacion', [
            'idoperacion' => $operationId,
            'estado' => '3',
        ]);
        $this->assertSame([], $service->unavailableTechnicians($startAt, $endAt));

        $registered = collect($service->attendanceData($operationId)['registered']);
        $this->assertSame('Excluido', $registered->first()['status']);
        $this->assertSame('3', $registered->first()['status_code']);
        $this->assertSame([], $service->attendanceData($operationId)['assignments']);

        $ticketAssignments = app(TicketsService::class)
            ->programmedAssignmentsForTicket(1, json_decode(
                (string) DB::table('ticket')->where('idticket', 1)->value('temp_data'),
                true
            ));
        $this->assertSame('Excluido', $ticketAssignments['programmedOperation']['status_label']);
        $this->assertSame('Excluido', $ticketAssignments['programmedAssignments'][0]['status']);
    }

    public function test_vista_six_requires_and_stores_one_vehicle_image_for_all_its_details(): void
    {
        $operationId = $this->seedAttendanceOperation();
        DB::table('detalleOperacion')->insert([
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 401,
                'vehiculo_placa' => 'ABC-123',
                'estado' => '2',
            ],
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 403,
                'vehiculo_placa' => 'ABC-123',
                'estado' => '2',
            ],
        ]);
        Storage::fake('public');
        $controller = app(TicketsController::class);
        $method = new \ReflectionMethod(TicketsController::class, 'persistVista6VehicleImages');
        $method->setAccessible(true);
        $storedPaths = [];
        $arguments = [1, ['ABC-123'], [], &$storedPaths];

        try {
            $method->invokeArgs($controller, $arguments);
            $this->fail('Debe exigir una imagen para el vehículo finalizado.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString(
                'Debes cargar una imagen',
                collect($exception->errors())->flatten()->first()
            );
        }

        $arguments = [
            1,
            ['ABC-123'],
            ['ABC-123' => UploadedFile::fake()->image('vehicle.jpg')],
            &$storedPaths,
        ];
        $method->invokeArgs($controller, $arguments);

        $this->assertCount(1, $storedPaths);
        Storage::disk('public')->assertExists($storedPaths[0]);
        $this->assertSame(
            [$storedPaths[0]],
            DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->where('vehiculo_placa', 'ABC-123')
                ->pluck('imagen')
                ->unique()
                ->values()
                ->all()
        );
    }

    public function test_vista_six_stores_unit_image_for_legacy_programming_without_assignment_key(): void
    {
        $operationId = $this->seedAttendanceOperation();
        DB::table('detalleOperacion')->insert([
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 401,
            'vehiculo_placa' => 'ABC-123',
            'assignment' => null,
            'estado' => '2',
        ]);
        Storage::fake('public');
        $controller = app(TicketsController::class);
        $method = new \ReflectionMethod(TicketsController::class, 'persistVista6VehicleImages');
        $method->setAccessible(true);
        $storedPaths = [];
        $arguments = [
            1,
            ['402:0'],
            ['402:0' => UploadedFile::fake()->image('unit.jpg')],
            &$storedPaths,
        ];

        $method->invokeArgs($controller, $arguments);

        $this->assertCount(1, $storedPaths);
        Storage::disk('public')->assertExists($storedPaths[0]);
        $this->assertSame(
            $storedPaths[0],
            DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->where('detalleCotizacion_iddetalleCotizacion', 401)
                ->where('vehiculo_placa', 'ABC-123')
                ->value('imagen')
        );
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
            ->assertJsonPath('operation_status', '1')
            ->assertJsonPath('assignments.0.registered', true)
            ->assertJsonPath('registered.0.plate', 'ABC-123')
            ->assertJsonPath('registered.0.coordinates', '-12.1234567 , -77.1234567')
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
            'coordenadas' => '-12.1234567 , -77.1234567',
            'fechaHoraInicioProgramada' => '2026-11-27 08:00:00',
            'fechaHoraFinProgramadada' => '2026-11-27 17:00:00',
            'fechaHoraInicio' => null,
            'fechaHoraFin' => null,
            'ubicacionDispositivo' => null,
            'estado' => '1',
            'observacion' => 'Instalar y probar los dispositivos.',
        ]);
        $this->assertDatabaseHas('detalleOperacion', [
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 401,
            'vehiculo_placa' => 'ABC-123',
            'tecnico' => '44444444',
            'locacion' => 'Av. Lima 123, Lima',
            'coordenadas' => '-12.1234567 , -77.1234567',
            'ubicacionDispositivo' => null,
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
        $this->assertNull(DB::table('detalleOperacion')->value('fechaHoraInicio'));
        $this->assertNull(DB::table('detalleOperacion')->value('fechaHoraFin'));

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

        DB::table('operacion')->where('idoperacion', $operationId)->update(['estado' => '0']);
        $vistaData = app(TicketsService::class)->programmedAssignmentsForTicket(1, [
            'planes' => ['300' => [0 => ['401_1', '403_1']]],
            'placas' => ['300' => [0 => 'ABC-123']],
            'numeros' => ['300' => [0 => '010101653285']],
        ]);
        $this->assertSame('0', $vistaData['programmedOperation']['status']);
        $this->assertSame('En proceso', $vistaData['programmedOperation']['status_label']);
        $this->assertCount(2, $vistaData['programmedAssignments']);
        $this->assertSame('En proceso', $vistaData['programmedAssignments'][0]['status']);
        $this->assertSame('010101653285', $vistaData['programmedAssignments'][0]['phone_number']);
        $this->assertSame('Instalar y probar los dispositivos.', $vistaData['programmedAssignments'][0]['observation']);
        $this->assertContains('Carlos Técnico', array_column($vistaData['programmedAssignments'][0]['technicians'], 'name'));
        $this->assertContains('IMEI-TEST-1', array_column($vistaData['programmedAssignments'][0]['devices'], 'identifier'));
        $programmedDevices = collect($vistaData['programmedAssignments'][0]['devices'])->keyBy('identifier');
        $this->assertSame('Equipo GPS', $programmedDevices->get('IMEI-TEST-1')['type']);
        $this->assertSame('Sensor de combustible', $programmedDevices->get('SENSOR-TEST-1')['type']);
        $this->assertSame('Sensor de combustible', $programmedDevices->get('SENSOR-TEST-1')['product']);
        $this->assertSame('Accesorio', $programmedDevices->get('ACC-TEST-1')['type']);
        $this->assertSame('Accesorio de prueba', $programmedDevices->get('ACC-TEST-1')['product']);

        DB::table('detalleOperacion')
            ->where('operacion_idoperacion', $operationId)
            ->update(['estado' => '2']);
        DB::table('operacion')->where('idoperacion', $operationId)->update(['estado' => '2']);
        app(OperacionesProgramacionService::class)->validateTicketAssignmentsFinalized(1);

        $this->assertSame('2', (string) DB::table('operacion')->where('idoperacion', $operationId)->value('estado'));
        $this->assertSame(3, DB::table('detalleOperacion')
            ->where('operacion_idoperacion', $operationId)
            ->where('estado', '2')
            ->count());

        DB::table('detalleOperacion')
            ->where('operacion_idoperacion', $operationId)
            ->where('detalleCotizacion_iddetalleCotizacion', 401)
            ->update(['fechaHoraFinProgramadada' => '2026-11-28 17:00:00']);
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
        Carbon::setTestNow('2026-11-26 12:00:00');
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
            Carbon::setTestNow();
        }

        $calendarResponse->assertOk()
            ->assertSee('ABC-123')
            ->assertSee('SERVICIO TECNICO')
            ->assertSee('MDVR')
            ->assertSee('Av. Lima 123, Lima')
            ->assertSee('Equipo GPS')
            ->assertSee('IMEI-TEST-1')
            ->assertSee('913025619')
            ->assertSee('Movistar')
            ->assertSee('Toyota')
            ->assertSee('Corolla')
            ->assertSee('Sensor de combustible')
            ->assertSee('SENSOR-TEST-1')
            ->assertSee('Carlos Mollapaza')
            ->assertSee('995890371')
            ->assertSee('Administrativo')
            ->assertSee('2026-11-27T08:00:00')
            ->assertDontSee('data-upcoming-event=', false)
            ->assertSee('data-calendar-filter', false)
            ->assertSee('<select data-calendar-filter', false)
            ->assertSee('data-programaciones-event-modal', false)
            ->assertSee('data-event-detail-components', false)
            ->assertDontSee('Coordenadas')
            ->assertSee('data-events=', false);

        preg_match("/data-events='([^']+)'/", $calendarResponse->getContent(), $eventDataMatch);
        $calendarEvents = json_decode($eventDataMatch[1] ?? '', true);
        $gpsEvent = collect($calendarEvents)->first(
            fn (array $event): bool => ($event['extendedProps']['imei'] ?? '') === 'IMEI-TEST-1'
        );
        $this->assertNotNull($gpsEvent);
        $this->assertSame(['programaciones-event--finalized'], $gpsEvent['classNames'] ?? null);
        $this->assertSame('finalized', $gpsEvent['extendedProps']['status'] ?? null);
        $this->assertSame('Finalizado', $gpsEvent['extendedProps']['statusLabel'] ?? null);
        $this->assertSame('913025619', $gpsEvent['extendedProps']['phoneNumber'] ?? null);
        $this->assertSame('Movistar', $gpsEvent['extendedProps']['operator'] ?? null);
    }

    public function test_calendar_uses_the_start_day_to_distinguish_scheduled_from_in_progress(): void
    {
        $operationId = (int) DB::table('operacion')->insertGetId([
            'ticket_idticket' => 1,
            'estado' => '1',
        ]);
        $today = Carbon::today();
        DB::table('detalleOperacion')->insert([
            [
                'operacion_idoperacion' => $operationId,
                'fechaHoraInicioProgramada' => $today->copy()->setTime(23, 59)->format('Y-m-d H:i:s'),
                'fechaHoraFinProgramadada' => $today->copy()->setTime(23, 59)->addHour()->format('Y-m-d H:i:s'),
                'estado' => '1',
            ],
            [
                'operacion_idoperacion' => $operationId,
                'fechaHoraInicioProgramada' => $today->copy()->addDay()->setTime(8, 0)->format('Y-m-d H:i:s'),
                'fechaHoraFinProgramadada' => $today->copy()->addDay()->setTime(9, 0)->format('Y-m-d H:i:s'),
                'estado' => '0',
            ],
        ]);

        $response = $this->withSession([
            'erp_auth' => [
                'usuario' => 'operador.programaciones',
                'roles' => ['operador'],
                'modules' => ['programaciones.calendario'],
                'permissions' => ['programaciones.calendario' => ['ver']],
            ],
        ])->get(route('modules.programaciones.calendario.index'));

        $response->assertOk();
        preg_match("/data-events='([^']+)'/", $response->getContent(), $eventDataMatch);
        $events = collect(json_decode($eventDataMatch[1] ?? '', true));

        $this->assertSame(
            'in-progress',
            $events->first(fn (array $event): bool => str_starts_with($event['start'], $today->toDateString()))['extendedProps']['status'] ?? null
        );
        $this->assertSame(
            'scheduled',
            $events->first(fn (array $event): bool => str_starts_with(
                $event['start'],
                $today->copy()->addDay()->toDateString()
            ))['extendedProps']['status'] ?? null
        );
        $this->assertSame(
            ['programaciones-event--scheduled'],
            $events->first(fn (array $event): bool => str_starts_with(
                $event['start'],
                $today->copy()->addDay()->toDateString()
            ))['classNames'] ?? null
        );
    }

    public function test_calendar_detail_refreshes_temp_data_and_matches_legacy_assignment_keys(): void
    {
        $operationId = $this->seedAttendanceOperation();
        $latestTempData = json_decode((string) DB::table('ticket')->where('idticket', 1)->value('temp_data'), true);
        DB::table('ticket')->where('idticket', 1)->update(['temp_data' => json_encode([])]);
        $assignmentKey = 'legacy-assignment-key';
        DB::table('detalleOperacion')->insert([
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 401,
            'assignment' => $assignmentKey,
            'vehiculo_placa' => 'ABC-123',
            'coordenadas' => '-12.090553 , -77.022905',
            'fechaHoraInicioProgramada' => Carbon::tomorrow()->setTime(8, 0)->format('Y-m-d H:i:s'),
            'fechaHoraFinProgramada' => Carbon::tomorrow()->setTime(10, 0)->format('Y-m-d H:i:s'),
            'estado' => '0',
        ]);
        $this->withSession([
            'erp_auth' => [
                'usuario' => 'operador.programaciones',
                'roles' => ['operador'],
                'modules' => ['programaciones.calendario'],
                'permissions' => ['programaciones.calendario' => ['ver']],
            ],
        ]);

        $calendarResponse = $this->get(route('modules.programaciones.calendario.index'))->assertOk();
        preg_match("/data-events='([^']+)'/", $calendarResponse->getContent(), $eventDataMatch);
        $event = collect(json_decode($eventDataMatch[1] ?? '', true))->first(
            fn (array $candidate): bool => ($candidate['extendedProps']['serviceId'] ?? null) === 401
        );
        $this->assertNotNull($event);
        $this->assertSame('', $event['extendedProps']['imei'] ?? null);
        $this->assertSame($assignmentKey, $event['extendedProps']['assignmentKey'] ?? null);
        $this->assertSame('-12.090553 , -77.022905', $event['extendedProps']['coordinates'] ?? null);

        $latestTempData['numeros']['402'][0] = '999888777';
        DB::table('ticket')->where('idticket', 1)->update([
            'temp_data' => json_encode($latestTempData),
        ]);
        DB::table('detalleOperacion')
            ->where('operacion_idoperacion', $operationId)
            ->update(['coordenadas' => '-12.100000 , -77.020000']);
        $this->getJson(route('modules.programaciones.calendario.assignment-details', [
            'operationId' => $operationId,
            'serviceId' => 401,
            'plate' => 'ABC-123',
            'assignmentKey' => $assignmentKey,
        ]))
            ->assertOk()
            ->assertJsonPath('assignment.equipment', 'Equipo GPS')
            ->assertJsonPath('assignment.imei', 'IMEI-TEST-1')
            ->assertJsonPath('assignment.phoneNumber', '999888777')
            ->assertJsonPath('assignment.operator', 'Movistar')
            ->assertJsonPath('assignment.coordinates', '-12.100000 , -77.020000')
            ->assertJsonFragment(['identifier' => 'SENSOR-TEST-1']);
    }

    public function test_calendar_matches_repeated_services_with_stale_assignment_keys(): void
    {
        $operationId = $this->seedAttendanceOperation();
        DB::table('detallecotizacion')->where('iddetalleCotizacion', 401)->update(['cantidad' => 2]);
        $tempData = json_decode((string) DB::table('ticket')->where('idticket', 1)->value('temp_data'), true);
        $tempData['planes']['402'][0] = ['401_1', '401_2'];
        DB::table('ticket')->where('idticket', 1)->update([
            'temp_data' => json_encode($tempData),
        ]);
        DB::table('detalleOperacion')->insert([
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 401,
                'assignment' => 'stale-assignment-one',
                'vehiculo_placa' => 'ABC-123',
                'fechaHoraInicioProgramada' => Carbon::tomorrow()->setTime(8, 0)->format('Y-m-d H:i:s'),
                'fechaHoraFinProgramada' => Carbon::tomorrow()->setTime(10, 0)->format('Y-m-d H:i:s'),
                'estado' => '0',
            ],
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 401,
                'assignment' => 'stale-assignment-two',
                'vehiculo_placa' => 'ABC-123',
                'fechaHoraInicioProgramada' => Carbon::tomorrow()->setTime(11, 0)->format('Y-m-d H:i:s'),
                'fechaHoraFinProgramada' => Carbon::tomorrow()->setTime(13, 0)->format('Y-m-d H:i:s'),
                'estado' => '0',
            ],
        ]);
        $this->withSession([
            'erp_auth' => [
                'usuario' => 'operador.programaciones',
                'roles' => ['operador'],
                'modules' => ['programaciones.calendario'],
                'permissions' => ['programaciones.calendario' => ['ver']],
            ],
        ]);

        $response = $this->get(route('modules.programaciones.calendario.index'))->assertOk();
        preg_match("/data-events='([^']+)'/", $response->getContent(), $eventDataMatch);
        $events = collect(json_decode($eventDataMatch[1] ?? '', true))
            ->filter(fn (array $event): bool => ($event['extendedProps']['serviceId'] ?? null) === 401)
            ->values();

        $this->assertCount(2, $events);
        $this->assertNotSame(
            $events[0]['extendedProps']['assignmentKey'],
            $events[1]['extendedProps']['assignmentKey']
        );
        foreach ($events as $event) {
            $this->assertSame('Toyota', $event['extendedProps']['vehicleBrand'] ?? null);
            $this->assertSame('Corolla', $event['extendedProps']['vehicleModel'] ?? null);
            $this->assertSame('Equipo GPS', $event['extendedProps']['equipment'] ?? null);
            $this->assertSame('IMEI-TEST-1', $event['extendedProps']['imei'] ?? null);
            $this->assertSame('913025619', $event['extendedProps']['phoneNumber'] ?? null);
            $this->assertSame('Movistar', $event['extendedProps']['operator'] ?? null);
        }
    }

    public function test_registered_service_status_depends_on_the_start_date_not_the_start_time(): void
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
        $start = Carbon::tomorrow()->setTime(8, 0);
        $end = $start->copy()->addHours(2);
        $payload = [
            'operation_id' => $operationId,
            'services' => [
                ['service_id' => 401, 'vehicle_plate' => 'ABC-123', 'technicians' => ['22222222']],
            ],
            'latitude' => -12.1234567,
            'longitude' => -77.1234567,
            'location_name' => 'Av. Lima 123, Lima',
            'fechaHoraInicio' => $start->format('Y-m-d\TH:i'),
            'fechaHoraFin' => $end->format('Y-m-d\TH:i'),
            'observacion' => 'Instalar el GPS.',
        ];

        $this->postJson(route('modules.programaciones.operaciones.attend'), $payload)
            ->assertOk()
            ->assertJsonPath('registered.0.status', 'Programado');
        $this->assertDatabaseHas('detalleOperacion', [
            'operacion_idoperacion' => $operationId,
            'estado' => '0',
        ]);

        $todayLateStart = Carbon::today()->setTime(23, 30);
        $payload['mode'] = 'reprogram';
        $payload['fechaHoraInicio'] = $todayLateStart->format('Y-m-d\TH:i');
        $payload['fechaHoraFin'] = $todayLateStart->copy()->addHours(2)->format('Y-m-d\TH:i');
        $this->postJson(route('modules.programaciones.operaciones.attend'), $payload)
            ->assertOk()
            ->assertJsonPath('registered.0.status', 'En proceso');
        $this->assertDatabaseHas('detalleOperacion', [
            'operacion_idoperacion' => $operationId,
            'estado' => '1',
            'fechaHoraInicioProgramada' => $todayLateStart->format('Y-m-d H:i:s'),
        ]);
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
            ->assertJsonPath('operation_status', '1')
            ->assertJsonPath('assignments.0.registered', true)
            ->assertJsonPath('assignments.1.registered', false)
            ->assertJsonCount(1, 'registered');

        $this->assertDatabaseHas('operacion', [
            'idoperacion' => $operationId,
            'estado' => '1',
        ]);
        $this->assertDatabaseHas('detalleOperacion', [
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 401,
            'observacion' => 'Instalar el GPS.',
        ]);
        $this->assertDatabaseCount('detalleOperacion', 1);

        $this->get(route('modules.programaciones.operaciones.index'))
            ->assertOk()
            ->assertSee('data-operation-attend="'.$operationId.'"', false)
            ->assertDontSee('data-operation-reprogram="'.$operationId.'"', false);

        $reprogramPayload = $payload;
        $reprogramPayload['mode'] = 'reprogram';
        $reprogramPayload['services'] = [
            ['service_id' => 401, 'vehicle_plate' => 'ABC-123', 'technicians' => ['44444444']],
        ];
        $reprogramPayload['fechaHoraInicio'] = '2026-11-28T08:00';
        $reprogramPayload['fechaHoraFin'] = '2026-11-28T17:00';
        $this->postJson(route('modules.programaciones.operaciones.attend'), $reprogramPayload)
            ->assertOk()
            ->assertJsonPath('message', 'Se actualizaron los servicios reprogramados.');
        $this->assertDatabaseHas('detalleOperacion', [
            'operacion_idoperacion' => $operationId,
            'detalleCotizacion_iddetalleCotizacion' => 401,
            'tecnico' => '44444444',
            'fechaHoraInicioProgramada' => '2026-11-28 08:00:00',
        ]);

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

    public function test_partial_ready_plates_are_finalized_independently_per_plate(): void
    {
        $operationId = $this->seedAttendanceOperation();
        DB::table('detalleOperacion')->insert([
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 401,
                'vehiculo_placa' => 'ABC-123',
                'estado' => '2',
            ],
            [
                'operacion_idoperacion' => $operationId,
                'detalleCotizacion_iddetalleCotizacion' => 403,
                'vehiculo_placa' => 'ABC-123',
                'estado' => '0',
            ],
        ]);

        $service = app(OperacionesProgramacionService::class);
        $this->assertSame(['ABC-123' => 'ABC-123'], $service->finalizedAssignmentPlates(1));

        DB::table('detalleOperacion')
            ->where('operacion_idoperacion', $operationId)
            ->where('detalleCotizacion_iddetalleCotizacion', 403)
            ->update(['estado' => '2']);

        $this->assertSame(['ABC-123' => 'ABC-123'], $service->finalizedAssignmentPlates(1));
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

    public function test_location_search_uses_segurtrack_when_nominatim_returns_no_results(): void
    {
        RateLimiter::clear('programaciones-nominatim');
        Http::fake([
            'https://nominatim.openstreetmap.org/search*' => Http::response([]),
            'https://tools.segurtrack.com/STKsearch/getDir.php*' => Http::response([
                'success' => true,
                'tipo' => 'decimal',
                'latitud' => -12.0666815,
                'longitud' => -77.0213056,
                'exacta' => true,
            ]),
        ]);

        $this->getJson(route('modules.programaciones.operaciones.location.search', [
            'q' => 'https://maps.google.com/?q=-12.0666815,-77.0213056',
        ]))
            ->assertOk()
            ->assertJsonPath('0.lat', '-12.0666815')
            ->assertJsonPath('0.lon', '-77.0213056')
            ->assertJsonPath('0.source', 'segurtrack')
            ->assertJsonPath('0.needs_reverse', true);

        Http::assertSent(fn ($request): bool => str_contains(
            $request->url(),
            '/STKsearch/getDir.php?busqueda='
        ) && str_contains($request->url(), 'maps.google.com'));
    }

    public function test_location_search_does_not_use_segurtrack_when_nominatim_has_results(): void
    {
        RateLimiter::clear('programaciones-nominatim');
        Http::fake([
            'https://nominatim.openstreetmap.org/search*' => Http::response([
                ['lat' => '-12.0464', 'lon' => '-77.0428', 'display_name' => 'Lima, Perú'],
            ]),
            'https://tools.segurtrack.com/STKsearch/getDir.php*' => Http::response([
                'success' => true,
                'latitud' => -12.0666815,
                'longitud' => -77.0213056,
            ]),
        ]);

        $this->getJson(route('modules.programaciones.operaciones.location.search', ['q' => 'Lima']))
            ->assertOk()
            ->assertJsonPath('0.display_name', 'Lima, Perú');

        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'tools.segurtrack.com'));
    }

    public function test_ticket_view_can_search_locations_without_operations_module_access(): void
    {
        $this->withSession([
            'erp_auth' => [
                'usuario' => 'operador.tickets',
                'roles' => ['operador'],
                'modules' => ['tickets'],
                'permissions' => ['tickets' => ['ver']],
            ],
        ]);
        RateLimiter::clear('programaciones-nominatim');
        Http::fake([
            'https://nominatim.openstreetmap.org/search*' => Http::response([
                ['lat' => '-12.0464', 'lon' => '-77.0428', 'display_name' => 'Lima, Perú'],
            ]),
        ]);

        $this->getJson(route('modules.tickets.reference.location.search', ['q' => 'Lima']))
            ->assertOk()
            ->assertJsonPath('0.display_name', 'Lima, Perú');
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
        DB::table('almacen')->where('idalmacen', 4)->update(['usaRedMovil' => 'N']);
        DB::table('elementoalmacen')->insert([
            ['imei' => 'IMEI-TEST-1', 'dispositivo_iddispositivo' => 2],
            ['imei' => 'SENSOR-TEST-1', 'dispositivo_iddispositivo' => 4],
            ['imei' => 'ACC-TEST-1', 'dispositivo_iddispositivo' => 6],
        ]);
        DB::table('operador')->insert(['idoperador' => 1, 'nombre' => 'Movistar']);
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
                'numeros' => ['402' => [0 => '913025619']],
                'operadores' => ['402' => [0 => '1']],
            ]),
        ]);

        return (int) DB::table('operacion')->insertGetId([
            'ticket_idticket' => 1,
            'pedidoReferencia' => 'PED-1',
            'estado' => '0',
        ]);
    }
}
