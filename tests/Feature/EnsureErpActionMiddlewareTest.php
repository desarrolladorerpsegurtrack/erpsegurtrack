<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureErpAction;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class EnsureErpActionMiddlewareTest extends TestCase
{
    public function test_allows_access_with_exact_granular_permission(): void
    {
        $response = $this->runMiddleware(
            routeName: 'modules.clientes.grupos.index',
            method: 'GET',
            authData: [
                'roles' => ['operador'],
                'modules' => ['clientes'],
                'permissions' => [
                    'clientes' => ['ver'],
                    'clientes.grupo_cliente' => ['ver'],
                ],
            ],
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_plan_telefonico_routes_require_its_own_granular_permission(): void
    {
        $response = $this->runMiddleware(
            routeName: 'modules.lineas-chips.plan-telefonico.store',
            method: 'POST',
            authData: [
                'roles' => ['operador'],
                'modules' => ['lineas_chips'],
                'permissions' => [
                    'lineas_chips.plan_telefonico' => ['crear'],
                ],
            ],
        );

        $this->assertSame(200, $response->getStatusCode());

        $this->assertForbidden(function (): void {
            $this->runMiddleware(
                routeName: 'modules.lineas-chips.plan-telefonico.store',
                method: 'POST',
                authData: [
                    'roles' => ['operador'],
                    'modules' => ['lineas_chips'],
                    'permissions' => [
                        'lineas_chips.numero_telefonico' => ['crear'],
                    ],
                ],
            );
        });
    }

    public function test_denies_access_when_only_sibling_granular_permission_exists(): void
    {
        $this->assertForbidden(function (): void {
            $this->runMiddleware(
                routeName: 'modules.clientes.index',
                method: 'GET',
                authData: [
                    'roles' => ['operador'],
                    'modules' => ['clientes'],
                    'permissions' => [
                        'clientes' => ['ver'],
                        'clientes.grupo_cliente' => ['ver'],
                    ],
                ],
            );
        });
    }

    public function test_allows_admin_bypass_even_without_explicit_permissions(): void
    {
        $response = $this->runMiddleware(
            routeName: 'modules.configuracion.ubigeos.destroy',
            method: 'DELETE',
            authData: [
                'roles' => ['admin'],
                'modules' => [],
                'permissions' => [],
            ],
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_denies_unresolvable_modules_route_name(): void
    {
        $this->assertForbidden(function (): void {
            $this->runMiddleware(
                routeName: 'modules.inventario.index',
                method: 'GET',
                authData: [
                    'roles' => ['operador'],
                    'modules' => ['inventario'],
                    'permissions' => [
                        'inventario' => ['ver'],
                    ],
                ],
            );
        });
    }

    public function test_allows_parent_permission_fallback_when_no_granular_keys_exist(): void
    {
        $response = $this->runMiddleware(
            routeName: 'modules.clientes.create',
            method: 'GET',
            authData: [
                'roles' => ['operador'],
                'modules' => ['clientes'],
                'permissions' => [
                    'clientes' => ['ver', 'crear'],
                ],
            ],
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_allows_import_preview_route_for_lineas_chips_detallesimcard_viewers(): void
    {
        $response = $this->runMiddleware(
            routeName: 'modules.lineas-chips.detallesimcard.import.preview',
            method: 'POST',
            authData: [
                'roles' => ['operador'],
                'modules' => ['lineas_chips'],
                'permissions' => [
                    'lineas_chips.detallesimcard' => ['ver'],
                ],
            ],
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    public function test_does_not_use_parent_fallback_when_granular_keys_exist(): void
    {
        $this->assertForbidden(function (): void {
            $this->runMiddleware(
                routeName: 'modules.clientes.create',
                method: 'GET',
                authData: [
                    'roles' => ['operador'],
                    'modules' => ['clientes'],
                    'permissions' => [
                        'clientes' => ['ver', 'crear'],
                        'clientes.grupo_cliente' => ['ver', 'crear'],
                    ],
                ],
            );
        });
    }

    public function test_cxc_payment_requires_approve_permission(): void
    {
        $response = $this->runMiddleware(
            routeName: 'modules.cuentasporcobrar.quotations.approve',
            method: 'POST',
            authData: [
                'roles' => ['operador'],
                'permissions' => ['cuentasporcobrar' => ['ver', 'aprobar']],
            ],
        );

        $this->assertSame(200, $response->getStatusCode());

        $this->assertForbidden(function (): void {
            $this->runMiddleware(
                routeName: 'modules.cuentasporcobrar.quotations.approve',
                method: 'POST',
                authData: [
                    'roles' => ['operador'],
                    'permissions' => ['cuentasporcobrar' => ['ver']],
                ],
            );
        });
    }

    public function test_cxc_service_payments_require_create_not_approve_permission(): void
    {
        $response = $this->runMiddleware(
            routeName: 'modules.cuentasporcobrar.cobrar-servicios',
            method: 'POST',
            authData: [
                'roles' => ['operador'],
                'permissions' => ['cuentasporcobrar' => ['ver', 'crear']],
            ],
        );

        $this->assertSame(200, $response->getStatusCode());

        $this->assertForbidden(function (): void {
            $this->runMiddleware(
                routeName: 'modules.cuentasporcobrar.cobrar-servicios',
                method: 'POST',
                authData: [
                    'roles' => ['operador'],
                    'permissions' => ['cuentasporcobrar' => ['ver', 'aprobar']],
                ],
            );
        });
    }

    public function test_cxc_export_post_requires_export_permission(): void
    {
        $response = $this->runMiddleware(
            routeName: 'modules.cuentasporcobrar.quotations.export.post',
            method: 'POST',
            authData: [
                'roles' => ['operador'],
                'permissions' => ['cuentasporcobrar' => ['ver', 'exportar']],
            ],
        );

        $this->assertSame(200, $response->getStatusCode());

        $this->assertForbidden(function (): void {
            $this->runMiddleware(
                routeName: 'modules.cuentasporcobrar.quotations.export.post',
                method: 'POST',
                authData: [
                    'roles' => ['operador'],
                    'permissions' => ['cuentasporcobrar' => ['ver']],
                ],
            );
        });
    }

    public function test_ticket_regression_requires_regresar_instead_of_crear_permission(): void
    {
        $response = $this->runMiddleware(
            routeName: 'modules.tickets.regress',
            method: 'POST',
            authData: [
                'roles' => ['operador'],
                'modules' => ['tickets'],
                'permissions' => ['tickets' => ['ver', 'regresar']],
            ],
        );

        $this->assertSame(200, $response->getStatusCode());

        $this->assertForbidden(function (): void {
            $this->runMiddleware(
                routeName: 'modules.tickets.regress',
                method: 'POST',
                authData: [
                    'roles' => ['operador'],
                    'modules' => ['tickets'],
                    'permissions' => ['tickets' => ['ver', 'crear']],
                ],
            );
        });
    }

    public function test_ticket_flow_permission_allows_read_routes_but_not_workflow_actions(): void
    {
        $authData = [
            'roles' => ['supervisor'],
            'modules' => ['tickets'],
            'permissions' => ['tickets' => ['ver_flujo']],
        ];

        foreach ([
            'modules.tickets',
            'modules.tickets.show.vista',
            'modules.tickets.available-views',
            'modules.tickets.flow-status',
        ] as $routeName) {
            try {
                $response = $this->runMiddleware(
                    routeName: $routeName,
                    method: 'GET',
                    authData: $authData,
                );
            } catch (HttpException $exception) {
                $this->fail($routeName . ': ' . $exception->getMessage());
            }

            $this->assertSame(200, $response->getStatusCode(), $routeName);
        }

        foreach ([
            'modules.tickets.store',
            'modules.tickets.advance',
            'modules.tickets.cancel',
            'modules.tickets.regress',
        ] as $routeName) {
            $this->assertForbidden(function () use ($authData, $routeName): void {
                $this->runMiddleware(
                    routeName: $routeName,
                    method: 'POST',
                    authData: $authData,
                );
            });
        }

        $this->assertForbidden(function () use ($authData): void {
            $this->runMiddleware(
                routeName: 'modules.tickets.create',
                method: 'GET',
                authData: $authData,
            );
        });
    }

    public function test_service_deactivation_requires_dar_de_baja_permission(): void
    {
        $response = $this->runMiddleware(
            routeName: 'modules.cuentasporcobrar.dar-de-baja-servicios',
            method: 'POST',
            authData: [
                'roles' => ['operador'],
                'permissions' => ['cuentasporcobrar' => ['ver', 'dar_de_baja']],
            ],
        );

        $this->assertSame(200, $response->getStatusCode());

        $this->assertForbidden(function (): void {
            $this->runMiddleware(
                routeName: 'modules.cuentasporcobrar.dar-de-baja-servicios',
                method: 'POST',
                authData: [
                    'roles' => ['operador'],
                    'permissions' => ['cuentasporcobrar' => ['ver']],
                ],
            );
        });
    }

    private function runMiddleware(
        string $routeName,
        string $method,
        array $authData,
        ?string $module = null,
        ?string $action = null
    ): HttpResponse {
        $middleware = new EnsureErpAction();
        $request = $this->makeRequest($routeName, $method, $authData);

        return $middleware->handle(
            $request,
            static fn () => new HttpResponse('ok', 200),
            $module,
            $action
        );
    }

    private function makeRequest(string $routeName, string $method, array $authData): Request
    {
        $request = Request::create('/test/' . $routeName, $method);

        $session = new Store('test', new ArraySessionHandler(120));
        $session->start();
        $session->put('erp_auth', $authData);
        $request->setLaravelSession($session);

        $route = new Route([$method], '/test/' . $routeName, [
            'uses' => static fn () => null,
        ]);
        $route->name($routeName);

        $request->setRouteResolver(static fn () => $route);

        return $request;
    }

    private function assertForbidden(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Se esperaba una excepcion HttpException con codigo 403.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }
}
