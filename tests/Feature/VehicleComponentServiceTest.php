<?php

namespace Tests\Feature;

use App\Http\Controllers\VehiculosController;
use App\Services\VehicleComponentService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class VehicleComponentServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('almacen', function (Blueprint $table): void {
            $table->integer('idalmacen')->primary();
            $table->integer('tipoElemento_idtipoElemento');
            $table->integer('modelo_idmodelo')->nullable();
            $table->string('detalle')->nullable();
            $table->string('usaRedMovil')->nullable();
        });
        Schema::create('marca', function (Blueprint $table): void {
            $table->integer('idmarca')->primary();
            $table->string('nombreMarca')->nullable();
        });
        Schema::create('modelo', function (Blueprint $table): void {
            $table->integer('idmodelo')->primary();
            $table->integer('marca_idmarca')->nullable();
            $table->string('nombreModelo')->nullable();
        });
        Schema::create('tipoelemento', function (Blueprint $table): void {
            $table->integer('idtipoElemento')->primary();
            $table->string('nombre');
        });
        Schema::create('elementoalmacen', function (Blueprint $table): void {
            $table->string('imei')->primary();
            $table->integer('dispositivo_iddispositivo');
            $table->integer('estado')->default(1);
        });
        Schema::create('dispositivocliente', function (Blueprint $table): void {
            $table->string('iddispositivoCliente')->primary();
            $table->string('vehiculo_placa')->nullable();
            $table->string('marcaDispositivo')->nullable();
            $table->string('modeloDispositivo')->nullable();
            $table->dateTime('fechaInstalacion')->nullable();
            $table->dateTime('fechaBaja')->nullable();
            $table->string('estado');
        });
        Schema::create('vehiculo', function (Blueprint $table): void {
            $table->string('placa')->primary();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('dispositivocliente');
        Schema::dropIfExists('vehiculo');
        Schema::dropIfExists('elementoalmacen');
        Schema::dropIfExists('tipoelemento');
        Schema::dropIfExists('modelo');
        Schema::dropIfExists('marca');
        Schema::dropIfExists('almacen');

        parent::tearDown();
    }

    public function test_it_reads_active_sensors_accessories_and_no_mobile_equipment_linked_to_the_vehicle(): void
    {
        DB::table('tipoelemento')->insert([
            ['idtipoElemento' => 1, 'nombre' => 'Sensor'],
            ['idtipoElemento' => 2, 'nombre' => 'Accesorio'],
            ['idtipoElemento' => 3, 'nombre' => 'Equipo'],
        ]);
        DB::table('almacen')->insert([
            ['idalmacen' => 501, 'tipoElemento_idtipoElemento' => 1, 'detalle' => 'Sensor de combustible', 'usaRedMovil' => 'N'],
            ['idalmacen' => 502, 'tipoElemento_idtipoElemento' => 2, 'detalle' => 'Botón de pánico', 'usaRedMovil' => 'S'],
            ['idalmacen' => 503, 'tipoElemento_idtipoElemento' => 3, 'detalle' => 'GPS principal', 'usaRedMovil' => 'S'],
            ['idalmacen' => 504, 'tipoElemento_idtipoElemento' => 1, 'detalle' => 'Sensor dado de baja', 'usaRedMovil' => 'N'],
            ['idalmacen' => 505, 'tipoElemento_idtipoElemento' => 3, 'detalle' => 'Equipo sin red móvil', 'usaRedMovil' => 'N'],
        ]);
        DB::table('elementoalmacen')->insert([
            ['imei' => 'SENSOR-IMEI', 'dispositivo_iddispositivo' => 501],
            ['imei' => 'ACCESSORY-IMEI', 'dispositivo_iddispositivo' => 502],
            ['imei' => 'GPS-IMEI', 'dispositivo_iddispositivo' => 503],
            ['imei' => 'INACTIVE-IMEI', 'dispositivo_iddispositivo' => 504],
            ['imei' => 'NO-MOBILE-IMEI', 'dispositivo_iddispositivo' => 505],
        ]);
        DB::table('dispositivocliente')->insert([
            ['iddispositivoCliente' => 'SENSOR-IMEI', 'vehiculo_placa' => 'ABC-123', 'estado' => '1'],
            ['iddispositivoCliente' => 'ACCESSORY-IMEI', 'vehiculo_placa' => 'ABC-123', 'estado' => '1'],
            ['iddispositivoCliente' => 'GPS-IMEI', 'vehiculo_placa' => 'ABC-123', 'estado' => '1'],
            ['iddispositivoCliente' => 'INACTIVE-IMEI', 'vehiculo_placa' => 'ABC-123', 'estado' => '0'],
            ['iddispositivoCliente' => 'NO-MOBILE-IMEI', 'vehiculo_placa' => 'ABC-123', 'estado' => '1'],
            ['iddispositivoCliente' => 'OTHER-IMEI', 'vehiculo_placa' => 'XYZ-987', 'estado' => '1'],
        ]);

        $components = app(VehicleComponentService::class)->forVehicle('ABC-123');
        $html = view('vehiculo.componentes', [
            'componentesVehiculo' => $components,
            'componentesTitle' => 'Accesorios',
        ])->render();

        $this->assertCount(3, $components);
        $this->assertSame('SENSOR-IMEI', $components[0]->imei);
        $this->assertSame('Sensor de combustible', $components[0]->producto);
        $this->assertSame('Sensor', $components[0]->categoria);
        $this->assertSame('No', $components[0]->usa_red_movil_label);
        $this->assertSame('ACCESSORY-IMEI', $components[1]->imei);
        $this->assertSame('Botón de pánico', $components[1]->producto);
        $this->assertSame('Accesorio', $components[1]->categoria);
        $this->assertSame('Sí', $components[1]->usa_red_movil_label);
        $this->assertSame('NO-MOBILE-IMEI', $components[2]->imei);
        $this->assertSame('Equipo sin red móvil', $components[2]->producto);
        $this->assertSame('Equipo', $components[2]->categoria);
        $this->assertStringContainsString('ACCESSORY-IMEI', $html);
        $this->assertFalse(Schema::hasTable('vehiculo_componente'));
    }

    public function test_component_table_is_hidden_when_the_vehicle_has_no_components(): void
    {
        $html = view('vehiculo.componentes', [
            'componentesVehiculo' => collect(),
            'componentesTitle' => 'Accesorios',
        ])->render();

        $this->assertSame('', trim($html));
    }

    public function test_vehicle_component_cards_show_product_names_and_disabled_actions_until_edit_mode(): void
    {
        $html = view('vehiculo.componentes', [
            'componentesVehiculo' => collect([
                (object) ['categoria' => 'Sensor', 'producto' => 'Sensor de combustible', 'imei' => 'SENSOR-1'],
                (object) ['categoria' => 'Accesorio', 'producto' => 'Botón de pánico', 'imei' => 'ACCESSORY-1'],
                (object) ['categoria' => 'Sensor', 'producto' => 'Sensor de puerta', 'imei' => 'SENSOR-2'],
            ]),
            'componentesTitle' => 'Accesorios y sensores del vehículo',
            'vehicleComponentsView' => true,
            'vehiclePlate' => 'ABC-123',
            'availableComponentsUrl' => '/available',
            'storeComponentUrl' => '/store',
            'deactivateComponentUrl' => '/deactivate',
            'canAddVehicleComponent' => true,
            'canDeactivateVehicleComponent' => true,
        ])->render();

        $this->assertStringContainsString('Sensor de combustible', $html);
        $this->assertStringContainsString('Sensor de puerta', $html);
        $this->assertStringContainsString('Botón de pánico', $html);
        $this->assertStringContainsString('SENSOR-1', $html);
        $this->assertStringContainsString('ACCESSORY-1', $html);
        $this->assertStringContainsString('width:360px;min-width:360px;max-width:360px;flex:0 0 360px;', $html);
        $this->assertStringContainsString('flex min-h-8 items-center justify-between', $html);
        $this->assertStringContainsString('mt-3 min-h-10 break-words', $html);
        $this->assertStringContainsString('Agregar dispositivo', $html);
        $this->assertStringContainsString('Desactivar', $html);
        $this->assertStringContainsString('disabled', $html);
        $this->assertStringContainsString('vehicle-component-modal-backdrop', $html);
        $this->assertStringContainsString('bg-danger', $html);
        $this->assertStringNotContainsString("!event.target.closest('.vehicle-component-modal-dialog')", $html);
        $this->assertStringNotContainsString("event.key === 'Escape'", $html);
        $this->assertStringNotContainsString('h-16 w-16', $html);
        $this->assertStringNotContainsString('Usa red móvil', $html);
        $this->assertStringNotContainsString('Sensor 1', $html);
    }

    public function test_service_component_cards_use_the_same_design_without_vehicle_actions(): void
    {
        $html = view('vehiculo.componentes', [
            'componentesVehiculo' => collect([
                (object) ['categoria' => 'Sensor', 'producto' => 'Sensor de combustible', 'imei' => 'SENSOR-1'],
                (object) ['categoria' => 'Accesorio', 'producto' => 'Botón de pánico', 'imei' => 'ACCESSORY-1'],
            ]),
            'componentesTitle' => 'Accesorios',
            'componentCardsView' => true,
        ])->render();

        $this->assertStringContainsString('Sensor de combustible', $html);
        $this->assertStringContainsString('Botón de pánico', $html);
        $this->assertStringContainsString('SENSOR-1', $html);
        $this->assertStringContainsString('ACCESSORY-1', $html);
        $this->assertStringContainsString('Tipo: Sensor', $html);
        $this->assertStringContainsString('width:360px;min-width:360px;max-width:360px;flex:0 0 360px;', $html);
        $this->assertStringNotContainsString('Desactivar', $html);
        $this->assertStringNotContainsString('Agregar dispositivo', $html);
        $this->assertStringNotContainsString('vehicle-components-add-dialog', $html);
        $this->assertStringNotContainsString('vehicle-components-deactivate-dialog', $html);
    }

    public function test_available_components_include_unassigned_no_mobile_equipment_in_stock(): void
    {
        DB::table('tipoelemento')->insert([
            ['idtipoElemento' => 1, 'nombre' => 'Sensor'],
            ['idtipoElemento' => 2, 'nombre' => 'Accesorio'],
            ['idtipoElemento' => 3, 'nombre' => 'GPS'],
        ]);
        DB::table('almacen')->insert([
            ['idalmacen' => 501, 'tipoElemento_idtipoElemento' => 1, 'detalle' => 'Sensor de combustible', 'usaRedMovil' => null],
            ['idalmacen' => 502, 'tipoElemento_idtipoElemento' => 2, 'detalle' => 'Botón de pánico', 'usaRedMovil' => null],
            ['idalmacen' => 503, 'tipoElemento_idtipoElemento' => 3, 'detalle' => 'GPS principal', 'usaRedMovil' => 'S'],
            ['idalmacen' => 504, 'tipoElemento_idtipoElemento' => 1, 'detalle' => 'Sensor sin stock', 'usaRedMovil' => null],
            ['idalmacen' => 505, 'tipoElemento_idtipoElemento' => 3, 'detalle' => 'Equipo sin red móvil', 'usaRedMovil' => 'N'],
        ]);
        DB::table('elementoalmacen')->insert([
            ['imei' => 'AVAILABLE-SENSOR', 'dispositivo_iddispositivo' => 501, 'estado' => 1],
            ['imei' => 'AVAILABLE-ACCESSORY', 'dispositivo_iddispositivo' => 502, 'estado' => 2],
            ['imei' => 'ACTIVE-GPS', 'dispositivo_iddispositivo' => 503, 'estado' => 1],
            ['imei' => 'OUT-OF-STOCK', 'dispositivo_iddispositivo' => 504, 'estado' => 0],
            ['imei' => 'AVAILABLE-NO-MOBILE', 'dispositivo_iddispositivo' => 505, 'estado' => 1],
        ]);
        DB::table('dispositivocliente')->insert([
            ['iddispositivoCliente' => 'AVAILABLE-ACCESSORY', 'vehiculo_placa' => 'ABC-123', 'estado' => '1'],
            ['iddispositivoCliente' => 'INACTIVE-IMEI', 'vehiculo_placa' => 'ABC-123', 'estado' => '0'],
        ]);

        $available = app(VehicleComponentService::class)->availableForAssignment();

        $this->assertSame(['AVAILABLE-SENSOR', 'AVAILABLE-NO-MOBILE'], $available->pluck('imei')->all());
        $this->assertSame('Sensor', $available->first()->categoria);
        $this->assertSame('GPS', $available->last()->categoria);
    }

    public function test_component_can_be_added_and_deactivated_without_becoming_available_in_stock(): void
    {
        config(['locks.enabled' => false]);
        DB::table('tipoelemento')->insert(['idtipoElemento' => 1, 'nombre' => 'Equipo']);
        DB::table('almacen')->insert([
            'idalmacen' => 601,
            'tipoElemento_idtipoElemento' => 1,
            'detalle' => 'Equipo sin red móvil',
            'usaRedMovil' => 'N',
        ]);
        DB::table('elementoalmacen')->insert([
            'imei' => 'SENSOR-TO-LINK',
            'dispositivo_iddispositivo' => 601,
            'estado' => 1,
        ]);
        DB::table('vehiculo')->insert(['placa' => 'ABC-123']);

        $storeRequest = $this->componentRequest([
            'imei' => 'SENSOR-TO-LINK',
            'fechaInstalacion' => '2026-11-18',
        ]);
        $storeResponse = app(VehiculosController::class)->storeComponent($storeRequest, 'ABC-123');

        $this->assertSame(200, $storeResponse->getStatusCode());
        $this->assertDatabaseHas('dispositivocliente', [
            'iddispositivoCliente' => 'SENSOR-TO-LINK',
            'vehiculo_placa' => 'ABC-123',
            'estado' => '1',
        ]);
        $this->assertSame(6, (int) DB::table('elementoalmacen')->where('imei', 'SENSOR-TO-LINK')->value('estado'));
        $this->assertCount(1, app(VehicleComponentService::class)->forVehicle('ABC-123'));

        $deactivateRequest = $this->componentRequest(['imei' => 'SENSOR-TO-LINK']);
        $deactivateResponse = app(VehiculosController::class)->deactivateComponent($deactivateRequest, 'ABC-123');

        $this->assertSame(200, $deactivateResponse->getStatusCode());
        $this->assertDatabaseHas('dispositivocliente', [
            'iddispositivoCliente' => 'SENSOR-TO-LINK',
            'estado' => '0',
        ]);
        $this->assertSame(6, (int) DB::table('elementoalmacen')->where('imei', 'SENSOR-TO-LINK')->value('estado'));
        $this->assertCount(0, app(VehicleComponentService::class)->forVehicle('ABC-123'));
    }

    private function componentRequest(array $data): Request
    {
        $request = app('request');
        $request->replace($data);
        $request->setLaravelSession(app('session')->driver());

        return $request;
    }
}
