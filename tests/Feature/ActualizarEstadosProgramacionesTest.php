<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ActualizarEstadosProgramacionesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-04 10:00:00');
        Schema::create('detalleOperacion', function (Blueprint $table): void {
            $table->increments('iddetalleOperacion');
            $table->dateTime('fechaHoraInicioProgramada')->nullable();
            $table->string('estado', 1)->nullable();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_scheduler_promotes_only_scheduled_details_whose_start_date_has_arrived(): void
    {
        DB::table('detalleOperacion')->insert([
            ['iddetalleOperacion' => 1, 'fechaHoraInicioProgramada' => '2026-12-03 09:00:00', 'estado' => '0'],
            ['iddetalleOperacion' => 2, 'fechaHoraInicioProgramada' => '2026-12-04 23:59:00', 'estado' => '0'],
            ['iddetalleOperacion' => 3, 'fechaHoraInicioProgramada' => '2026-12-05 08:00:00', 'estado' => '0'],
            ['iddetalleOperacion' => 4, 'fechaHoraInicioProgramada' => '2026-12-03 09:00:00', 'estado' => '1'],
            ['iddetalleOperacion' => 5, 'fechaHoraInicioProgramada' => '2026-12-03 09:00:00', 'estado' => '2'],
            ['iddetalleOperacion' => 6, 'fechaHoraInicioProgramada' => null, 'estado' => '0'],
        ]);

        $this->artisan('programaciones:actualizar-estados')
            ->expectsOutput('Programaciones actualizadas a En proceso: 2.')
            ->assertExitCode(0);

        $this->assertSame(
            ['1', '1', '0', '1', '2', '0'],
            DB::table('detalleOperacion')->orderBy('iddetalleOperacion')->pluck('estado')->all()
        );
    }

}
