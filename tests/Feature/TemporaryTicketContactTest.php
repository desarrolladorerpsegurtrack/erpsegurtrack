<?php

namespace Tests\Feature;

use App\Http\Controllers\TicketsController;
use ReflectionMethod;
use Tests\TestCase;

class TemporaryTicketContactTest extends TestCase
{
    public function test_temporary_contact_reference_is_resolved_only_from_ticket_drafts(): void
    {
        $method = new ReflectionMethod(TicketsController::class, 'resolveTemporaryTicketContactReference');
        $method->setAccessible(true);
        $controller = app(TicketsController::class);
        $tempId = 'tmp_123e4567-e89b-12d3-a456-426614174000';
        $tempData = [
            'contactos_temporales' => [[
                'tempId' => $tempId,
                'tipoContacto_idtipoContacto' => 3,
            ]],
        ];

        $this->assertSame(
            $tempId,
            $method->invoke($controller, $tempId, $tempData, ['*'])
        );
        $this->assertNull(
            $method->invoke($controller, $tempId, $tempData, [1])
        );
    }

    public function test_temporary_contact_references_are_replaced_once(): void
    {
        $method = new ReflectionMethod(TicketsController::class, 'replaceTemporaryTicketContactReferences');
        $method->setAccessible(true);
        $controller = app(TicketsController::class);
        $tempId = 'tmp_123e4567-e89b-12d3-a456-426614174000';

        $result = $method->invoke($controller, [
            'contacto_general_id' => $tempId,
            'vehiculo_programacion' => [
                10 => [
                    0 => ['contacto_idcontacto' => $tempId],
                ],
            ],
            'contactos_temporales' => [['tempId' => $tempId]],
        ], [$tempId => 987]);

        $this->assertSame(987, (int) $result['contacto_general_id']);
        $this->assertSame(987, (int) $result['vehiculo_programacion'][10][0]['contacto_idcontacto']);
        $this->assertSame([['tempId' => $tempId]], $result['contactos_temporales']);
    }

    public function test_temporary_contact_references_are_replaced_in_accessory_installation_view_eight(): void
    {
        $method = new ReflectionMethod(TicketsController::class, 'replaceTemporaryTicketContactReferences');
        $method->setAccessible(true);
        $controller = app(TicketsController::class);
        $tempId = 'tmp_123e4567-e89b-12d3-a456-426614174000';

        $result = $method->invoke($controller, [
            'operation_13' => [
                'view_8' => [
                    'location' => ['contacto_idcontacto' => $tempId],
                    'assignments' => [[
                        'vehicle_programming' => ['contacto_idcontacto' => $tempId],
                    ]],
                ],
            ],
            'contactos_temporales' => [['tempId' => $tempId]],
        ], [$tempId => 987]);

        $this->assertSame(
            987,
            (int) $result['operation_13']['view_8']['location']['contacto_idcontacto']
        );
        $this->assertSame(
            987,
            (int) $result['operation_13']['view_8']['assignments'][0]['vehicle_programming']['contacto_idcontacto']
        );
    }
}
