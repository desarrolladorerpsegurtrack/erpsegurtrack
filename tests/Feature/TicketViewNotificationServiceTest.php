<?php

namespace Tests\Feature;

use App\Services\TicketsService;
use App\Services\TicketViewNotificationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TicketViewNotificationServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createSchema();
        $this->createAuthorizedUser('vista-3', 3, '1');
        $this->createAuthorizedUser('vista-4', 4, '1');
        $this->createAuthorizedUser('vista-3-inactivo', 3, '0');
        $this->createAuthorizedUser('despacho', 2, '1', true);
        $this->createAuthorizedUser('vista-2-only', 2, '1');

        DB::table('ticket')->insert([
            'idticket' => 77,
            'pedidoReferencia' => 'COT-77',
        ]);
        DB::table('ticket')->insert([
            'idticket' => 88,
            'pedidoReferencia' => 'COT-88',
        ]);
        DB::table('ticket')->insert([
            'idticket' => 99,
            'pedidoReferencia' => 'COT-99',
        ]);
        DB::table('cliente')->insert([
            'idcliente' => 'CLI-77',
            'razonSocial' => 'MARBEGONSA E.I.R.L.',
            'nombreComercial' => null,
        ]);
        DB::table('cotizacion')->insert([
            'nroCotizacion' => 'COT-77',
            'batch_id' => null,
            'cliente_idcliente' => 'CLI-77',
        ]);
    }

    public function test_notifies_only_active_users_with_permission_for_the_view(): void
    {
        $service = new TicketViewNotificationService(new TicketsService());

        $notification = $service->notifyUsersForView(77, 3, 'Vista 3');

        $this->assertSame(['vista-3'], $notification['users']);
        $this->assertSame(1, DB::table('notificaciones')->count());

        $row = DB::table('notificaciones')->first();
        $payload = json_decode($row->data, true);

        $this->assertSame('vista-3', $row->notifiable_id);
        $this->assertSame(77, $payload['ticket_id']);
        $this->assertSame(3, $payload['vista_id']);
        $this->assertSame('MARBEGONSA E.I.R.L.', $payload['cliente']);
        $this->assertSame(
            'Tienes pendiente atender Vista 3 para el cliente MARBEGONSA E.I.R.L.',
            $payload['mensaje']
        );
        $this->assertStringContainsString('/modulos/tickets/77/vistas/3', $payload['url']);
    }

    public function test_reopens_the_same_notification_instead_of_creating_a_duplicate(): void
    {
        $service = new TicketViewNotificationService(new TicketsService());
        $service->notifyUsersForView(88, 3, 'Vista 3');

        DB::table('notificaciones')->update(['read_at' => Carbon::now()]);
        $service->notifyUsersForView(88, 3, 'Vista 3');

        $this->assertSame(1, DB::table('notificaciones')->count());
        $this->assertNull(DB::table('notificaciones')->value('read_at'));
    }

    public function test_mark_all_as_read_hides_ticket_view_notifications(): void
    {
        $service = new TicketViewNotificationService(new TicketsService());
        $service->notifyUsersForView(99, 3, 'Vista 3');

        $this->withSession([
            'erp_auth' => ['usuario' => 'vista-3'],
        ])
            ->post(route('api.notificaciones.read_all'))
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertNotNull(DB::table('notificaciones')->value('read_at'));
    }

    public function test_completing_a_view_marks_its_notifications_as_read_for_all_users(): void
    {
        $service = new TicketViewNotificationService(new TicketsService());
        $service->notifyUsersForView(99, 3, 'Vista 3');
        $service->notifyUsersForView(99, 4, 'Vista 4');

        $service->markViewNotificationsAsRead(99, 3);

        $vista3Notification = DB::table('notificaciones')
            ->where('notifiable_id', 'vista-3')
            ->first();
        $vista4Notification = DB::table('notificaciones')
            ->where('notifiable_id', 'vista-4')
            ->first();

        $this->assertNotNull($vista3Notification->read_at);
        $this->assertNull($vista4Notification->read_at);
    }

    public function test_dispatch_view_requires_both_view_and_dispatch_permissions(): void
    {
        $service = new TicketViewNotificationService(new TicketsService());

        $notification = $service->notifyUsersForView(77, 2, 'Despacho');

        $this->assertSame(['despacho'], $notification['users']);
        $this->assertSame(
            'Tienes pendiente atender Despacho para el cliente MARBEGONSA E.I.R.L.',
            $notification['payload']['mensaje']
        );
        $this->assertStringContainsString(
            '/modulos/tickets/77/vistas/2?return_to=dispatch',
            $notification['payload']['url']
        );
    }

    private function createSchema(): void
    {
        Schema::create('usuario', function (Blueprint $table): void {
            $table->string('usuario')->primary();
            $table->string('estado');
            $table->string('personal_dniPersonal')->nullable();
        });
        Schema::create('rol', function (Blueprint $table): void {
            $table->increments('idrol');
            $table->string('nombre');
        });
        Schema::create('detallerol', function (Blueprint $table): void {
            $table->string('usuario_usuario');
            $table->unsignedInteger('rol_idrol');
        });
        Schema::create('inforol', function (Blueprint $table): void {
            $table->unsignedInteger('rol_idrol');
            $table->string('modulo')->nullable();
            $table->string('accion')->nullable();
        });
        Schema::create('notificaciones', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('type');
            $table->string('notifiable_type');
            $table->string('notifiable_id');
            $table->text('data');
            $table->dateTime('read_at')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
        });
        Schema::create('ticket', function (Blueprint $table): void {
            $table->increments('idticket');
            $table->string('pedidoReferencia')->nullable();
        });
        Schema::create('cotizacion', function (Blueprint $table): void {
            $table->string('nroCotizacion')->nullable();
            $table->string('batch_id')->nullable();
            $table->string('cliente_idcliente')->nullable();
        });
        Schema::create('cliente', function (Blueprint $table): void {
            $table->string('idcliente')->primary();
            $table->string('razonSocial')->nullable();
            $table->string('nombreComercial')->nullable();
        });
    }

    private function createAuthorizedUser(
        string $username,
        int $vistaId,
        string $estado,
        bool $hasDispatchPermission = false
    ): void
    {
        $roleId = (int) DB::table('rol')->max('idrol') + 1;

        DB::table('usuario')->insert([
            'usuario' => $username,
            'estado' => $estado,
        ]);
        DB::table('rol')->insert([
            'idrol' => $roleId,
            'nombre' => 'Rol vista ' . $vistaId,
        ]);
        DB::table('detallerol')->insert([
            'usuario_usuario' => $username,
            'rol_idrol' => $roleId,
        ]);
        $permissions = [
            [
                'rol_idrol' => $roleId,
                'modulo' => 'ticket.vista.' . $vistaId,
                'accion' => 'ver',
            ],
        ];
        if ($hasDispatchPermission) {
            $permissions[] = [
                'rol_idrol' => $roleId,
                'modulo' => 'almacen.despacho',
                'accion' => 'ver',
            ];
        }
        DB::table('inforol')->insert($permissions);
    }
}
