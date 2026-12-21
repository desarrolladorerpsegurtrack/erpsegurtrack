<?php

namespace App\Services;

use App\Support\ErpAuthSession;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TicketViewNotificationService
{
    public const NOTIFICATION_TYPE = 'App\\Notifications\\TicketViewNotification';

    public function __construct(private readonly TicketsService $ticketsService)
    {
    }

    /**
     * @return array{users:array<int,string>,payload:array<string,mixed>}
     */
    public function notifyUsersForView(int $ticketId, int $vistaId, string $vistaName): array
    {
        $vistaName = trim($vistaName) !== '' ? trim($vistaName) : 'Vista ' . $vistaId;
        $clientName = $this->resolveTicketClientLabel($ticketId);
        $urlParameters = [
            'ticketId' => $ticketId,
            'vistaId' => $vistaId,
        ];
        if ($vistaId === 2) {
            $urlParameters['return_to'] = 'dispatch';
        }

        $payload = [
            'titulo' => 'GESTIÓN #' . $ticketId,
            'mensaje' => "Tienes pendiente atender {$vistaName} para el cliente {$clientName}",
            'ticket_id' => $ticketId,
            'vista_id' => $vistaId,
            'vista_nombre' => $vistaName,
            'cliente' => $clientName,
            'url' => route('modules.tickets.show.vista', $urlParameters),
        ];
        $data = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $now = Carbon::now();
        $targetUsers = $this->targetUsersForView($vistaId);

        foreach ($targetUsers as $username) {
            $existing = DB::table('notificaciones')
                ->where('notifiable_id', $username)
                ->where('type', self::NOTIFICATION_TYPE)
                ->get()
                ->first(function ($row) use ($ticketId, $vistaId): bool {
                    $rowData = is_string($row->data)
                        ? json_decode($row->data, true)
                        : (array) $row->data;
                    if (!is_array($rowData)) {
                        return false;
                    }

                    return (int) ($rowData['ticket_id'] ?? 0) === $ticketId
                        && (int) ($rowData['vista_id'] ?? 0) === $vistaId;
                });

            if ($existing) {
                DB::table('notificaciones')
                    ->where('id', $existing->id)
                    ->update([
                        'data' => $data,
                        'read_at' => null,
                        'updated_at' => $now,
                    ]);
                continue;
            }

            DB::table('notificaciones')->insert([
                'id' => (string) Str::uuid(),
                'type' => self::NOTIFICATION_TYPE,
                'notifiable_type' => 'App\\Models\\User',
                'notifiable_id' => $username,
                'data' => $data,
                'read_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return [
            'users' => $targetUsers,
            'payload' => $payload,
        ];
    }

    public function markViewNotificationsAsRead(int $ticketId, int $vistaId): void
    {
        $notificationIds = DB::table('notificaciones')
            ->where('type', self::NOTIFICATION_TYPE)
            ->get(['id', 'data'])
            ->filter(function ($row) use ($ticketId, $vistaId): bool {
                $data = is_string($row->data) ? json_decode($row->data, true) : (array) $row->data;

                return is_array($data)
                    && (int) ($data['ticket_id'] ?? 0) === $ticketId
                    && (int) ($data['vista_id'] ?? 0) === $vistaId;
            })
            ->pluck('id')
            ->all();

        if ($notificationIds === []) {
            return;
        }

        DB::table('notificaciones')
            ->whereIn('id', $notificationIds)
            ->whereNull('read_at')
            ->update(['read_at' => Carbon::now()]);
    }

    /**
     * @return array<int,string>
     */
    private function targetUsersForView(int $vistaId): array
    {
        $activeUsernames = DB::table('usuario')
            ->where('estado', '1')
            ->pluck('usuario');
        $targetUsers = [];

        foreach ($activeUsernames as $username) {
            $authData = ErpAuthSession::calculateAuthForUser((string) $username);
            if (!$authData) {
                continue;
            }

            $context = $this->ticketsService->resolveAuthContext($authData);
            if (!$context['isAdmin'] && !in_array($vistaId, $context['allowedVistaIds'], true)) {
                continue;
            }

            if ($vistaId === 2
                && !$context['isAdmin']
                && !in_array('almacen.despacho', $authData['modules'] ?? [], true)) {
                continue;
            }

            $targetUsers[] = (string) $username;
        }

        return array_values(array_unique($targetUsers));
    }

    private function resolveTicketClientLabel(int $ticketId): string
    {
        $ticket = DB::table('ticket')
            ->where('idticket', $ticketId)
            ->first(['pedidoReferencia']);
        $reference = trim((string) ($ticket->pedidoReferencia ?? ''));

        if ($reference === '') {
            return 'Sin cliente';
        }

        $client = DB::table('cotizacion as c')
            ->leftJoin('cliente as cli', 'cli.idcliente', '=', 'c.cliente_idcliente')
            ->where(function ($query) use ($reference): void {
                $query->where('c.nroCotizacion', $reference)
                    ->orWhere('c.batch_id', $reference);
            })
            ->selectRaw(
                "COALESCE(NULLIF(TRIM(cli.razonSocial), ''), NULLIF(TRIM(cli.nombreComercial), ''), c.cliente_idcliente, 'Sin cliente') as cliente_nombre"
            )
            ->first();

        return trim((string) ($client->cliente_nombre ?? '')) ?: 'Sin cliente';
    }
}
