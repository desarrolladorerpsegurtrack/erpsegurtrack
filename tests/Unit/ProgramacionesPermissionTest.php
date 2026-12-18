<?php

namespace Tests\Unit;

use App\Support\ErpPermission;
use App\Support\RolePermissionMatrix;
use PHPUnit\Framework\TestCase;

class ProgramacionesPermissionTest extends TestCase
{
    public function test_programaciones_routes_resolve_to_independent_permissions(): void
    {
        $this->assertSame(
            'programaciones.operaciones',
            ErpPermission::resolvePermissionKeyFromRouteName('modules.programaciones.operaciones.index')
        );
        $this->assertSame(
            'programaciones.calendario',
            ErpPermission::resolvePermissionKeyFromRouteName('modules.programaciones.calendario.index')
        );
        $this->assertSame('programaciones.operaciones', ErpPermission::normalizePermissionKey('programaciones.operacion'));
    }

    public function test_operations_and_calendar_have_their_specific_action_permissions(): void
    {
        $matrix = RolePermissionMatrix::defaultMatrix();

        $this->assertSame(
            ['ver' => false, 'editar' => false, 'atender' => false],
            $matrix['programaciones.operaciones']
        );
        $this->assertSame(
            ['ver' => false, 'crear' => false, 'editar' => false],
            $matrix['programaciones.calendario']
        );
        $this->assertSame(
            'atender',
            ErpPermission::inferActionFromRouteName('modules.programaciones.operaciones.attend', 'POST')
        );

        $selected = RolePermissionMatrix::extractSelectedPermissions([
            'programaciones.calendario' => [
                'crear' => true,
                'editar' => true,
                'exportar' => true,
            ],
        ]);

        $this->assertSame([
            ['modulo' => 'programaciones.calendario', 'accion' => 'crear'],
            ['modulo' => 'programaciones.calendario', 'accion' => 'editar'],
        ], $selected);
    }

    public function test_atender_is_only_available_for_programaciones_operaciones(): void
    {
        $matrix = RolePermissionMatrix::defaultMatrix();

        $this->assertArrayHasKey('atender', $matrix['programaciones.operaciones']);
        $this->assertArrayNotHasKey('atender', $matrix['finanzas.estado_cuenta']);
        $this->assertArrayNotHasKey('atender', $matrix['lineas_chips.numero_dispositivo']);

        $selected = RolePermissionMatrix::extractSelectedPermissions([
            'programaciones.operaciones' => ['editar' => true, 'atender' => true],
            'finanzas.estado_cuenta' => ['atender' => true],
            'lineas_chips.numero_dispositivo' => ['atender' => true],
        ]);

        $this->assertSame([
            ['modulo' => 'programaciones.operaciones', 'accion' => 'editar'],
            ['modulo' => 'programaciones.operaciones', 'accion' => 'atender'],
        ], $selected);

        $stored = RolePermissionMatrix::matrixFromStoredPermissions([
            ['modulo' => 'programaciones.operaciones', 'accion' => 'editar'],
            ['modulo' => 'programaciones.operaciones', 'accion' => 'atender'],
            ['modulo' => 'finanzas.estado_cuenta', 'accion' => 'atender'],
        ]);

        $this->assertTrue($stored['programaciones.operaciones']['editar']);
        $this->assertTrue($stored['programaciones.operaciones']['atender']);
        $this->assertArrayNotHasKey('atender', $stored['finanzas.estado_cuenta']);
    }
}
