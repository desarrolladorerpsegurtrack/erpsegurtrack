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
    public function test_vista_seven_displays_finalization_errors(): void
    {
        session()->flash('error', 'No se pudo finalizar el ticket.');

        $html = view('vistas.vista_7', [
            'title' => 'Resumen Final del Ticket',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 7],
            'currentStep' => 7,
            'totalSteps' => 7,
            'cotizaciones' => [],
            'readerMode' => false,
        ])->render();

        $this->assertStringContainsString('role="alert"', $html);
        $this->assertStringContainsString('No se pudo finalizar el ticket.', $html);
    }

    public function test_view_can_advance_only_when_it_has_data_to_process_or_confirm(): void
    {
        $service = new TicketsService();
        $incompleteAssignment = (object) [
            'iddetalleCotizacion' => 10,
            'cantidad' => 1,
            'imeis_seleccionados' => [],
            'placas_seleccionadas' => [],
            'numeros_seleccionados' => [],
            'operadores_seleccionados' => [],
        ];
        $completeAssignment = clone $incompleteAssignment;
        $completeAssignment->imeis_seleccionados = [0 => 'IMEI-10'];
        $completeAssignment->placas_seleccionadas = [0 => 'ABC-123'];
        $completeAssignment->numeros_seleccionados = [0 => '999111222'];
        $completeAssignment->operadores_seleccionados = [0 => '7'];
        $operatorCatalog = [(object) ['idoperador' => 7, 'nombre' => 'CLARO']];

        $this->assertTrue($service->canAdvanceView(1, [
            'equipamiento' => [$incompleteAssignment],
            'operadores' => $operatorCatalog,
        ], [
            'placas' => ['10' => ['ABC-123']],
        ]));
        $this->assertTrue($service->canAdvanceView(1, [
            'equipamiento' => [$incompleteAssignment],
            'operadores' => $operatorCatalog,
        ], [
            'placas' => ['10' => ['ABC-123']],
            'operadores' => ['10' => ['7']],
        ]));
        $this->assertTrue($service->canAdvanceView(2, [
            'equipamiento' => [$incompleteAssignment],
            'operadores' => $operatorCatalog,
        ]));
        $this->assertTrue($service->canAdvanceView(2, [
            'equipamiento' => [$completeAssignment],
            'operadores' => $operatorCatalog,
        ], [
            'imeis' => ['10' => ['IMEI-10']],
            'numeros' => ['10' => ['999111222']],
        ]));
        $multiOperatorData = [
            'equipamiento' => [$completeAssignment],
            'operadores' => [
                (object) ['idoperador' => 7, 'nombre' => 'MULTIOPERADOR'],
                (object) ['idoperador' => 8, 'nombre' => 'CLARO'],
            ],
        ];
        $this->assertTrue($service->hasMultiOperatorAssignment($multiOperatorData));
        $this->assertFalse($service->hasMultiOperatorAssignment($multiOperatorData, ['10' => ['8']]));
        $this->assertTrue($service->hasMultiOperatorAssignment($multiOperatorData, ['10' => ['7']]));
        $this->assertTrue($service->canAdvanceView(2, $multiOperatorData, [
            'imeis' => ['10' => ['IMEI-10']],
            'numeros' => ['10' => ['999111222']],
            'operadores' => ['10' => ['7']],
        ]));
        $this->assertTrue($service->canAdvanceView(2, $multiOperatorData, [
            'imeis' => ['10' => ['IMEI-10']],
            'numeros' => ['10' => ['999111222']],
            'operadores' => ['10' => ['8']],
        ]));
        $this->assertFalse($service->canAdvanceView(5, [
            'credentialServices' => [['detailId' => '10']],
            'equipamiento' => [$incompleteAssignment],
        ]));
        $this->assertTrue($service->canAdvanceView(5, [
            'credentialServices' => [['detailId' => '10']],
            'equipamiento' => [$completeAssignment],
        ]));
        $this->assertTrue($service->canAdvanceView(5, [
            'tempData' => ['cliente_nuevo' => false],
            'credentialServices' => [],
            'equipamiento' => [$completeAssignment],
        ]));
        $this->assertFalse($service->canAdvanceView(5, [
            'tempData' => ['cliente_nuevo' => true],
            'credentialServices' => [],
            'equipamiento' => [$completeAssignment],
        ]));
        $this->assertFalse($service->canAdvanceView(4, ['programmedAssignments' => [['detail_id' => 10]]]));
        $this->assertFalse($service->canAdvanceView(4, ['equipamiento' => [$incompleteAssignment]]));
        $this->assertTrue($service->canAdvanceView(4, ['equipamiento' => [$completeAssignment]]));
        $this->assertTrue($service->canAdvanceView(6, ['programmedAssignments' => [['detail_id' => 10]]]));
        $this->assertFalse($service->canAdvanceView(1, ['equipamiento' => []]));
        $this->assertFalse($service->canAdvanceView(2, ['equipamiento' => []]));
        $this->assertFalse($service->canAdvanceView(4, ['programmedAssignments' => []]));
        $this->assertFalse($service->canAdvanceView(5, ['credentialServices' => []]));
        $this->assertFalse($service->canAdvanceView(6, ['programmedAssignments' => []]));
        $this->assertFalse($service->canAdvanceView(8, ['equipamiento' => [(object) ['id' => 1]]]));
    }

    public function test_view_seven_requires_all_equipment_assignments_without_row_checkboxes(): void
    {
        $service = new TicketsService();
        $incomplete = (object) [
            'iddetalleCotizacion' => 10,
            'cantidad' => 2,
            'imeis_seleccionados' => ['IMEI-10'],
            'placas_seleccionadas' => ['ABC-123'],
            'numeros_seleccionados' => ['999111222'],
        ];
        $complete = clone $incomplete;
        $complete->imeis_seleccionados = ['IMEI-10', 'IMEI-11'];
        $complete->placas_seleccionadas = ['ABC-123', 'DEF-456'];
        $complete->numeros_seleccionados = ['999111222', '999111223'];

        $this->assertFalse($service->canAdvanceView(7, ['equipamiento' => [$incomplete]]));
        $this->assertTrue($service->canAdvanceView(7, ['equipamiento' => [$complete]]));
    }

    public function test_actions_partial_hides_save_button_when_view_has_no_data(): void
    {
        $html = view('vistas._actions', [
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 5],
            'actionLabel' => 'Guardar',
            'canAdvance' => false,
        ])->render();

        $this->assertStringContainsString('Cancelar', $html);
        $this->assertStringNotContainsString('Guardar', $html);
    }

    public function test_view_seven_actions_do_not_require_row_completion_selection(): void
    {
        $html = view('vistas._actions', [
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 7],
            'canAdvance' => true,
            'canSaveRowProgress' => true,
        ])->render();

        $this->assertSame(0, preg_match('/<button\b[^>]*\bdata-row-completion-submit\b/s', $html));
        $this->assertStringNotContainsString('name="row_completion_present"', $html);
    }

    public function test_annulled_ticket_shows_anulado_instead_of_an_action(): void
    {
        foreach ([true, false] as $canAttend) {
            $html = view('ticket.partials.actions-cell', [
                'row' => (object) ['idticket' => 1, 'estado' => 'Anulado'],
                'canAttend' => $canAttend,
            ])->render();

            $this->assertStringContainsString('Anulado', $html);
            $this->assertStringNotContainsString('Gestionar', $html);
            $this->assertStringNotContainsString('Seguimiento', $html);
        }
    }

    public function test_resolved_ticket_opens_permitted_views_from_purple_finalizado_action(): void
    {
        $html = view('ticket.partials.actions-cell', [
            'row' => (object) ['idticket' => 1, 'estado' => 'Resuelto'],
            'canAttend' => true,
        ])->render();

        $this->assertStringContainsString('Finalizado', $html);
        $this->assertStringNotContainsString('Gestionar', $html);
        $this->assertStringContainsString('data-ticket-vistas-toggle', $html);
        $this->assertStringContainsString('background-color: #7e22ce;', $html);
    }

    public function test_resolved_ticket_without_view_permission_remains_follow_up_only(): void
    {
        $html = view('ticket.partials.actions-cell', [
            'row' => (object) ['idticket' => 1, 'estado' => 'Resuelto'],
            'canAttend' => false,
        ])->render();

        $this->assertStringContainsString('Seguimiento', $html);
        $this->assertStringNotContainsString('data-ticket-vistas-toggle', $html);
    }

    public function test_actions_keep_advance_button_visible_on_views_one_and_two(): void
    {
        foreach ([1, 2] as $vistaId) {
            $html = view('vistas._actions', [
                'ticket' => (object) ['idticket' => 1],
                'vista' => (object) ['idvista' => $vistaId],
                'actionLabel' => 'Continuar',
                'canAdvance' => true,
            ])->render();

            $this->assertStringContainsString('Continuar', $html);
            $this->assertStringNotContainsString('data-advance-input-requirement', $html);
        }
    }

    public function test_reader_mode_hides_actions_and_shows_edit_only_when_allowed(): void
    {
        $actions = view('vistas._actions', [
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 1],
            'readerMode' => true,
            'canAdvance' => true,
        ])->render();
        $editAction = view('vistas._reader_mode_action', [
            'readerMode' => true,
            'canEditCompletedView' => true,
            'editUrl' => '/edit',
        ])->render();
        $readOnlyAction = view('vistas._reader_mode_action', [
            'readerMode' => true,
            'canEditCompletedView' => false,
            'editUrl' => '/edit',
        ])->render();
        $dispatchReturnUrl = route('modules.almacen.despacho.index');
        $dispatchReturnAction = view('vistas._reader_mode_action', [
            'readerMode' => true,
            'canEditCompletedView' => false,
            'ticketUrl' => $dispatchReturnUrl,
        ])->render();

        $this->assertStringNotContainsString('Cancelar', $actions);
        $this->assertStringNotContainsString('form-action-input', $actions);
        $this->assertStringContainsString('Editar', $editAction);
        $this->assertStringContainsString('Volver', $editAction);
        $this->assertStringContainsString('href="' . $dispatchReturnUrl . '"', $dispatchReturnAction);
        $this->assertStringContainsString('select.tomselect', $editAction);
        $this->assertStringContainsString('.leaflet-container', $editAction);
        $this->assertStringNotContainsString('Editar', $readOnlyAction);
        $this->assertStringNotContainsString('MutationObserver', view('vistas._reader_mode_action', [
            'readerMode' => false,
        ])->render());
    }

    public function test_view_two_shows_previous_vista_one_comment(): void
    {
        $html = view('vistas.vista_2', [
            'title' => 'Despacho de mercadería',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 2],
            'currentStep' => 2,
            'totalSteps' => 7,
            'clienteNuevo' => true,
            'previousViewComments' => [[
                'name' => 'Asignación de placas y servicios',
                'comment' => 'Observación guardada en Vista 1',
            ]],
            'tempData' => [
                'comentario_vista1' => 'Observación guardada en Vista 1',
                'comentario_devolucion' => 'Completa el IMEI pendiente.',
            ],
            'cotizaciones' => [(object) [
                'nroCotizacion' => 'COT-1',
                'cliente_idcliente' => 'CLIENTE-1',
            ]],
            'equipamiento' => [],
        ])->render();

        $this->assertStringContainsString('<details', $html);
        $this->assertStringContainsString('Cliente Nuevo', $html);
        $this->assertStringContainsString('Comentario de Asignación de placas y servicios', $html);
        $this->assertStringContainsString('Observación guardada en Vista 1', $html);
        $this->assertStringContainsString('Observación de devolución', $html);
        $this->assertStringNotContainsString('name="comentario_devolucion"', $html);
        $this->assertStringContainsString('textarea id="comentario" name="comentario"', $html);
        $this->assertStringContainsString('Completa el IMEI pendiente.', $html);
        $this->assertStringContainsString("if (select.matches(':disabled')) instance.disable();", $html);
        $this->assertStringNotContainsString('id="comentario" required', $html);
    }

    public function test_client_status_uses_vista_one_new_client_selection(): void
    {
        $newClient = view('vistas._client_status', ['clienteNuevo' => true])->render();
        $existingClient = view('vistas._client_status', ['clienteNuevo' => false])->render();

        $this->assertStringContainsString('Cliente Nuevo', $newClient);
        $this->assertStringContainsString('Cliente no es nuevo', $existingClient);
    }

    public function test_previous_view_comments_use_stage_names_and_preserve_flow_order(): void
    {
        $comments = (new TicketsService())->previousViewComments([
            'comentario_vista1' => 'Comentario inicial',
            'comentario' => 'Comentario de despacho',
            'comentario_vista3' => '   ',
            'comentario_vista4' => 'Comentario de recepción',
            'comentarios' => [
                2 => 'Comentario de carga',
                3 => 'Comentario de programación',
            ],
        ], [
            (object) ['vista_idvista' => 1, 'vista_nombre' => 'Asignación de placas y servicios'],
            (object) ['vista_idvista' => 2, 'vista_nombre' => 'Despacho de mercadería'],
            (object) ['vista_idvista' => 3, 'vista_nombre' => 'Confirmación de equipamiento'],
            (object) ['vista_idvista' => 4, 'vista_nombre' => 'Confirmación de recepción'],
            (object) ['vista_idvista' => 5, 'vista_nombre' => 'Carga en sistema'],
            (object) ['vista_idvista' => 6, 'vista_nombre' => 'Programación'],
        ]);

        $this->assertSame([
            ['name' => 'Asignación de placas y servicios', 'comment' => 'Comentario inicial'],
            ['name' => 'Despacho de mercadería', 'comment' => 'Comentario de despacho'],
            ['name' => 'Confirmación de recepción', 'comment' => 'Comentario de recepción'],
            ['name' => 'Carga en sistema', 'comment' => 'Comentario de carga'],
            ['name' => 'Programación', 'comment' => 'Comentario de programación'],
        ], $comments);
    }

    public function test_vista_three_does_not_offer_return_when_some_equipment_data_is_missing(): void
    {
        $html = view('vistas.vista_3', [
            'title' => 'Confirmación de equipamiento',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 3],
            'currentStep' => 3,
            'totalSteps' => 7,
            'previousViewComments' => [
                [
                    'name' => 'Asignación de placas y servicios',
                    'comment' => 'Comentario inicial',
                ],
                [
                    'name' => 'Despacho de mercadería',
                    'comment' => 'Comentario de despacho',
                ],
            ],
            'cotizaciones' => [(object) [
                'nroCotizacion' => 'COT-1',
                'cliente_idcliente' => 'CLIENTE-1',
            ]],
            'equipamiento' => [(object) [
                'iddetalleCotizacion' => 10,
                'producto' => 'Equipo de prueba',
                'cantidad' => 1,
                'imeis_seleccionados' => ['IMEI-10'],
                'placas_seleccionadas' => ['ABC-123'],
                'numeros_seleccionados' => [''],
            ]],
            'componentAssignments' => ['products' => [], 'sensors' => [], 'accessories' => []],
            'tempData' => [],
            'advanceUrl' => '/advance',
            'cancelUrl' => '/cancel',
            'lockResource' => 'ticket.vista',
            'lockId' => '1',
        ])->render();

        $this->assertStringNotContainsString('back_to_2', $html);
        $this->assertStringNotContainsString('>Devolver</button>', $html);
        $tablePosition = strpos($html, '</table>');
        $commentsPosition = strpos($html, '<details');
        $this->assertNotFalse($tablePosition);
        $this->assertNotFalse($commentsPosition);
        $this->assertTrue($tablePosition < $commentsPosition);
        $this->assertStringContainsString('#f0f9ff', $html);
        $this->assertStringContainsString('#fffbeb', $html);
    }

    public function test_view_four_displays_the_vista_three_observation(): void
    {
        $html = view('vistas.vista_4', [
            'title' => 'Confirmación de recepción de equipo',
            'ticket' => (object) ['idticket' => 1],
            'vista' => (object) ['idvista' => 4],
            'currentStep' => 4,
            'totalSteps' => 7,
            'previousViewComments' => [[
                'name' => 'Confirmación de equipamiento',
                'comment' => 'Validar los datos observados.',
            ]],
            'cotizaciones' => [],
            'equipamiento' => [],
            'tempData' => [
                'comentario_vista3' => 'Validar los datos observados.',
                'comentario_vista4' => 'Equipo recibido conforme.',
            ],
            'canAdvance' => true,
            'actionLabel' => 'Confirmar',
            'actionValue' => 'complete',
            'errors' => new \Illuminate\Support\MessageBag(),
            'advanceUrl' => '/advance',
            'cancelUrl' => '/cancel',
            'lockResource' => 'ticket.vista',
            'lockId' => '1',
        ])->render();

        $this->assertStringContainsString('Comentario de Confirmación de equipamiento', $html);
        $this->assertStringContainsString('Validar los datos observados.', $html);
        $this->assertStringContainsString('Equipo recibido conforme.', $html);
        $this->assertStringContainsString('¿Estás seguro que deseas guardar y continuar con el proceso?', $html);
        $this->assertStringContainsString('¿Estás seguro que deseas devolver la gestión a la Vista 2?', $html);
        $this->assertStringNotContainsString('>Devolver</button>', $html);
        $this->assertStringContainsString('Confirmar', $html);
        $formStart = strpos($html, '<form method="POST" action="/advance" data-lock-action="ticket.vista" class="mt-6">');
        $commentField = strpos($html, 'id="comentario"');
        $actionField = strpos($html, 'id="form-action-input"');
        $formEnd = strpos($html, '</form>', $formStart);
        $this->assertNotFalse($formStart);
        $this->assertNotFalse($commentField);
        $this->assertNotFalse($actionField);
        $this->assertNotFalse($formEnd);
        $this->assertTrue($formStart < $commentField && $commentField < $actionField && $actionField < $formEnd);
    }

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

    public function test_persist_temp_session_stores_new_client_choice_and_clears_credentials_for_existing_client(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->text('temp_data')->nullable();
        });
        DB::table('ticket')->insert([
            'idticket' => 1,
            'temp_data' => json_encode(['credenciales' => ['10' => ['usuario' => 'anterior', 'clave' => 'anterior']]]),
        ]);

        try {
            $service = new TicketsService();
            $newClientData = $service->persistTempSession(
                Request::create('/', 'POST', ['cliente_nuevo' => '1']),
                1,
                'ticket_temp_1',
                1,
                'operador'
            );
            $existingClientData = $service->persistTempSession(
                Request::create('/', 'POST', ['cliente_nuevo' => '0']),
                1,
                'ticket_temp_1',
                1,
                'operador'
            );

            $this->assertTrue($newClientData['cliente_nuevo']);
            $this->assertFalse($existingClientData['cliente_nuevo']);
            $this->assertSame([], $existingClientData['credenciales']);
        } finally {
            Schema::dropIfExists('ticket');
        }
    }

    public function test_persist_temp_session_keeps_each_view_comment_separate(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->text('temp_data')->nullable();
        });
        DB::table('ticket')->insert(['idticket' => 1, 'temp_data' => '{}']);

        try {
            $service = new TicketsService();
            $commentsByView = [
                3 => 'Observación de Vista 3',
                4 => 'Comentario de Vista 4',
                2 => 'Comentario de la vista 2',
                5 => 'Comentario de la vista 5',
                6 => 'Comentario de la vista 6',
            ];
            foreach ($commentsByView as $vistaId => $comment) {
                $request = Request::create('/', 'POST', ['comentario' => $comment]);
                $savedData = $service->persistTempSession(
                    $request,
                    $vistaId,
                    'ticket_temp_1',
                    1,
                    'operador'
                );
            }

            $this->assertSame('Comentario de la vista 2', $savedData['comentario']);
            $this->assertSame([
                1 => 'Comentario de la vista 2',
                2 => 'Comentario de la vista 5',
                3 => 'Comentario de la vista 6',
            ], $savedData['comentarios']);
            $this->assertSame('Observación de Vista 3', $savedData['comentario_vista3']);
            $this->assertSame('Comentario de Vista 4', $savedData['comentario_vista4']);
        } finally {
            Schema::dropIfExists('ticket');
        }
    }

    public function test_persist_temp_session_updates_return_observation_without_replacing_view_comment(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->text('temp_data')->nullable();
        });
        DB::table('ticket')->insert([
            'idticket' => 1,
            'temp_data' => json_encode([
                'comentario_vista1' => 'Comentario propio de Vista 1',
                'comentario_vista3' => 'Observación original',
                'comentario_devolucion' => 'Observación original',
            ]),
        ]);

        try {
            $savedData = (new TicketsService())->persistTempSession(
                Request::create('/', 'POST', [
                    'comentario' => 'Comentario propio actualizado',
                    'comentario_devolucion' => 'Observación editada en Vista 1',
                ]),
                1,
                'ticket_temp_1',
                1,
                'operador'
            );

            $this->assertSame('Comentario propio actualizado', $savedData['comentario_vista1']);
            $this->assertSame('Observación original', $savedData['comentario_vista3']);
            $this->assertSame('Observación editada en Vista 1', $savedData['comentario_devolucion']);
        } finally {
            Schema::dropIfExists('ticket');
        }
    }

    public function test_vista_one_persists_operators_and_clears_previous_phone_numbers(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->text('temp_data')->nullable();
        });
        DB::table('ticket')->insert([
            'idticket' => 1,
            'temp_data' => json_encode([
                'numeros' => ['10' => ['999111222']],
                'planes' => ['10' => [0 => ['20_1']]],
                'comentario' => 'Comentario previo de Vista 2',
            ]),
        ]);

        try {
            $savedData = (new TicketsService())->persistTempSession(
                Request::create('/', 'POST', [
                    'operadores' => ['10' => ['7']],
                    'comentario' => ' Observación de Vista 1 ',
                    'referencia_cliente' => [
                        'fecha_inicio' => '2026-12-03T08:30',
                        'fecha_fin' => '2026-12-03T10:30',
                        'ubicacion' => 'Av. Lima 123',
                        'latitud' => '-12.0464',
                        'longitud' => '-77.0428',
                    ],
                ]),
                1,
                'ticket_temp_1',
                1,
                'operador'
            );

            $this->assertSame(['10' => ['7']], $savedData['operadores']);
            $this->assertSame([], $savedData['numeros']);
            $this->assertSame(['10' => [0 => ['20_1']]], $savedData['planes']);
            $this->assertSame('Observación de Vista 1', $savedData['comentario_vista1']);
            $this->assertSame('Comentario previo de Vista 2', $savedData['comentario']);
            $this->assertSame([
                'fecha_inicio' => '2026-12-03T08:30',
                'fecha_fin' => '2026-12-03T10:30',
                'ubicacion' => 'Av. Lima 123',
                'latitud' => '-12.0464',
                'longitud' => '-77.0428',
            ], $savedData['referencia_cliente']);
        } finally {
            Schema::dropIfExists('ticket');
        }
    }

    public function test_vista_one_keeps_phone_numbers_for_unchanged_operators(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->text('temp_data')->nullable();
        });
        DB::table('ticket')->insert([
            'idticket' => 1,
            'temp_data' => json_encode([
                'operadores' => ['10' => ['7', '8']],
                'numeros' => ['10' => ['555111111', '555222222']],
            ]),
        ]);

        try {
            $savedData = (new TicketsService())->persistTempSession(
                Request::create('/', 'POST', [
                    'operadores' => ['10' => ['7', '9']],
                ]),
                1,
                'ticket_temp_1',
                1,
                'operador'
            );

            $this->assertSame(['10' => ['555111111']], $savedData['numeros']);
            $this->assertSame(['10' => ['7', '9']], $savedData['operadores']);
        } finally {
            Schema::dropIfExists('ticket');
        }
    }

    public function test_partial_save_preserves_existing_unit_assignments_and_adds_missing_values(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->text('temp_data')->nullable();
        });
        DB::table('ticket')->insert([
            'idticket' => 1,
            'temp_data' => json_encode([
                'persisted_units' => ['10:0' => '2026-12-04 10:00:00'],
                'imeis' => ['10' => [0 => 'IMEI-GUARDADO', 1 => '']],
                'placas' => ['10' => [0 => 'ABC-123', 1 => '']],
                'numeros' => ['10' => [0 => '999111222', 1 => '']],
                'operadores' => ['10' => [0 => '1', 1 => '']],
            ]),
        ]);

        try {
            $savedData = (new TicketsService())->persistTempSession(
                Request::create('/', 'POST', [
                    'action' => 'partial_save',
                    'imeis' => ['10' => [0 => 'IMEI-ALTERADO', 1 => 'IMEI-NUEVO']],
                    'placas' => ['10' => [0 => 'XYZ-999', 1 => 'DEF-456']],
                    'numeros' => ['10' => [0 => '999000000', 1 => '988111222']],
                    'operadores' => ['10' => [0 => '2', 1 => '2']],
                ]),
                2,
                'ticket_temp_1',
                1,
                'operador'
            );

            $this->assertSame('IMEI-GUARDADO', $savedData['imeis']['10'][0]);
            $this->assertSame('ABC-123', $savedData['placas']['10'][0]);
            $this->assertSame('999111222', $savedData['numeros']['10'][0]);
            $this->assertSame('IMEI-NUEVO', $savedData['imeis']['10'][1]);
            $this->assertSame('DEF-456', $savedData['placas']['10'][1]);
            $this->assertSame('988111222', $savedData['numeros']['10'][1]);
        } finally {
            Schema::dropIfExists('ticket');
        }
    }

    public function test_partial_save_persists_vista_one_comment_and_reference_without_changing_saved_units(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->text('temp_data')->nullable();
        });
        DB::table('ticket')->insert([
            'idticket' => 1,
            'temp_data' => json_encode([
                'persisted_units' => ['10:0' => '2026-12-04 10:00:00'],
                'placas' => ['10' => [0 => 'ABC-123', 1 => '']],
                'operadores' => ['10' => [0 => '1', 1 => '']],
                'comentario_vista1' => 'Comentario anterior',
                'referencia_cliente' => [
                    'fecha_inicio' => '2026-12-08T08:00',
                    'fecha_fin' => '2026-12-08T23:59',
                    'ubicacion' => 'Ubicación anterior',
                    'latitud' => '-12.0464',
                    'longitud' => '-77.0428',
                ],
            ]),
        ]);

        try {
            $savedData = (new TicketsService())->persistTempSession(
                Request::create('/', 'POST', [
                    'action' => 'partial_save',
                    'placas' => ['10' => [0 => 'XYZ-999', 1 => 'DEF-456']],
                    'operadores' => ['10' => [0 => '2', 1 => '2']],
                    'comentario' => 'Comentario nuevo',
                    'referencia_cliente' => [
                        'fecha_inicio' => '2026-12-09T08:00',
                        'fecha_fin' => '2026-12-09T23:59',
                        'ubicacion' => 'Ubicación nueva',
                        'latitud' => '-12.0500',
                        'longitud' => '-77.0500',
                    ],
                ]),
                1,
                'ticket_temp_1',
                1,
                'operador'
            );

            $this->assertSame('ABC-123', $savedData['placas']['10'][0]);
            $this->assertSame('DEF-456', $savedData['placas']['10'][1]);
            $this->assertSame('Comentario nuevo', $savedData['comentario_vista1']);
            $this->assertSame('Ubicación nueva', $savedData['referencia_cliente']['ubicacion']);
            $this->assertSame('-12.0500', $savedData['referencia_cliente']['latitud']);
            $this->assertSame('-77.0500', $savedData['referencia_cliente']['longitud']);
        } finally {
            Schema::dropIfExists('ticket');
        }
    }

    public function test_temp_resources_are_reserved_by_other_open_tickets_only(): void
    {
        Schema::dropIfExists('ticket');
        Schema::create('ticket', function (Blueprint $table): void {
            $table->unsignedBigInteger('idticket')->primary();
            $table->string('estado');
            $table->text('temp_data')->nullable();
        });
        DB::table('ticket')->insert([
            [
                'idticket' => 1,
                'estado' => 'Activo',
                'temp_data' => json_encode(['imeis' => ['SELF-IMEI'], 'numeros' => ['SELF-NUMBER']]),
            ],
            [
                'idticket' => 2,
                'estado' => 'En proceso',
                'temp_data' => json_encode([
                    'imeis' => ['  imei-open  '],
                    'component_imeis' => ['sensor-1' => [0 => 'component-open']],
                    'numeros' => ['number-open'],
                ]),
            ],
            [
                'idticket' => 3,
                'estado' => 'Resuelto',
                'temp_data' => json_encode(['imeis' => ['IMEI-CLOSED'], 'numeros' => ['NUMBER-CLOSED']]),
            ],
            [
                'idticket' => 4,
                'estado' => 'Anulado',
                'temp_data' => json_encode(['imeis' => ['IMEI-ANNULLED'], 'numeros' => ['NUMBER-ANNULLED']]),
            ],
        ]);

        try {
            $service = new TicketsService();
            $method = new \ReflectionMethod($service, 'getReservedTempResources');
            $reserved = $method->invoke($service, 1);

            $this->assertSame([
                'IMEI-OPEN' => true,
                'COMPONENT-OPEN' => true,
            ], $reserved['imeis']);
            $this->assertSame(['NUMBER-OPEN' => true], $reserved['numbers']);
        } finally {
            Schema::dropIfExists('ticket');
        }
    }
}
