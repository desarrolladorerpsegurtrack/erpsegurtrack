<?php

namespace Tests\Unit;

use App\Support\ErpPermission;
use PHPUnit\Framework\TestCase;

class ErpPermissionRouteResolutionTest extends TestCase
{
    public function test_resolves_expected_permission_key_from_route_name(): void
    {
        $cases = [
            'modules.personal' => 'personal',
            'modules.roles.edit' => 'roles',
            'modules.clientes.index' => 'clientes.cliente',
            'modules.clientes.credenciales.index' => 'clientes.credenciales',
            'modules.clientes.credenciales.crear-rapido' => 'clientes.credenciales',
            'modules.clientes.grupos.index' => 'clientes.grupo_cliente',
            'modules.almacen' => 'almacen.almacen',
            'modules.almacen.index' => 'almacen.almacen',
            'modules.almacen.nota-salida.index' => 'almacen.nota_salida',
            'modules.almacen.despacho.index' => 'almacen.despacho',
            'modules.lineas-chips.plan-telefonico.index' => 'lineas_chips.plan_telefonico',
            'modules.lineas-chips.plan-telefonico.store' => 'lineas_chips.plan_telefonico',
            'modules.vehiculos.index' => 'vehiculos',
            'modules.dispositivo-cliente.index' => 'dispositivo_cliente',
            'modules.vehiculos.edit' => 'vehiculos',
            'modules.vehiculos.componentes.index' => 'vehiculos',
            'modules.vehiculos.componentes.store' => 'vehiculos',
            'modules.vehiculos.componentes.update' => 'vehiculos',
            'modules.cuentasporcobrar.index' => 'cuentasporcobrar',
            'modules.cuentasporpagar.index' => 'cuentasporpagar',
            'modules.finanzas.estado-cuenta.index' => 'finanzas.estado_cuenta',
            'modules.finanzas.bancos.index' => 'finanzas.bancos',
            'modules.finanzas.nota-creditos.index' => 'finanzas.nota_creditos',
            'modules.servicio-cliente.index' => 'servicio_cliente',
            'modules.servicio-cliente.export' => 'servicio_cliente',
            'modules.configuracion.estados.index' => 'configuracion.estado',
            'modules.configuracion.tipos-contacto.index' => 'configuracion.tipo_contacto',
            'modules.configuracion.ubigeos.index' => 'configuracion.ubigeo',
            'modules.configuracion.cargos.index' => 'configuracion.cargo',
            'modules.configuracion.auditoria.index' => 'configuracion.auditoria',
            'modules.configuracion' => 'configuracion',
            'modules.ventas' => 'ventas.planes_servicios',
            'modules.ventas.cotizaciones.index' => 'ventas.cotizaciones',
            'modules.ventas.cotizaciones.crear' => 'ventas.cotizaciones',
            'modules.cuentasporcobrar.quotations.approve' => 'cuentasporcobrar',
            'modules.cuentasporcobrar.quotations.anular' => 'ventas.cotizaciones',
        ];

        foreach ($cases as $routeName => $expectedPermissionKey) {
            $this->assertSame(
                $expectedPermissionKey,
                ErpPermission::resolvePermissionKeyFromRouteName($routeName)
            );
        }
    }

