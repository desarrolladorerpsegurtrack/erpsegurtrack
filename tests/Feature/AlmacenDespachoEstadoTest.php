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

    private function dispatchItems(array $query = []): Collection
    {
        $request = Request::create('/modulos/almacen/despacho', 'GET', $query);
        $session = app('session')->driver();
        $session->put('erp_auth', ['usuario' => 'admin', 'roles' => ['admin']]);
        $request->setLaravelSession($session);

        $view = (new AlmacenDespachoController($this->createMock(TicketsService::class)))->index($request);

        return $view->getData()['items']->getCollection();
    }
}
