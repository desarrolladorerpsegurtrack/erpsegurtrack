<?php

namespace Tests\Unit;

use App\Http\Controllers\TicketsController;
use App\Support\ResourceLock;
use App\Support\TicketFlowProgress;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class TicketFlowProgressTest extends TestCase
{
    public function test_confirmation_markers_are_shown_only_for_partial_or_completed_views(): void
    {
        $pendingBeforeProgress = view('vistas._confirmation_status', [
            'confirmationStatus' => 'pending',
            'showRowConfirmationStatus' => false,
        ])->render();
        $confirmedBeforeProgress = view('vistas._confirmation_status', [
            'confirmationStatus' => 'confirmed',
            'showRowConfirmationStatus' => false,
        ])->render();
        $pendingAfterProgress = view('vistas._confirmation_status', [
            'confirmationStatus' => 'pending',
            'showRowConfirmationStatus' => true,
        ])->render();
        $confirmedAfterProgress = view('vistas._confirmation_status', [
            'confirmationStatus' => 'confirmed',
            'showRowConfirmationStatus' => true,
        ])->render();
        $returnedBeforeProgress = view('vistas._confirmation_status', [
            'confirmationStatus' => 'returned',
            'showRowConfirmationStatus' => false,
        ])->render();

        $this->assertSame('', trim($pendingBeforeProgress));
        $this->assertSame('', trim($confirmedBeforeProgress));
        $this->assertStringContainsString('aria-label="Pendiente de confirmar"', $pendingAfterProgress);
        $this->assertStringContainsString('aria-label="Confirmado"', $confirmedAfterProgress);
        $this->assertStringContainsString('aria-label="Devuelto"', $returnedBeforeProgress);
    }

    public function test_only_views_three_six_and_seven_wait_for_all_previous_views(): void
    {
        $rules = new Collection([
            (object) ['idflujoregla' => 1, 'vista_idvista' => 1],
            (object) ['idflujoregla' => 2, 'vista_idvista' => 2],
            (object) ['idflujoregla' => 3, 'vista_idvista' => 3],
            (object) ['idflujoregla' => 4, 'vista_idvista' => 4],
            (object) ['idflujoregla' => 5, 'vista_idvista' => 5],
            (object) ['idflujoregla' => 6, 'vista_idvista' => 6],
            (object) ['idflujoregla' => 7, 'vista_idvista' => 7],
        ]);
        $progress = [1 => 'atendiendo'];

        $this->assertTrue(TicketFlowProgress::isEligible($rules[3], $rules, $progress));
        $this->assertFalse(TicketFlowProgress::isEligible($rules[2], $rules, $progress));

        $progress[1] = 'completado';
        $this->assertFalse(TicketFlowProgress::isEligible($rules[2], $rules, $progress));

        $progress[2] = 'finalizado';
        $this->assertTrue(TicketFlowProgress::isEligible($rules[2], $rules, $progress));
        $this->assertFalse(TicketFlowProgress::isEligible($rules[5], $rules, $progress));
        $this->assertFalse(TicketFlowProgress::isEligible($rules[6], $rules, $progress));

        $progress[3] = 'completado';
        $progress[4] = 'completado';
        $progress[5] = 'completado';
        $this->assertTrue(TicketFlowProgress::isEligible($rules[5], $rules, $progress));
        $this->assertFalse(TicketFlowProgress::isEligible($rules[6], $rules, $progress));
        $progress[6] = 'completado';
        $this->assertTrue(TicketFlowProgress::isEligible($rules[6], $rules, $progress));
    }

    public function test_partial_previous_view_allows_continuing_but_remains_incomplete(): void
    {
        $rules = new Collection([
            (object) ['idflujoregla' => 1, 'vista_idvista' => 1],
            (object) ['idflujoregla' => 2, 'vista_idvista' => 2],
            (object) ['idflujoregla' => 3, 'vista_idvista' => 3],
        ]);
        $progress = [1 => 'parcial', 2 => 'completado'];

        $this->assertTrue(TicketFlowProgress::isEligible($rules[2], $rules, $progress));
        $this->assertFalse(TicketFlowProgress::isComplete($rules[0], $progress));
    }

    public function test_accessory_installation_views_follow_their_own_sequence_and_allow_ready_partial_batches(): void
    {
        $rules = new Collection([
            (object) ['idflujoregla' => 8, 'vista_idvista' => 8],
            (object) ['idflujoregla' => 9, 'vista_idvista' => 9],
            (object) ['idflujoregla' => 10, 'vista_idvista' => 10],
            (object) ['idflujoregla' => 11, 'vista_idvista' => 11],
            (object) ['idflujoregla' => 12, 'vista_idvista' => 12],
            (object) ['idflujoregla' => 13, 'vista_idvista' => 13],
        ]);
        $progress = [8 => 'pendiente'];

        $this->assertTrue(TicketFlowProgress::isAccessoryInstallationEligible($rules[1], $rules, $progress, false));
        $this->assertTrue(TicketFlowProgress::isAccessoryInstallationEligible($rules[1], $rules, $progress, true));

        $progress[9] = 'completado';
        $this->assertTrue(TicketFlowProgress::isAccessoryInstallationEligible($rules[2], $rules, $progress, true));
        $this->assertTrue(TicketFlowProgress::isAccessoryInstallationEligible($rules[3], $rules, $progress, true));

        $progress[9] = 'parcial';
        $this->assertTrue(TicketFlowProgress::isAccessoryInstallationEligible($rules[2], $rules, $progress, true));

        $progress[10] = 'parcial';
        $this->assertTrue(TicketFlowProgress::isAccessoryInstallationEligible($rules[3], $rules, $progress, true));
        $progress[9] = 'pendiente';
        $progress[10] = 'completado';
        $this->assertTrue(TicketFlowProgress::isAccessoryInstallationEligible($rules[3], $rules, $progress, true));
        $progress[9] = 'parcial';
        $progress[10] = 'parcial';
        $progress[11] = 'parcial';
        $this->assertTrue(TicketFlowProgress::isAccessoryInstallationEligible($rules[4], $rules, $progress, true));
        $progress[12] = 'parcial';
        $this->assertFalse(TicketFlowProgress::isAccessoryInstallationEligible($rules[5], $rules, $progress, true));

        $progress[10] = 'completado';
        $progress[11] = 'completado';
        $progress[12] = 'completado';
        $this->assertTrue(TicketFlowProgress::isAccessoryInstallationEligible($rules[5], $rules, $progress, true));

        $this->assertFalse(TicketFlowProgress::isAccessoryInstallationEligible(
            $rules[5],
            $rules,
            [8 => 'pendiente', 9 => 'pendiente', 10 => 'pendiente', 11 => 'pendiente', 12 => 'pendiente'],
            false
        ));
    }

    public function test_controller_applies_the_nia_sequence_without_changing_other_operation_types(): void
    {
        $rules = new Collection([
            (object) ['idflujoregla' => 8, 'vista_idvista' => 8],
            (object) ['idflujoregla' => 9, 'vista_idvista' => 9],
            (object) ['idflujoregla' => 10, 'vista_idvista' => 10],
            (object) ['idflujoregla' => 11, 'vista_idvista' => 11],
        ]);
        $controller = app(TicketsController::class);
        $method = new \ReflectionMethod(TicketsController::class, 'isViewEligibleForTicket');
        $ticket = (object) [
            'tipoOperacion_idtipoOperacion' => 13,
            'temp_data' => json_encode([
                'operation_13' => [
                    'view_8' => [
                        'assignments' => [[
                            'ready' => true,
                            'processed' => false,
                            'selected_items' => ['21_unit_1'],
                        ]],
                    ],
                ],
            ]),
        ];
        $ticketWithoutReadyBatch = (object) [
            'tipoOperacion_idtipoOperacion' => 13,
            'temp_data' => json_encode([
                'operation_13' => [
                    'view_8' => [
                        'assignments' => [[
                            'ready' => false,
                            'processed' => false,
                            'selected_items' => ['21_unit_1'],
                        ]],
                    ],
                ],
            ]),
        ];

        $this->assertTrue($method->invoke(
            $controller,
            $rules[1],
            $rules,
            [8 => 'pendiente'],
            $ticketWithoutReadyBatch,
            42
        ));
        $this->assertTrue($method->invoke($controller, $rules[1], $rules, [8 => 'pendiente'], $ticket, 42));
        $this->assertFalse($method->invoke($controller, $rules[2], $rules, [8 => 'pendiente'], $ticket, 42));
        $this->assertTrue($method->invoke(
            $controller,
            $rules[2],
            $rules,
            [8 => 'pendiente', 9 => 'completado'],
            $ticket,
            42
        ));
        $this->assertTrue($method->invoke(
            $controller,
            $rules[3],
            $rules,
            [8 => 'pendiente', 9 => 'completado'],
            $ticket,
            42
        ));
        $this->assertTrue($method->invoke(
            $controller,
            $rules[1],
            $rules,
            [8 => 'pendiente', 9 => 'parcial'],
            $ticketWithoutReadyBatch,
            42
        ));
        $this->assertTrue($method->invoke(
            $controller,
            $rules[3],
            $rules,
            [8 => 'pendiente', 9 => 'pendiente', 10 => 'pendiente', 11 => 'parcial'],
            $ticketWithoutReadyBatch,
            42
        ));
        $this->assertTrue($method->invoke(
            $controller,
            $rules[3],
            $rules,
            [],
            $ticketWithoutReadyBatch,
            42
        ));
        $ticketWithSelectedView10Rows = (object) [
            'tipoOperacion_idtipoOperacion' => 13,
            'temp_data' => json_encode([
                'operation_13' => [
                    'view_8' => [
                        'assignments' => [[
                            'vehicle_plate' => 'ABC-123',
                            'ready' => true,
                            'processed' => false,
                            'selected_items' => ['21_unit_1'],
                        ]],
                    ],
                    'view_10' => ['selected_vehicle_plates' => ['ABC-123']],
                ],
            ]),
        ];
        $this->assertTrue($method->invoke(
            $controller,
            $rules[3],
            $rules,
            [8 => 'pendiente', 9 => 'pendiente', 10 => 'pendiente'],
            $ticketWithSelectedView10Rows,
            42
        ));

        $otherOperationTicket = (object) ['tipoOperacion_idtipoOperacion' => 15, 'temp_data' => '{}'];
        $this->assertTrue($method->invoke($controller, $rules[3], $rules, [], $otherOperationTicket, 42));
    }

    public function test_nia_view_eight_reports_partial_or_complete_from_ready_vehicles(): void
    {
        $controller = app(TicketsController::class);
        $method = new \ReflectionMethod(TicketsController::class, 'applyRowCompletionProgress');

        $rules = new Collection([
            (object) ['idflujoregla' => 8, 'vista_idvista' => 8],
            (object) ['idflujoregla' => 9, 'vista_idvista' => 9],
        ]);
        $partialSnapshot = [
            8 => [
                'total' => 5,
                'completed' => 1,
                'persistedCompleted' => 0,
                'missing' => 4,
                'saved' => true,
            ],
        ];
        $partialProgress = $method->invoke($controller, [], $rules, $partialSnapshot);
        $this->assertSame('parcial', $partialProgress[8]);

        $completeSnapshot = [
            8 => [
                'total' => 5,
                'completed' => 5,
                'persistedCompleted' => 5,
                'missing' => 0,
                'saved' => true,
            ],
        ];
        $completeProgress = $method->invoke($controller, [], $rules, $completeSnapshot);
        $this->assertSame('completado', $completeProgress[8]);
    }

    public function test_completed_view_can_be_edited_until_two_later_views_are_completed(): void
    {
        $rules = new Collection([
            (object) ['idflujoregla' => 1, 'vista_idvista' => 1],
            (object) ['idflujoregla' => 2, 'vista_idvista' => 2],
            (object) ['idflujoregla' => 3, 'vista_idvista' => 3],
        ]);
        $progress = [1 => 'completado', 2 => 'completado'];

        $this->assertTrue(TicketFlowProgress::canEditCompletedRule($rules[0], $rules, $progress));

        $progress[3] = 'completado';
        $this->assertFalse(TicketFlowProgress::canEditCompletedRule($rules[0], $rules, $progress));
        $this->assertTrue(TicketFlowProgress::canEditCompletedRule($rules[1], $rules, $progress));
    }

    public function test_partial_view_can_correct_confirmed_data_within_its_edit_window(): void
    {
        $rules = new Collection([
            (object) ['idflujoregla' => 1, 'vista_idvista' => 1],
            (object) ['idflujoregla' => 2, 'vista_idvista' => 2],
            (object) ['idflujoregla' => 3, 'vista_idvista' => 3],
            (object) ['idflujoregla' => 4, 'vista_idvista' => 4],
        ]);
        $progress = [1 => 'parcial', 2 => 'completado', 3 => 'atendiendo'];

        $this->assertTrue(TicketFlowProgress::isWithinEditWindow($rules[0], $rules, $progress));

        $progress[3] = 'completado';
        $this->assertFalse(TicketFlowProgress::isWithinEditWindow($rules[0], $rules, $progress));
        $this->assertTrue(TicketFlowProgress::isWithinEditWindow($rules[1], $rules, $progress));
    }

    public function test_locking_one_view_does_not_block_another_view_of_the_same_ticket(): void
    {
        config(['locks.enabled' => true, 'cache.default' => 'array']);
        Cache::flush();

        $firstView = ResourceLock::acquire('ticket.vista', '42:1', 'user.one');
        $otherView = ResourceLock::acquire('ticket.vista', '42:4', 'user.two');
        $sameView = ResourceLock::acquire('ticket.vista', '42:1', 'user.three');

        $this->assertTrue($firstView['success']);
        $this->assertTrue($otherView['success']);
        $this->assertFalse($sameView['success']);
    }

    public function test_continue_resolves_the_next_view_only_when_authorized_and_unlocked(): void
    {
        config(['locks.enabled' => true, 'cache.default' => 'array']);
        Cache::flush();

        $rules = new Collection([
            (object) ['idflujoregla' => 1, 'vista_idvista' => 1],
            (object) ['idflujoregla' => 2, 'vista_idvista' => 2],
            (object) ['idflujoregla' => 3, 'vista_idvista' => 3],
        ]);
        $controller = app(TicketsController::class);
        $method = new \ReflectionMethod(TicketsController::class, 'resolveNextAvailableRule');

        $nextRule = $method->invoke($controller, $rules[0], $rules, [1 => 'completado'], [1, 2, 3], false, 42, 'user.one');
        $this->assertSame(2, (int) $nextRule->vista_idvista);

        $unauthorizedNextRule = $method->invoke($controller, $rules[0], $rules, [1 => 'completado'], [1], false, 42, 'user.one');
        $this->assertNull($unauthorizedNextRule);

        $nextSequentialRule = $method->invoke(
            $controller,
            $rules[1],
            $rules,
            [1 => 'completado', 2 => 'atendiendo'],
            [1, 2, 3],
            false,
            42,
            'user.one'
        );
        $this->assertSame(3, (int) $nextSequentialRule->vista_idvista);

        $blockedSequentialRule = $method->invoke(
            $controller,
            $rules[1],
            $rules,
            [],
            [1, 2, 3],
            false,
            43,
            'user.one'
        );
        $this->assertNull($blockedSequentialRule);

        ResourceLock::acquire('ticket.vista', '42:2', 'user.two');
        $lockedNextRule = $method->invoke($controller, $rules[0], $rules, [1 => 'completado'], [1, 2, 3], false, 42, 'user.one');
        $this->assertNull($lockedNextRule);
    }
}
