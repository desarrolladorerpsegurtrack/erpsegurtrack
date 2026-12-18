<?php

namespace Tests\Unit;

use App\Http\Controllers\ServicioClienteController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ServicioClienteTicketReservationsTest extends TestCase
{
    public function test_open_ticket_temp_data_reserves_vehicle_device_phone_and_service_assignments(): void
    {
        Schema::dropIfExists('detallecotizacion');
        Schema::dropIfExists('vehiculo');
        Schema::dropIfExists('almacen');
        Schema::dropIfExists('tipoelemento');
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->string('estado');
            $table->text('temp_data')->nullable();
        });
        Schema::create('detallecotizacion', function (Blueprint $table): void {
            $table->unsignedBigInteger('iddetalleCotizacion')->primary();
            $table->unsignedBigInteger('almacen_idalmacen');
        });
        Schema::create('tipoelemento', function (Blueprint $table): void {
            $table->unsignedBigInteger('idtipoElemento')->primary();
            $table->string('nombre');
        });
        Schema::create('almacen', function (Blueprint $table): void {
            $table->unsignedBigInteger('idalmacen')->primary();
            $table->unsignedBigInteger('tipoElemento_idtipoElemento');
            $table->string('detalle');
            $table->string('periodo')->nullable();
        });
        Schema::create('vehiculo', function (Blueprint $table): void {
            $table->string('placa')->primary();
            $table->string('marca')->nullable();
            $table->string('modelo')->nullable();
            $table->string('cliente_idcliente')->nullable();
        });
        DB::table('detallecotizacion')->insert([
            'iddetalleCotizacion' => 20,
            'almacen_idalmacen' => 501,
        ]);
        DB::table('tipoelemento')->insert(['idtipoElemento' => 1, 'nombre' => 'Plan']);
        DB::table('almacen')->insert([
            ['idalmacen' => 501, 'tipoElemento_idtipoElemento' => 1, 'detalle' => 'Plan reservado', 'periodo' => null],
            ['idalmacen' => 502, 'tipoElemento_idtipoElemento' => 1, 'detalle' => 'Plan disponible', 'periodo' => null],
        ]);
        DB::table('vehiculo')->insert([
            ['placa' => 'ABC123', 'marca' => null, 'modelo' => null, 'cliente_idcliente' => 'CLIENT-1'],
            ['placa' => 'OTHER-1', 'marca' => null, 'modelo' => null, 'cliente_idcliente' => 'CLIENT-1'],
        ]);
        DB::table('ticket')->insert([
            [
                'idticket' => 1,
                'estado' => 'En proceso',
                'temp_data' => json_encode([
                    'placas' => ['100' => [0 => ' abc123 ']],
                    'vehiculos' => [['placa' => 'new-456']],
                    'imeis' => ['100' => [0 => 'imei-1']],
                    'component_imeis' => ['200' => [0 => 'component-imei']],
                    'numeros' => ['100' => [0 => '555-0101']],
                    'planes' => ['100' => [0 => ['20_1']]],
                ]),
            ],
            [
                'idticket' => 2,
                'estado' => 'Resuelto',
                'temp_data' => json_encode([
                    'placas' => ['100' => [0 => 'CLOSED-1']],
                    'imeis' => ['100' => [0 => 'CLOSED-IMEI']],
                ]),
            ],
        ]);

        try {
            $controller = new ServicioClienteController;
            $method = new \ReflectionMethod($controller, 'getReservedTicketResources');
            $reserved = $method->invoke($controller);

            $this->assertSame(['ABC123' => true, 'NEW-456' => true], $reserved['plates']);
            $this->assertSame(['IMEI-1' => true, 'COMPONENT-IMEI' => true], $reserved['imeis']);
            $this->assertSame(['555-0101' => true], $reserved['numbers']);
            $this->assertSame([501 => true], $reserved['servicesByVehicle']['ABC123']);

            $vehicleOptionsMethod = new \ReflectionMethod($controller, 'vehiculoOptions');
            $vehicleOptions = $vehicleOptionsMethod->invoke($controller);
            $this->assertSame(['OTHER-1'], array_column($vehicleOptions, 'placa'));

            $serviceOptionsMethod = new \ReflectionMethod($controller, 'servicioOptions');
            $serviceOptions = $serviceOptionsMethod->invoke($controller, 'ABC123');
            $serviceOptionsById = collect($serviceOptions)->keyBy('value');
            $this->assertTrue($serviceOptionsById->get('501')['disabled']);
            $this->assertFalse($serviceOptionsById->get('502')['disabled']);
        } finally {
            Schema::dropIfExists('detallecotizacion');
            Schema::dropIfExists('vehiculo');
            Schema::dropIfExists('almacen');
            Schema::dropIfExists('tipoelemento');
            Schema::dropIfExists('ticket');
        }
    }
}