    public function test_infers_expected_action_from_route_name_and_http_method(): void
    {
        $this->assertSame('crear', ErpPermission::inferActionFromRouteName('modules.clientes.store', 'POST'));
        $this->assertSame('editar', ErpPermission::inferActionFromRouteName('modules.clientes.update', 'PUT'));
        $this->assertSame('eliminar', ErpPermission::inferActionFromRouteName('modules.clientes.destroy', 'DELETE'));
        $this->assertSame('ver', ErpPermission::inferActionFromRouteName('modules.clientes.export', 'GET'));
        $this->assertSame('exportar', ErpPermission::inferActionFromRouteName('modules.lineas-chips.plan-telefonico.export', 'GET'));
        $this->assertSame('exportar', ErpPermission::inferActionFromRouteName('modules.lineas-chips.plan-telefonico.export.post', 'POST'));
        $this->assertSame('ver', ErpPermission::inferActionFromRouteName('modules.vehiculos.index', 'GET'));
        $this->assertSame('ver', ErpPermission::inferActionFromRouteName('modules.vehiculos.componentes.index', 'GET'));
        $this->assertSame('crear', ErpPermission::inferActionFromRouteName('modules.vehiculos.componentes.store', 'POST'));
        $this->assertSame('editar', ErpPermission::inferActionFromRouteName('modules.vehiculos.componentes.update', 'POST'));
        $this->assertSame(
            'aprobar',
            ErpPermission::inferActionFromRouteName('modules.cuentasporcobrar.quotations.approve', 'POST')
        );
        $this->assertSame(
            'crear',
            ErpPermission::inferActionFromRouteName('modules.cuentasporcobrar.cobrar-servicios', 'POST')
        );
        $this->assertSame(
            'exportar',
            ErpPermission::inferActionFromRouteName('modules.cuentasporcobrar.quotations.export.post', 'POST')
        );
        $this->assertSame(
            'anular',
            ErpPermission::inferActionFromRouteName('modules.cuentasporcobrar.quotations.anular', 'POST')
        );
        $this->assertSame('editar', ErpPermission::inferActionFromRouteName('modules.clientes.lock', 'POST'));
        $this->assertSame('ver', ErpPermission::inferActionFromRouteName('modules.lineas-chips.detallesimcard.import.preview', 'POST'));
        $this->assertSame('ver', ErpPermission::inferActionFromRouteName('modules.lineas-chips.detallesimcard.import.process', 'POST'));
        $this->assertSame('ver', ErpPermission::inferActionFromRouteName('modules.lineas-chips.numeros-telefonico.import.preview', 'POST'));
        $this->assertSame('ver', ErpPermission::inferActionFromRouteName('modules.lineas-chips.numeros-telefonico.import.process', 'POST'));
        $this->assertSame('ver', ErpPermission::inferActionFromRouteName('modules.lineas-chips.simcard.import.preview', 'POST'));
        $this->assertSame('ver', ErpPermission::inferActionFromRouteName('modules.lineas-chips.simcard.import.process', 'POST'));
        $this->assertSame('ver', ErpPermission::inferActionFromRouteName('modules.lineas-chips.detallesimcard.preview.export', 'POST'));
        $this->assertSame('ver', ErpPermission::inferActionFromRouteName('modules.lineas-chips.detallesimcard.bulk-deactivate', 'POST'));
        $this->assertSame('ver', ErpPermission::inferActionFromRouteName('modules.lineas-chips.detallesimcard.bulk-deactivate.parse-file', 'POST'));
        $this->assertNull(ErpPermission::inferActionFromRouteName('home', 'GET'));
    }

    public function test_relation_context_uses_real_lineas_chips_primary_keys(): void
    {
        $context = \App\Support\RelationContext::resolveResourceContext('lineas_chips.detallesimcard');

        $this->assertNotNull($context);
        $this->assertSame('detallesimcard', $context['table']);
        $this->assertSame('iddetalleSimCard', $context['primaryKey']);

        $simContext = \App\Support\RelationContext::resolveResourceContext('lineas_chips.simcard');
        $this->assertNotNull($simContext);
        $this->assertSame('simcard', $simContext['table']);
        $this->assertSame('idsimCard', $simContext['primaryKey']);
    }

    public function test_import_routes_use_their_specific_solo_permission_key(): void
    {
        $this->assertSame(
            'lineas_chips.cargar_numeros_solo',
            ErpPermission::resolvePermissionKeyFromRouteName('modules.lineas-chips.numeros-telefonico.import.preview')
        );
        $this->assertSame(
            'lineas_chips.cargar_simcard_solo',
            ErpPermission::resolvePermissionKeyFromRouteName('modules.lineas-chips.simcard.import.process')
        );
    }

    public function test_normalizes_credenciales_permission_key(): void
    {
        $this->assertSame('clientes.credenciales', ErpPermission::normalizePermissionKey('clientes.credenciales'));
        $this->assertSame('clientes.credenciales', ErpPermission::normalizePermissionKey('clientes.credencial'));
    }

