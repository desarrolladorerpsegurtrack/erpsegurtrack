<?php

namespace Tests\Feature;

use App\Http\Controllers\OperacionesController;
use App\Http\Middleware\EnsureErpAuthenticated;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
        });
        Schema::create('operacion', function (Blueprint $table): void {
            $table->increments('idoperacion');
            $table->unsignedInteger('ticket_idticket');
            $table->string('pedidoReferencia', 15)->nullable();
            $table->string('coordinador', 20)->nullable();
            $table->dateTime('fechaHoraInicio')->nullable();
            $table->dateTime('fechaHoraFin')->nullable();
            $table->string('estado', 1)->nullable();
            $table->string('detalle', 200)->nullable();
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
                'permissions' => [
                    'programaciones.operaciones' => ['ver', 'crear', 'editar', 'eliminar'],
                ],
            ],
        ]);
    }

    public function test_operations_support_create_update_and_delete(): void
    {
        $index = route('modules.programaciones.operaciones.index');

        $this->post(route('modules.programaciones.operaciones.store'), [
            'ticket_idticket' => 1,
            'pedidoReferencia' => 'ORD-1',
            'coordinador' => 'Ana',
            'fechaHoraInicio' => '2026-11-18T10:00',
            'fechaHoraFin' => '2026-11-18T11:00',
            'estado' => 'A',
            'detalle' => 'Instalación inicial',
        ])->assertRedirect($index);

        $operation = DB::table('operacion')->first();
        $this->assertNotNull($operation);
        $this->assertSame('2026-11-18 10:00:00', $operation->fechaHoraInicio);

        $editView = app(OperacionesController::class)->edit((int) $operation->idoperacion);
        $this->assertSame('2026-11-18T10:00', $editView->getData()['record']->fechaHoraInicio);

        $this->put(route('modules.programaciones.operaciones.update', $operation->idoperacion), [
            'ticket_idticket' => 1,
            'pedidoReferencia' => 'ORD-2',
            'coordinador' => 'Luis',
            'fechaHoraInicio' => '2026-11-18T10:00',
            'fechaHoraFin' => '2026-11-18T12:00',
            'estado' => 'F',
            'detalle' => 'Actualización',
        ])->assertRedirect($index);

        $this->assertDatabaseHas('operacion', [
            'idoperacion' => $operation->idoperacion,
            'pedidoReferencia' => 'ORD-2',
            'estado' => 'F',
        ]);

        $this->delete(route('modules.programaciones.operaciones.destroy', $operation->idoperacion))
            ->assertRedirect($index);

        $this->assertDatabaseMissing('operacion', ['idoperacion' => $operation->idoperacion]);
    }

    public function test_operations_validate_ticket_and_date_range(): void
    {
        $this->from(route('modules.programaciones.operaciones.create'))
            ->post(route('modules.programaciones.operaciones.store'), [
                'ticket_idticket' => 999,
                'pedidoReferencia' => 'ORD-1',
                'coordinador' => 'Ana',
                'fechaHoraInicio' => '2026-11-18T11:00',
                'fechaHoraFin' => '2026-11-18T10:00',
                'estado' => 'A',
                'detalle' => 'Detalle',
            ])
            ->assertSessionHasErrors(['ticket_idticket', 'fechaHoraFin']);

        $this->assertDatabaseCount('operacion', 0);
    }

    public function test_operations_list_shows_ticket_reference_and_filtered_total(): void
    {
        DB::table('operacion')->insert([
            'ticket_idticket' => 1,
            'pedidoReferencia' => 'ORD-1',
            'coordinador' => 'Ana',
        ]);

        $view = app(OperacionesController::class)->index(Request::create(
            '/modulos/programaciones/operaciones?q=ORD-1',
            'GET'
        ));

        $this->assertSame(1, $view->getData()['items']->total());
        $this->assertSame('PED-1', $view->getData()['items']->first()->ticketReferencia);
        $this->assertSame(1, $view->getData()['stats'][0]['value']);
    }

    public function test_operations_and_empty_calendar_pages_render(): void
    {
        $this->get(route('modules.programaciones.operaciones.index'))
            ->assertOk()
            ->assertSee('Programaciones: Operaciones');

        $this->withSession([
            'erp_auth' => [
                'usuario' => 'operador.programaciones',
                'roles' => ['operador'],
                'modules' => ['programaciones.calendario'],
                'permissions' => ['programaciones.calendario' => ['ver']],
            ],
        ])->get(route('modules.programaciones.calendario.index'))
            ->assertOk()
            ->assertSee('Programaciones: Calendario')
            ->assertSee('data-programaciones-calendar')
            ->assertSee('Sin programaciones');
    }

    public function test_operation_lock_routes_can_publish_inherited_lock_events(): void
    {
        config(['locks.enabled' => true]);
        Http::fake();

        $id = DB::table('operacion')->insertGetId(['ticket_idticket' => 1]);

        $this->post(route('modules.programaciones.operaciones.lock', $id))
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->post(route('modules.programaciones.operaciones.unlock', $id))
            ->assertOk()
            ->assertJsonPath('success', true);
    }
}
