<?php

namespace Tests\Feature;

use App\Http\Controllers\VehiculosController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class VehiculoTicketTempReservationTest extends TestCase
{
    public function test_vehicle_module_rejects_plate_staged_in_an_open_ticket(): void
    {
        Schema::dropIfExists('ticket');
        Schema::dropIfExists('vehiculo');
        Schema::dropIfExists('cliente');
        Schema::dropIfExists('tipovehiculo');

        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->string('estado');
            $table->text('temp_data')->nullable();
        });
        Schema::create('vehiculo', function (Blueprint $table): void {
            $table->string('placa')->primary();
        });
        Schema::create('cliente', function (Blueprint $table): void {
            $table->string('idcliente')->primary();
        });
        Schema::create('tipovehiculo', function (Blueprint $table): void {
            $table->unsignedBigInteger('idtipoVehiculo')->primary();
        });
        DB::table('ticket')->insert([
            'idticket' => 318,
            'estado' => 'En proceso',
            'temp_data' => json_encode([
                'vehiculos' => [['placa' => ' KG45SX ']],
            ]),
        ]);
        DB::table('cliente')->insert(['idcliente' => 'CLIENT-1']);
        DB::table('tipovehiculo')->insert(['idtipoVehiculo' => 1]);

        try {
            app(VehiculosController::class)->store(Request::create('/modulos/vehiculos', 'POST', [
                'placa' => 'kg45sx',
                'cliente_idcliente' => 'CLIENT-1',
                'tipoUnidad_idtable1' => 1,
                'marca' => 'SCANIA',
                'anio' => '2011',
            ]));

            $this->fail('A plate staged in an open ticket must not be added as a vehicle.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                ['La placa ya está reservada en una Gestión en proceso.'],
                $exception->errors()['placa']
            );
            $this->assertSame(0, DB::table('vehiculo')->count());
        } finally {
            Schema::dropIfExists('ticket');
            Schema::dropIfExists('vehiculo');
            Schema::dropIfExists('cliente');
            Schema::dropIfExists('tipovehiculo');
        }
    }
}
