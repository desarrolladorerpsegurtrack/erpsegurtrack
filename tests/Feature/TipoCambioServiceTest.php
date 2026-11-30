<?php

namespace Tests\Feature;

use App\Services\TipoCambioService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TipoCambioServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists('tipodecambio');
        Schema::create('tipodecambio', function (Blueprint $table): void {
            $table->increments('idtipodecambio');
            $table->decimal('valor', 5, 2)->nullable();
            $table->dateTime('fecha_actualizacion')->nullable();
            $table->date('fecha')->nullable();
            $table->string('estado', 1)->nullable();
            $table->string('tiporegistro', 1)->nullable();
            $table->string('usuario', 100)->nullable();
        });

        config(['services.segurtrack_tipo_cambio.token' => 'test-token']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Schema::dropIfExists('tipodecambio');

        parent::tearDown();
    }

    public function test_manual_create_and_edit_keep_one_record_per_day_and_preserve_past_state(): void
    {
        Carbon::setTestNow('2026-11-26 10:00:00');
        $service = app(TipoCambioService::class);

        $todayRecord = $service->createManual('2026-11-26', '3.48', 'ana');
        $this->assertSame('1', (string) $todayRecord->estado);
        $this->assertSame('M', $todayRecord->tiporegistro);
        $this->assertSame('ana', $todayRecord->usuario);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $service->createManual('2026-11-26', '3.50', 'ana');
    }

    public function test_editing_a_past_record_does_not_change_the_active_record(): void
    {
        Carbon::setTestNow('2026-11-26 10:00:00');
        $service = app(TipoCambioService::class);
        $pastRecord = $service->createManual('2026-11-25', '3.45', 'ana');
        $todayRecord = $service->createManual('2026-11-26', '3.48', 'ana');

        Carbon::setTestNow('2026-11-26 15:00:00');
        $updated = $service->updateManual((int) $pastRecord->idtipodecambio, '3.46', 'luis');

        $this->assertSame('0', (string) $updated->estado);
        $this->assertSame('M', $updated->tiporegistro);
        $this->assertSame('luis', $updated->usuario);
        $this->assertSame('1', (string) DB::table('tipodecambio')
            ->where('idtipodecambio', $todayRecord->idtipodecambio)
            ->value('estado'));
    }

    public function test_history_can_be_filtered_by_range_and_searching_a_formatted_date(): void
    {
        Carbon::setTestNow('2026-11-26 10:00:00');
        $service = app(TipoCambioService::class);
        $service->createManual('2026-11-25', '3.45', 'ana');
        $service->createManual('2026-11-26', '3.48', 'luis');

        $this->assertCount(1, $service->list('2026-11-26', '2026-11-26'));
        $this->assertCount(1, $service->list(null, null, '26/11/2026'));
        $this->assertCount(1, $service->list(null, null, 'luis'));
    }

    public function test_active_rate_lookup_returns_only_today_active_rate(): void
    {
        Carbon::setTestNow('2026-11-30 10:00:00');
        DB::table('tipodecambio')->insert([
            [
                'valor' => '3.46',
                'fecha_actualizacion' => '2026-11-29 12:00:00',
                'fecha' => '2026-11-29',
                'estado' => '1',
                'tiporegistro' => 'A',
                'usuario' => 'sistema',
            ],
            [
                'valor' => '3.47',
                'fecha_actualizacion' => '2026-11-30 09:00:00',
                'fecha' => '2026-11-30',
                'estado' => '0',
                'tiporegistro' => 'A',
                'usuario' => 'sistema',
            ],
        ]);
        $service = app(TipoCambioService::class);

        $this->assertNull($service->activeRateForToday());

        DB::table('tipodecambio')
            ->whereDate('fecha', '2026-11-30')
            ->update(['estado' => '1']);

        $this->assertSame('3.47', $service->activeRateForToday());
    }

    public function test_automatic_poll_updates_daily_row_skips_manual_edits_and_activates_new_day(): void
    {
        $service = app(TipoCambioService::class);
        Carbon::setTestNow('2026-11-26 08:00:00');
        $this->fakeApiQuotes([
            ['fecha' => '2026-11-26 08:00:00', 'tipoCambio' => 3.48],
            ['fecha' => '2026-11-26 14:00:00', 'tipoCambio' => 3.50],
            ['fecha' => '2026-11-27 02:00:00', 'tipoCambio' => 3.57],
        ]);
        $this->assertSame('created', $service->updateFromApi());

        $row = DB::table('tipodecambio')->whereDate('fecha', '2026-11-26')->first();
        $this->assertSame('A', $row->tiporegistro);
        $this->assertSame('sistema', $row->usuario);
        $this->assertSame('1', (string) $row->estado);

        Carbon::setTestNow('2026-11-26 14:00:00');
        $this->assertSame('updated', $service->updateFromApi());
        $this->assertSame(1, DB::table('tipodecambio')->whereDate('fecha', '2026-11-26')->count());
        $this->assertEquals(3.50, (float) DB::table('tipodecambio')
            ->whereDate('fecha', '2026-11-26')
            ->value('valor'));

        $row = DB::table('tipodecambio')->whereDate('fecha', '2026-11-26')->first();
        $service->updateManual((int) $row->idtipodecambio, '3.52', 'ana');
        Carbon::setTestNow('2026-11-26 20:00:00');
        $this->assertSame('manual', $service->updateFromApi());
        $this->assertCount(2, Http::recorded());
        $this->assertSame('3.52', (string) DB::table('tipodecambio')
            ->where('idtipodecambio', $row->idtipodecambio)
            ->value('valor'));

        Carbon::setTestNow('2026-11-27 02:00:00');
        $this->assertSame('created', $service->updateFromApi());
        $this->assertCount(3, Http::recorded());
        $this->assertSame('0', (string) DB::table('tipodecambio')
            ->whereDate('fecha', '2026-11-26')
            ->value('estado'));
        $this->assertSame('1', (string) DB::table('tipodecambio')
            ->whereDate('fecha', '2026-11-27')
            ->value('estado'));
    }

    public function test_sync_today_inserts_one_automatic_record_and_skips_api_when_it_already_exists(): void
    {
        Carbon::setTestNow('2026-11-30 09:30:00');
        $service = app(TipoCambioService::class);
        Http::fake([
            '*' => Http::response([
                'fecha' => '2026-11-30 09:30:15',
                'tipoCambio' => 3.46,
            ]),
        ]);

        $this->assertSame('created', $service->syncTodayFromApi());
        $this->assertSame('exists', $service->syncTodayFromApi());

        $records = DB::table('tipodecambio')->whereDate('fecha', '2026-11-30')->get();
        $this->assertCount(1, $records);
        $this->assertSame('3.46', (string) $records->first()->valor);
        $this->assertSame('A', $records->first()->tiporegistro);
        $this->assertSame('sistema', $records->first()->usuario);
        $this->assertSame('1', (string) $records->first()->estado);
        $this->assertCount(1, Http::recorded());
    }

    public function test_sync_today_rejects_api_quote_for_another_date_without_changing_records(): void
    {
        Carbon::setTestNow('2026-11-30 09:30:00');
        $service = app(TipoCambioService::class);
        DB::table('tipodecambio')->insert([
            'valor' => '3.45',
            'fecha_actualizacion' => '2026-11-29 12:00:00',
            'fecha' => '2026-11-29',
            'estado' => '1',
            'tiporegistro' => 'A',
            'usuario' => 'sistema',
        ]);
        Http::fake([
            '*' => Http::response([
                'fecha' => '2026-11-29 12:00:00',
                'tipoCambio' => 3.46,
            ]),
        ]);

        try {
            $service->syncTodayFromApi();
            $this->fail('Se esperaba rechazar una cotización con fecha distinta de hoy.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('no corresponde a hoy', $exception->getMessage());
        }

        $this->assertSame(1, DB::table('tipodecambio')->count());
        $this->assertSame('1', (string) DB::table('tipodecambio')->whereDate('fecha', '2026-11-29')->value('estado'));
    }

    private function fakeApiQuotes(array $quotes): void
    {
        $index = 0;
        Http::fake(function () use ($quotes, &$index) {
            $quote = $quotes[$index++];
            return Http::response($quote);
        });
    }
}
