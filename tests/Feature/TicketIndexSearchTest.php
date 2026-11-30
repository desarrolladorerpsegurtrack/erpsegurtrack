<?php

namespace Tests\Feature;

use App\Http\Controllers\TicketsController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TicketIndexSearchTest extends TestCase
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

        Schema::create('cotizacion', function (Blueprint $table): void {
            $table->string('nroCotizacion')->primary();
            $table->string('batch_id')->nullable();
            $table->string('estado');
        });
        Schema::create('tipooperacion', function (Blueprint $table): void {
            $table->increments('idtipoOperacion');
            $table->string('nomenclatura')->nullable();
            $table->string('detalle')->nullable();
        });
        Schema::create('ticket', function (Blueprint $table): void {
            $table->increments('idticket');
            $table->string('pedidoReferencia')->nullable();
            $table->string('usuarioEmisor')->nullable();
            $table->string('usuarioReceptor')->nullable();
            $table->unsignedInteger('tipoOperacion_idtipoOperacion');
            $table->dateTime('fechaHoraRegistro')->nullable();
            $table->dateTime('fechaHoraCierre')->nullable();
            $table->text('detalle')->nullable();
            $table->string('estado');
        });
        Schema::create('historialflujo', function (Blueprint $table): void {
            $table->increments('idhistorialflujo');
            $table->unsignedInteger('ticket_idticket');
            $table->unsignedInteger('vista_idvista');
            $table->string('resultado')->nullable();
            $table->string('usuario_usuario')->nullable();
            $table->unsignedInteger('flujoregla_idflujoregla')->nullable();
            $table->dateTime('fechaejecucion')->nullable();
        });
        Schema::create('vista', function (Blueprint $table): void {
            $table->increments('idvista');
            $table->string('nombre');
            $table->string('detalle')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('vista');
        Schema::dropIfExists('historialflujo');
        Schema::dropIfExists('ticket');
        Schema::dropIfExists('tipooperacion');
        Schema::dropIfExists('cotizacion');

        parent::tearDown();
    }

    public function test_search_matches_ticket_detail_and_current_stage(): void
    {
        $operationId = DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NP',
            'detalle' => 'Nuevo Pedido',
        ]);
        $ticketId = DB::table('ticket')->insertGetId([
            'pedidoReferencia' => 'GRUPO-1',
            'tipoOperacion_idtipoOperacion' => $operationId,
            'detalle' => 'Revisión del módem',
            'estado' => 'En proceso',
        ]);
        $vistaId = DB::table('vista')->insertGetId([
            'nombre' => 'Despacho de mercadería',
            'detalle' => 'Preparación del envío',
        ]);
        DB::table('historialflujo')->insert([
            'ticket_idticket' => $ticketId,
            'vista_idvista' => $vistaId,
            'resultado' => 'completado',
        ]);

        $controller = app(TicketsController::class);
        $buildQuery = new \ReflectionMethod(TicketsController::class, 'buildTicketIndexQuery');
        $applyFilters = new \ReflectionMethod(TicketsController::class, 'applyTicketIndexFilters');
        $baseQuery = $buildQuery->invoke($controller, [
            'isAdmin' => true,
            'canSeeFlow' => true,
            'canAttendTickets' => true,
            'allowedVistaIds' => [],
        ]);

        foreach (['Despacho', 'módem'] as $term) {
            $query = clone $baseQuery;
            $query = $applyFilters->invoke($controller, Request::create('/', 'GET', ['q' => $term]), $query);

            $this->assertSame([$ticketId], $query->pluck('t.idticket')->all());
        }
    }
}
