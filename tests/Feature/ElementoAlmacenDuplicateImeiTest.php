<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ElementoAlmacenDuplicateImeiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('almacen', function (Blueprint $table): void {
            $table->integer('idalmacen')->primary();
        });
        Schema::create('elementoalmacen', function (Blueprint $table): void {
            $table->string('imei', 30)->primary();
            $table->integer('dispositivo_iddispositivo');
            $table->dateTime('fechaIngreso')->nullable();
            $table->integer('estado')->nullable();
            $table->string('idAuxiliar', 30)->nullable();
        });

        DB::table('almacen')->insert(['idalmacen' => 195]);
        DB::table('elementoalmacen')->insert([
            'imei' => 'COM96321478504',
            'dispositivo_iddispositivo' => 195,
            'estado' => 1,
        ]);

        $this->withoutMiddleware();
    }

    public function test_duplicate_imei_returns_a_friendly_validation_error_without_inserting(): void
    {
        $message = 'Este IMEI ya está registrado en el almacén. Verifica el número e intenta con otro.';

        $this->post(route('modules.almacen.elemento-almacen.store'), [
            'imei' => 'COM96321478504',
            'dispositivo_iddispositivo' => 195,
            'estado' => 2,
        ])->assertSessionHasErrors([
            'imei' => $message,
        ]);

        $this->assertDatabaseCount('elementoalmacen', 1);
    }
}
