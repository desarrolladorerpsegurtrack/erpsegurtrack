<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Export\ExportableList;
use App\Services\TicketsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AlmacenDespachoController extends Controller
{
    use ExportableList;

    public function __construct(private readonly TicketsService $ticketsService)
    {
    }

    public function index(Request $request): View
    {
        $authData = $request->session()->get('erp_auth', []);
        $currentUser = (string) ($authData['usuario'] ?? 'anonimo');
        $roles = collect($authData['roles'] ?? [])
            ->map(fn ($role) => mb_strtolower(trim((string) $role)));
        $isAdmin = $roles->contains('admin');

        $latestVista1 = DB::table('historialflujo as vista1_history')
            ->select('vista1_history.ticket_idticket', DB::raw('MAX(vista1_history.idhistorialflujo) as historial_id'))
            ->where('vista1_history.vista_idvista', 1)
            ->groupBy('vista1_history.ticket_idticket');

        $latestDispatch = DB::table('historialflujo as dispatch_history')
            ->select('dispatch_history.ticket_idticket', DB::raw('MAX(dispatch_history.idhistorialflujo) as historial_id'))
            ->where('dispatch_history.vista_idvista', 2)
            ->groupBy('dispatch_history.ticket_idticket');

        $latestVista3 = DB::table('historialflujo as vista3_history')
            ->select('vista3_history.ticket_idticket', DB::raw('MAX(vista3_history.idhistorialflujo) as historial_id'))
            ->where('vista3_history.vista_idvista', 3)
            ->groupBy('vista3_history.ticket_idticket');

        $dispatchStatusExpression = "CASE
            WHEN LOWER(TRIM(COALESCE(dispatch.resultado, ''))) IN ('completado', 'finalizado') THEN 'Despachado'
            WHEN LOWER(TRIM(COALESCE(dispatch.resultado, ''))) = 'pendiente'
                AND LOWER(TRIM(COALESCE(dispatch.detalle, ''))) LIKE 'avance parcial:%' THEN 'Parcial'
            ELSE 'En proceso'
        END";

        $clientLabel = DB::table('cotizacion as c')
            ->leftJoin('cliente as cli', 'c.cliente_idcliente', '=', 'cli.idcliente')
            ->selectRaw("COALESCE(NULLIF(TRIM(cli.razonSocial), ''), NULLIF(TRIM(cli.nombreComercial), ''), c.cliente_idcliente, 'Sin cliente')")
            ->whereColumn('c.nroCotizacion', 't.pedidoReferencia')
            ->orWhereColumn('c.batch_id', 't.pedidoReferencia')
            ->orderBy('c.nroCotizacion')
            ->limit(1);

        $query = DB::table('ticket as t')
            ->joinSub($latestVista1, 'latest_vista1', function ($join) {
                $join->on('latest_vista1.ticket_idticket', '=', 't.idticket');
            })
            ->join('historialflujo as vista1', 'vista1.idhistorialflujo', '=', 'latest_vista1.historial_id')
            ->leftJoinSub($latestDispatch, 'latest_dispatch', function ($join) {
                $join->on('latest_dispatch.ticket_idticket', '=', 't.idticket');
            })
            ->leftJoin('historialflujo as dispatch', 'dispatch.idhistorialflujo', '=', 'latest_dispatch.historial_id')
            ->leftJoinSub($latestVista3, 'latest_vista3', function ($join) {
                $join->on('latest_vista3.ticket_idticket', '=', 't.idticket');
            })
            ->leftJoin('historialflujo as vista3', 'vista3.idhistorialflujo', '=', 'latest_vista3.historial_id')
            ->select(
                't.idticket',
                't.pedidoReferencia',
                'dispatch.usuario_usuario',
                'dispatch.resultado as despacho_resultado',
                'vista3.resultado as vista3_resultado',
                DB::raw('COALESCE(dispatch.fechaejecucion, vista1.fechaejecucion) as fechaejecucion'),
            )->selectRaw($dispatchStatusExpression . ' as despacho_estado')
            ->selectSub($clientLabel, 'cliente');

        $query->whereRaw("LOWER(TRIM(COALESCE(t.estado, ''))) <> ?", ['anulado']);

        if (!$isAdmin) {
            $query->where(function ($visibilityQuery) use ($currentUser) {
                $visibilityQuery
                    ->where('dispatch.usuario_usuario', $currentUser)
                    ->orWhereNull('dispatch.idhistorialflujo')
                    ->orWhereIn(DB::raw('LOWER(dispatch.resultado)'), ['pendiente', 'atendiendo']);
            });
        }

        $query->where(function ($visibilityQuery): void {
            $visibilityQuery
                ->whereIn(DB::raw('LOWER(vista1.resultado)'), ['completado', 'finalizado'])
                ->orWhere(function ($partialQuery): void {
                    $partialQuery
                        ->whereRaw("LOWER(TRIM(COALESCE(vista1.resultado, ''))) = 'pendiente'")
                        ->where('vista1.detalle', 'like', 'Avance parcial:%');
                });
        });

        $totalDispatches = (clone $query)
            ->whereIn(DB::raw('LOWER(dispatch.resultado)'), ['completado', 'finalizado'])
            ->count('t.idticket');
        $search = trim((string) $request->input('q', ''));
        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where(function ($searchQuery) use ($like) {
                $searchQuery
                    ->where('t.idticket', 'like', $like)
                    ->orWhere('t.pedidoReferencia', 'like', $like)
                    ->orWhereExists(function ($clientQuery) use ($like) {
                        $clientQuery->selectRaw('1')
                            ->from('cotizacion as c')
                            ->leftJoin('cliente as cli', 'c.cliente_idcliente', '=', 'cli.idcliente')
                            ->where(function ($referenceQuery) {
                                $referenceQuery
                                    ->whereColumn('c.nroCotizacion', 't.pedidoReferencia')
                                    ->orWhereColumn('c.batch_id', 't.pedidoReferencia');
                            })
                            ->where(function ($nameQuery) use ($like) {
                                $nameQuery
                                    ->where('cli.razonSocial', 'like', $like)
                                    ->orWhere('cli.nombreComercial', 'like', $like);
                            });
                    });
            });
        }

        $statusFilter = trim((string) $request->input('estado', ''));
        if ($statusFilter !== '') {
            $query->whereRaw('LOWER(' . $dispatchStatusExpression . ') = ?', [mb_strtolower($statusFilter)]);
        }

        $items = $query
            ->orderByDesc('dispatch.fechaejecucion')
            ->orderByDesc('t.idticket')
            ->paginate($this->resolvePerPage($request))
            ->withQueryString();

        $items->through(function ($row) {
            $ticketId = (int) $row->idticket;
            $detailUrl = e(route('modules.almacen.despacho.detail', ['ticketId' => $ticketId]));
            $dispatchComplete = \in_array(mb_strtolower(trim((string) ($row->despacho_resultado ?? ''))), ['completado', 'finalizado'], true);
            $vista3Complete = \in_array(mb_strtolower(trim((string) ($row->vista3_resultado ?? ''))), ['completado', 'finalizado'], true);
            $allViewsComplete = $dispatchComplete && $vista3Complete;
            $row->ticket_link = $allViewsComplete
                ? '<button type="button" class="font-medium text-slate-700 hover:text-primary hover:underline" data-dispatch-detail data-url="' .
                    $detailUrl . '">#' . e((string) $ticketId) . '</button>'
                : '<span class="font-medium text-slate-700">#' . e((string) $ticketId) . '</span>';
            $vista2Url = e(route('modules.tickets.show.vista', [
                'ticketId' => $ticketId,
                'vistaId' => 2,
                'return_to' => 'dispatch',
            ]));
            $actionLabel = $dispatchComplete ? 'Ver' : 'Atender';
            $row->action_link = '<a href="' . $vista2Url .
                '" aria-label="' . $actionLabel . ' la gestión ' . e((string) $ticketId) .
                '" style="display:inline-flex;align-items:center;gap:6px;background-color:#B41B29;color:#fff;border-radius:6px;padding:6px 12px;font-weight:600;">' .
                $actionLabel . '</a>';

            $status = (string) $row->despacho_estado;
            $statusColors = match (mb_strtolower($status)) {
                'en proceso' => ['bg' => '#cffafe', 'text' => '#0e7490'],
                'parcial' => ['bg' => '#fef3c7', 'text' => '#b45309'],
                'despachado' => ['bg' => '#dcfce7', 'text' => '#15803d'],
                default => ['bg' => '#f9fafb', 'text' => '#6b7280'],
            };
            $row->estado_badge = '<div class="flex justify-center"><span class="inline-flex items-center rounded-md border px-2.5 py-1.5 text-xs font-semibold" style="background-color:' .
                $statusColors['bg'] . ';color:' . $statusColors['text'] . ';">' .
                e($status) . '</span></div>';

            return $row;
        });

        return view('almacen.despacho.index', [
            'title' => 'Almacén: Despacho',
            'singularTitle' => 'Despacho',
            'items' => $items,
            'columns' => [
                ['key' => 'ticket_link', 'label' => 'Gestion', 'type' => 'custom'],
                ['key' => 'pedidoReferencia', 'label' => 'Pedido', 'type' => 'text'],
                ['key' => 'cliente', 'label' => 'Cliente', 'type' => 'text', 'wrap' => true],
                ['key' => 'estado_badge', 'label' => 'Estado', 'type' => 'custom'],
                ['key' => 'fechaejecucion', 'label' => 'Fecha de despacho', 'type' => 'date'],
                ['key' => 'action_link', 'label' => 'Acción', 'type' => 'custom'],
            ],
            'identifierKey' => 'idticket',
            'showActionsColumn' => false,
            'tableWrapperClass' => 'almacen-despacho-table',
            'resultsLabel' => 'Despachos',
            'stats' => [
                ['label' => 'Tickets atendidos en Vista 2', 'value' => number_format($totalDispatches, 0, ',', '.')],
            ],
            'filters' => [
                [
                    'name' => 'estado',
                    'label' => 'Estado',
                    'type' => 'select',
                    'options' => [
                        ['value' => 'En proceso', 'label' => 'En proceso'],
                        ['value' => 'Parcial', 'label' => 'Parcial'],
                        ['value' => 'Despachado', 'label' => 'Despachado'],
                    ],
                    'placeholder' => 'Todos los estados',
                ],
            ],
        ]);
    }

    public function detail(Request $request, int $ticketId): JsonResponse
    {
        $authData = $request->session()->get('erp_auth', []);
        $currentUser = (string) ($authData['usuario'] ?? 'anonimo');
        $roles = collect($authData['roles'] ?? [])
            ->map(fn ($role) => mb_strtolower(trim((string) $role)));
        $isAdmin = $roles->contains('admin');

        $dispatchQuery = DB::table('historialflujo')
            ->where('ticket_idticket', $ticketId)
            ->where('vista_idvista', 2);

        if (!$isAdmin) {
            $dispatchQuery->where('usuario_usuario', $currentUser);
        }

        $dispatch = $dispatchQuery->orderByDesc('idhistorialflujo')->first();
        $ticket = DB::table('ticket')->where('idticket', $ticketId)->first();
        if (!$dispatch
            || !\in_array(mb_strtolower(trim((string) $dispatch->resultado)), ['completado', 'finalizado'], true)
            || !$ticket) {
            abort(404);
        }
        $latestVista3 = DB::table('historialflujo')
            ->where('ticket_idticket', $ticketId)
            ->where('vista_idvista', 3)
            ->orderByDesc('idhistorialflujo')
            ->first();
        if (!$latestVista3
            || !\in_array(mb_strtolower(trim((string) $latestVista3->resultado)), ['completado', 'finalizado'], true)) {
            abort(404);
        }

        $extraData = $this->ticketsService->buildShowExtraData($ticket, 2, $ticketId);
        $tempData = $extraData['tempData'] ?? [];
        $componentAssignments = $extraData['componentAssignments'] ?? [
            'products' => [],
            'sensors' => [],
            'accessories' => [],
        ];
        $equipment = [];

        foreach ($extraData['equipamiento'] ?? [] as $item) {
            $detailId = (string) $item->iddetalleCotizacion;
            for ($unitIndex = 0; $unitIndex < (int) $item->cantidad; $unitIndex++) {
                $equipmentKey = $detailId . '_' . $unitIndex;
                $componentsForUnit = function (string $category) use ($componentAssignments, $equipmentKey): array {
                    return collect($componentAssignments[$category] ?? [])
                        ->filter(fn ($component) => (string) $component['equipmentDetailId'] . '_' . (int) $component['equipmentIndex'] === $equipmentKey)
                        ->map(fn ($component) => [
                            'product' => (string) ($component['producto'] ?? ''),
                            'imei' => trim((string) ($component['selectedImei'] ?? '')),
                        ])
                        ->values()
                        ->all();
                };

                $equipment[] = [
                    'product' => (string) ($item->producto ?? ''),
                    'vehicle' => trim((string) ($tempData['placas'][$detailId][$unitIndex] ?? '')),
                    'imei' => trim((string) ($tempData['imeis'][$detailId][$unitIndex] ?? '')),
                    'products' => $componentsForUnit('products'),
                    'sensors' => $componentsForUnit('sensors'),
                    'accessories' => $componentsForUnit('accessories'),
                ];
            }
        }

        $quotation = collect($extraData['cotizaciones'] ?? [])->first();
        $client = trim((string) (
            $quotation->razonSocial
            ?? $quotation->nombreComercial
            ?? $quotation->cliente_label
            ?? ''
        ));

        return response()->json([
            'ticket' => [
                'id' => (int) $ticket->idticket,
                'reference' => (string) ($ticket->pedidoReferencia ?? ''),
                'client' => $client !== '' ? $client : 'Sin cliente',
                'status' => 'Despachado',
                'warehouseUser' => (string) $dispatch->usuario_usuario,
                'dispatchedAt' => (string) ($dispatch->fechaejecucion ?? ''),
            ],
            'equipment' => $equipment,
        ]);
    }
}
