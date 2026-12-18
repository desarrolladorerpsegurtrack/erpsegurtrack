<?php

namespace Tests\Feature;

use App\Http\Controllers\VehiculosController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class VehiculosExportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('cliente', function (Blueprint $table): void {
            $table->string('idcliente')->primary();
            $table->string('nombreComercial')->nullable();
            $table->string('razonSocial')->nullable();
        });
        Schema::create('tipovehiculo', function (Blueprint $table): void {
            $table->integer('idtipoVehiculo')->primary();
            $table->string('nombre')->nullable();
        });
        Schema::create('tipocontacto', function (Blueprint $table): void {
            $table->integer('idtipoContacto')->primary();
            $table->string('detalle')->nullable();
        });
        Schema::create('contacto', function (Blueprint $table): void {
            $table->integer('idcontacto')->primary();
            $table->string('cliente_idcliente');
            $table->string('numero')->nullable();
            $table->integer('tipoContacto_idtipoContacto')->nullable();
            $table->boolean('default')->default(false);
        });
        Schema::create('vehiculo', function (Blueprint $table): void {
            $table->string('placa')->primary();
            $table->string('cliente_idcliente')->nullable();
            $table->integer('tipoUnidad_idtable1')->nullable();
            $table->string('anio')->nullable();
            $table->string('color')->nullable();
            $table->string('marca')->nullable();
            $table->string('modelo')->nullable();
            $table->string('tracto')->nullable();
        });
        Schema::create('dispositivocliente', function (Blueprint $table): void {
            $table->string('iddispositivoCliente')->primary();
            $table->string('vehiculo_placa');
            $table->string('marcaDispositivo')->nullable();
            $table->string('modeloDispositivo')->nullable();
            $table->string('fechaInstalacion')->nullable();
            $table->string('fechaBaja')->nullable();
            $table->string('estado')->nullable();
        });
        Schema::create('detnumerosdispositivo', function (Blueprint $table): void {
            $table->integer('iddetNumerosDispositivo')->primary();
            $table->string('dispositivoCliente_iddispositivoCliente');
            $table->string('numeroTelefonico_numeroTelefonico');
            $table->string('fechaAsignacion')->nullable();
        });
        Schema::create('detallesimcard', function (Blueprint $table): void {
            $table->integer('iddetalleSimCard')->primary();
            $table->string('numeroTelefonico_numeroTelefonico');
            $table->integer('simCard_idsimCard')->nullable();
            $table->string('estado')->nullable();
        });
        Schema::create('simcard', function (Blueprint $table): void {
            $table->integer('idsimCard')->primary();
            $table->integer('operador_idoperador')->nullable();
        });
        Schema::create('operador', function (Blueprint $table): void {
            $table->integer('idoperador')->primary();
            $table->string('nombre')->nullable();
        });
        Schema::create('serviciocliente', function (Blueprint $table): void {
            $table->integer('idservicioCliente')->primary();
            $table->string('vehiculo_placa');
            $table->string('fechaInicio')->nullable();
            $table->string('fecheVencimiento')->nullable();
            $table->decimal('monto', 10, 2)->nullable();
            $table->string('estado')->nullable();
            $table->string('docReferencia')->nullable();
            $table->integer('almacen_idalmacen')->nullable();
            $table->integer('moneda_idmoneda')->nullable();
        });
        Schema::create('almacen', function (Blueprint $table): void {
            $table->integer('idalmacen')->primary();
            $table->string('detalle')->nullable();
            $table->integer('tipoElemento_idtipoElemento')->nullable();
            $table->string('periodo')->nullable();
        });
        Schema::create('tipoelemento', function (Blueprint $table): void {
            $table->integer('idtipoElemento')->primary();
            $table->integer('plataforma_idplataforma')->nullable();
        });
        Schema::create('plataforma', function (Blueprint $table): void {
            $table->integer('idplataforma')->primary();
            $table->string('nombrePlataforma')->nullable();
        });
        Schema::create('moneda', function (Blueprint $table): void {
            $table->integer('idmoneda')->primary();
            $table->string('simbolo')->nullable();
        });
    }

    protected function tearDown(): void
    {
        foreach ([
            'moneda',
            'plataforma',
            'tipoelemento',
            'almacen',
            'serviciocliente',
            'operador',
            'simcard',
            'detallesimcard',
            'detnumerosdispositivo',
            'dispositivocliente',
            'vehiculo',
            'contacto',
            'tipocontacto',
            'tipovehiculo',
            'cliente',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_selected_vehicle_exports_include_its_device_and_service_details(): void
    {
        DB::table('cliente')->insert([
            ['idcliente' => 'CLIENTE-1', 'nombreComercial' => 'Empresa de prueba'],
            ['idcliente' => 'CLIENTE-2', 'nombreComercial' => 'No debe exportarse'],
        ]);
        DB::table('tipovehiculo')->insert(['idtipoVehiculo' => 1, 'nombre' => 'CAMION']);
        DB::table('vehiculo')->insert([
            [
                'placa' => 'ATJ948',
                'cliente_idcliente' => 'CLIENTE-1',
                'tipoUnidad_idtable1' => 1,
                'anio' => '2026',
                'color' => 'NEGRO',
                'marca' => 'VOLVO',
                'modelo' => 'FH16',
                'tracto' => 'No',
            ],
            [
                'placa' => 'NO-EXPORTAR',
                'cliente_idcliente' => 'CLIENTE-2',
                'tipoUnidad_idtable1' => 1,
                'anio' => '2025',
                'color' => null,
                'marca' => null,
                'modelo' => null,
                'tracto' => null,
            ],
        ]);
        DB::table('dispositivocliente')->insert([
            'iddispositivoCliente' => '860573082979241',
            'vehiculo_placa' => 'ATJ948',
            'marcaDispositivo' => 'RUPTELA',
            'modeloDispositivo' => 'EC05 LITE',
            'fechaInstalacion' => '2026-09-16',
            'estado' => '1',
        ]);
        DB::table('operador')->insert(['idoperador' => 1, 'nombre' => 'CLARO']);
        DB::table('simcard')->insert(['idsimCard' => 1, 'operador_idoperador' => 1]);
        DB::table('detallesimcard')->insert([
            'iddetalleSimCard' => 1,
            'numeroTelefonico_numeroTelefonico' => '987661506',
            'simCard_idsimCard' => 1,
            'estado' => '0',
        ]);
        DB::table('detnumerosdispositivo')->insert([
            'iddetNumerosDispositivo' => 1,
            'dispositivoCliente_iddispositivoCliente' => '860573082979241',
            'numeroTelefonico_numeroTelefonico' => '987661506',
            'fechaAsignacion' => '2026-09-16',
        ]);
        DB::table('plataforma')->insert(['idplataforma' => 1, 'nombrePlataforma' => 'Rastreo Segurtrack']);
        DB::table('tipoelemento')->insert(['idtipoElemento' => 1, 'plataforma_idplataforma' => 1]);
        DB::table('almacen')->insert([
            'idalmacen' => 1,
            'detalle' => 'SERVICIO DE RASTREO GPS CORPORATIVO',
            'tipoElemento_idtipoElemento' => 1,
        ]);
        DB::table('moneda')->insert(['idmoneda' => 1, 'simbolo' => 'S/']);
        DB::table('serviciocliente')->insert([
            'idservicioCliente' => 8523,
            'vehiculo_placa' => 'ATJ948',
            'fechaInicio' => '2026-09-16',
            'fecheVencimiento' => '2027-09-16',
            'monto' => 35.40,
            'estado' => '1',
            'docReferencia' => 'BB01-1138',
            'almacen_idalmacen' => 1,
            'moneda_idmoneda' => 1,
        ]);

        $request = Request::create('/', 'POST', ['selectedIds' => ['ATJ948']]);
        $response = app(VehiculosController::class)->export($request, 'xlsx');
        $xlsxPath = $response->getFile()->getPathname();
        $spreadsheet = IOFactory::load($xlsxPath);

        try {
            $values = implode(' ', array_merge(...$spreadsheet->getActiveSheet()->toArray(null, true, true, false)));
            $this->assertStringContainsString('ATJ948', $values);
            $this->assertStringContainsString('860573082979241', $values);
            $this->assertStringContainsString('987661506', $values);
            $this->assertStringContainsString('CLARO', $values);
            $this->assertStringContainsString('RUPTELA', $values);
            $this->assertStringContainsString('Activo', $values);
            $this->assertStringContainsString('8523', $values);
            $this->assertStringContainsString('Rastreo Segurtrack', $values);
            $this->assertStringContainsString('BB01-1138', $values);
            $this->assertStringNotContainsString('NO-EXPORTAR', $values);
        } finally {
            $spreadsheet->disconnectWorksheets();
            if (is_file($xlsxPath)) {
                unlink($xlsxPath);
            }
        }

        $pdfRequest = Request::create('/', 'POST', ['selectedIds' => ['ATJ948']]);
        $pdfResponse = app(VehiculosController::class)->export($pdfRequest, 'pdf');
        $this->assertSame('application/pdf', $pdfResponse->headers->get('Content-Type'));
    }
}
