<?php

namespace Tests\Feature;

use App\Http\Controllers\CotizacionController;
use App\Services\CotizacionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CotizacionGestionStatusLinkTest extends TestCase
{
    private int $quotationOperationId;

    private int $vista1RuleId;

    private int $otherOperationId;

    private int $otherVista1RuleId;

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
            $table->string('cliente_idcliente');
            $table->unsignedInteger('tipoOperacion_idtipoOperacion')->nullable();
            $table->unsignedInteger('tipoDocumento_idtipoDocumento')->nullable();
            $table->string('tipoDocumentoIDCliente')->nullable();
            $table->string('direccion')->nullable();
            $table->string('telefono')->nullable();
            $table->string('correo')->nullable();
            $table->unsignedInteger('moneda_idmoneda');
            $table->unsignedInteger('vigenciaOferta_idvigenciaOferta');
            $table->unsignedInteger('formaPago_idformaPago');
            $table->string('personal_dniPersonal')->nullable();
            $table->decimal('subtotal', 10, 2)->default(0);
            $table->decimal('descuento', 10, 2)->default(0);
            $table->decimal('igv', 10, 2)->default(0);
            $table->decimal('total', 10, 2)->default(0);
            $table->string('comentario')->nullable();
            $table->dateTime('fechaHoraEmision')->nullable();
            $table->string('estado');
        });
        Schema::create('detallecotizacion', function (Blueprint $table): void {
            $table->string('cotizacion_nroCotizacion');
        });
        Schema::create('cliente', function (Blueprint $table): void {
            $table->string('idcliente')->primary();
            $table->string('razonSocial')->nullable();
            $table->string('nombreComercial')->nullable();
        });
        Schema::create('moneda', function (Blueprint $table): void {
            $table->increments('idmoneda');
            $table->string('detalle');
        });
        Schema::create('vigenciaoferta', function (Blueprint $table): void {
            $table->increments('idvigenciaOferta');
            $table->string('detalle');
            $table->unsignedInteger('dias')->default(30);
        });
        Schema::create('formapago', function (Blueprint $table): void {
            $table->increments('idformaPago');
            $table->string('detalle');
            $table->unsignedInteger('tiempo')->default(0);
        });
        Schema::create('personal', function (Blueprint $table): void {
            $table->string('dniPersonal')->primary();
            $table->string('nombre')->nullable();
            $table->string('apellido')->nullable();
        });
        Schema::create('usuario', function (Blueprint $table): void {
            $table->string('usuario')->primary();
            $table->string('personal_dniPersonal')->nullable();
        });
        Schema::create('cuentasporcobrar', function (Blueprint $table): void {
            $table->increments('idcuentasPorCobrar');
            $table->string('descripcion');
            $table->dateTime('fechaRegistro')->nullable();
        });
        Schema::create('tipooperacion', function (Blueprint $table): void {
            $table->increments('idtipoOperacion');
            $table->string('nomenclatura')->nullable();
            $table->string('detalle')->nullable();
        });
        Schema::create('flujo', function (Blueprint $table): void {
            $table->increments('idflujo');
            $table->unsignedInteger('tipoOperacion_idtipoOperacion');
        });
        Schema::create('flujoregla', function (Blueprint $table): void {
            $table->increments('idflujoregla');
            $table->unsignedInteger('flujo_idflujo');
            $table->unsignedInteger('vista_idvista');
            $table->unsignedInteger('orden');
            $table->string('estado');
        });
        Schema::create('ticket', function (Blueprint $table): void {
            $table->increments('idticket');
            $table->string('pedidoReferencia');
            $table->unsignedInteger('tipoOperacion_idtipoOperacion');
            $table->string('usuarioEmisor')->nullable();
            $table->string('usuarioReceptor')->nullable();
            $table->dateTime('fechaHoraRegistro')->nullable();
            $table->dateTime('fechaHoraCierre')->nullable();
            $table->string('detalle')->nullable();
            $table->string('ImagenEvidencia')->nullable();
            $table->string('respuesta')->nullable();
            $table->string('estado');
        });
        Schema::create('historialflujo', function (Blueprint $table): void {
            $table->increments('idhistorialflujo');
            $table->unsignedInteger('ticket_idticket');
            $table->unsignedInteger('flujoregla_idflujoregla');
            $table->unsignedInteger('vista_idvista')->nullable();
            $table->string('usuario_usuario')->nullable();
            $table->string('detalle')->nullable();
            $table->string('resultado');
            $table->dateTime('fechaejecucion')->nullable();
        });

        DB::table('cliente')->insert([
            'idcliente' => 'CLIENT-1',
            'razonSocial' => 'Cliente de prueba',
        ]);
        DB::table('moneda')->insert([
            'detalle' => 'Soles',
        ]);
        DB::table('vigenciaoferta')->insert([
            'detalle' => 'Vigencia de prueba',
        ]);
        DB::table('formapago')->insert([
            'detalle' => 'Contado',
        ]);
        $this->quotationOperationId = (int) DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'NI',
            'detalle' => 'Nuevo Ingreso',
        ]);
        $flowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $this->quotationOperationId,
        ]);
        $this->vista1RuleId = (int) DB::table('flujoregla')->insertGetId([
            'flujo_idflujo' => $flowId,
            'vista_idvista' => 1,
            'orden' => 1,
            'estado' => '1',
        ]);

        $this->otherOperationId = (int) DB::table('tipooperacion')->insertGetId([
            'nomenclatura' => 'OT',
            'detalle' => 'Otra operación',
        ]);
        $otherFlowId = DB::table('flujo')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $this->otherOperationId,
        ]);
        $this->otherVista1RuleId = (int) DB::table('flujoregla')->insertGetId([
            'flujo_idflujo' => $otherFlowId,
            'vista_idvista' => 1,
            'orden' => 1,
            'estado' => '1',
        ]);
    }

    protected function tearDown(): void
    {
        foreach ([
            'historialflujo',
            'ticket',
            'flujoregla',
            'flujo',
            'detallecotizacion',
            'tipooperacion',
            'cuentasporcobrar',
            'usuario',
            'personal',
            'formapago',
            'vigenciaoferta',
            'moneda',
            'cliente',
            'cotizacion',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_grouped_approved_quotes_link_to_the_shared_vista_one_management(): void
    {
        $this->createQuote('CT-001', 'GRP-307', CotizacionService::STATE_APROBADO_SP);
        $this->createQuote('CT-002', 'GRP-307', CotizacionService::STATE_APROBADO_SP);
        $ticketId = $this->createTicket('GRP-307', 'creado');

        $rows = $this->indexRows($this->authorizedUser());
        $expectedUrl = route('modules.tickets.show.vista', ['ticketId' => $ticketId, 'vistaId' => 1]);

        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertStringContainsString('href="'.$expectedUrl.'"', $row->estado_label);
            $this->assertStringContainsString('Aprobado(SP)', $row->estado_label);
            $this->assertSame(['CT-001', 'CT-002'], $row->annulQuoteNumbers);
            $this->assertSame('GRP-307', $row->annulGroupLabel);
        }

        $filteredRow = $this->indexRows($this->authorizedUser(), 'CT-001')->first();
        $this->assertNotNull($filteredRow);
        $this->assertSame(['CT-001', 'CT-002'], $filteredRow->annulQuoteNumbers);
    }

    public function test_quote_payload_keeps_the_selected_operation_type(): void
    {
        $payload = app(CotizacionService::class)->preparePayload([
            'tipoOperacion_idtipoOperacion' => $this->otherOperationId,
        ]);

        $this->assertSame((string) $this->otherOperationId, $payload['tipoOperacion_idtipoOperacion']);
    }

    public function test_new_quote_operation_selector_defaults_to_ni(): void
    {
        $service = app(CotizacionService::class);
        $applyOptions = new \ReflectionMethod(CotizacionService::class, 'applyCreateFieldOptions');
        $fields = $applyOptions->invoke(
            $service,
            $service->buildFields(),
            Request::create('/', 'GET'),
            false,
            null,
            collect(),
            collect(),
            collect(),
            collect(),
            collect(),
            DB::table('tipooperacion')->get(),
            (string) $this->quotationOperationId
        );
        $operationField = collect($fields)->firstWhere('name', 'tipoOperacion_idtipoOperacion');

        $this->assertSame('select', $operationField['type']);
        $this->assertSame((string) $this->quotationOperationId, (string) $operationField['value']);
    }

    public function test_copy_quote_replaces_default_operation_type_with_source_operation_type(): void
    {
        $this->createQuote(
            'CT-COPY',
            'IND-COPY',
            CotizacionService::STATE_GENERADO,
            'CLIENT-1',
            $this->otherOperationId
        );

        $service = app(CotizacionService::class);
        $applyOptions = new \ReflectionMethod(CotizacionService::class, 'applyCreateFieldOptions');
        $fields = $applyOptions->invoke(
            $service,
            $service->buildFields(),
            Request::create('/', 'GET'),
            false,
            null,
            collect(),
            collect(),
            collect(),
            collect(),
            collect(),
            DB::table('tipooperacion')->get(),
            (string) $this->quotationOperationId
        );

        $loadCopy = new \ReflectionMethod(CotizacionService::class, 'loadCopyFromData');
        [, , $copiedFields] = $loadCopy->invoke(
            $service,
            Request::create('/modulos/ventas/cotizaciones', 'GET', ['copy_from' => 'CT-COPY']),
            $fields
        );

        $operationField = collect($copiedFields)->firstWhere('name', 'tipoOperacion_idtipoOperacion');
        $this->assertSame((string) $this->otherOperationId, (string) $operationField['value']);
    }

    public function test_quote_can_be_edited_to_a_different_operation_type(): void
    {
        config(['locks.enabled' => false]);
        $this->createQuote('CT-012', 'IND-012', CotizacionService::STATE_GENERADO);
        $request = Request::create('/modulos/ventas/cotizaciones/CT-012', 'PUT', [
            'cliente_idcliente' => 'CLIENT-1',
            'tipoOperacion_idtipoOperacion' => $this->otherOperationId,
            'direccion' => 'Dirección de prueba',
            'fechaHoraEmision' => now()->format('Y-m-d H:i:s'),
            'vigenciaOferta_idvigenciaOferta' => 1,
            'formaPago_idformaPago' => 1,
            'moneda_idmoneda' => 1,
            'descuento' => 0,
            'subtotal' => 100,
            'igv' => 18,
            'total' => 118,
        ]);
        $session = app('session')->driver();
        $session->start();
        $session->flush();
        $request->setLaravelSession($session);
        app()->instance('request', $request);

        app(CotizacionController::class)->update($request, 'CT-012');

        $this->assertSame(
            $this->otherOperationId,
            DB::table('cotizacion')->where('nroCotizacion', 'CT-012')->value('tipoOperacion_idtipoOperacion')
        );
    }

    public function test_approval_creates_management_with_the_quote_operation_type(): void
    {
        config(['locks.enabled' => false]);
        $this->createQuote(
            'CT-013',
            'IND-013',
            CotizacionService::STATE_GENERADO,
            'CLIENT-1',
            $this->otherOperationId
        );

        $session = app('session')->driver();
        $session->start();
        $session->flush();
        $session->put('erp_auth.usuario', 'test-user');
        $request = Request::create('/modulos/ventas/cotizaciones/CT-013/aprobar', 'POST', ['origen' => 'cxc']);
        $request->setLaravelSession($session);
        app()->instance('request', $request);

        app(CotizacionController::class)->approve($request, 'CT-013');

        $ticket = DB::table('ticket')->where('pedidoReferencia', 'IND-013')->first();
        $this->assertNotNull($ticket);
        $this->assertSame($this->otherOperationId, (int) $ticket->tipoOperacion_idtipoOperacion);
    }

    public function test_grouped_approved_quotes_link_when_management_uses_another_operation_type(): void
    {
        $this->createQuote('CT-006', 'GRP-308', CotizacionService::STATE_APROBADO_SP);
        $ticketId = $this->createTicket('GRP-308', 'pendiente', $this->otherOperationId, $this->otherVista1RuleId);

        $row = $this->indexRows($this->authorizedUser())->first();
        $expectedUrl = route('modules.tickets.show.vista', ['ticketId' => $ticketId, 'vistaId' => 1]);

        $this->assertNotNull($row);
        $this->assertStringContainsString('href="'.$expectedUrl.'"', $row->estado_label);
    }

    public function test_individual_approved_quote_links_to_its_vista_one_management(): void
    {
        $this->createQuote('CT-005', 'IND-005', CotizacionService::STATE_APROBADO);
        $ticketId = $this->createTicket('IND-005', 'creado');

        $row = $this->indexRows($this->authorizedUser())->first();
        $expectedUrl = route('modules.tickets.show.vista', ['ticketId' => $ticketId, 'vistaId' => 1]);

        $this->assertNotNull($row);
        $this->assertStringContainsString('href="'.$expectedUrl.'"', $row->estado_label);
        $this->assertStringContainsString('Aprobado', $row->estado_label);
    }

    public function test_approved_status_is_plain_text_after_vista_one_is_completed(): void
    {
        $this->createQuote('CT-003', 'IND-003', CotizacionService::STATE_APROBADO);
        $this->createTicket('IND-003', 'completado', $this->otherOperationId, $this->otherVista1RuleId);

        $row = $this->indexRows($this->authorizedUser())->first();

        $this->assertNotNull($row);
        $this->assertStringNotContainsString('<a ', $row->estado_label);
        $this->assertStringContainsString('Aprobado', $row->estado_label);
    }

    public function test_approved_status_is_plain_text_without_ticket_or_vista_one_permission(): void
    {
        $this->createQuote('CT-004', 'IND-004', CotizacionService::STATE_APROBADO_SP);

        $withoutTicketPermission = $this->indexRows([
            'permissions' => ['ventas.personal' => ['ver']],
            'allowed_vistas' => [1],
        ])->first();
        $withoutVista1Permission = $this->indexRows([
            'permissions' => ['ventas.personal' => ['ver'], 'tickets' => ['ver']],
            'allowed_vistas' => [2],
        ])->first();

        $this->assertNotNull($withoutTicketPermission);
        $this->assertNotNull($withoutVista1Permission);
        $this->assertStringNotContainsString('<a ', $withoutTicketPermission->estado_label);
        $this->assertStringNotContainsString('<a ', $withoutVista1Permission->estado_label);
    }

    public function test_quotes_can_be_searched_by_client_ruc_or_dni(): void
    {
        $clientId = '20505120702';
        DB::table('cliente')->insert([
            'idcliente' => $clientId,
            'razonSocial' => 'Cliente con RUC',
        ]);
        $this->createQuote('CT-007', 'IND-007', CotizacionService::STATE_GENERADO, $clientId);
        $this->createQuote('CT-008', 'IND-008', CotizacionService::STATE_GENERADO);

        $rows = $this->indexRows($this->authorizedUser(), $clientId);

        $this->assertCount(1, $rows);
        $this->assertSame('CT-007', $rows->first()->nroCotizacion);
    }

    public function test_approval_saves_multiple_optional_reference_documents(): void
    {
        config(['locks.enabled' => false]);
        Storage::fake('public');
        $this->createQuote('CT-009', 'IND-009', CotizacionService::STATE_GENERADO);

        $session = app('session')->driver();
        $session->start();
        $session->flush();
        $session->put('erp_auth.usuario', 'test-user');
        $request = Request::create('/modulos/ventas/cotizaciones/CT-009/aprobar', 'POST', ['origen' => 'cxc']);
        $request->files->set('archivoReferencia', [
            UploadedFile::fake()->image('referencia.png'),
            UploadedFile::fake()->image('segunda-referencia.png'),
        ]);
        $request->setLaravelSession($session);
        app()->instance('request', $request);

        $response = app(CotizacionController::class)->approve($request, 'CT-009');

        $storedPath = app(CotizacionService::class)->quotationReferenceDocumentPath('CT-009', 'IND-009');
        $storedPaths = Storage::disk('public')->allFiles('comprobante-cot');
        $this->assertSame(CotizacionService::STATE_APROBADO, DB::table('cotizacion')->where('nroCotizacion', 'CT-009')->value('estado'));
        $this->assertNotNull($storedPath);
        $this->assertStringStartsWith('comprobante-cot/', $storedPath);
        $this->assertCount(2, $storedPaths);
        foreach ($storedPaths as $path) {
            Storage::disk('public')->assertExists($path);
        }
        $this->assertSame(route('modules.ventas.cotizaciones.index'), $response->getTargetUrl());
    }

    public function test_approval_rejects_more_than_ten_reference_documents(): void
    {
        config(['locks.enabled' => false]);
        $this->createQuote('CT-010', 'IND-010', CotizacionService::STATE_GENERADO);

        $request = Request::create('/modulos/ventas/cotizaciones/CT-010/aprobar', 'POST', ['origen' => 'cxc']);
        $request->files->set('archivoReferencia', array_map(
            static fn (int $index): UploadedFile => UploadedFile::fake()->image('referencia-'.$index.'.png'),
            range(1, 11)
        ));

        $this->expectException(ValidationException::class);
        app(CotizacionController::class)->approve($request, 'CT-010');
    }

    public function test_approval_rejects_reference_documents_over_fifteen_megabytes_total(): void
    {
        config(['locks.enabled' => false]);
        $this->createQuote('CT-011', 'IND-011', CotizacionService::STATE_GENERADO);

        $request = Request::create('/modulos/ventas/cotizaciones/CT-011/aprobar', 'POST', ['origen' => 'cxc']);
        $request->files->set('archivoReferencia', array_map(
            static fn (int $index): UploadedFile => UploadedFile::fake()->create(
                'referencia-'.$index.'.pdf',
                4096,
                'application/pdf'
            ),
            range(1, 4)
        ));

        $this->expectException(ValidationException::class);
        app(CotizacionController::class)->approve($request, 'CT-011');
    }

    private function createQuote(
        string $quoteId,
        string $reference,
        string $state,
        string $clientId = 'CLIENT-1',
        ?int $operationId = null
    ): void
    {
        DB::table('cotizacion')->insert([
            'nroCotizacion' => $quoteId,
            'batch_id' => $reference,
            'cliente_idcliente' => $clientId,
            'tipoOperacion_idtipoOperacion' => $operationId ?? $this->quotationOperationId,
            'moneda_idmoneda' => 1,
            'vigenciaOferta_idvigenciaOferta' => 1,
            'formaPago_idformaPago' => 1,
            'subtotal' => 100,
            'total' => 118,
            'fechaHoraEmision' => now()->format('Y-m-d H:i:s'),
            'estado' => $state,
        ]);
    }

    private function createTicket(string $reference, string $vista1Result, ?int $operationId = null, ?int $vista1RuleId = null): int
    {
        $ticketId = (int) DB::table('ticket')->insertGetId([
            'pedidoReferencia' => $reference,
            'tipoOperacion_idtipoOperacion' => $operationId ?? $this->quotationOperationId,
            'estado' => 'Pendiente',
        ]);
        DB::table('historialflujo')->insert([
            'ticket_idticket' => $ticketId,
            'flujoregla_idflujoregla' => $vista1RuleId ?? $this->vista1RuleId,
            'resultado' => $vista1Result,
        ]);

        return $ticketId;
    }

    private function authorizedUser(): array
    {
        return [
            'usuario' => 'test-user',
            'permissions' => [
                'ventas.personal' => ['ver'],
                'tickets' => ['ver'],
            ],
            'allowed_vistas' => [1],
        ];
    }

    private function indexRows(array $authData, string $search = '')
    {
        $session = app('session')->driver();
        $session->start();
        $session->flush();
        $session->put('erp_auth', $authData);

        $request = Request::create('/modulos/ventas/cotizaciones', 'GET', ['q' => $search]);
        $request->setLaravelSession($session);
        app()->instance('request', $request);

        $view = app(CotizacionController::class)->index($request);

        return $view->getData()['items']->getCollection();
    }
}