    public function test_plan_telefonico_is_a_granular_lineas_chips_permission(): void
    {
        $this->assertSame(
            'lineas_chips.plan_telefonico',
            ErpPermission::normalizePermissionKey('lineas-chips.plan-telefonico')
        );

        $matrix = \App\Support\RolePermissionMatrix::defaultMatrix();
        foreach (['ver', 'crear', 'editar', 'eliminar', 'exportar'] as $action) {
            $this->assertArrayHasKey($action, $matrix['lineas_chips.plan_telefonico']);
        }

        $this->assertSame(
            'modules.lineas-chips.plan-telefonico.index',
            ErpPermission::getDefaultRedirectRoute([
                'permissions' => ['lineas_chips.plan_telefonico' => ['ver']],
            ])
        );
    }

    public function test_tipo_cambio_has_only_ver_crear_editar_permissions_without_inheriting_inicio_access(): void
    {
        $matrix = \App\Support\RolePermissionMatrix::defaultMatrix();

        $this->assertSame(
            ['ver' => false, 'crear' => false, 'editar' => false],
            $matrix['tipo_cambio']
        );
        $this->assertArrayHasKey('inicio', $matrix);

        $selected = \App\Support\RolePermissionMatrix::extractSelectedPermissions([
            'tipo_cambio' => [
                'ver' => true,
                'crear' => true,
                'editar' => true,
                'eliminar' => true,
                'atender' => true,
                'exportar' => true,
            ],
        ]);
        $this->assertSame([
            ['modulo' => 'tipo_cambio', 'accion' => 'ver'],
            ['modulo' => 'tipo_cambio', 'accion' => 'crear'],
            ['modulo' => 'tipo_cambio', 'accion' => 'editar'],
        ], $selected);
    }

    public function test_regresar_permission_is_only_available_for_tickets(): void
    {
        $matrix = \App\Support\RolePermissionMatrix::defaultMatrix();

        $this->assertArrayHasKey('regresar', $matrix['tickets']);
        $this->assertArrayNotHasKey('regresar', $matrix['roles']);
        $this->assertSame('regresar', ErpPermission::normalizeAction('Regresar'));
        $this->assertSame('regresar', ErpPermission::inferActionFromRouteName('modules.tickets.regress', 'POST'));

        $selected = \App\Support\RolePermissionMatrix::extractSelectedPermissions([
            'tickets' => ['regresar' => true],
            'roles' => ['regresar' => true],
        ]);
        $this->assertSame([
            ['modulo' => 'tickets', 'accion' => 'regresar'],
        ], $selected);

        $stored = \App\Support\RolePermissionMatrix::matrixFromStoredPermissions([
            ['modulo' => 'inicio', 'accion' => 'ver'],
        ]);
        $this->assertFalse($stored['tipo_cambio']['ver']);
    }

    public function test_tipo_cambio_permission_is_separate_from_inicio(): void
    {
        $this->assertSame('tipo_cambio', ErpPermission::normalizePermissionKey('Tipo de cambio'));
        $this->assertContains('tipo_cambio', ErpPermission::allPermissionKeys());
        $this->assertSame(
            'tipo_cambio',
            ErpPermission::resolvePermissionKeyFromRouteName('modules.tipo-cambio.index')
        );
        $this->assertSame('crear', ErpPermission::inferActionFromRouteName('modules.tipo-cambio.store', 'POST'));
        $this->assertSame('ver', ErpPermission::inferActionFromRouteName('modules.tipo-cambio.sync-today', 'POST'));
        $this->assertSame('editar', ErpPermission::inferActionFromRouteName('modules.tipo-cambio.update', 'PATCH'));
        $this->assertSame(
            'home',
            ErpPermission::getDefaultRedirectRoute([
                'permissions' => ['tipo_cambio' => ['ver']],
            ])
        );
        $this->assertSame(
            'modules.personal',
            ErpPermission::getDefaultRedirectRoute([
                'permissions' => [
                    'tipo_cambio' => ['ver'],
                    'personal' => ['ver'],
                ],
            ])
        );
        $this->assertSame('home', ErpPermission::getDefaultRedirectRoute([
            'permissions' => ['inicio' => ['ver']],
        ]));
    }

