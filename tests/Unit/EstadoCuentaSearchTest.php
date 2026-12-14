<?php

namespace Tests\Unit;

use App\Services\BancosService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class EstadoCuentaSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('cliente', function (Blueprint $table): void {
            $table->string('idcliente')->primary();
            $table->string('razonSocial')->nullable();
            $table->string('nombreComercial')->nullable();
        });
        Schema::create('moneda', function (Blueprint $table): void {
            $table->increments('idmoneda');
            $table->string('simbolo')->nullable();
        });
        Schema::create('cuentasporcobrar', function (Blueprint $table): void {
            $table->increments('idcuentasPorCobrar');
            $table->string('cliente_idcliente');
            $table->integer('moneda_idmoneda');
            $table->string('descripcion')->nullable();
            $table->decimal('montoOriginal', 10, 2);
            $table->decimal('montoActual', 10, 2);
            $table->string('estado');
        });
        Schema::create('bancos', function (Blueprint $table): void {
            $table->increments('idbancos');
            $table->string('tipoMov');
            $table->string('informacion');
            $table->decimal('monto', 10, 2);
        });
        Schema::create('detallecxc', function (Blueprint $table): void {
            $table->increments('iddetalleCXC');
            $table->integer('bancos_idbancos');
            $table->integer('cuentasPorCobrar_idcuentasPorCobrar');
            $table->integer('moneda_idmoneda');
            $table->string('estado');
        });
        Schema::create('nota_credito', function (Blueprint $table): void {
            $table->increments('idnotacredito');
            $table->string('cliente_idcliente');
            $table->integer('moneda_idmoneda');
            $table->decimal('monto', 10, 2);
            $table->string('estado');
        });
        Schema::create('nota_credito_aplicacion', function (Blueprint $table): void {
            $table->increments('idnotaCreditoAplicacion');
            $table->integer('nota_credito_idnotacredito');
            $table->decimal('monto', 10, 2);
            $table->string('estado');
        });

        DB::table('moneda')->insert(['idmoneda' => 1, 'simbolo' => 'S/']);
    }

    public function test_search_does_not_add_unfiltered_credit_only_clients(): void
    {
        DB::table('cliente')->insert([
            [
                'idcliente' => '20526124404',
                'razonSocial' => 'EMPRESA BUSCADA',
                'nombreComercial' => null,
            ],
            [
                'idcliente' => '1098208165',
                'razonSocial' => 'EMPRESA AJENA',
                'nombreComercial' => null,
            ],
        ]);
        DB::table('cuentasporcobrar')->insert([
            [
                'idcuentasPorCobrar' => 20,
                'cliente_idcliente' => '20526124404',
                'moneda_idmoneda' => 1,
                'descripcion' => 'Deuda buscada',
                'montoOriginal' => 2420,
                'montoActual' => 2420,
                'estado' => '1',
            ],
            [
                'idcuentasPorCobrar' => 21,
                'cliente_idcliente' => '1098208165',
                'moneda_idmoneda' => 1,
                'descripcion' => 'Deuda ajena',
                'montoOriginal' => 100,
                'montoActual' => 100,
                'estado' => '1',
            ],
        ]);
        DB::table('nota_credito')->insert([
            'idnotacredito' => 1,
            'cliente_idcliente' => '1098208165',
            'moneda_idmoneda' => 1,
            'monto' => 50,
            'estado' => 'E',
        ]);

        $request = Request::create('/modulos/finanzas/estado-cuenta?q=20526124404', 'GET');
        $service = new BancosService();
        $method = new \ReflectionMethod($service, 'getFilteredEstadoCuentaCxcClientIds');
        $clientIds = $method->invoke($service, $request);

        $this->assertSame(['20526124404'], $clientIds);
    }
}
