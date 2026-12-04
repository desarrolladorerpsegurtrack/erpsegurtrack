<?php

namespace Tests\Feature;

use App\Http\Controllers\PlanesServiciosController;
use App\Http\Middleware\EnsureErpAuthenticated;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PlanesServiciosCrudTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('operador', function (Blueprint $table): void {
            $table->unsignedInteger('idoperador')->primary();
            $table->string('nombre');
        });

        Schema::create('empresapropietaria', function (Blueprint $table): void {
            $table->unsignedBigInteger('RUC')->primary();
            $table->string('razonSocial')->nullable();
        });

        Schema::create('plataforma', function (Blueprint $table): void {
            $table->increments('idplataforma');
            $table->string('nombrePlataforma')->nullable();
        });

        Schema::create('tipoelemento', function (Blueprint $table): void {
            $table->increments('idtipoElemento');
            $table->string('nombre')->nullable();
            $table->string('detalle')->nullable();
            $table->unsignedInteger('plataforma_idplataforma')->nullable();
        });

        Schema::create('moneda', function (Blueprint $table): void {
            $table->increments('idmoneda');
            $table->string('detalle')->nullable();
            $table->string('simbolo')->nullable();
        });

        Schema::create('listaprecio', function (Blueprint $table): void {
            $table->increments('idListaPrecio');
            $table->string('nombreLista')->nullable();
        });

        Schema::create('detallelistaprecio', function (Blueprint $table): void {
            $table->increments('iddetalleListaPrecio');
            $table->unsignedInteger('almacen_idalmacen');
            $table->unsignedInteger('ListaPrecio_idListaPrecio');
            $table->decimal('precio', 10, 2);
        });

        Schema::create('marca', function (Blueprint $table): void {
            $table->increments('idmarca');
            $table->string('nombreMarca')->nullable();
        });

        Schema::create('modelo', function (Blueprint $table): void {
            $table->increments('idmodelo');
            $table->unsignedInteger('marca_idmarca')->nullable();
            $table->string('nombreModelo')->nullable();
        });

        Schema::create('tecnologia', function (Blueprint $table): void {
            $table->increments('idtecnologia');
            $table->string('nombreTecnologia')->nullable();
        });

        Schema::create('unidadmedida', function (Blueprint $table): void {
            $table->increments('idunidadMedida');
            $table->string('nomenclatura')->nullable();
            $table->string('detalle')->nullable();
        });

        Schema::create('almacen', function (Blueprint $table): void {
            $table->increments('idalmacen');
            $table->unsignedBigInteger('empresaPropietaria_RUC')->nullable();
            $table->unsignedInteger('modelo_idmodelo')->nullable();
            $table->unsignedInteger('tipoElemento_idtipoElemento')->nullable();
            $table->unsignedInteger('tecnologia_idtecnologia')->nullable();
            $table->unsignedInteger('unidadMedida_idunidadMedida')->nullable();
            $table->unsignedInteger('moneda_idmoneda')->nullable();
            $table->unsignedInteger('operador_idoperador')->nullable();
            $table->string('usaRedMovil', 1)->nullable();
            $table->decimal('cantidadDisponible', 10, 2)->nullable();
            $table->string('detalle', 200)->nullable();
            $table->decimal('precio', 20, 2)->nullable();
            $table->integer('renovacion')->nullable();
            $table->string('periodo', 50)->nullable();
            $table->string('cantidad_datos', 50)->nullable();
        });

        Schema::create('notificaciones', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('type');
            $table->string('notifiable_type');
            $table->string('notifiable_id');
            $table->text('data')->nullable();
            $table->dateTime('read_at')->nullable();
            $table->dateTime('created_at')->nullable();
        });

        DB::table('empresapropietaria')->insert(['RUC' => 20123456789, 'razonSocial' => 'Empresa de prueba']);
        DB::table('plataforma')->insert(['idplataforma' => 1, 'nombrePlataforma' => 'Móvil']);
        DB::table('tipoelemento')->insert([
            [
                'idtipoElemento' => 1,
                'nombre' => 'Plan',
                'detalle' => 'Datos',
                'plataforma_idplataforma' => 1,
            ],
            [
                'idtipoElemento' => 2,
                'nombre' => 'Servicio',
                'detalle' => 'Retiro de GPS',
                'plataforma_idplataforma' => 1,
            ],
        ]);
        DB::table('moneda')->insert(['idmoneda' => 2, 'detalle' => 'Sol', 'simbolo' => 'S/']);
        DB::table('operador')->insert([
            ['idoperador' => 4, 'nombre' => 'Claro'],
            ['idoperador' => 16, 'nombre' => 'MULTIOPERADOR'],
        ]);

        config(['locks.enabled' => false]);
        $this->withoutMiddleware(EnsureErpAuthenticated::class);
        $this->withSession([
            'erp_auth' => [
                'usuario' => 'admin.planes',
                'roles' => ['admin'],
            ],
        ]);
    }

    public function test_plan_form_saves_operator_and_data_with_the_selected_unit(): void
    {
        $fields = collect(app(PlanesServiciosController::class)->create()->getData()['fields']);
        $operatorField = $fields->firstWhere('name', 'operador_idoperador');
        $dataField = $fields->firstWhere('name', 'cantidad_datos');

        $this->assertTrue($operatorField['tomSelect']);
        $this->assertTrue($operatorField['required']);
        $this->assertContains(['value' => '16', 'label' => 'MULTIOPERADOR'], $operatorField['optionsData']->all());
        $this->assertSame('data_quantity', $dataField['type']);
        $this->assertTrue($dataField['required']);
        $this->assertSame(
            ['precio', 'operador_idoperador', 'cantidad_datos'],
            \array_slice($fields->pluck('name')->all(), 2, 3)
        );

        $createRoute = route('modules.ventas.planes-servicios.create');
        $this->get($createRoute)
            ->assertOk()
            ->assertSee('name="cantidad_datos_cantidad"', false)
            ->assertSee('name="cantidad_datos_unidad"', false)
            ->assertSee('>MB<', false)
            ->assertSee('>GB<', false)
            ->assertSee('accent-color: #dc2626 !important;', false);

        $payload = [
            'empresaPropietaria_RUC' => 20123456789,
            'tipoElemento_idtipoElemento' => 1,
            'operador_idoperador' => 16,
            'cantidad_datos_cantidad' => '30',
            'cantidad_datos_unidad' => 'MB',
            'precio' => '35.40',
            'renovacion' => '1',
            'periodo' => '12 Meses',
            'detalle' => 'Servicio de datos móviles',
        ];

        $this->post(route('modules.ventas.planes-servicios.store'), $payload)
            ->assertRedirect(route('modules.ventas.planes-servicios.index'));

        $plan = DB::table('almacen')->first();
        $this->assertNotNull($plan);
        $this->assertSame(16, (int) $plan->operador_idoperador);
        $this->assertSame('30MB', $plan->cantidad_datos);

        $this->get(route('modules.ventas.planes-servicios.edit', $plan->idalmacen))
            ->assertOk()
            ->assertSee('value="30"', false)
            ->assertSee('value="MB"', false)
            ->assertSee('MULTIOPERADOR');

        $payload['operador_idoperador'] = 4;
        $payload['cantidad_datos_cantidad'] = '12.5';
        $payload['cantidad_datos_unidad'] = 'GB';
        $this->put(route('modules.ventas.planes-servicios.update', $plan->idalmacen), $payload)
            ->assertRedirect(route('modules.ventas.planes-servicios.index'));

        $this->assertDatabaseHas('almacen', [
            'idalmacen' => $plan->idalmacen,
            'operador_idoperador' => 4,
            'cantidad_datos' => '12.5GB',
        ]);

    }

    public function test_plan_requires_operator_data_amount_and_unit(): void
    {
        $this->from(route('modules.ventas.planes-servicios.create'))
            ->post(route('modules.ventas.planes-servicios.store'), [
                'empresaPropietaria_RUC' => 20123456789,
                'tipoElemento_idtipoElemento' => 1,
                'precio' => '35.40',
                'renovacion' => '1',
                'detalle' => 'Servicio de datos móviles',
            ])
            ->assertSessionHasErrors([
                'operador_idoperador',
                'cantidad_datos_cantidad',
                'cantidad_datos_unidad',
            ]);

        $this->assertDatabaseCount('almacen', 0);
    }

    public function test_index_filters_by_operator_and_data_amount(): void
    {
        DB::connection()->getPdo()->sqliteCreateFunction(
            'CONCAT_WS',
            static function ($separator, $first, $second, $third): string {
                return implode((string) $separator, array_filter(
                    [$first, $second, $third],
                    static fn ($value): bool => $value !== null
                ));
            },
            4
        );

        DB::table('almacen')->insert([
            [
                'idalmacen' => 1,
                'tipoElemento_idtipoElemento' => 1,
                'operador_idoperador' => 4,
                'cantidad_datos' => '30GB',
                'detalle' => 'Plan Claro 30GB',
            ],
            [
                'idalmacen' => 2,
                'tipoElemento_idtipoElemento' => 1,
                'operador_idoperador' => 16,
                'cantidad_datos' => '500MB',
                'detalle' => 'Plan multi 500MB',
            ],
        ]);

        $this->get(route('modules.ventas.planes-servicios.index', [
            'operador_search' => 'Claro',
            'datos_search' => '30GB',
        ]))
            ->assertOk()
            ->assertSee('Plan Claro 30GB')
            ->assertDontSee('Plan multi 500MB')
            ->assertSee('name="operador_search"', false)
            ->assertSee('name="datos_search"', false);
    }

    public function test_service_hides_plan_fields_and_saves_them_as_null(): void
    {
        $this->get(route('modules.ventas.planes-servicios.create'))
            ->assertOk()
            ->assertSee('data-plan-only-field', false)
            ->assertSee('plan(?:\\s*[-–—]|\\b)', false);

        $servicePayload = [
            'empresaPropietaria_RUC' => 20123456789,
            'tipoElemento_idtipoElemento' => 2,
            'precio' => '35.40',
            'renovacion' => '1',
            'detalle' => 'Retiro de GPS',
        ];

        $this->post(route('modules.ventas.planes-servicios.store'), $servicePayload)
            ->assertRedirect(route('modules.ventas.planes-servicios.index'));

        $service = DB::table('almacen')->first();
        $this->assertNotNull($service);
        $this->assertNull($service->operador_idoperador);
        $this->assertNull($service->cantidad_datos);

        $planPayload = [
            'empresaPropietaria_RUC' => 20123456789,
            'tipoElemento_idtipoElemento' => 1,
            'operador_idoperador' => 16,
            'cantidad_datos_cantidad' => '30',
            'cantidad_datos_unidad' => 'GB',
            'precio' => '35.40',
            'renovacion' => '1',
            'detalle' => 'Plan de datos',
        ];
        $this->post(route('modules.ventas.planes-servicios.store'), $planPayload)
            ->assertRedirect(route('modules.ventas.planes-servicios.index'));

        $plan = DB::table('almacen')->where('tipoElemento_idtipoElemento', 1)->first();
        $this->assertNotNull($plan);

        $this->put(route('modules.ventas.planes-servicios.update', $plan->idalmacen), $servicePayload)
            ->assertRedirect(route('modules.ventas.planes-servicios.index'));

        $this->assertDatabaseHas('almacen', [
            'idalmacen' => $plan->idalmacen,
            'tipoElemento_idtipoElemento' => 2,
            'operador_idoperador' => null,
            'cantidad_datos' => null,
        ]);
    }
}
