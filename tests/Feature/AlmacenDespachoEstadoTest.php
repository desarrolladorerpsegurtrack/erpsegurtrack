<?php

namespace Tests\Feature;

use App\Http\Controllers\AlmacenDespachoController;
use App\Services\TicketsService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AlmacenDespachoEstadoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        Schema::create('ticket', function (Blueprint $table): void {
            $table->increments('idticket');
            $table->string('pedidoReferencia')->nullable();
            $table->unsignedInteger('tipoOperacion_idtipoOperacion')->nullable();
            $table->string('estado');
        });
        Schema::create('historialflujo', function (Blueprint $table): void {
            $table->increments('idhistorialflujo');
            $table->unsignedInteger('ticket_idticket');
            $table->unsignedInteger('vista_idvista');
            $table->string('detalle')->nullable();
            $table->string('resultado')->nullable();
            $table->string('usuario_usuario')->nullable();
            $table->dateTime('fechaejecucion')->nullable();
        });
        Schema::create('cotizacion', function (Blueprint $table): void {
            $table->string('nroCotizacion')->primary();
            $table->string('batch_id')->nullable();
            $table->string('cliente_idcliente')->nullable();
        });
        Schema::create('cliente', function (Blueprint $table): void {
            $table->string('idcliente')->primary();
            $table->string('razonSocial')->nullable();
            $table->string('nombreComercial')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('cliente');
        Schema::dropIfExists('cotizacion');
        Schema::dropIfExists('historialflujo');
        Schema::dropIfExists('ticket');

        parent::tearDown();
    }

    public function test_dispatch_status_depends_on_vista_two_completion_and_filter(): void
    {
        $inProgressTicketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'ORD-1',
            'estado' => 'Resuelto',
        ]);
        $dispatchedTicketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'ORD-2',
            'estado' => 'Pendiente',
        ]);
        $completedTicketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'ORD-3',
            'estado' => 'En proceso',
        ]);
        $partialTicketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'ORD-4',
            'estado' => 'En proceso',
        ]);
        $cancelledTicketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'ORD-5',
            'estado' => 'Anulado',
        ]);

        DB::table('historialflujo')->insert([
            [
                'ticket_idticket' => $inProgressTicketId,
                'vista_idvista' => 1,
                'detalle' => null,
                'resultado' => 'completado',
            ],
            [
                'ticket_idticket' => $dispatchedTicketId,
                'vista_idvista' => 1,
                'detalle' => null,
                'resultado' => 'finalizado',
            ],
            [
                'ticket_idticket' => $dispatchedTicketId,
                'vista_idvista' => 2,
                'detalle' => null,
                'resultado' => 'completado',
            ],
            [
                'ticket_idticket' => $completedTicketId,
                'vista_idvista' => 1,
                'detalle' => null,
                'resultado' => 'completado',
            ],
            [
                'ticket_idticket' => $completedTicketId,
                'vista_idvista' => 2,
                'detalle' => null,
                'resultado' => 'finalizado',
            ],
            [
                'ticket_idticket' => $completedTicketId,
                'vista_idvista' => 3,
                'detalle' => null,
                'resultado' => 'completado',
            ],
            [
                'ticket_idticket' => $partialTicketId,
                'vista_idvista' => 1,
                'detalle' => 'Avance parcial: 1 de 2 filas completadas',
                'resultado' => 'pendiente',
            ],
            [
                'ticket_idticket' => $partialTicketId,
                'vista_idvista' => 2,
                'detalle' => 'Avance parcial: 1 de 2 filas completadas',
                'resultado' => 'pendiente',
            ],
            [
                'ticket_idticket' => $cancelledTicketId,
                'vista_idvista' => 1,
                'detalle' => null,
                'resultado' => 'completado',
            ],
            [
                'ticket_idticket' => $cancelledTicketId,
                'vista_idvista' => 2,
                'detalle' => null,
                'resultado' => 'completado',
            ],
        ]);

        $allItems = $this->dispatchItems();
        $this->assertSame(
            [
                $inProgressTicketId => 'En proceso',
                $dispatchedTicketId => 'Despachado',
                $completedTicketId => 'Despachado',
                $partialTicketId => 'Parcial',
            ],
            $allItems->mapWithKeys(fn ($item) => [(int) $item->idticket => strip_tags($item->estado_badge)])->sortKeys()->all(),
        );
        $itemsById = $allItems->keyBy('idticket');
        foreach ([$inProgressTicketId, $partialTicketId] as $ticketId) {
            $this->assertStringContainsString('Atender', $itemsById[$ticketId]->action_link);
            $this->assertStringContainsString(
                route('modules.tickets.show.vista', [
                    'ticketId' => $ticketId,
                    'vistaId' => 2,
                    'return_to' => 'dispatch',
                ]),
                $itemsById[$ticketId]->action_link,
            );
        }
        foreach ([$dispatchedTicketId, $completedTicketId] as $ticketId) {
            $this->assertStringContainsString('Ver', $itemsById[$ticketId]->action_link);
            $this->assertStringNotContainsString('Atender', $itemsById[$ticketId]->action_link);
            $this->assertStringContainsString(
                route('modules.tickets.show.vista', [
                    'ticketId' => $ticketId,
                    'vistaId' => 2,
                    'return_to' => 'dispatch',
                ]),
                $itemsById[$ticketId]->action_link,
            );
        }
        $this->assertStringNotContainsString('data-dispatch-detail', $itemsById[$completedTicketId]->action_link);

        $dispatchedItems = $this->dispatchItems(['estado' => 'Despachado']);
        $this->assertSame(
            [$dispatchedTicketId, $completedTicketId],
            $dispatchedItems->pluck('idticket')->map(fn ($id) => (int) $id)->sort()->values()->all(),
        );

        $inProgressItems = $this->dispatchItems(['estado' => 'En proceso']);
        $this->assertSame(
            [$inProgressTicketId],
            $inProgressItems->pluck('idticket')->map(fn ($id) => (int) $id)->sort()->values()->all(),
        );

        $partialItems = $this->dispatchItems(['estado' => 'Parcial']);
        $this->assertSame(
            [$partialTicketId],
            $partialItems->pluck('idticket')->map(fn ($id) => (int) $id)->sort()->values()->all(),
        );
    }

    public function test_dispatch_attend_action_requires_create_permission_but_completed_rows_remain_viewable(): void
    {
        $pendingTicketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'ORD-1',
            'estado' => 'En proceso',
        ]);
        $completedTicketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'ORD-2',
            'estado' => 'En proceso',
        ]);

        DB::table('historialflujo')->insert([
            [
                'ticket_idticket' => $pendingTicketId,
                'vista_idvista' => 1,
                'detalle' => null,
                'resultado' => 'completado',
                'usuario_usuario' => null,
                'fechaejecucion' => null,
            ],
            [
                'ticket_idticket' => $pendingTicketId,
                'vista_idvista' => 2,
                'detalle' => null,
                'resultado' => 'pendiente',
                'usuario_usuario' => 'usuario',
                'fechaejecucion' => null,
            ],
            [
                'ticket_idticket' => $completedTicketId,
                'vista_idvista' => 1,
                'detalle' => null,
                'resultado' => 'completado',
                'usuario_usuario' => null,
                'fechaejecucion' => null,
            ],
            [
                'ticket_idticket' => $completedTicketId,
                'vista_idvista' => 2,
                'detalle' => null,
                'resultado' => 'completado',
                'usuario_usuario' => 'usuario',
                'fechaejecucion' => null,
            ],
        ]);

        $authData = [
            'usuario' => 'usuario',
            'roles' => [],
            'permissions' => ['almacen.despacho' => ['ver']],
        ];
        $itemsWithoutCreate = $this->dispatchItems([], $authData)->keyBy('idticket');

        $this->assertSame('', $itemsWithoutCreate[$pendingTicketId]->action_link);
        $this->assertStringContainsString('Ver', $itemsWithoutCreate[$completedTicketId]->action_link);

        $authData['permissions']['almacen.despacho'][] = 'crear';
        $itemsWithCreate = $this->dispatchItems([], $authData)->keyBy('idticket');

        $this->assertStringContainsString('Atender', $itemsWithCreate[$pendingTicketId]->action_link);
        $this->assertStringContainsString('Ver', $itemsWithCreate[$completedTicketId]->action_link);
    }

    public function test_dispatch_items_are_ordered_by_arrival_date_and_ticket_id(): void
    {
        $olderTicketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'ORD-OLDER',
            'estado' => 'En proceso',
        ]);
        $newerTicketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'ORD-NEWER',
            'estado' => 'En proceso',
        ]);
        $newestTicketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'ORD-NEWEST',
            'estado' => 'En proceso',
        ]);

        DB::table('historialflujo')->insert([
            [
                'ticket_idticket' => $olderTicketId,
                'vista_idvista' => 1,
                'resultado' => 'completado',
                'fechaejecucion' => '2026-12-17 10:00:00',
            ],
            [
                'ticket_idticket' => $olderTicketId,
                'vista_idvista' => 2,
                'resultado' => 'pendiente',
                'fechaejecucion' => '2026-12-18 10:00:00',
            ],
            [
                'ticket_idticket' => $newerTicketId,
                'vista_idvista' => 1,
                'resultado' => 'completado',
                'fechaejecucion' => '2026-12-18 09:00:00',
            ],
            [
                'ticket_idticket' => $newestTicketId,
                'vista_idvista' => 1,
                'resultado' => 'completado',
                'fechaejecucion' => '2026-12-18 09:00:00',
            ],
        ]);

        $items = $this->dispatchItems();

        $this->assertSame(
            [$newestTicketId, $newerTicketId, $olderTicketId],
            $items->pluck('idticket')->map(fn ($id) => (int) $id)->all(),
        );
    }

    public function test_accessory_installation_uses_view_nine_as_dispatch_stage(): void
    {
        $ticketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'NIA-DISPATCH',
            'tipoOperacion_idtipoOperacion' => TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID,
            'estado' => 'En proceso',
        ]);
        DB::table('historialflujo')->insert([
            [
                'ticket_idticket' => $ticketId,
                'vista_idvista' => 8,
                'resultado' => 'completado',
                'usuario_usuario' => null,
            ],
            [
                'ticket_idticket' => $ticketId,
                'vista_idvista' => 9,
                'resultado' => 'pendiente',
                'usuario_usuario' => 'usuario',
            ],
            [
                'ticket_idticket' => $ticketId,
                'vista_idvista' => 10,
                'resultado' => 'pendiente',
                'usuario_usuario' => null,
            ],
        ]);

        $item = $this->dispatchItems()->firstWhere('idticket', $ticketId);
        $this->assertNotNull($item);
        $this->assertStringContainsString(
            route('modules.tickets.show.vista', [
                'ticketId' => $ticketId,
                'vistaId' => 9,
                'return_to' => 'dispatch',
            ]),
            $item->action_link
        );
        $this->assertStringContainsString('Atender', $item->action_link);
    }

    private function dispatchItems(
        array $query = [],
        array $authData = ['usuario' => 'admin', 'roles' => ['admin']],
    ): Collection
    {
        $request = Request::create('/modulos/almacen/despacho', 'GET', $query);
        $session = app('session')->driver();
        $session->put('erp_auth', $authData);
        $request->setLaravelSession($session);

        $view = (new AlmacenDespachoController($this->createMock(TicketsService::class)))->index($request);

        return $view->getData()['items']->getCollection();
    }
}