    public function test_normalizes_cuentasporcobrar_permission_key(): void
    {
        $this->assertSame('cuentasporcobrar', ErpPermission::normalizePermissionKey('cuentasporcobrar'));
        $this->assertSame('cuentasporcobrar', ErpPermission::normalizePermissionKey('cuentas-por-cobrar'));
        $this->assertSame('cuentasporcobrar', ErpPermission::normalizePermissionKey('cuenta por cobrar'));
        $this->assertSame('cuentasporcobrar', ErpPermission::normalizePermissionKey('cuentasporcobrar.index'));
        $this->assertSame('cuentasporcobrar', ErpPermission::normalizePermissionKey('cuentas-por-cobrar.ver'));
    }

    public function test_cuentasporcobrar_matrix_offers_approval_instead_of_delete(): void
    {
        $matrix = \App\Support\RolePermissionMatrix::defaultMatrix();

        $this->assertArrayHasKey('aprobar', $matrix['cuentasporcobrar']);
        $this->assertArrayNotHasKey('anular', $matrix['cuentasporcobrar']);
        $this->assertArrayNotHasKey('eliminar', $matrix['cuentasporcobrar']);

        $selected = \App\Support\RolePermissionMatrix::extractSelectedPermissions([
            'cuentasporcobrar' => ['aprobar' => true, 'eliminar' => true],
        ]);

        $this->assertContains(
            ['modulo' => 'cuentasporcobrar', 'accion' => 'aprobar'],
            $selected
        );
        $this->assertNotContains(
            ['modulo' => 'cuentasporcobrar', 'accion' => 'eliminar'],
            $selected
        );
    }

    public function test_normalizes_dar_de_baja_action_and_route(): void
    {
        $this->assertSame('dar_de_baja', ErpPermission::normalizeAction('Dar de baja'));
        $this->assertSame('dar_de_baja', ErpPermission::inferActionFromRouteName(
            'modules.cuentasporcobrar.dar-de-baja-servicios',
            'POST'
        ));
    }

    public function test_normalizes_cuentasporpagar_permission_key(): void
    {
        $this->assertSame('cuentasporpagar', ErpPermission::normalizePermissionKey('cuentasporpagar'));
        $this->assertSame('cuentasporpagar', ErpPermission::normalizePermissionKey('cuentas-por-pagar'));
        $this->assertSame('cuentasporpagar', ErpPermission::normalizePermissionKey('cuenta por pagar'));
        $this->assertSame('cuentasporpagar', ErpPermission::normalizePermissionKey('cuentasporpagar.index'));
        $this->assertSame('cuentasporpagar', ErpPermission::normalizePermissionKey('cuentas-por-pagar.ver'));
    }

    public function test_normalizes_almacen_leaf_permission_key(): void
    {
        $this->assertSame('almacen.almacen', ErpPermission::normalizePermissionKey('almacen.almacen'));
        $this->assertSame('almacen.despacho', ErpPermission::normalizePermissionKey('almacen.despacho'));

        $matrix = \App\Support\RolePermissionMatrix::defaultMatrix();
        $this->assertSame(
            ['ver' => false, 'crear' => false, 'exportar' => false],
            $matrix['almacen.despacho']
        );

        $selected = \App\Support\RolePermissionMatrix::extractSelectedPermissions([
            'almacen.despacho' => ['ver' => true, 'crear' => true, 'editar' => true],
        ]);
        $this->assertSame([
            ['modulo' => 'almacen.despacho', 'accion' => 'ver'],
            ['modulo' => 'almacen.despacho', 'accion' => 'crear'],
        ], $selected);
    }

    public function test_normalizes_dispositivo_cliente_permission_key(): void
    {
        $this->assertSame('dispositivo_cliente', ErpPermission::normalizePermissionKey('vehiculos.dispositivo_cliente'));
        $this->assertSame('dispositivo_cliente', ErpPermission::normalizePermissionKey('vehiculos.dispositivo-cliente'));
        $this->assertSame('dispositivo_cliente', ErpPermission::normalizePermissionKey('vehiculos.dispositivo cliente'));
        $this->assertSame('dispositivo_cliente', ErpPermission::normalizePermissionKey('dispositivo_cliente'));
        $this->assertSame('dispositivo_cliente', ErpPermission::normalizePermissionKey('dispositivo-cliente'));
        $this->assertSame('dispositivo_cliente', ErpPermission::normalizePermissionKey('dispositivo cliente'));
    }

