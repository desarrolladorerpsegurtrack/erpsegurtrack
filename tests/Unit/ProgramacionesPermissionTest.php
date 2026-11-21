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

    public function test_programaciones_permissions_offer_crud_and_view_only_calendar_access(): void
    {
        $matrix = RolePermissionMatrix::defaultMatrix();

        foreach (['ver', 'crear', 'editar', 'eliminar'] as $action) {
            $this->assertArrayHasKey($action, $matrix['programaciones.operaciones']);
        }
        $this->assertSame(['ver' => false, 'exportar' => false], $matrix['programaciones.calendario']);
    }
}
