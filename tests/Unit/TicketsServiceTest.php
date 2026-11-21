<?php

namespace Tests\Unit;

use App\Services\TicketsService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TicketsServiceTest extends TestCase
{
    public function test_resolve_cliente_data_uses_razon_social_and_idcliente_when_available(): void
    {
        $service = new TicketsService();

        $result = $service->resolveClienteData((object) [
            'cliente_idcliente' => 'C001',
            'razonSocial' => 'Empresa ABC',
            'nombreComercial' => 'ABC S.A.',
        ]);

        $this->assertSame('Empresa ABC', $result['nombre_cliente']);
        $this->assertSame('C001', $result['doc_cliente']);
    }

    public function test_resolve_cliente_data_falls_back_to_commercial_name_when_razon_social_is_empty(): void
    {
        $service = new TicketsService();

        $result = $service->resolveClienteData((object) [
            'cliente_idcliente' => 'C002',
            'razonSocial' => '',
            'nombreComercial' => 'Negocio XYZ',
        ]);

        $this->assertSame('Negocio XYZ', $result['nombre_cliente']);
        $this->assertSame('C002', $result['doc_cliente']);
    }

    public function test_build_credential_services_returns_one_row_per_distinct_assigned_plan(): void
    {
        $service = new TicketsService();
        $method = new \ReflectionMethod($service, 'buildCredentialServices');
        $result = $method->invoke($service, [
            (object) ['iddetalleCotizacion' => 10, 'tipo_nombre' => 'Plan', 'producto' => 'Rastreo GPS', 'periodo' => null, 'plataforma' => 'Segurtrack'],
            (object) ['iddetalleCotizacion' => 11, 'tipo_nombre' => 'Plan', 'producto' => 'Copiloto', 'periodo' => null, 'plataforma' => 'Copiloto'],
            (object) ['iddetalleCotizacion' => 12, 'tipo_nombre' => 'Servicio', 'producto' => 'Instalación', 'periodo' => null, 'plataforma' => 'General'],
        ], [
            '100' => [0 => ['10_1', '10_2', '12_1']],
            '101' => [0 => ['10_3', '11_1']],
        ]);

        $this->assertSame([
            ['detailId' => '10', 'label' => 'Rastreo GPS', 'platform' => 'Segurtrack'],
            ['detailId' => '11', 'label' => 'Copiloto', 'platform' => 'Copiloto'],
        ], $result);
    }

    public function test_persist_temp_session_stamps_credentials_at_view_save_time(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->text('temp_data')->nullable();
        });
        DB::table('ticket')->insert(['idticket' => 1, 'temp_data' => '{}']);
        Carbon::setTestNow('2026-11-10 14:30:00');

        try {
            $request = Request::create('/', 'POST', [
                'credenciales' => [
                    '10' => ['usuario' => 'cliente.gps', 'clave' => 'clave-segura-1'],
                ],
            ]);
            $result = (new TicketsService())->persistTempSession($request, 5, 'ticket_temp_1', 1, 'operador');

            $this->assertSame('2026-11-10 14:30:00', $result['credenciales']['10']['fechaCreacion']);
            $this->assertSame('2026-11-10 14:30:00', json_decode(DB::table('ticket')->where('idticket', 1)->value('temp_data'), true)['credenciales']['10']['fechaCreacion']);
        } finally {
            Carbon::setTestNow();
            Schema::dropIfExists('ticket');
        }
    }
}