    public function test_normalizes_lineas_chips_cargar_y_bajar_numeros_permission_keys(): void
    {
        $this->assertSame('lineas_chips.cargar_numeros', ErpPermission::normalizePermissionKey('lineas_chips.cargar_numeros'));
        $this->assertSame('lineas_chips.cargar_numeros', ErpPermission::normalizePermissionKey('lineas-chips.cargar-numeros'));
        $this->assertSame('lineas_chips.cargar_numeros', ErpPermission::normalizePermissionKey('cargar_numeros'));
        $this->assertSame('lineas_chips.cargar_numeros', ErpPermission::normalizePermissionKey('cargar-numeros'));
        $this->assertSame('lineas_chips.bajar_numeros', ErpPermission::normalizePermissionKey('lineas_chips.bajar_numeros'));
        $this->assertSame('lineas_chips.bajar_numeros', ErpPermission::normalizePermissionKey('lineas-chips.bajar-numeros'));
        $this->assertSame('lineas_chips.bajar_numeros', ErpPermission::normalizePermissionKey('bajar_numeros'));
        $this->assertSame('lineas_chips.bajar_numeros', ErpPermission::normalizePermissionKey('bajar-numeros'));
    }

    public function test_lineas_chips_cargar_y_bajar_numeros_are_ver_only_in_permission_matrix(): void
    {
        $matrix = \App\Support\RolePermissionMatrix::defaultMatrix();

        $this->assertArrayHasKey('lineas_chips.cargar_numeros', $matrix);
        $this->assertArrayHasKey('lineas_chips.bajar_numeros', $matrix);
        $this->assertSame(['ver' => false, 'exportar' => false], $matrix['lineas_chips.cargar_numeros']);
        $this->assertSame(['ver' => false, 'exportar' => false], $matrix['lineas_chips.bajar_numeros']);

        $stored = [
            ['modulo' => 'lineas_chips.cargar_numeros', 'accion' => 'crear'],
            ['modulo' => 'lineas_chips.bajar_numeros', 'accion' => 'editar'],
            ['modulo' => 'lineas_chips.cargar_numeros', 'accion' => 'ver'],
        ];

        $mapped = \App\Support\RolePermissionMatrix::matrixFromStoredPermissions($stored);
        $this->assertSame(['ver' => true, 'exportar' => false], $mapped['lineas_chips.cargar_numeros']);
        $this->assertSame(['ver' => false, 'exportar' => false], $mapped['lineas_chips.bajar_numeros']);
    }

    public function test_validate_dependencies_requires_detallesimcard_ver_before_cargar_o_bajar_numeros(): void
    {
        $error = \App\Support\RolePermissionMatrix::validateDependencies([
            ['modulo' => 'lineas_chips.cargar_numeros', 'accion' => 'ver'],
        ]);

        $this->assertStringContainsString('Para asignar permisos de Cargar números o Bajar números debes dar primero permisos de Asignación SimCard: Ver.', $error);

        $errorWithOtherLineas = \App\Support\RolePermissionMatrix::validateDependencies([
            ['modulo' => 'lineas_chips.numero_telefonico', 'accion' => 'ver'],
            ['modulo' => 'lineas_chips.cargar_numeros', 'accion' => 'ver'],
        ]);

        $this->assertStringContainsString('Para asignar permisos de Cargar números o Bajar números debes dar primero permisos de Asignación SimCard: Ver.', $errorWithOtherLineas);

        $this->assertNull(\App\Support\RolePermissionMatrix::validateDependencies([
            ['modulo' => 'lineas_chips.detallesimcard', 'accion' => 'ver'],
            ['modulo' => 'lineas_chips.cargar_numeros', 'accion' => 'ver'],
        ]));
    }

    public function test_expand_permission_keys_does_not_inherit_vehicle_device_access_from_parent_vehicle_permission(): void
    {
        $this->assertSame(['vehiculos'], ErpPermission::expandPermissionKeys('vehiculos'));
    }
}
