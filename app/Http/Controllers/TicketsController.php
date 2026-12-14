<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Permission\HandlesResourceLock;
use App\Services\ClienteService;
use App\Services\OperacionesProgramacionService;
use App\Services\TicketsService;
use App\Support\ResourceLock;
use App\Support\TicketFlowProgress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TicketsController extends Controller
{
    use HandlesResourceLock;

    public function __construct(
        private readonly TicketsService $ticketsService,
        private readonly ClienteService $clienteService
    ) {
    }

    protected const SAFE_TEXT_REGEX = '/^[^;<>`]+$/u';

    private const ESTADOS = [
        'Pendiente',
        'En proceso',
        'Resuelto',
    ];

    private const HISTORIAL_RESULT_ATENDIENDO = 'atendiendo';
    private const HISTORIAL_RESULT_COMPLETADO = 'completado';
    private const HISTORIAL_RESULT_FINALIZADO = 'finalizado';
    private const HISTORIAL_RESULT_PENDIENTE = 'pendiente';

    public function index(Request $request): View
    {
        $context = $this->resolveTicketIndexContext($request);
        $includeCompletedStages = $this->shouldIncludeCompletedStages($request);
        $statsBase = $this->buildTicketIndexQuery($context);
        $baseQuery = $this->buildTicketIndexQuery($context, $includeCompletedStages);
        $baseQuery = $this->applyTicketIndexFilters($request, $baseQuery, $context);

        $items = $baseQuery
            ->orderByDesc('t.fechaHoraRegistro')
            ->orderByDesc('t.idticket')
            ->paginate($this->resolvePerPage($request))
            ->withQueryString();

        $items->through(function ($row) use ($context) {
            return $this->decorateTicketIndexRow($row, $context['currentUser']);
        });

        $tipoOperaciones = DB::table('tipooperacion')
            ->orderBy('detalle')
            ->get();

        $stats = $this->buildTicketIndexStats($statsBase);

        return view('ticket.tickets', [
            'title' => 'Módulo Gestiones',
            'singularTitle' => 'Módulo Gestión',
            'items' => $items,
            'createRoute' => route('modules.tickets.create', $this->filterTicketIndexQueryParams($request->query())),
            'listResource' => 'ticket',
            'showActionsColumn' => true,
            'actionsColumnAfterFirst' => true,
            'columns' => $this->getTicketIndexColumns(),
            'stats' => $this->formatTicketIndexStats($stats),
            'filters' => $this->buildTicketIndexFilters($tipoOperaciones, $context),
            'identifierKey' => 'idticket',
        ]);
    }

    private function shouldIncludeCompletedStages(Request $request): bool
    {
        if (trim((string) $request->input('etapa', '')) !== '') {
            return true;
        }

        $estado = mb_strtolower(trim((string) $request->input('estado', '')));
        if ($estado === '' || $estado === 'todos') {
            return true;
        }

        return in_array(
            $this->normalizeEstadoValue((string) $request->input('estado', '')),
            ['Resuelto', 'Anulado'],
            true
        );
    }

    /**
     * @return array{currentUser:string,isAdmin:bool,canSeeFlow:bool,canAttendTickets:bool,allowedVistaIds:array<int>,authData:array<string,mixed>}
     */
    private function resolveTicketIndexContext(Request $request): array
    {
        $authData = $request->session()->get('erp_auth', []);
        $ctx = $this->ticketsService->resolveAuthContext($authData);

        return array_merge($ctx, ['authData' => $authData]);
    }

    private function buildTicketIndexQuery(array $context, bool $includeCompletedStages = false)
    {
        $latestHistorySubquery = DB::table('historialflujo as hf')
            ->select('hf.ticket_idticket', DB::raw('MAX(hf.idhistorialflujo) as max_historial_id'))
            ->groupBy('hf.ticket_idticket');

        $firstQuotePerBatch = DB::table('cotizacion')
            ->select('batch_id')
            ->selectRaw('MIN(nroCotizacion) as nroCotizacion')
            ->whereNotNull('batch_id')
            ->where('batch_id', '<>', '')
            ->groupBy('batch_id');
        $batchQuoteSubquery = DB::table('cotizacion as c')
            ->joinSub($firstQuotePerBatch, 'first_batch_quote', function ($join) {
                $join->on('c.nroCotizacion', '=', 'first_batch_quote.nroCotizacion');
            })
            ->leftJoin('cliente as cli', 'c.cliente_idcliente', '=', 'cli.idcliente')
            ->selectRaw('c.batch_id as ticket_reference')
            ->selectRaw('c.nroCotizacion as doc_referencia')
            ->selectRaw('c.cliente_idcliente as cliente_id')
            ->selectRaw("COALESCE(NULLIF(TRIM(cli.razonSocial), ''), NULLIF(TRIM(cli.nombreComercial), ''), c.cliente_idcliente) as cliente");
        $individualQuoteSubquery = DB::table('cotizacion as c')
            ->leftJoin('cliente as cli', 'c.cliente_idcliente', '=', 'cli.idcliente')
            ->selectRaw('c.nroCotizacion as ticket_reference')
            ->selectRaw('c.nroCotizacion as doc_referencia')
            ->selectRaw('c.cliente_idcliente as cliente_id')
            ->selectRaw("COALESCE(NULLIF(TRIM(cli.razonSocial), ''), NULLIF(TRIM(cli.nombreComercial), ''), c.cliente_idcliente) as cliente");
        $ticketQuoteSubquery = $batchQuoteSubquery->unionAll($individualQuoteSubquery);

        $baseQuery = DB::table('ticket as t')
            ->leftJoin('tipooperacion as tp', 't.tipoOperacion_idtipoOperacion', '=', 'tp.idtipoOperacion')
            ->leftJoinSub($ticketQuoteSubquery, 'ticket_quote', function ($join) {
                $join->on('t.pedidoReferencia', '=', 'ticket_quote.ticket_reference');
            })
            ->leftJoinSub($latestHistorySubquery, 'latest_historial', function ($join) {
                $join->on('t.idticket', '=', 'latest_historial.ticket_idticket');
            })
            ->leftJoin('historialflujo as hf', 'latest_historial.max_historial_id', '=', 'hf.idhistorialflujo')
            ->leftJoin('vista as v', 'hf.vista_idvista', '=', 'v.idvista')
            ->select(
                't.idticket',
                't.pedidoReferencia',
                't.usuarioEmisor',
                't.usuarioReceptor',
                't.tipoOperacion_idtipoOperacion as tipo_operacion_id',
                't.fechaHoraRegistro',
                't.fechaHoraCierre',
                't.detalle',
                't.estado',
                'ticket_quote.cliente',
                'ticket_quote.doc_referencia',
                DB::raw("CASE
                    WHEN t.fechaHoraCierre IS NOT NULL
                        AND (hf.fechaejecucion IS NULL OR t.fechaHoraCierre > hf.fechaejecucion)
                    THEN t.fechaHoraCierre
                    ELSE COALESCE(hf.fechaejecucion, t.fechaHoraRegistro)
                END as fecha_ultima_modificacion"),
                'tp.nomenclatura as tipo_nomenclatura',
                't.tipoOperacion_idtipoOperacion as tipo_operacion_id',
                'tp.detalle as tipo_detalle',
                'hf.vista_idvista as vista_actual_id',
                'hf.resultado as historial_resultado',
                'hf.usuario_usuario as historial_usuario',
                'hf.flujoregla_idflujoregla as historial_flujoregla_id',
                'hf.fechaejecucion as historial_fecha',
                'v.nombre as vista_actual_nombre',
                'v.detalle as vista_actual_detalle'
            );

        $baseQuery->whereNotExists(function ($query): void {
            $query->selectRaw('1')
                ->from('cotizacion as annulled_quote')
                ->join('tipooperacion as quote_operation', 'quote_operation.idtipoOperacion', '=', 'annulled_quote.tipoOperacion_idtipoOperacion')
                ->where('annulled_quote.estado', \App\Services\CotizacionService::STATE_ANULADO)
                ->where(function ($referenceQuery): void {
                    $referenceQuery
                        ->whereColumn('annulled_quote.nroCotizacion', 't.pedidoReferencia')
                        ->orWhereColumn('annulled_quote.batch_id', 't.pedidoReferencia');
                })
                ->whereColumn('quote_operation.idtipoOperacion', 't.tipoOperacion_idtipoOperacion')
                ->whereRaw("LOWER(COALESCE(t.estado, '')) = 'resuelto'");
        });

        $this->applyTicketIndexVisibilityFilter($baseQuery, $context);
        if (!$context['isAdmin'] && !$includeCompletedStages) {
            $baseQuery->whereNotIn(DB::raw('LOWER(t.estado)'), $this->closedTicketEstadoAliases());
        }

        return $baseQuery;
    }

    private function applyTicketIndexVisibilityFilter($query, array $context): void
    {
        if ($context['isAdmin']) {
            return;
        }

        if ($context['allowedVistaIds'] === []) {
            $query->whereRaw('1 = 0');
            return;
        }

        $query->where(function ($visibilityQuery) use ($context): void {
            $this->whereTicketHasPendingAuthorizedStage($visibilityQuery, $context);

            $visibilityQuery->orWhere(function ($completedQuery) use ($context): void {
                $this->whereTicketHasCompletedAuthorizedStage($completedQuery, $context);
            });
        });
    }

    private function whereTicketHasPendingAuthorizedStage($query, array $context): void
    {
        $query->whereExists(function ($pendingQuery) use ($context): void {
            $pendingQuery->selectRaw('1')
                ->from('flujoregla as pending_rule')
                ->join('flujo as pending_flow', 'pending_flow.idflujo', '=', 'pending_rule.flujo_idflujo')
                ->whereColumn('pending_flow.tipoOperacion_idtipoOperacion', 't.tipoOperacion_idtipoOperacion')
                ->where('pending_rule.estado', '1')
                ->whereNotExists(function ($historyQuery): void {
                    $historyQuery->selectRaw('1')
                        ->from('historialflujo as pending_history')
                        ->whereColumn('pending_history.ticket_idticket', 't.idticket')
                        ->whereColumn('pending_history.flujoregla_idflujoregla', 'pending_rule.idflujoregla')
                        ->whereRaw(
                            'pending_history.idhistorialflujo = (
                                SELECT MAX(pending_latest.idhistorialflujo)
                                FROM historialflujo AS pending_latest
                                WHERE pending_latest.ticket_idticket = t.idticket
                                    AND pending_latest.flujoregla_idflujoregla = pending_rule.idflujoregla
                            )'
                        )
                        ->whereIn('pending_history.resultado', [
                            self::HISTORIAL_RESULT_COMPLETADO,
                            self::HISTORIAL_RESULT_FINALIZADO,
                        ]);
                });

            if (!$context['isAdmin']) {
                $pendingQuery->whereIn('pending_rule.vista_idvista', $context['allowedVistaIds']);
            }
        });
    }

    private function applyTicketIndexFilters(Request $request, $baseQuery, array $context = [])
    {
        $search = trim((string) $request->input('q', ''));
        if ($search !== '') {
            $term = '%' . $search . '%';
            $baseQuery->where(function ($query) use ($term) {
                $query
                    ->where('t.idticket', 'like', $term)
                    ->orWhere('t.pedidoReferencia', 'like', $term)
                    ->orWhere('t.detalle', 'like', $term)
                    ->orWhere('t.usuarioEmisor', 'like', $term)
                    ->orWhere('t.usuarioReceptor', 'like', $term)
                    ->orWhere('t.estado', 'like', $term)
                    ->orWhere('ticket_quote.cliente', 'like', $term)
                    ->orWhere('ticket_quote.cliente_id', 'like', $term)
                    ->orWhere('ticket_quote.doc_referencia', 'like', $term)
                    ->orWhere('tp.nomenclatura', 'like', $term)
                    ->orWhere('tp.detalle', 'like', $term)
                    ->orWhere('v.nombre', 'like', $term)
                    ->orWhere('v.detalle', 'like', $term);
            });
        }

        $tipoOperacion = trim((string) $request->input('tipo_operacion', ''));
        if ($tipoOperacion !== '') {
            $baseQuery->where('t.tipoOperacion_idtipoOperacion', $tipoOperacion);
        }

        $emisor = trim((string) $request->input('emisor', ''));
        if ($emisor !== '') {
            $baseQuery->where('t.usuarioEmisor', $emisor);
        }

        $etapa = trim((string) $request->input('etapa', ''));
        if ($etapa !== '') {
            if (!ctype_digit($etapa)) {
                $baseQuery->whereRaw('1 = 0');
            } else {
                $this->applyTicketIndexStageFilter($baseQuery, (int) $etapa, $context);
            }
        }

        $desde = trim((string) $request->input('desde', ''));
        if ($desde !== '') {
            $baseQuery->whereDate('t.fechaHoraRegistro', '>=', $desde);
        }

        $hasta = trim((string) $request->input('hasta', ''));
        if ($hasta !== '') {
            $baseQuery->whereDate('t.fechaHoraRegistro', '<=', $hasta);
        }

        $estado = trim((string) $request->input('estado', ''));
        if ($estado !== '' && mb_strtolower($estado) !== 'todos') {
            $baseQuery->whereIn(DB::raw('LOWER(t.estado)'), $this->estadoAliases($this->normalizeEstadoValue($estado)));
        }

        if ($request->input('pro_interno', '1') !== '0') {
            $this->whereTicketHasPendingAuthorizedStage($baseQuery, $context);
        }

        return $baseQuery;
    }

    private function applyTicketIndexStageFilter($query, int $vistaId, array $context): void
    {
        $query->where(function ($stageQuery) use ($vistaId, $context): void {
            $stageQuery->whereExists(function ($pendingQuery) use ($vistaId, $context): void {
                $pendingQuery->selectRaw('1')
                    ->from('flujoregla as stage_rule')
                    ->join('flujo as stage_flow', 'stage_flow.idflujo', '=', 'stage_rule.flujo_idflujo')
                    ->whereColumn('stage_flow.tipoOperacion_idtipoOperacion', 't.tipoOperacion_idtipoOperacion')
                    ->where('stage_rule.vista_idvista', $vistaId)
                    ->where('stage_rule.estado', '1');

                if (!$context['isAdmin']) {
                    $pendingQuery->whereIn('stage_rule.vista_idvista', $context['allowedVistaIds']);
                }

                $pendingQuery->whereNotExists(function ($historyQuery): void {
                    $historyQuery->selectRaw('1')
                        ->from('historialflujo as stage_history')
                        ->whereColumn('stage_history.ticket_idticket', 't.idticket')
                        ->whereColumn('stage_history.flujoregla_idflujoregla', 'stage_rule.idflujoregla')
                        ->whereRaw(
                            'stage_history.idhistorialflujo = (
                                SELECT MAX(stage_latest.idhistorialflujo)
                                FROM historialflujo AS stage_latest
                                WHERE stage_latest.ticket_idticket = t.idticket
                                    AND stage_latest.flujoregla_idflujoregla = stage_rule.idflujoregla
                            )'
                        )
                        ->whereIn('stage_history.resultado', [
                            self::HISTORIAL_RESULT_COMPLETADO,
                            self::HISTORIAL_RESULT_FINALIZADO,
                        ]);
                });
            });

            $stageQuery->orWhere(function ($completedQuery) use ($vistaId, $context): void {
                $this->whereTicketHasCompletedAuthorizedStage($completedQuery, $context, $vistaId);
            });
        });
    }

    private function whereTicketHasCompletedAuthorizedStage($query, array $context, ?int $vistaId = null): void
    {
        $query->whereExists(function ($historyQuery) use ($context, $vistaId): void {
            $historyQuery->selectRaw('1')
                ->from('historialflujo as completed_history')
                ->join('flujoregla as completed_rule', 'completed_rule.idflujoregla', '=', 'completed_history.flujoregla_idflujoregla')
                ->join('flujo as completed_flow', 'completed_flow.idflujo', '=', 'completed_rule.flujo_idflujo')
                ->whereColumn('completed_history.ticket_idticket', 't.idticket')
                ->whereColumn('completed_flow.tipoOperacion_idtipoOperacion', 't.tipoOperacion_idtipoOperacion')
                ->where('completed_rule.estado', '1')
                ->whereIn('completed_history.resultado', [
                    self::HISTORIAL_RESULT_COMPLETADO,
                    self::HISTORIAL_RESULT_FINALIZADO,
                ])
                ->where('completed_history.usuario_usuario', $context['currentUser'])
                ->whereRaw(
                    'completed_history.idhistorialflujo = (
                        SELECT MAX(completed_latest.idhistorialflujo)
                        FROM historialflujo AS completed_latest
                        WHERE completed_latest.ticket_idticket = t.idticket
                            AND completed_latest.flujoregla_idflujoregla = completed_history.flujoregla_idflujoregla
                    )'
                );

            if ($vistaId !== null) {
                $historyQuery->where('completed_rule.vista_idvista', $vistaId);
            }

            if (!$context['isAdmin']) {
                $historyQuery->whereIn('completed_rule.vista_idvista', $context['allowedVistaIds']);
            }
        });
    }

    private function decorateTicketIndexRow(object $row, string $currentUser): object
    {
        $tipoNomenclatura = trim((string) ($row->tipo_nomenclatura ?? ''));
        $tipoDetalle = trim((string) ($row->tipo_detalle ?? ''));
        $row->tipo_operacion = $tipoNomenclatura !== ''
            ? $tipoNomenclatura
            : ($tipoDetalle !== '' ? $tipoDetalle : '-');
        $row->estado = $this->normalizeEstadoValue((string) ($row->estado ?? ''));
        $row->vista_actual = trim((string) ($row->vista_actual_nombre ?? '')) ?: '-';
        $vistaId = (int) ($row->vista_actual_id ?? 0);
        $lockInfo = $vistaId > 0
            ? ResourceLock::status('ticket.vista', $this->viewLockId((int) $row->idticket, $vistaId))
            : null;
        $row->lock_usuario = $lockInfo['usuario'] ?? null;
        $row->lock_expires_at = $lockInfo['expires_at'] ?? null;
        $row->is_locked = $lockInfo !== null;
        $row->locked_by_other = false;

        $displayInfo = $this->ticketsService->resolveTicketListDisplayInfo($row);
        $row->usuarioReceptor = $displayInfo['receptor'];
        $row->estado_fase_texto = $displayInfo['fase_texto'];
        $row->etapa_pendiente = $displayInfo['etapa_pendiente'] ?? '-';
        $row->etapa_realizada = $displayInfo['etapa_realizada'] ?? '-';
        $row->etapa_realizada_usuario = $displayInfo['etapa_realizada_usuario'] ?? null;
        $row->cliente = trim((string) ($row->cliente ?? '')) ?: '-';
        $row->doc_referencia = trim((string) ($row->doc_referencia ?? $row->pedidoReferencia ?? '')) ?: '-';
        $row->fecha_ultima_modificacion = $row->fecha_ultima_modificacion ?? $row->fechaHoraRegistro;

        return $row;
    }

    private function buildTicketIndexStats($statsBase): array
    {
        return [
            'pendientes' => (clone $statsBase)
                ->whereIn(DB::raw('LOWER(t.estado)'), $this->estadoAliases('Pendiente'))
                ->count('t.idticket'),
            'activos' => (clone $statsBase)
                ->whereIn(DB::raw('LOWER(t.estado)'), $this->estadoAliases('Activo'))
                ->count('t.idticket'),
            'en_proceso' => (clone $statsBase)
                ->whereIn(DB::raw('LOWER(t.estado)'), $this->estadoAliases('En proceso'))
                ->count('t.idticket'),
            'resueltos' => (clone $statsBase)
                ->whereIn(DB::raw('LOWER(t.estado)'), $this->estadoAliases('Resuelto'))
                ->count('t.idticket'),
            'anulados' => (clone $statsBase)
                ->whereIn(DB::raw('LOWER(t.estado)'), $this->estadoAliases('Anulado'))
                ->count('t.idticket'),
        ];
    }

    private function formatTicketIndexStats(array $stats): array
    {
        return [
            ['label' => 'Pendientes', 'value' => $stats['pendientes']], 
            ['label' => 'En proceso', 'value' => $stats['en_proceso']],
        ];
    }

    private function getTicketIndexColumns(): array
    {
        return [
            ['key' => 'idticket', 'label' => 'ID', 'type' => 'text'],
            ['key' => 'cliente', 'label' => 'Cliente', 'type' => 'text'],
            ['key' => 'usuarioEmisor', 'label' => 'Emisor', 'type' => 'text'],
            ['key' => 'etapa_pendiente', 'label' => 'Siguiente etapa', 'type' => 'text'],
            ['key' => 'etapa_realizada', 'label' => 'Última etapa realizada', 'type' => 'text'],
            ['key' => 'tipo_operacion', 'label' => 'Tipo Op.', 'type' => 'text'],
            ['key' => 'doc_referencia', 'label' => 'Doc. referencia', 'type' => 'text'],
            ['key' => 'fechaHoraRegistro', 'label' => 'Fecha registrado', 'type' => 'date'],
            ['key' => 'fecha_ultima_modificacion', 'label' => 'Fecha última modif.', 'type' => 'date'],
            ['key' => 'estado', 'label' => 'Estado', 'type' => 'estado'],
        ];
    }

    private function buildTicketIndexFilters($tipoOperaciones, array $context): array
    {
        $emitters = DB::table('ticket')
            ->whereNotNull('usuarioEmisor')
            ->distinct()
            ->orderBy('usuarioEmisor')
            ->pluck('usuarioEmisor')
            ->map(function ($emitter): ?array {
                $name = substr(trim((string) $emitter), 0, 50);

                return $name === '' ? null : ['value' => $name, 'label' => $name];
            })
            ->filter()
            ->unique('value')
            ->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();

        $stagesQuery = DB::table('vista as v')
            ->join('flujoregla as fr', 'fr.vista_idvista', '=', 'v.idvista')
            ->join('flujo as f', 'f.idflujo', '=', 'fr.flujo_idflujo')
            ->where('fr.estado', '1');

        if (!$context['isAdmin']) {
            if ($context['allowedVistaIds'] === []) {
                $stagesQuery->whereRaw('1 = 0');
            } else {
                $stagesQuery->whereIn('fr.vista_idvista', $context['allowedVistaIds']);
            }
        }

        $stages = $stagesQuery
            ->distinct()
            ->orderBy('v.nombre')
            ->get(['v.idvista', 'v.nombre'])
            ->map(fn ($stage): array => [
                'value' => (string) $stage->idvista,
                'label' => (string) $stage->nombre,
            ])
            ->all();

        return [

            [
                'name' => 'estado',
                'label' => 'Estado',
                'options' => array_merge(
                    [['value' => 'todos', 'label' => 'Todos los estados']],
                    array_map(function (string $estado): array {
                        return ['value' => $estado, 'label' => $estado];
                    }, array_merge(self::ESTADOS, ['Anulado']))
                ),
                'placeholder' => 'Todos los estados',
            ],
            [
                'name' => 'tipo_operacion',
                'label' => 'Tipo de operacion',
                'options' => $tipoOperaciones
                    ->map(function ($tipo): array {
                        $nomenclatura = trim((string) ($tipo->nomenclatura ?? ''));
                        $detalle = trim((string) ($tipo->detalle ?? ''));
                        $label = trim($nomenclatura . ' - ' . $detalle);

                        return [
                            'value' => (string) $tipo->idtipoOperacion,
                            'label' => $label !== '' ? $label : 'Sin descripcion',
                        ];
                    })
                    ->values()
                    ->all(),
                'placeholder' => 'Todos los tipos',
            ],
            [
                'name' => 'emisor',
                'label' => 'Emisor',
                'type' => 'select',
                'options' => $emitters,
                'placeholder' => 'Todos los emisores',
            ],
            [
                'name' => 'etapa',
                'label' => 'Etapa',
                'type' => 'select',
                'options' => $stages,
                'placeholder' => 'Todas tus etapas',
            ],
            [
                'name' => 'desde',
                'label' => 'Desde',
                'type' => 'date',
            ],
            [
                'name' => 'hasta',
                'label' => 'Hasta',
                'type' => 'date',
            ],
        ];
    }
    public function create(Request $request): View
    {
        $tipoOperaciones = $this->getTipoOperaciones();
        $listUrl = route('modules.tickets', $this->filterTicketIndexQueryParams($request->query()));

        return view('ticket.tickets-form', [
            'title' => 'Nuevo Gestion',
            'moduleTitle' => 'Módulo Gestiones',
            'mode' => 'create',
            'formAction' => route('modules.tickets.store'),
            'backRoute' => $listUrl,
            'return_route' => $listUrl,
            'record' => null,
            'readOnly' => false,
            'fields' => $this->buildTicketFields($tipoOperaciones),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validateTicket($request);

        $validated['fechaHoraRegistro'] = $this->normalizeDateTimeInput($validated['fechaHoraRegistro'] ?? null) ?? now()->format('Y-m-d H:i:s');
        $validated['fechaHoraCierre'] = $this->normalizeDateTimeInput($validated['fechaHoraCierre'] ?? null);
        $validated['estado'] = $this->normalizeEstadoValue($validated['estado'] ?? null);

        if ($request->hasFile('ImagenEvidencia')) {
            $validated['ImagenEvidencia'] = $this->storeEvidenceFile($request);
        }

        $ticketId = DB::table('ticket')->insertGetId($validated);
        $ticketId = (int) ($validated['idticket'] ?? $ticketId);

        $authUser = (string) $request->session()->get('erp_auth.usuario', '');
        $resolvedUserLabel = $this->resolveUserDisplayName($authUser, $validated['usuarioEmisor'] ?? null);
        $validated['usuarioEmisor'] = $resolvedUserLabel;
        $validated['usuarioReceptor'] = $validated['usuarioReceptor'] ?? null;
        $historialUser = $authUser !== ''
            ? $authUser
            : (string) ($validated['usuarioEmisor'] ?? 'anonimo');

        $this->createInitialHistorial($ticketId, (int) $validated['tipoOperacion_idtipoOperacion'], $historialUser);

        // Emitir evento realtime para que las listas se actualicen sin recargar.
        $this->publishResourceEvent('ticket', (string) $ticketId, 'created');

        // Notificar a todos los usuarios con permiso para la primera vista del flujo
        $flujo = $this->resolveFlujoForTicket((int) $validated['tipoOperacion_idtipoOperacion']);
        if ($flujo) {
            $reglas = $this->getFlujoReglas((int) $flujo->idflujo);
            $firstRule = $reglas->first();
            if ($firstRule) {
                $this->publishResourceEvent('vista', (string) $firstRule->vista_idvista, 'ticket.assigned', [
                    'message' => 'Tienes una nueva gestión para atender.',
                    'ticketId' => (int) $ticketId,
                    'url' => route('modules.tickets'),
                ]);
            }
        }

        // Si el ticket tiene un usuario receptor asignado, enviar una notificación
        // dirigida específicamente a ese usuario para avisarle que debe atenderlo.
        $receptor = trim((string) ($validated['usuarioReceptor'] ?? ''));
        if ($receptor !== '') {
            $this->publishResourceEvent('notification', $receptor, 'created', [
                'message' => 'Tienes una nueva gestión para atender.',
                'ticketId' => (int) $ticketId,
                'url' => route('modules.tickets'),
            ]);
        }

        return redirect()
            ->to($this->resolveTicketIndexReturnUrl($request->input('return_route')))
            ->with('success', 'Ticket creado correctamente.');
    }

    private function filterTicketIndexQueryParams(array $query): array
    {
        $allowedKeys = ['q', 'estado', 'tipo_operacion', 'emisor', 'etapa', 'desde', 'hasta', 'pro_interno', 'perPage', 'page'];
        $filtered = [];

        foreach ($allowedKeys as $key) {
            $value = $query[$key] ?? null;
            if (!is_scalar($value)) {
                continue;
            }

            $value = trim((string) $value);
            if ($value !== '' && mb_strlen($value) <= 255) {
                $filtered[$key] = $value;
            }
        }

        return $filtered;
    }

    private function ticketWorkflowReturnQuery(Request $request): array
    {
        return $request->query('return_to') === 'dispatch'
            ? ['return_to' => 'dispatch']
            : $this->filterTicketIndexQueryParams($request->query());
    }

    private function resolveTicketIndexReturnUrl(mixed $returnRoute): string
    {
        $listPath = parse_url(route('modules.tickets'), PHP_URL_PATH);
        $returnPath = is_string($returnRoute) ? parse_url($returnRoute, PHP_URL_PATH) : null;
        if ($returnPath !== $listPath) {
            return route('modules.tickets');
        }

        $query = [];
        $queryString = parse_url((string) $returnRoute, PHP_URL_QUERY);
        if (is_string($queryString)) {
            parse_str($queryString, $query);
        }

        return route('modules.tickets', $this->filterTicketIndexQueryParams($query));
    }

    public function latestRow(Request $request)
    {
        $ctx = $this->resolveTicketIndexContext($request);
        $canAttendTickets = $ctx['canAttendTickets'];

        $baseQuery = $this->buildTicketIndexQuery($ctx);

        $row = $baseQuery
            ->orderByDesc('t.fechaHoraRegistro')
            ->orderByDesc('t.idticket')
            ->first();

        if (!$row) {
            return response('', 204);
        }

        $this->decorateTicketIndexRow($row, $ctx['currentUser']);

        $showActionsColumn = true;

        $html = view('ticket.partials.row', [
            'row' => $row,
            'columns' => $this->getTicketIndexColumns(),
            'showActionsColumn' => $showActionsColumn,
            'actionsColumnAfterFirst' => true,
            'canAttend' => $canAttendTickets,
        ])->render();

        return response($html, 200)->header('Content-Type', 'text/html');
    }

    private function validateTicket(Request $request, ?int $ticketId = null): array
    {
        $uniqueTicketRule = $ticketId !== null
            ? Rule::unique('ticket', 'idticket')->ignore($ticketId, 'idticket')
            : Rule::unique('ticket', 'idticket');

        $rules = [
            'idticket' => ['nullable', 'integer', 'min:1', $uniqueTicketRule],
            'tipoOperacion_idtipoOperacion' => ['required', 'integer', 'exists:tipooperacion,idtipoOperacion'],
            'pedidoReferencia' => ['nullable', 'string', 'max:45', 'regex:' . self::SAFE_TEXT_REGEX],
            'fechaHoraRegistro' => ['required', 'date_format:Y-m-d\TH:i'],
            'fechaHoraCierre' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'detalle' => ['nullable', 'string', 'max:500', 'regex:' . self::SAFE_TEXT_REGEX],
            'ImagenEvidencia' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'respuesta' => ['nullable', 'string', 'max:500', 'regex:' . self::SAFE_TEXT_REGEX],
            'estado' => ['nullable', 'string', Rule::in(self::ESTADOS)],
        ];

        $messages = [
            'ImagenEvidencia.required' => 'El campo imagen/evidencia es obligatorio.',
            'ImagenEvidencia.file' => 'El campo imagen/evidencia debe ser un archivo válido.',
            'ImagenEvidencia.mimes' => 'El campo imagen/evidencia debe ser un archivo de tipo: jpg, jpeg, png, webp.',
            'ImagenEvidencia' => 'El campo imagen/evidencia no debe superar los 5MB.',
            'ImagenEvidencia.max' => 'El campo imagen/evidencia no debe superar los 5MB.',
        ];

        $rules['usuarioEmisor'] = ['required', 'string', 'max:50', 'regex:' . self::SAFE_TEXT_REGEX];
        $rules['usuarioReceptor'] = ['nullable', 'string', 'max:50', 'regex:' . self::SAFE_TEXT_REGEX];

        if ($ticketId === null) {
            $rules['ImagenEvidencia'] = ['required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'];
        }

        return $request->validate($rules, $messages);
    }

    private function getTipoOperaciones()
    {
        return DB::table('tipooperacion')
            ->orderBy('detalle')
            ->get()
            ->map(function ($tipo) {
                $nomenclatura = trim((string) ($tipo->nomenclatura ?? ''));
                $detalle = trim((string) ($tipo->detalle ?? ''));
                $tipo->label = trim($nomenclatura . ' ' . $detalle) !== ''
                    ? trim($nomenclatura . ' ' . $detalle)
                    : 'Sin descripción';
                return $tipo;
            });
    }

    private function buildTicketFields($tipoOperaciones, ?object $record = null): array
    {
        return [
            [
                'name' => 'tipoOperacion_idtipoOperacion',
                'type' => 'select',
                'label' => 'Tipo de operación',
                'required' => true,
                'tomSelect' => true,
                'optionsData' => $tipoOperaciones,
                'optionKey' => 'idtipoOperacion',
                'optionLabel' => 'label',
                'placeholder' => 'Selecciona tipo de operación',
            ],
            [
                'name' => 'pedidoReferencia',
                'type' => 'text',
                'label' => 'Pedido de referencia',
                'required' => false,
                'maxlength' => 45,
                'helpText' => 'Opcional.',
            ],
            [
                'name' => 'usuarioEmisor',
                'type' => 'text',
                'label' => 'Usuario emisor',
                'required' => true,
                'value' => $record ? (string) ($record->usuarioEmisor ?? '') : (string) session('erp_auth.usuario', ''),
                'readonly' => true,
                'maxlength' => 50,
            ],
            [
                'name' => 'usuarioReceptor',
                'type' => 'text',
                'label' => 'Usuario receptor',
                'required' => false,
                'maxlength' => 50,
            ],
            [
                'name' => 'fechaHoraRegistro',
                'type' => 'datetime-local',
                'label' => 'Fecha y hora de registro',
                'required' => true,
                'value' => $record ? $this->formatDateTimeForForm((string) ($record->fechaHoraRegistro ?? '')) : now()->format('Y-m-d\TH:i'),
            ],
            [
                'name' => 'fechaHoraCierre',
                'type' => 'datetime-local',
                'label' => 'Fecha y hora de cierre',
                'required' => false,
                'value' => $record ? $this->formatDateTimeForForm((string) ($record->fechaHoraCierre ?? '')) : null,
            ],
            [
                'name' => 'detalle',
                'type' => 'textarea',
                'label' => 'Detalle',
                'required' => false,
                'colSpan' => 1,
                'rows' => 4,
            ],
            [
                'name' => 'respuesta',
                'type' => 'textarea',
                'label' => 'Respuesta',
                'required' => false,
                'colSpan' => 1,
                'rows' => 4,
            ],
            [
                'name' => 'ImagenEvidencia',
                'type' => 'file',
                'label' => 'Imagen / evidencia',
                'required' => false,
                'fileKind' => 'file',
                'accept' => 'image/jpeg,image/png,image/webp,application/pdf',
                'colSpan' => 1,
            ],
            [
                'name' => 'estado',
                'type' => 'select',
                'label' => 'Estado',
                'required' => true,
                'colSpan' => 1,
                'options' => array_combine(self::ESTADOS, self::ESTADOS),
                'value' => $record->estado ?? 'Pendiente',
            ],
        ];
    }

    private function resolveUserDisplayName(string $authUser, ?string $fallback = null): string
    {
        $authUser = trim($authUser);
        if ($authUser === '') {
            $authUser = trim((string) ($fallback ?? ''));
        }

        $userRow = DB::table('usuario')
            ->where('usuario', $authUser)
            ->first();

        if ($userRow && !empty($userRow->personal_dniPersonal)) {
            $personalRow = DB::table('personal')
                ->where('dniPersonal', $userRow->personal_dniPersonal)
                ->first();

            $displayName = trim((string) (($personalRow->nombre ?? '') . ' ' . ($personalRow->apellido ?? '')));
            if ($displayName !== '') {
                return substr($displayName, 0, 50);
            }
        }

        return substr($authUser !== '' ? $authUser : 'anonimo', 0, 50);
    }

    private function normalizeDateTimeInput(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d\TH:i', $value)->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            try {
                return Carbon::parse($value)->format('Y-m-d H:i:s');
            } catch (\Throwable) {
                return null;
            }
        }
    }

    private function normalizeEstadoValue(?string $estado): string
    {
        $estado = mb_strtolower(trim((string) $estado));

        return match ($estado) {
            'pendiente', 'nuevo', 'asignado' => 'Pendiente',
            'activo' => 'Activo',
            'en proceso', 'en progreso' => 'En proceso',
            'resuelto', 'cancelado' => 'Resuelto',
            'anulado' => 'Anulado',
            default => 'Pendiente',
        };
    }

    private function estadoAliases(string $estado): array
    {
        return match ($this->normalizeEstadoValue($estado)) {
            'Pendiente' => ['pendiente', 'nuevo', 'asignado'],
            'Activo' => ['activo'],
            'En proceso' => ['en proceso', 'en progreso'],
            'Resuelto' => ['resuelto', 'cancelado'],
            'Anulado' => ['anulado'],
            default => ['pendiente'],
        };
    }

    private function closedTicketEstadoAliases(): array
    {
        return array_merge($this->estadoAliases('Resuelto'), $this->estadoAliases('Anulado'));
    }

    private function formatDateTimeForForm(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->format('Y-m-d\TH:i');
        } catch (\Throwable) {
            return null;
        }
    }

    private function storeEvidenceFile(Request $request): ?string
    {
        if (!$request->hasFile('ImagenEvidencia')) {
            return null;
        }

        $file = $request->file('ImagenEvidencia');
        if ($file === null) {
            return null;
        }

        $filename = 'evidencia_' . Str::lower(Str::random(12)) . '.' . $file->extension();

        return $file->storePubliclyAs('tickets', $filename, 'public');
    }

    public function show(Request $request, int $ticketId): RedirectResponse
    {
        $returnQuery = $this->ticketWorkflowReturnQuery($request);
        if (!DB::table('ticket')->where('idticket', $ticketId)->exists()) {
            return redirect()->route('modules.tickets', $returnQuery)->with('error', 'Ticket no encontrado.');
        }

        $flashMessages = [];
        foreach (['success', 'error', 'warning', 'info'] as $key) {
            if (session()->has($key)) {
                $flashMessages[$key] = session($key);
            }
        }

        return redirect()->route('modules.tickets', $returnQuery)->with($flashMessages);
    }

    public function availableViews(Request $request, int $ticketId): JsonResponse
    {
        $authData = $request->session()->get('erp_auth', []);
        $ctx = $this->ticketsService->resolveAuthContext($authData);
        if (!$ctx['isAdmin'] && !$ctx['canAttendTickets']) {
            abort(403, 'No tienes permiso para atender gestiones.');
        }

        $ticket = DB::table('ticket')->where('idticket', $ticketId)->first();
        if (!$ticket) {
            return response()->json(['message' => 'Ticket no encontrado.'], 404);
        }
        $isTerminalTicket = \in_array(
            mb_strtolower(trim((string) $ticket->estado)),
            ['resuelto', 'cancelado', 'anulado'],
            true
        );

        $flujo = $this->resolveFlujoForTicket((int) $ticket->tipoOperacion_idtipoOperacion);
        if (!$flujo) {
            return response()->json(['message' => 'No se encontró flujo para el tipo de operación del ticket.'], 422);
        }

        $reglas = $this->getFlujoReglas((int) $flujo->idflujo);
        if ($reglas->isEmpty()) {
            return response()->json(['message' => 'No hay reglas de flujo disponibles para este ticket.'], 422);
        }

        $progress = $this->getRuleProgress($ticketId, $reglas, $ticket);
        $pendingEquipmentUnits = $this->pendingPartialEquipmentMissingCount($ticket);
        $fallbackPendingVistaId = $reglas
            ->filter(fn ($rule): bool => in_array((int) $rule->vista_idvista, [1, 2, 3, 4, 5, 6], true))
            ->max('vista_idvista');
        $vista3Rule = $reglas->first(fn ($rule) => (int) $rule->orden === 3);
        $vista3RealizadaOParcial = $vista3Rule !== null && (
            TicketFlowProgress::isComplete($vista3Rule, $progress)
            || ($progress[(int) $vista3Rule->idflujoregla] ?? null) === 'parcial'
            || ($pendingEquipmentUnits > 0 && (int) $vista3Rule->vista_idvista === (int) $fallbackPendingVistaId)
        );
        $allowedRules = $reglas->filter(function ($rule) use ($ctx) {
            return $ctx['isAdmin'] || in_array((int) $rule->vista_idvista, $ctx['allowedVistaIds'], true);
        });
        $returnQuery = $this->ticketWorkflowReturnQuery($request);
        $vistas = $allowedRules->map(function ($rule) use ($ticket, $ticketId, $ctx, $progress, $reglas, $isTerminalTicket, $returnQuery, $pendingEquipmentUnits, $fallbackPendingVistaId) {
            $vistaId = (int) $rule->vista_idvista;
            $isComplete = TicketFlowProgress::isComplete($rule, $progress);
            $isPartial = !$isComplete && (
                ($progress[(int) $rule->idflujoregla] ?? null) === 'parcial'
                || ($pendingEquipmentUnits > 0 && $vistaId === (int) $fallbackPendingVistaId)
            );
            $isEligible = $this->isViewEligibleForTicket($rule, $reglas, $progress, $ticket, $ticketId);
            $lockId = $this->viewLockId($ticketId, $vistaId);
            $lock = ResourceLock::status('ticket.vista', $lockId);
            $lockedByOther = $lock && ($lock['usuario'] ?? '') !== $ctx['currentUser'];

            $reason = match (true) {
                $isComplete => 'Completada',
                $isTerminalTicket => 'Gestión finalizada',
                !$isEligible => 'Completa primero las vistas anteriores',
                $lockedByOther => 'En atención por ' . ($lock['usuario'] ?? 'otro usuario'),
                default => null,
            };

            return (object) [
                'idvista' => $vistaId,
                'nombre' => $rule->vista_nombre ?? ('Vista ' . $vistaId),
                'orden' => $rule->orden,
                'completada' => $isComplete,
                'estado' => $isPartial
                    ? 'Parcial'
                    : ($isComplete ? 'Realizado' : 'No resuelto'),
                'disponible' => $isComplete || (!$isTerminalTicket && $reason === null),
                'motivo' => $reason,
                'url' => route('modules.tickets.show.vista', ['ticketId' => $ticketId, 'vistaId' => $vistaId] + $returnQuery),
            ];
        });

        return response()->json([
            'ticketId' => $ticketId,
            'vista3RealizadaOParcial' => $vista3RealizadaOParcial,
            'vistas' => $vistas->values(),
        ]);
    }

    public function flowStatus(Request $request, int $ticketId): JsonResponse
    {
        $ctx = $this->ticketsService->resolveAuthContext($request->session()->get('erp_auth', []));
        $returnQuery = $this->ticketWorkflowReturnQuery($request);
        $ticket = DB::table('ticket')->where('idticket', $ticketId)->first();
        if (!$ticket) {
            return response()->json(['message' => 'Gestión no encontrada.'], 404);
        }
        $isTerminalTicket = $this->isTerminalTicket($ticket);

        if (!$ctx['isAdmin'] && !$this->buildTicketIndexQuery($ctx, true)->where('t.idticket', $ticketId)->exists()) {
            abort(403, 'No tienes permiso para ver esta gestión.');
        }

        $flujo = $this->resolveFlujoForTicket((int) $ticket->tipoOperacion_idtipoOperacion);
        $reglas = $flujo ? $this->getFlujoReglas((int) $flujo->idflujo) : collect();
        $latestHistories = collect();
        $ruleIds = $reglas->pluck('idflujoregla')->map(fn ($id) => (int) $id)->all();
        if ($ruleIds !== []) {
            $latestHistories = DB::table('historialflujo')
                ->where('ticket_idticket', $ticketId)
                ->whereIn('flujoregla_idflujoregla', $ruleIds)
                ->orderBy('idhistorialflujo')
                ->get()
                ->groupBy('flujoregla_idflujoregla')
                ->map(fn ($rows) => $rows->last());
        }
        $progress = $latestHistories
            ->map(fn ($history) => (string) $history->resultado)
            ->all();
        $rowCompletion = $this->rowCompletionSnapshots($ticket, $ticketId, $reglas);
        $legacyMissingRows = $this->pendingPartialEquipmentMissingCount($ticket);
        $fallbackPendingVistaId = $reglas
            ->filter(fn ($rule): bool => in_array((int) $rule->vista_idvista, [1, 2, 3, 4, 5, 6], true))
            ->max('vista_idvista');
        $progress = $this->applyRowCompletionProgress($progress, $reglas, $rowCompletion, $legacyMissingRows);
        $hasPendingPartialEquipment = $legacyMissingRows > 0;
        $tempData = $this->decodeTicketTempData($ticket);
        $progressedRuleIds = $latestHistories
            ->filter(fn ($history): bool => $this->isProgressedHistory($history))
            ->keys()
            ->mapWithKeys(fn ($id): array => [(int) $id => true])
            ->all();
        $hasPersistedUnits = !empty($tempData['persisted_units']);
        $vistas = $reglas->map(function ($rule) use (
            $progress,
            $latestHistories,
            $hasPendingPartialEquipment,
            $legacyMissingRows,
            $fallbackPendingVistaId,
            $rowCompletion,
            $tempData,
            $ctx,
            $ticketId,
            $returnQuery,
            $progressedRuleIds,
            $reglas,
            $isTerminalTicket,
            $hasPersistedUnits
        ): array {
            $vistaId = (int) $rule->vista_idvista;
            $rowState = $rowCompletion[$vistaId] ?? null;
            $isComplete = TicketFlowProgress::isComplete($rule, $progress);
            $history = $latestHistories->get((int) $rule->idflujoregla);
            $hasPartialProgress = false;
            $missingRows = 0;
            if ($vistaId === (int) $fallbackPendingVistaId
                && $rowState === null
                && $legacyMissingRows > 0) {
                $isComplete = false;
                $hasPartialProgress = true;
                $missingRows = $legacyMissingRows;
            }
            if ($rowState
                && $rowState['total'] > 0
                && ($rowState['saved'] || ($rowState['completed'] > 0 && $rowState['missing'] > 0))) {
                $missingRows = $rowState['missing'];
                $hasPartialProgress = $rowState['completed'] > 0 && $missingRows > 0;
                if ($missingRows > 0) {
                    $isComplete = false;
                }
            }
            if ($vistaId === 7 && $hasPendingPartialEquipment) {
                $isComplete = false;
                $hasPartialProgress = true;
                if ($missingRows === 0) {
                    $missingRows = $legacyMissingRows;
                }
            }
            $estado = $isComplete
                ? 'Realizado'
                : ($hasPartialProgress ? 'Parcial' : 'No resuelto');
            $rowProgressUser = trim((string) ($tempData['row_completion_users'][$vistaId] ?? ''));
            $username = ($isComplete || $hasPartialProgress)
                ? ($rowProgressUser !== '' && $hasPartialProgress
                    ? $rowProgressUser
                    : trim((string) ($history->usuario_usuario ?? '')))
                : '';

            $result = [
                'orden' => (int) $rule->orden,
                'nombre' => $rule->vista_nombre ?? ('Vista ' . (int) $rule->vista_idvista),
                'resuelta' => $isComplete,
                'pendiente' => !$isComplete && $hasPartialProgress,
                'estado' => $estado,
                'usuario' => $username !== ''
                    ? $this->ticketsService->resolveUserDisplayNameFromUsername($username)
                    : null,
            ];
            if ($result['pendiente'] && $missingRows > 0) {
                $result['faltan'] = $missingRows;
            }

            $ruleIndex = $reglas->search(
                fn ($candidate): bool => (int) $candidate->idflujoregla === (int) $rule->idflujoregla
            );
            $laterRules = $ruleIndex === false ? collect() : $reglas->slice($ruleIndex + 1);
            $hasLaterProgress = $laterRules->contains(function ($laterRule) use (
                $progressedRuleIds
            ): bool {
                return isset($progressedRuleIds[(int) $laterRule->idflujoregla]);
            });
            $canUseRegress = $ctx['canRegressTickets']
                && $isComplete
                && $hasLaterProgress;

            if ($canUseRegress) {
                $hasUnpersistedRows = !empty($rowState['keys']);
                $result['regresarUrl'] = route(
                    'modules.tickets.regress',
                    ['ticketId' => $ticketId, 'vistaId' => $vistaId] + $returnQuery
                );
                $result['puedeRegresar'] = !$isTerminalTicket
                    && (!$hasPersistedUnits || $hasUnpersistedRows);
                if ($hasPersistedUnits && $hasUnpersistedRows) {
                    $result['preservarEnviadas'] = true;
                }
                $result['motivoRegreso'] = $isTerminalTicket
                    ? 'La gestión ya está finalizada.'
                    : ($hasPersistedUnits && !$hasUnpersistedRows
                        ? 'No hay vehículos pendientes para regresar.'
                        : null);
            }

            return $result;
        })->values();

        return response()->json([
            'ticketId' => $ticketId,
            'canRegresar' => $ctx['canRegressTickets'],
            'vistas' => $vistas,
        ]);
    }

    public function regressToView(Request $request, int $ticketId, int $vistaId): JsonResponse
    {
        $ctx = $this->ticketsService->resolveAuthContext($request->session()->get('erp_auth', []));
        if (!$ctx['canRegressTickets']) {
            abort(403, 'No tienes permiso para regresar etapas de esta gestión.');
        }

        $regression = DB::transaction(function () use ($request, $ticketId, $vistaId, $ctx): array {
            $ticket = DB::table('ticket')
                ->where('idticket', $ticketId)
                ->lockForUpdate()
                ->first();
            if (!$ticket) {
                abort(404, 'Gestión no encontrada.');
            }
            if ($this->isTerminalTicket($ticket)) {
                abort(409, 'No se puede regresar una gestión finalizada.');
            }
            $flujo = $this->resolveFlujoForTicket((int) $ticket->tipoOperacion_idtipoOperacion);
            $reglas = $flujo ? $this->getFlujoReglas((int) $flujo->idflujo) : collect();
            $currentRule = $reglas->firstWhere('vista_idvista', $vistaId);
            if (!$currentRule) {
                abort(422, 'La etapa indicada no pertenece al flujo de esta gestión.');
            }

            $currentIndex = $reglas->search(
                fn ($rule): bool => (int) $rule->idflujoregla === (int) $currentRule->idflujoregla
            );
            $laterRules = $currentIndex === false ? collect() : $reglas->slice($currentIndex + 1);
            if ($laterRules->isEmpty()) {
                abort(409, 'No hay etapas posteriores para limpiar.');
            }

            foreach ($reglas->slice($currentIndex === false ? 0 : $currentIndex) as $affectedRule) {
                $lock = ResourceLock::status(
                    'ticket.vista',
                    $this->viewLockId($ticketId, (int) $affectedRule->vista_idvista)
                );
                if ($lock && ($lock['usuario'] ?? '') !== $ctx['currentUser']) {
                    abort(409, 'Una de las etapas está siendo atendida por otra persona.');
                }
            }

            $tempData = $this->decodeTicketTempData($ticket);
            $progress = $this->getRuleProgress($ticketId, $reglas, $ticket);
            if (!TicketFlowProgress::isComplete($currentRule, $progress)) {
                abort(409, 'Solo puedes regresar a una etapa ya realizada.');
            }
            if (!$this->hasLaterTicketProgress($ticketId, $laterRules)) {
                abort(409, 'No hay avances posteriores para limpiar.');
            }

            $persistedUnitKeys = array_fill_keys(
                array_map('strval', array_keys((array) ($tempData['persisted_units'] ?? []))),
                true
            );
            $editableUnitKeys = [];
            if ($persistedUnitKeys !== []) {
                $targetRows = (array) ($tempData['row_completion'][$vistaId] ?? []);
                $editableUnitKeys = array_values(array_filter(
                    array_map('strval', array_filter($targetRows, 'is_scalar')),
                    fn (string $unitKey): bool => !isset($persistedUnitKeys[$unitKey])
                ));
                if ($editableUnitKeys === []) {
                    abort(409, 'No hay vehículos pendientes para regresar; los ya enviados están protegidos.');
                }
            }
            $sourceViewName = trim((string) ($currentRule->vista_nombre ?? '')) ?: 'Vista ' . $vistaId;
            $tempData = $persistedUnitKeys === []
                ? $this->clearLaterTicketTempData($tempData, $laterRules)
                : $this->clearLaterTicketTempDataForPendingUnits(
                    $tempData,
                    $laterRules,
                    array_keys($persistedUnitKeys)
                );
            DB::table('ticket')
                ->where('idticket', $ticketId)
                ->update(['temp_data' => json_encode($tempData, JSON_UNESCAPED_UNICODE)]);

            foreach ($laterRules as $laterRule) {
                $laterVistaId = (int) $laterRule->vista_idvista;
                DB::table('historialflujo')->insert([
                    'flujoregla_idflujoregla' => (int) $laterRule->idflujoregla,
                    'ticket_idticket' => $ticketId,
                    'usuario_usuario' => $ctx['currentUser'],
                    'vista_idvista' => $laterVistaId,
                    'detalle' => 'Etapa reiniciada desde ' . $sourceViewName,
                    'resultado' => self::HISTORIAL_RESULT_PENDIENTE,
                    'fechaejecucion' => now()->format('Y-m-d H:i:s'),
                ]);
            }

            $returnQuery = $this->ticketWorkflowReturnQuery($request);
            $canEditTargetView = $ctx['canAttendTickets']
                && ($ctx['isAdmin'] || in_array($vistaId, $ctx['allowedVistaIds'], true));

            return [
                'url' => $canEditTargetView
                    ? route('modules.tickets.show.vista', [
                        'ticketId' => $ticketId,
                        'vistaId' => $vistaId,
                        'edit' => 1,
                    ] + $returnQuery)
                    : route('modules.tickets', $returnQuery),
                'laterVistaIds' => $laterRules->pluck('vista_idvista')->map(fn ($id): int => (int) $id)->all(),
            ];
        });

        foreach ($regression['laterVistaIds'] as $laterVistaId) {
            $this->releaseTicketViewLock($ticketId, $laterVistaId, $ctx['currentUser']);
        }
        $this->publishResourceEvent('ticket', (string) $ticketId, 'updated', [
            'action' => 'regress',
            'vistaId' => $vistaId,
        ]);

        return response()->json([
            'message' => 'Se limpiaron las etapas posteriores.',
            'url' => $regression['url'],
        ]);
    }

    private function hasLaterTicketProgress(int $ticketId, Collection $laterRules): bool
    {
        if ($laterRules->isEmpty()) {
            return false;
        }

        $ruleIds = $laterRules->pluck('idflujoregla')->map(fn ($id): int => (int) $id)->all();
        $latestHistories = DB::table('historialflujo')
            ->where('ticket_idticket', $ticketId)
            ->whereIn('flujoregla_idflujoregla', $ruleIds)
            ->orderBy('idhistorialflujo')
            ->get()
            ->groupBy('flujoregla_idflujoregla')
            ->map(fn ($rows) => $rows->last());

        return $laterRules->contains(fn ($rule): bool => $this->isProgressedHistory(
            $latestHistories->get((int) $rule->idflujoregla)
        ));
    }

    private function isProgressedHistory(?object $history): bool
    {
        $result = (string) ($history->resultado ?? '');
        if (in_array($result, [
            self::HISTORIAL_RESULT_ATENDIENDO,
            self::HISTORIAL_RESULT_COMPLETADO,
            self::HISTORIAL_RESULT_FINALIZADO,
        ], true)) {
            return true;
        }

        return $result === self::HISTORIAL_RESULT_PENDIENTE
            && str_starts_with(trim((string) ($history->detalle ?? '')), 'Avance parcial:');
    }

    private function clearLaterTicketTempDataForPendingUnits(
        array $tempData,
        Collection $laterRules,
        array $persistedUnitKeys
    ): array
    {
        $persistedData = $this->ticketsService->tempDataForEquipmentUnits($tempData, $persistedUnitKeys);
        $clearedData = $this->clearLaterTicketTempData($tempData, $laterRules);
        $laterVistaIds = $laterRules->pluck('vista_idvista')->map(fn ($id): int => (int) $id)->all();

        $assignmentFieldsByVista = [
            1 => ['placas', 'operadores', 'planes'],
            2 => ['imeis', 'component_imeis', 'numeros'],
        ];
        foreach ($assignmentFieldsByVista as $vistaId => $fields) {
            if (!in_array($vistaId, $laterVistaIds, true)) {
                continue;
            }

            foreach ($fields as $field) {
                $clearedData[$field] = $persistedData[$field] ?? [];
            }
        }

        if (in_array(2, $laterVistaIds, true)) {
            foreach (['personalReceptor', 'fechaHoraRecepcion'] as $field) {
                if (array_key_exists($field, $tempData)) {
                    $clearedData[$field] = $tempData[$field];
                }
            }
        }

        if (in_array(4, $laterVistaIds, true)) {
            $persistedLookup = array_fill_keys($persistedUnitKeys, true);
            $clearedData['returned_equipment_units'] = array_intersect_key(
                (array) ($tempData['returned_equipment_units'] ?? []),
                $persistedLookup
            );
        }

        if (in_array(5, $laterVistaIds, true)) {
            $persistedServiceIds = [];
            foreach ((array) ($persistedData['planes'] ?? []) as $units) {
                foreach ((array) $units as $assignments) {
                    foreach (is_array($assignments) ? $assignments : [$assignments] as $assignment) {
                        [$serviceId] = array_pad(explode('_', (string) $assignment, 2), 2, '');
                        if ($serviceId !== '') {
                            $persistedServiceIds[$serviceId] = true;
                        }
                    }
                }
            }
            $clearedData['credenciales'] = array_intersect_key(
                (array) ($tempData['credenciales'] ?? []),
                $persistedServiceIds
            );
        }

        if (in_array(1, $laterVistaIds, true) && !empty($tempData['vehiculos'])) {
            $persistedPlates = collect($persistedData['placas'] ?? [])
                ->flatMap(fn ($units) => is_array($units) ? $units : [])
                ->filter(fn ($plate): bool => is_scalar($plate) && trim((string) $plate) !== '')
                ->map(fn ($plate): string => mb_strtoupper(trim((string) $plate)))
                ->unique()
                ->all();
            $clearedData['vehiculos'] = array_values(array_filter(
                (array) $tempData['vehiculos'],
                fn ($vehicle): bool => in_array(
                    mb_strtoupper(trim((string) ($vehicle['placa'] ?? ''))),
                    $persistedPlates,
                    true
                )
            ));
        }

        return $clearedData;
    }

    private function clearLaterTicketTempData(array $tempData, Collection $laterRules): array
    {
        $laterVistaIds = $laterRules
            ->pluck('vista_idvista')
            ->map(fn ($id): int => (int) $id)
            ->all();

        foreach (['row_completion', 'row_completion_saved', 'row_completion_users'] as $field) {
            foreach ($laterVistaIds as $laterVistaId) {
                unset($tempData[$field][$laterVistaId], $tempData[$field][(string) $laterVistaId]);
            }
            if (($tempData[$field] ?? []) === []) {
                unset($tempData[$field]);
            }
        }

        $fieldsByVista = [
            2 => ['comentario_vista2', 'comentario', 'numeros', 'imeis', 'component_imeis', 'personalReceptor', 'fechaHoraRecepcion'],
            3 => ['comentario_vista3'],
            4 => ['comentario_vista4', 'comentario_devolucion', 'returned_equipment_units'],
            5 => ['comentario_vista5', 'credenciales'],
            6 => ['comentario_vista6'],
            7 => ['comentario_vista7'],
        ];
        $commentNumbersByVista = [2 => 1, 5 => 2, 6 => 3, 7 => 4];

        foreach ($laterVistaIds as $laterVistaId) {
            foreach ($fieldsByVista[$laterVistaId] ?? [] as $field) {
                unset($tempData[$field]);
            }
            if (isset($commentNumbersByVista[$laterVistaId])) {
                unset($tempData['comentarios'][$commentNumbersByVista[$laterVistaId]]);
            }
        }
        if (($tempData['comentarios'] ?? []) === []) {
            unset($tempData['comentarios']);
        }

        return $tempData;
    }

    private function pendingPartialEquipmentMissingCount(object $ticket): int
    {
        $tempData = json_decode((string) ($ticket->temp_data ?? ''), true);
        $persistedUnits = is_array($tempData)
            ? array_keys((array) ($tempData['persisted_units'] ?? []))
            : [];
        if ($persistedUnits === [] || empty($ticket->pedidoReferencia)) {
            return 0;
        }

        $reference = (string) $ticket->pedidoReferencia;
        $quoteNumbers = DB::table('cotizacion')
            ->where('batch_id', $reference)
            ->exists()
            ? DB::table('cotizacion')->where('batch_id', $reference)->pluck('nroCotizacion')
            : collect([$reference]);
        $expectedUnits = DB::table('detallecotizacion as d')
            ->join('cotizacion as c', 'c.nroCotizacion', '=', 'd.cotizacion_nroCotizacion')
            ->join('almacen as a', 'a.idalmacen', '=', 'd.almacen_idalmacen')
            ->join('tipoelemento as te', 'te.idtipoElemento', '=', 'a.tipoElemento_idtipoElemento')
            ->whereIn('d.cotizacion_nroCotizacion', $quoteNumbers)
            ->whereIn(DB::raw("LOWER(TRIM(COALESCE(a.usaRedMovil, '')))"), ['s', 'si', 'sí', '1', 'y', 'yes'])
            ->whereRaw('LOWER(TRIM(te.nombre)) NOT LIKE ?', ['%plan%'])
            ->whereRaw('LOWER(TRIM(te.nombre)) NOT LIKE ?', ['%servicio%'])
            ->get(['d.iddetalleCotizacion', 'd.cantidad']);
        $persistedLookup = array_fill_keys(array_map('strval', $persistedUnits), true);
        $missingUnits = 0;
        foreach ($expectedUnits as $item) {
            for ($unitIndex = 0; $unitIndex < (int) $item->cantidad; $unitIndex++) {
                if (!isset($persistedLookup[$item->iddetalleCotizacion . ':' . $unitIndex])) {
                    $missingUnits++;
                }
            }
        }

        return $missingUnits;
    }

    public function showVista(Request $request, int $ticketId, int $vistaId): View|RedirectResponse
    {
        $returnQuery = $this->ticketWorkflowReturnQuery($request);
        $authData = $request->session()->get('erp_auth', []);
        $ctx = $this->ticketsService->resolveAuthContext($authData);
        if (!$ctx['isAdmin'] && !$ctx['canAttendTickets']) {
            abort(403, 'No tienes permiso para atender gestiones.');
        }

        $ticket = DB::table('ticket')->where('idticket', $ticketId)->first();
        if (!$ticket) {
            return redirect()->route('modules.tickets', $returnQuery)->with('error', 'Ticket no encontrado.');
        }
        $isTerminalTicket = in_array(
            mb_strtolower(trim((string) $ticket->estado)),
            ['resuelto', 'cancelado', 'anulado'],
            true
        );

        $flujo = $this->resolveFlujoForTicket((int) $ticket->tipoOperacion_idtipoOperacion);
        $reglas = $flujo ? $this->getFlujoReglas((int) $flujo->idflujo) : collect();
        $currentRule = $reglas->firstWhere('vista_idvista', $vistaId);
        if (!$currentRule) {
            return redirect()->route('modules.tickets.show', ['ticketId' => $ticketId] + $returnQuery)
                ->with('error', 'La vista no pertenece al flujo de esta gestión.');
        }

        if (!$ctx['isAdmin'] && !in_array($vistaId, $ctx['allowedVistaIds'], true)) {
            abort(403, 'No tienes permiso para ver esta vista.');
        }

        if (!$this->getLatestHistorial($ticketId)) {
            $this->createInitialHistorial($ticketId, (int) $ticket->tipoOperacion_idtipoOperacion, $ctx['currentUser']);
        }
        $progress = $this->getRuleProgress($ticketId, $reglas, $ticket);
        $isComplete = TicketFlowProgress::isComplete($currentRule, $progress);
        $stepIndex = $reglas->search(
            fn ($rule) => (int) $rule->idflujoregla === (int) $currentRule->idflujoregla
        );
        $canEditCompletedView = $isComplete
            && !$isTerminalTicket
            && TicketFlowProgress::canEditCompletedRule($currentRule, $reglas, $progress);
        $editingCompletedView = false;
        $readerMode = $isComplete;

        if ($isComplete && $request->boolean('edit')) {
            if (!$canEditCompletedView) {
                return redirect()->route('modules.tickets.show.vista', [
                    'ticketId' => $ticketId,
                    'vistaId' => $vistaId,
                ] + $returnQuery)->with('error', 'Esta vista ya no se puede editar; solo está disponible para lectura.');
            }
            if ($this->hasLaterViewLockByOther($ticketId, $currentRule, $reglas, $ctx['currentUser'])) {
                return redirect()->route('modules.tickets.show.vista', [
                    'ticketId' => $ticketId,
                    'vistaId' => $vistaId,
                ] + $returnQuery)->with('error', 'No se puede editar mientras otra persona está atendiendo una vista posterior.');
            }

            $editingCompletedView = true;
            $readerMode = false;
        } elseif (!$isComplete && ($isTerminalTicket
            || !$this->isViewEligibleForTicket($currentRule, $reglas, $progress, $ticket, $ticketId))) {
            return redirect()->route('modules.tickets.show', ['ticketId' => $ticketId] + $returnQuery)
                ->with('error', $isTerminalTicket
                    ? 'Esta gestión ya está finalizada.'
                    : 'Completa las vistas anteriores antes de atender esta vista única.');
        }

        $vista = DB::table('vista')->where('idvista', $vistaId)->first();
        if (!$vista) {
            return redirect()->route('modules.tickets.show', ['ticketId' => $ticketId] + $returnQuery)
                ->with('error', 'Vista no encontrada.');
        }
        $viewName = $this->resolveViewName($vistaId);
        if ($viewName === null) {
            abort(404, 'Plantilla de vista no encontrada.');
        }

        $tipoOperacion = DB::table('tipooperacion')
            ->where('idtipoOperacion', $ticket->tipoOperacion_idtipoOperacion)
            ->first();
        $extraData = $this->ticketsService->buildShowExtraData($ticket, $vistaId, $ticketId);
        $extraData['persistedProgrammedAssignmentKeys'] = $this->persistedProgrammedAssignmentKeys(
            (array) ($extraData['tempData'] ?? [])
        );
        $rowCompletion = $this->rowCompletionSnapshots($ticket, $ticketId, $reglas, true);
        $currentRowCompletion = $rowCompletion[$vistaId] ?? null;
        $extraData['rowCompletionSelected'] = $currentRowCompletion['selected'] ?? [];
        $extraData['rowCompletionTotal'] = $currentRowCompletion['total'] ?? 0;
        $extraData['canSaveRowProgress'] = ($currentRowCompletion['total'] ?? 0) > 0;
        if ($currentRowCompletion !== null && in_array($vistaId, [1, 2, 3, 4, 5], true)) {
            $extraData['activeEquipmentUnitKeys'] = $currentRowCompletion['keys'];
        } elseif ($vistaId === 6) {
            $extraData['activeProgrammedAssignmentKeys'] = $this->activeProgrammedAssignmentKeys(
                $currentRowCompletion,
                (array) ($extraData['persistedProgrammedAssignmentKeys'] ?? [])
            );
        } elseif ($vistaId === 7) {
            $extraData['activeEquipmentUnitKeys'] = array_keys(
                (array) data_get($extraData, 'tempData.persisted_units', [])
            );
        }
        $extraData['returnedEquipmentUnits'] = (array) data_get(
            $extraData,
            'tempData.returned_equipment_units',
            []
        );
        $hasSavedPartialRowProgress = $currentRowCompletion
            && $currentRowCompletion['saved']
            && $currentRowCompletion['completed'] > 0
            && $currentRowCompletion['missing'] > 0;
        $isPartialRowsProgress = in_array($vistaId, [1, 2, 3, 4, 5], true)
            && !$isComplete
            && $hasSavedPartialRowProgress;
        $extraData['previousViewComments'] = $this->ticketsService->previousViewComments(
            (array) ($extraData['tempData'] ?? []),
            $reglas->take($stepIndex === false ? 0 : $stepIndex)
        );
        $persistedUnitKeys = array_fill_keys((array) ($extraData['persistedUnits'] ?? []), true);
        $canAddPartial = in_array($vistaId, [1, 2, 3, 4, 5], true)
            && ($isComplete || $isPartialRowsProgress)
            && !$isTerminalTicket
            && ($isPartialRowsProgress
                || $this->hasIncompleteUnpersistedEquipmentUnits($extraData, $persistedUnitKeys, $vistaId));
        $partialMode = $request->boolean('partial') && $canAddPartial;
        if ($partialMode) {
            $readerMode = false;
        } elseif ($isPartialRowsProgress) {
            $readerMode = true;
        }
        $showCompletedViewHistory = $isComplete && $readerMode && !$partialMode;
        $partialEditableFields = $canAddPartial
            ? $this->partialEditableFieldsForVista(
                $vistaId,
                $reglas,
                $progress,
                (array) ($extraData['tempData'] ?? [])
            )
            : [];
        $canEditPartialCurrentData = $canAddPartial
            && TicketFlowProgress::isWithinEditWindow($currentRule, $reglas, $progress);

        $readyUnitKeys = [];
        $canFinalizeTicket = false;
        if ($vistaId === 6) {
            $readyPlates = app(OperacionesProgramacionService::class)->finalizedAssignmentPlates($ticketId);
            $readyUnitKeys = $this->readyUnpersistedEquipmentUnitKeys(
                $extraData,
                $persistedUnitKeys,
                $readyPlates
            );
            $extraData['readyEquipmentUnitKeys'] = $readyUnitKeys;
        } elseif ($isFinalRule = $stepIndex !== false && $stepIndex === $reglas->count() - 1) {
            $canFinalizeTicket = $this->canFinalizeTicket($ticketId, $reglas, $progress, $extraData);
        }
        if ($vistaId === 1 && !empty($extraData['clienteId'])) {
            $allowedContactTypes = $this->clienteService->getAllowedContactTypes($ctx['currentUser']);
            $extraData['contactoTipos'] = $this->clienteService->getTiposContacto($allowedContactTypes)
                ->map(fn ($tipo) => [
                    'id' => (int) $tipo->idtipoContacto,
                    'label' => (string) ($tipo->detalle ?? ''),
                ])
                ->values()
                ->all();
            $extraData['contactosCliente'] = $this->clienteService
                ->getContactosByCliente((string) $extraData['clienteId'], $allowedContactTypes)
                ->map(fn ($contacto) => [
                    'id' => (int) $contacto->idcontacto,
                    'label' => (string) $contacto->label_completo,
                    'nombreApellido' => (string) ($contacto->nombreApellido ?? ''),
                    'tipoDetalle' => (string) ($contacto->tipoDetalle ?? ''),
                    'numero' => (string) ($contacto->numero ?? ''),
                ])
                ->values()
                ->all();
        }
        $ticketContacto = !empty($ticket->contacto_idcontacto)
            ? DB::table('contacto as c')
                ->leftJoin('tipocontacto as tc', 'c.tipoContacto_idtipoContacto', '=', 'tc.idtipoContacto')
                ->where('c.idcontacto', $ticket->contacto_idcontacto)
                ->first([
                    'c.idcontacto',
                    'c.nombreApellido',
                    'c.cargo',
                    'c.correo',
                    'c.numero',
                    'tc.detalle as tipoDetalle',
                ])
            : null;

        $currentUser = $ctx['currentUser'];
        $lockResource = 'ticket.vista';
        $lockId = $this->viewLockId($ticketId, $vistaId);
        if (!$readerMode) {
            $lockResult = ResourceLock::acquire($lockResource, $lockId, $currentUser);
            if (!$lockResult['success']) {
                return redirect()->route('modules.tickets.show', ['ticketId' => $ticketId] + $returnQuery)
                    ->with('error', 'Esta vista está siendo atendida por ' . ($lockResult['lock']['usuario'] ?? 'otro usuario') . '.');
            }
            if (!empty($lockResult['lock'])) {
                $this->publishLockEvent($lockResource, $lockId, $currentUser, 'locked', $lockResult['lock']['expires_at'] ?? null);
            }
        }

        if (!$readerMode && !$editingCompletedView) {
            $latestForRule = DB::table('historialflujo')
                ->where('ticket_idticket', $ticketId)
                ->where('flujoregla_idflujoregla', (int) $currentRule->idflujoregla)
                ->orderByDesc('idhistorialflujo')
                ->first();
            if (!$hasSavedPartialRowProgress
                && (($latestForRule->resultado ?? null) !== self::HISTORIAL_RESULT_ATENDIENDO
                    || (string) ($latestForRule->usuario_usuario ?? '') !== $currentUser)) {
                DB::table('historialflujo')->insert([
                    'flujoregla_idflujoregla' => (int) $currentRule->idflujoregla,
                    'ticket_idticket' => $ticketId,
                    'usuario_usuario' => $currentUser,
                    'vista_idvista' => $vistaId,
                    'detalle' => 'Orden ' . $currentRule->orden,
                    'resultado' => self::HISTORIAL_RESULT_ATENDIENDO,
                    'fechaejecucion' => now()->format('Y-m-d H:i:s'),
                ]);
                $this->publishResourceEvent('ticket', (string) $ticketId, 'updated', ['action' => 'attend', 'vistaId' => $vistaId]);
            }
        }

        $isFinalRule = $stepIndex !== false && $stepIndex === $reglas->count() - 1;
        $nextRule = $isFinalRule
            ? null
            : $this->resolveNextAvailableRule(
                $currentRule,
                $reglas,
                $progress,
                $ctx['allowedVistaIds'],
                $ctx['isAdmin'],
                $ticketId,
                $currentUser
            );
        $historial = $this->getLatestHistorial($ticketId);
        $returnToDispatch = ($returnQuery['return_to'] ?? null) === 'dispatch'
            || str_contains((string) $request->getRequestUri(), 'return_to=dispatch');
        $cancelQuery = $returnQuery + ($editingCompletedView ? ['edit' => '1'] : []);
        $editUrl = route('modules.tickets.show.vista', [
            'ticketId' => $ticketId,
            'vistaId' => $vistaId,
        ] + $returnQuery + ['edit' => '1']);
        $actionLabel = 'Confirmar';
        if (!$returnToDispatch && !$editingCompletedView) {
            if ($partialMode) {
                $actionLabel = $nextRule ? 'Continuar' : 'Confirmar datos pendientes';
            } elseif ($vistaId !== 4) {
                $actionLabel = $isFinalRule
                    ? 'Finalizar gestión'
                    : ($nextRule ? 'Continuar' : 'Confirmar');
            }
        }

        return view($viewName, array_merge([
            'ticket' => $ticket,
            'isGestionesWorkflow' => true,
            'historial' => $historial,
            'vista' => $vista,
            'tipoOperacion' => $tipoOperacion,
            'user' => $authData,
            'readerMode' => $readerMode,
            'showCompletedViewHistory' => $showCompletedViewHistory,
            'canEditCompletedView' => $canEditCompletedView,
            'canAddPartial' => $canAddPartial,
            'partialMode' => $partialMode,
            'canEditPartialCurrentData' => $canEditPartialCurrentData,
            'canCorrectVista1Assignments' => in_array('placas', $partialEditableFields, true),
            'canCorrectVista2Assignments' => in_array('imeis', $partialEditableFields, true),
            'canUpdateContactInPartial' => empty($ticket->contacto_idcontacto)
                || in_array('contacto_idcontacto', $partialEditableFields, true),
            'partialUrl' => route('modules.tickets.show.vista', [
                'ticketId' => $ticketId,
                'vistaId' => $vistaId,
            ] + $returnQuery + ['partial' => '1']),
            'ticketUrl' => $returnToDispatch
                ? route('modules.almacen.despacho.index')
                : route('modules.tickets.show', ['ticketId' => $ticketId] + $returnQuery),
            'returnToDispatch' => $returnToDispatch,
            'editingCompletedView' => $editingCompletedView,
            'editUrl' => $editUrl,
            'actionLabel' => $actionLabel,
            'actionValue' => $editingCompletedView
                ? 'edit_save'
                : ($partialMode
                    ? 'partial_save'
                    : ($isFinalRule ? 'finish' : 'complete')),
            'currentStep' => $stepIndex === false ? 1 : $stepIndex + 1,
            'totalSteps' => $reglas->count(),
            'nextVistaId' => $nextRule ? (int) $nextRule->vista_idvista : null,
            'cancelUrl' => route('modules.tickets.cancel', ['ticketId' => $ticketId] + $cancelQuery),
            'advanceUrl' => route('modules.tickets.advance', ['ticketId' => $ticketId] + $returnQuery),
            'lockResource' => $lockResource,
            'lockId' => $lockId,
            'ticketContacto' => $ticketContacto,
            'canAdvance' => $vistaId === 6
                ? !empty($extraData['activeProgrammedAssignmentKeys'])
                : ($vistaId === 7
                    ? $canFinalizeTicket
                    : $this->ticketsService->canAdvanceView(
                        $vistaId,
                        $extraData,
                        $request->session()->get('_old_input', [])
                    )),
        ], $extraData));
    }

    public function refreshAssignmentOptions(Request $request, int $ticketId, int $vistaId): JsonResponse
    {
        if (!in_array($vistaId, [1, 2], true)) {
            abort(404);
        }

        $authData = $request->session()->get('erp_auth', []);
        $ctx = $this->ticketsService->resolveAuthContext($authData);
        if (!$ctx['isAdmin'] && !$ctx['canAttendTickets']) {
            abort(403, 'No tienes permiso para atender gestiones.');
        }
        if (!$ctx['isAdmin'] && !in_array($vistaId, $ctx['allowedVistaIds'], true)) {
            abort(403, 'No tienes permiso para ver esta vista.');
        }

        $ticket = DB::table('ticket')->where('idticket', $ticketId)->first();
        if (!$ticket) {
            abort(404, 'Ticket no encontrado.');
        }

        $flow = $this->resolveFlujoForTicket((int) $ticket->tipoOperacion_idtipoOperacion);
        $rules = $flow ? $this->getFlujoReglas((int) $flow->idflujo) : collect();
        $currentRule = $rules->firstWhere('vista_idvista', $vistaId);
        if (!$currentRule) {
            abort(404, 'La vista no pertenece al flujo de esta gestión.');
        }

        $progress = $this->getRuleProgress($ticketId, $rules, $ticket);
        $isComplete = TicketFlowProgress::isComplete($currentRule, $progress);
        $isTerminalTicket = in_array(
            mb_strtolower(trim((string) $ticket->estado)),
            ['resuelto', 'cancelado', 'anulado'],
            true
        );
        if (!$isComplete && ($isTerminalTicket
            || !$this->isViewEligibleForTicket($currentRule, $rules, $progress, $ticket, $ticketId))) {
            abort(403, 'Esta vista no está disponible para esta gestión.');
        }

        $viewData = $this->ticketsService->buildShowExtraData($ticket, $vistaId, $ticketId);
        $imeisByDevice = [];
        $addImeis = static function ($deviceId, $imeis) use (&$imeisByDevice): void {
            $deviceId = (string) $deviceId;
            if ($deviceId === '') {
                return;
            }

            $imeisByDevice[$deviceId] = collect($imeis)
                ->map(fn ($imei) => trim((string) $imei))
                ->filter()
                ->merge($imeisByDevice[$deviceId] ?? [])
                ->unique()
                ->values()
                ->all();
        };

        foreach ($viewData['equipamiento'] ?? [] as $item) {
            $addImeis($item->almacen_idalmacen ?? '', $item->availableImeis ?? []);
        }
        foreach (['products', 'sensors', 'accessories'] as $category) {
            foreach ($viewData['componentAssignments'][$category] ?? [] as $component) {
                $addImeis($component['almacen_idalmacen'] ?? '', $component['availableImeis'] ?? []);
            }
        }

        $phoneOptionsByOperator = collect($viewData['numerosTelefonicos'] ?? [])
            ->groupBy(fn ($number) => (string) ($number->operador_idoperador ?? ''))
            ->map(fn ($numbers) => $numbers->pluck('numeroTelefonico')->map(fn ($number) => (string) $number)->values()->all())
            ->all();
        $allowedContactTypes = $this->clienteService->getAllowedContactTypes($ctx['currentUser']);
        $contactTypes = $this->clienteService->getTiposContacto($allowedContactTypes)
            ->map(fn($tipo) => [
                'id' => (int) $tipo->idtipoContacto,
                'label' => (string) ($tipo->detalle ?? ''),
            ])
            ->filter(fn($tipo) => $tipo['id'] > 0 && trim($tipo['label']) !== '')
            ->values()
            ->all();

        return response()->json([
            'vehicles' => collect($viewData['vehiculos'] ?? [])
                ->pluck('placa')
                ->map(fn ($plate) => trim((string) $plate))
                ->filter()
                ->unique()
                ->values()
                ->all(),
            'operators' => collect($viewData['operadores'] ?? [])
                ->map(fn ($operator) => [
                    'id' => (string) ($operator->idoperador ?? ''),
                    'name' => (string) ($operator->nombre ?? ''),
                ])
                ->filter(fn ($operator) => $operator['id'] !== '' && $operator['name'] !== '')
                ->values()
                ->all(),
            'phoneOptionsByOperator' => $phoneOptionsByOperator,
            'imeisByDevice' => $imeisByDevice,
            'contactTypes' => $contactTypes,
            'vehicleTypes' => collect($viewData['tipoVehiculos'] ?? [])
                ->map(fn($tipo) => [
                    'id' => (string) ($tipo->idtipoVehiculo ?? ''),
                    'name' => (string) ($tipo->nombre ?? ''),
                ])
                ->filter(fn($tipo) => $tipo['id'] !== '' && $tipo['name'] !== '')
                ->values()
                ->all(),
        ], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function storeVistaContacto(Request $request, int $ticketId): JsonResponse
    {
        $authData = $request->session()->get('erp_auth', []);
        $ctx = $this->ticketsService->resolveAuthContext($authData);
        if (!$ctx['isAdmin'] && !$ctx['canAttendTickets']) {
            abort(403, 'No tienes permiso para atender gestiones.');
        }

        $ticket = DB::table('ticket')->where('idticket', $ticketId)->first();
        if (!$ticket) {
            return response()->json(['ok' => false, 'message' => 'Ticket no encontrado.'], 404);
        }
        if (in_array(mb_strtolower(trim((string) $ticket->estado)), ['resuelto', 'cancelado', 'anulado'], true)) {
            return response()->json(['ok' => false, 'message' => 'Esta gestión ya está finalizada.'], 409);
        }

        $lock = ResourceLock::status('ticket.vista', $this->viewLockId($ticketId, 1));
        if (!$lock || ($lock['usuario'] ?? '') !== $ctx['currentUser']) {
            return response()->json(['ok' => false, 'message' => 'Debes tener abierta la Vista 1 para crear un contacto.'], 409);
        }

        $clienteId = $this->resolveTicketClienteId($ticket);
        if (!$clienteId) {
            return response()->json(['ok' => false, 'message' => 'No se encontró el cliente de la cotización.'], 422);
        }

        $validated = $request->validate([
            'tipoContacto_idtipoContacto' => ['required', 'integer', 'exists:tipocontacto,idtipoContacto'],
            'nombreApellido' => ['required', 'string', 'min:5', 'max:100', 'regex:' . self::SAFE_TEXT_REGEX],
            'cargo' => ['nullable', 'string', 'min:2', 'max:50', 'regex:' . self::SAFE_TEXT_REGEX],
            'correo' => ['required', 'email', 'max:100'],
            'correo2' => ['nullable', 'email', 'max:100'],
            'numero' => ['required', 'digits:9'],
            'numero2' => ['nullable', 'digits:9'],
        ]);

        $allowedContactTypes = $this->clienteService->getAllowedContactTypes($ctx['currentUser']);
        if (!in_array('*', $allowedContactTypes, true)
            && !in_array((int) $validated['tipoContacto_idtipoContacto'], $allowedContactTypes, true)) {
            return response()->json([
                'ok' => false,
                'message' => 'No tienes permiso para asignar este tipo de contacto.',
            ], 403);
        }

        $contactoId = DB::transaction(function () use ($validated, $clienteId): int {
            $nextId = ((int) DB::table('contacto')->max('idcontacto')) + 1;
            DB::table('contacto')->insert([
                'idcontacto' => $nextId,
                'cliente_idcliente' => $clienteId,
                'tipoContacto_idtipoContacto' => $validated['tipoContacto_idtipoContacto'],
                'nombreApellido' => $validated['nombreApellido'],
                'cargo' => $validated['cargo'] ?? null,
                'correo' => $validated['correo'],
                'correo2' => $validated['correo2'] ?? null,
                'numero' => $validated['numero'],
                'numero2' => $validated['numero2'] ?? null,
            ]);

            return $nextId;
        });

        $contacto = $this->clienteService
            ->getContactosByCliente($clienteId, $allowedContactTypes)
            ->firstWhere('idcontacto', $contactoId);

        return response()->json([
            'ok' => true,
            'message' => 'Contacto creado correctamente.',
            'data' => [
                'id' => (int) $contacto->idcontacto,
                'label' => (string) $contacto->label_completo,
                'nombreApellido' => (string) ($contacto->nombreApellido ?? ''),
                'tipoDetalle' => (string) ($contacto->tipoDetalle ?? ''),
                'numero' => (string) ($contacto->numero ?? ''),
            ],
        ], 201);
    }

    public function cancel(Request $request, int $ticketId): RedirectResponse
    {
        $returnQuery = $this->ticketWorkflowReturnQuery($request);
        $authData = $request->session()->get('erp_auth', []);
        $ctx = $this->ticketsService->resolveAuthContext($authData);
        $currentUser = $ctx['currentUser'];
        $vistaId = (int) $request->input('current_vista_id', 0);
        if (!$ctx['isAdmin'] && !$ctx['canAttendTickets']) {
            abort(403, 'No tienes permiso para atender gestiones.');
        }
        if ($vistaId <= 0) {
            return redirect()->route('modules.tickets', $returnQuery)->with('error', 'No se indicó la vista que se está atendiendo.');
        }

        $lockResource = 'ticket.vista';
        $lockId = $this->viewLockId($ticketId, $vistaId);
        $lockInfo = ResourceLock::status($lockResource, $lockId);
        if ($lockInfo && ($lockInfo['usuario'] ?? '') !== $currentUser) {
            return redirect()->route('modules.tickets.show', ['ticketId' => $ticketId] + $returnQuery)
                ->with('error', 'Esta vista está siendo atendida por ' . ($lockInfo['usuario'] ?? 'otro usuario') . '.');
        }

        $ticket = DB::table('ticket')->where('idticket', $ticketId)->first();

        if ($ticket && $vistaId > 0) {
            $flujo = $this->resolveFlujoForTicket((int) $ticket->tipoOperacion_idtipoOperacion);
            $reglas = $flujo ? $this->getFlujoReglas((int) $flujo->idflujo) : collect();
            $currentRule = $reglas->firstWhere('vista_idvista', $vistaId);
            $latestForRule = $currentRule
                ? DB::table('historialflujo')
                    ->where('ticket_idticket', $ticketId)
                    ->where('flujoregla_idflujoregla', (int) $currentRule->idflujoregla)
                    ->orderByDesc('idhistorialflujo')
                    ->first()
                : null;
            $isTerminalTicket = in_array(
                mb_strtolower(trim((string) $ticket->estado)),
                ['resuelto', 'cancelado', 'anulado'],
                true
            );
            if ($currentRule
                && !$request->boolean('edit')
                && !$isTerminalTicket
                && ($latestForRule->resultado ?? null) === self::HISTORIAL_RESULT_ATENDIENDO
                && (string) ($latestForRule->usuario_usuario ?? '') === $currentUser
                && ($ctx['isAdmin'] || in_array($vistaId, $ctx['allowedVistaIds'], true))) {
                DB::table('historialflujo')->insert([
                    'flujoregla_idflujoregla' => (int) $currentRule->idflujoregla,
                    'ticket_idticket' => $ticketId,
                    'usuario_usuario' => $currentUser,
                    'vista_idvista' => $vistaId,
                    'detalle' => 'Cancelado por usuario',
                    'resultado' => self::HISTORIAL_RESULT_PENDIENTE,
                    'fechaejecucion' => now()->format('Y-m-d H:i:s'),
                ]);
            }
        }

        if ($lockInfo && ($lockInfo['usuario'] ?? '') === $currentUser) {
            ResourceLock::release($lockResource, $lockId, $currentUser);
            $this->publishLockEvent($lockResource, $lockId, $currentUser, 'released', null);
        }

        $this->publishResourceEvent('ticket', (string) $ticketId, 'updated', ['action' => 'cancel']);

        if ($request->boolean('edit')) {
            return redirect()->route('modules.tickets.show.vista', [
                'ticketId' => $ticketId,
                'vistaId' => $vistaId,
            ] + $returnQuery)->with('info', 'Edición cancelada; la vista continúa en modo lectura.');
        }

        if ($request->query('return_to') === 'dispatch') {
            return redirect()
                ->route('modules.almacen.despacho.index')
                ->with('success', 'Atención cancelada. Regresaste a Despacho.');
        }

        return redirect()
            ->route('modules.tickets.show', ['ticketId' => $ticketId] + $returnQuery)
            ->with('success', 'Ticket liberado correctamente.');
    }

    public function advance(
        Request $request,
        int $ticketId,
        OperacionesProgramacionService $programacionService
    ): RedirectResponse
    {
        $authData = $request->session()->get('erp_auth', []);
        $ctx = $this->ticketsService->resolveAuthContext($authData);
        $currentUser = $ctx['currentUser'];
        $vistaId = (int) $request->input('current_vista_id', 0);
        $returnQuery = $this->ticketWorkflowReturnQuery($request);
        $returnToDispatch = $request->query('return_to') === 'dispatch';

        $ticket = DB::table('ticket')
            ->where('idticket', $ticketId)
            ->first();

        if (!$ticket) {
            return redirect()
                ->route('modules.tickets', $returnQuery)
                ->with('error', 'Ticket no encontrado.');
        }
        if (in_array(mb_strtolower(trim((string) $ticket->estado)), ['resuelto', 'cancelado', 'anulado'], true)) {
            return redirect()
                ->route('modules.tickets.show', ['ticketId' => $ticketId] + $returnQuery)
                ->with('error', 'Esta gestión ya está finalizada.');
        }

        if ($vistaId <= 0) {
            return redirect()->route('modules.tickets', $returnQuery)->with('error', 'No se indicó la vista que se está atendiendo.');
        }

        $flujo = $this->resolveFlujoForTicket((int) $ticket->tipoOperacion_idtipoOperacion);
        if (!$flujo) {
            return redirect()
                ->route('modules.tickets', $returnQuery)
                ->with('error', 'No se encontró flujo para el tipo de operación del ticket.');
        }

        $reglas = $this->getFlujoReglas((int) $flujo->idflujo);
        $currentRule = $reglas->firstWhere('vista_idvista', $vistaId);
        if (!$currentRule) {
            return redirect()
                ->route('modules.tickets.show', ['ticketId' => $ticketId] + $returnQuery)
                ->with('error', 'La vista indicada no pertenece al flujo de esta gestión.');
        }

        if (!$ctx['isAdmin'] && !$ctx['canAttendTickets']) {
            abort(403, 'No tienes permiso para atender gestiones.');
        }
        if (!$ctx['isAdmin'] && !in_array($vistaId, $ctx['allowedVistaIds'], true)) {
            abort(403, 'No tienes permiso para modificar esta vista.');
        }

        $progress = $this->getRuleProgress($ticketId, $reglas, $ticket);
        $action = (string) $request->input('action', '');
        $isEditSave = $action === 'edit_save';
        $isPartialSave = $action === 'partial_save';
        $currentRuleIndex = $reglas->search(
            fn ($rule) => (int) $rule->idflujoregla === (int) $currentRule->idflujoregla
        );
        $isComplete = TicketFlowProgress::isComplete($currentRule, $progress);
        $canEditCompletedView = $isComplete
            && TicketFlowProgress::canEditCompletedRule($currentRule, $reglas, $progress);

        $storedTempData = $this->decodeTicketTempData($ticket);
        $persistedUnitKeys = array_fill_keys(array_keys((array) ($storedTempData['persisted_units'] ?? [])), true);
        $rowSnapshot = $vistaId === 7
            ? null
            : ($this->rowCompletionSnapshots($ticket, $ticketId, $reglas, true)[$vistaId] ?? null);
        $vista6StatusUpdates = [];
        $vista6FinalizedKeys = array_values((array) ($rowSnapshot['completedKeys'] ?? []));
        if ($vistaId === 6 && $request->exists('assignment_status')) {
            $submittedStatuses = $request->input('assignment_status');
            $activeAssignmentKeys = array_fill_keys((array) ($rowSnapshot['keys'] ?? []), true);
            if (!is_array($submittedStatuses)
                || collect($submittedStatuses)->contains(fn ($status): bool => !is_scalar($status))
                || array_diff(array_map('strval', array_keys($submittedStatuses)), array_keys($activeAssignmentKeys)) !== []) {
                return redirect()->back()
                    ->withInput()
                    ->with('error', 'La selección de estado de los servicios no es válida.');
            }

            $finalizedLookup = array_fill_keys($vista6FinalizedKeys, true);
            $originalFinalizedLookup = $finalizedLookup;
            foreach ($submittedStatuses as $assignmentKey => $status) {
                $assignmentKey = (string) $assignmentKey;
                $status = (string) $status;
                if (!in_array($status, ['1', '2'], true)) {
                    return redirect()->back()
                        ->withInput()
                        ->with('error', 'Selecciona En proceso o Finalizado para cada servicio.');
                }

                $shouldBeFinalized = $status === '2';
                if ($shouldBeFinalized) {
                    $finalizedLookup[$assignmentKey] = true;
                } else {
                    unset($finalizedLookup[$assignmentKey]);
                }

                if (isset($originalFinalizedLookup[$assignmentKey]) !== $shouldBeFinalized) {
                    $vista6StatusUpdates[$assignmentKey] = $status;
                }
            }
            $vista6FinalizedKeys = array_keys($finalizedLookup);
        }
        $hasUnpersistedEquipmentUnits = false;
        if (in_array($vistaId, [1, 2, 3, 4, 5], true)) {
            $allEquipmentData = $this->ticketsService->buildShowExtraData($ticket, 1, $ticketId);
            $allEquipmentKeys = $this->expectedEquipmentUnitKeys($allEquipmentData);
            $hasUnpersistedEquipmentUnits = count(array_diff(
                $allEquipmentKeys,
                array_keys($persistedUnitKeys)
            )) > 0;
        }
        $hasSavedPartialRowProgress = in_array($vistaId, [1, 2, 3, 4, 5], true)
            && $rowSnapshot
            && $rowSnapshot['saved']
            && $rowSnapshot['completed'] > 0
            && $rowSnapshot['missing'] > 0;
        $partialAllowed = ($isComplete || $hasSavedPartialRowProgress)
            && in_array($vistaId, [1, 2, 3, 4, 5], true)
            && !$this->isTerminalTicket($ticket)
            && ($hasSavedPartialRowProgress
                || $this->hasIncompleteUnpersistedEquipmentUnits(
                    $this->ticketsService->buildShowExtraData($ticket, $vistaId, $ticketId),
                    $persistedUnitKeys,
                    $vistaId
                )
                || $hasUnpersistedEquipmentUnits);
        $partialEditableFields = $isPartialSave && $partialAllowed
            ? $this->partialEditableFieldsForVista(
                $vistaId,
                $reglas,
                $progress,
                $storedTempData
            )
            : [];
        $canEditPartialCurrentData = $isPartialSave
            && $partialAllowed
            && TicketFlowProgress::isWithinEditWindow($currentRule, $reglas, $progress);
        if ($vistaId === 5 && $canEditPartialCurrentData) {
            $partialEditableFields[] = 'credenciales';
        }
        $canReturnRows = $action === 'back_to_2'
            && $vistaId === 4
            && ($partialAllowed || $canEditCompletedView)
            && TicketFlowProgress::isWithinEditWindow($currentRule, $reglas, $progress);
        $allowedCompletedAction = ($isEditSave && $canEditCompletedView)
            || ($isPartialSave && $partialAllowed)
            || $canReturnRows;
        if ($isComplete && !$allowedCompletedAction) {
            return redirect()->route('modules.tickets.show.vista', [
                'ticketId' => $ticketId,
                'vistaId' => $vistaId,
            ] + $returnQuery)->with('error', 'Esta vista ya está completada y solo puedes verla o agregar datos pendientes.');
        }
        if (!$isComplete && ($isEditSave || ($isPartialSave && !$partialAllowed))) {
            return redirect()->route('modules.tickets.show', ['ticketId' => $ticketId] + $returnQuery)
                ->with('error', 'Solo puedes editar o completar datos de una vista previamente confirmada.');
        }
        if (!$isComplete && !$this->isViewEligibleForTicket($currentRule, $reglas, $progress, $ticket, $ticketId)) {
            return redirect()->route('modules.tickets.show', ['ticketId' => $ticketId] + $returnQuery)
                ->with('error', 'Completa las vistas anteriores antes de atender esta vista única.');
        }
        if ($isPartialSave && $this->hasPartialEditsOutsideEditWindow(
            $request,
            $storedTempData,
            $partialEditableFields,
            $canEditPartialCurrentData,
            $ticket->contacto_idcontacto ?? null
        )) {
            return redirect()->back()
                ->withInput()
                ->with('error', 'Los datos ya confirmados solo se pueden corregir dentro de la regla de edición.');
        }
        if ($isEditSave && $this->hasLaterViewLockByOther($ticketId, $currentRule, $reglas, $currentUser)) {
            return redirect()->route('modules.tickets.show.vista', [
                'ticketId' => $ticketId,
                'vistaId' => $vistaId,
            ] + $returnQuery)->with('error', 'No se puede guardar mientras otra persona está atendiendo una vista posterior.');
        }
        if ($isPartialSave && $partialEditableFields !== []
            && $this->hasLaterViewLockByOther($ticketId, $currentRule, $reglas, $currentUser)) {
            return redirect()->route('modules.tickets.show.vista', [
                'ticketId' => $ticketId,
                'vistaId' => $vistaId,
            ] + $returnQuery)->with('error', 'No se puede corregir mientras otra persona está atendiendo una vista posterior.');
        }

        $lockResource = 'ticket.vista';
        $lockId = $this->viewLockId($ticketId, $vistaId);
        $lockResult = ResourceLock::acquire($lockResource, $lockId, $currentUser);
        if (!$lockResult['success']) {
            return redirect()->route('modules.tickets.show', ['ticketId' => $ticketId] + $returnQuery)
                ->with('error', 'Esta vista está siendo atendida por ' . ($lockResult['lock']['usuario'] ?? 'otro usuario') . '.');
        }

        if (!in_array($action, ['complete', 'confirm', 'next', 'save', 'finish', 'edit_save', 'partial_save', 'back_to_2'], true)) {
            $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
            return redirect()->route('modules.tickets.show', ['ticketId' => $ticketId] + $returnQuery)
                ->with('error', 'Acción no válida para esta vista.');
        }

        if (in_array($vistaId, [1, 2, 3, 4, 5], true)
            && $rowSnapshot
            && $request->exists('row_completion_present')
            && in_array($action, ['complete', 'confirm', 'next', 'save', 'finish', 'edit_save', 'partial_save', 'save_progress'], true)) {
            $selectedRows = $request->input("row_completion.{$vistaId}", []);
            if (is_array($selectedRows)
                && !collect($selectedRows)->contains(fn ($key): bool => !is_scalar($key))) {
                $selectedRows = array_values(array_unique(array_map('strval', $selectedRows)));
                if (array_diff($selectedRows, $rowSnapshot['keys']) === []) {
                    $incompleteSelectedRows = $this->incompleteSelectedEquipmentRows(
                        $ticket,
                        $ticketId,
                        $vistaId,
                        $request,
                        $selectedRows
                    );
                    if ($incompleteSelectedRows !== []) {
                        $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                        return redirect()->back()
                            ->withInput()
                            ->with('error', 'Completa los datos obligatorios de las filas marcadas antes de confirmar.');
                    }
                }
            }
        }

        if ($action === 'back_to_2') {
            if ($vistaId !== 4 || !$rowSnapshot || $rowSnapshot['total'] === 0) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->route('modules.tickets.show', ['ticketId' => $ticketId] + $returnQuery)
                    ->with('error', 'Solo la Vista 4 puede devolver filas a la Vista 2.');
            }

            $returnRows = $request->input('return_rows', []);
            if (!is_array($returnRows) || collect($returnRows)->contains(fn ($key): bool => !is_scalar($key))) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()->withInput()->with('error', 'Selecciona al menos una fila para devolver.');
            }
            $returnRows = array_values(array_unique(array_map('strval', $returnRows)));
            if ($returnRows === [] || array_diff($returnRows, $rowSnapshot['keys']) !== []) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()->withInput()->with('error', 'La selección de filas para devolver no es válida.');
            }
            $selectedRows = $request->input('row_completion.4', []);
            if (!is_array($selectedRows)
                || collect($selectedRows)->contains(fn ($key): bool => !is_scalar($key))) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()->withInput()->with('error', 'La selección de filas no es válida.');
            }
            $selectedRows = array_values(array_unique(array_map('strval', $selectedRows)));
            if (array_diff($selectedRows, $rowSnapshot['keys']) !== []) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()->withInput()->with('error', 'La selección de filas no es válida.');
            }
            $passedRows = array_values(array_diff($selectedRows, $returnRows));
            $incompletePassedRows = $this->incompleteVista4Rows($ticket, $ticketId, $request, $passedRows);
            if ($incompletePassedRows !== []) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()->withInput()->with('error', 'Solo puedes aprobar filas con todos sus datos completos.');
            }
            $commentInput = $request->input('comentario');
            $comment = is_string($commentInput) ? trim($commentInput) : '';
            if ($comment === '' || mb_strlen($comment) > 100) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()->withInput()->with('error', 'Escribe un comentario de hasta 100 caracteres para devolver las filas.');
            }

            return $this->returnVista4Rows(
                $request,
                $ticketId,
                $currentUser,
                $reglas,
                $rowSnapshot,
                $returnRows,
                $selectedRows,
                $returnQuery,
                $ctx,
                $lockResource
            );
        }

        if ($vistaId === 4
            && in_array($action, ['complete', 'partial_save', 'edit_save'], true)
            && $rowSnapshot
            && $rowSnapshot['total'] > 0) {
            $selectedRows = $request->input('row_completion.4', []);
            if (!is_array($selectedRows)
                || collect($selectedRows)->contains(fn ($key): bool => !is_scalar($key))) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()->withInput()->with('error', 'La selección de filas no es válida.');
            }
            $selectedRows = array_values(array_unique(array_map('strval', $selectedRows)));
            if (array_diff($selectedRows, $rowSnapshot['keys']) !== []) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()->withInput()->with('error', 'La selección de filas no es válida.');
            }
            $incompletePassedRows = $this->incompleteVista4Rows($ticket, $ticketId, $request, $selectedRows);
            if ($incompletePassedRows !== []) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()->withInput()->with('error', 'Solo puedes aprobar filas con todos sus datos completos.');
            }
            if ($isPartialSave && !$this->hasPartialSaveChanges(
                $request,
                $storedTempData,
                $partialEditableFields,
                $ticket->contacto_idcontacto ?? null,
                $canEditPartialCurrentData
            )) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()
                    ->withInput()
                    ->with('error', 'Completa un dato pendiente o modifica el comentario o la referencia antes de confirmar.');
            }

            $returnedRows = array_values(array_diff($rowSnapshot['keys'], $selectedRows));
            if ($returnedRows !== []) {
                $commentInput = $request->input('comentario');
                $comment = is_string($commentInput) ? trim($commentInput) : '';
                if ($comment === '' || mb_strlen($comment) > 100) {
                    $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                    return redirect()->back()->withInput()->with('error', 'Escribe un comentario de hasta 100 caracteres para devolver las filas no marcadas.');
                }

                $request->merge(['row_completion_present' => '1']);
                return $this->returnVista4Rows(
                    $request,
                    $ticketId,
                    $currentUser,
                    $reglas,
                    $rowSnapshot,
                    $returnedRows,
                    $selectedRows,
                    $returnQuery,
                    $ctx,
                    $lockResource,
                    $isEditSave
                );
            }
        }

        $isPartialVista6Save = false;
        $isStatusOnlyVista6Save = false;
        if (!$isPartialSave && !$isEditSave && $rowSnapshot && $rowSnapshot['total'] > 0) {
            $selectedRows = $request->input("row_completion.{$vistaId}", []);
            $hasInvalidRowSelection = !is_array($selectedRows)
                || collect($selectedRows)->contains(fn ($key): bool => !is_scalar($key));
            $selectedRows = $hasInvalidRowSelection
                ? []
                : array_values(array_unique(array_map('strval', $selectedRows)));
            if ($hasInvalidRowSelection
                || array_diff($selectedRows, $rowSnapshot['keys']) !== []
                || ($vistaId === 6 && array_diff($selectedRows, $vista6FinalizedKeys) !== [])) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()
                    ->withInput()
                    ->with('error', 'La selección de filas no es válida.');
            }
            if ($selectedRows === [] && !($vistaId === 6 && $vista6StatusUpdates !== [])) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()
                    ->withInput()
                    ->with('error', 'Marca al menos una fila antes de continuar.');
            }
            if (count($selectedRows) < $rowSnapshot['total'] && $vistaId !== 6) {
                $request->merge([
                    'action' => 'save_progress',
                    'row_completion_present' => '1',
                ]);
                DB::transaction(function () use (
                    $request,
                    $vistaId,
                    $ticketId,
                    $currentUser,
                    $currentRule,
                    $selectedRows,
                    $rowSnapshot,
                    $programacionService
                ): void {
                    $this->ticketsService->persistTempSession(
                        $request,
                        $vistaId,
                        'ticket_temp_' . $ticketId,
                        $ticketId,
                        $currentUser
                    );
                    DB::table('historialflujo')->insert([
                        'flujoregla_idflujoregla' => (int) $currentRule->idflujoregla,
                        'ticket_idticket' => $ticketId,
                        'usuario_usuario' => $currentUser,
                        'vista_idvista' => $vistaId,
                        'detalle' => 'Avance parcial: ' . count($selectedRows) . ' de ' . $rowSnapshot['total'] . ' filas completadas',
                        'resultado' => self::HISTORIAL_RESULT_PENDIENTE,
                        'fechaejecucion' => now()->format('Y-m-d H:i:s'),
                    ]);
                    DB::table('ticket')
                        ->where('idticket', $ticketId)
                        ->update(['estado' => 'En proceso']);
                    if ($vistaId === 1) {
                        $this->ticketsService->ensureOperationForCompletedVista1($ticketId);
                    }
                    $programacionService->refreshPendingAssignmentStatus($ticketId);
                });
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                $this->publishResourceEvent('ticket', (string) $ticketId, 'updated', [
                    'action' => 'partial_progress',
                    'vistaId' => $vistaId,
                ]);

                if ($returnToDispatch) {
                    return redirect()
                        ->route('modules.almacen.despacho.index')
                        ->with('success', 'Avance parcial guardado. El despacho quedó pendiente.');
                }

                $updatedTicket = DB::table('ticket')->where('idticket', $ticketId)->first();
                $updatedProgress = $updatedTicket
                    ? $this->getRuleProgress($ticketId, $reglas, $updatedTicket)
                    : [];
                $nextRule = $this->resolveNextAvailableRule(
                    $currentRule,
                    $reglas,
                    $updatedProgress,
                    $ctx['allowedVistaIds'],
                    $ctx['isAdmin'],
                    $ticketId,
                    $currentUser
                );
                if ($nextRule) {
                    return redirect()->route('modules.tickets.show.vista', [
                        'ticketId' => $ticketId,
                        'vistaId' => (int) $nextRule->vista_idvista,
                    ] + $returnQuery);
                }

                return redirect()->route('modules.tickets.show.vista', [
                    'ticketId' => $ticketId,
                    'vistaId' => $vistaId,
                ] + $returnQuery);
            }
            $isPartialVista6Save = $vistaId === 6 && count($selectedRows) < $rowSnapshot['total'];
            $isStatusOnlyVista6Save = $vistaId === 6
                && $selectedRows === []
                && $vista6StatusUpdates !== [];
        }

        $completesPartialRows = false;
        if ($isPartialSave && $hasSavedPartialRowProgress && $rowSnapshot) {
            $selectedRows = $request->input("row_completion.{$vistaId}", []);
            if (!is_array($selectedRows)
                || collect($selectedRows)->contains(fn ($key): bool => !is_scalar($key))) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()->withInput()->with('error', 'La selección de filas no es válida.');
            }
            $selectedRows = array_values(array_unique(array_map('strval', $selectedRows)));
            if (array_diff($selectedRows, $rowSnapshot['keys']) !== []) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()->withInput()->with('error', 'La selección de filas no es válida.');
            }
            $completesPartialRows = count($selectedRows) >= $rowSnapshot['total'];
        }

        $progress = $this->getRuleProgress($ticketId, $reglas, $ticket);
        $stepIndex = $reglas->search(fn ($rule) => (int) $rule->idflujoregla === (int) $currentRule->idflujoregla);
        $isFinalRule = $stepIndex !== false && $stepIndex === $reglas->count() - 1;
        if (!$isEditSave && !$isPartialSave && ($action === 'finish') !== $isFinalRule) {
            $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
            return redirect()->route('modules.tickets.show', ['ticketId' => $ticketId] + $returnQuery)
                ->with('error', $isFinalRule ? 'La última vista debe finalizar la gestión.' : 'Solo la última vista puede finalizar la gestión.');
        }
        if ($isFinalRule && !$this->canFinalizeTicket(
            $ticketId,
            $reglas,
            $progress,
            $this->ticketsService->buildShowExtraData($ticket, $vistaId, $ticketId)
        )) {
            $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
            return redirect()->route('modules.tickets.show', ['ticketId' => $ticketId] + $returnQuery)
                ->with('error', 'No se puede finalizar hasta completar todas las vistas anteriores.');
        }

        $viewData = $this->ticketsService->buildShowExtraData($ticket, $vistaId, $ticketId);
        if ($rowSnapshot !== null && in_array($vistaId, [1, 2, 3, 4, 5], true)) {
            $viewData['activeEquipmentUnitKeys'] = $rowSnapshot['keys'];
        } elseif ($rowSnapshot !== null && $vistaId === 6) {
            $viewData['activeProgrammedAssignmentKeys'] = $rowSnapshot['keys'];
        }
        if ($isPartialSave && !$this->hasPartialSaveChanges(
            $request,
            $storedTempData,
            $partialEditableFields,
            $ticket->contacto_idcontacto ?? null,
            $canEditPartialCurrentData
        )) {
            $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
            return redirect()->back()
                ->withInput()
                ->with('error', 'Completa un dato pendiente o modifica el comentario o la referencia antes de confirmar.');
        }
        $submittedOperators = $request->input('operadores', []);
        $submittedOperators = is_array($submittedOperators) ? $submittedOperators : [];
        if (($vistaId === 2 || ($isPartialSave && in_array('operadores', $partialEditableFields, true)))
            && $this->ticketsService->hasMultiOperatorAssignment(
            $viewData,
            $submittedOperators
        )) {
            $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
            return redirect()->back()
                ->withInput()
                ->with('error', 'MULTIOPERADOR no permite asignar números telefónicos. Selecciona otro operador en la Vista 2.');
        }
        if ($vistaId === 2 && !$request->has('numeros')) {
            $request->merge(['numeros' => []]);
        }
        if (! $this->ticketsService->canAdvanceView($vistaId, $viewData, $request->all())) {
            $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
            return redirect()->back()
                ->withInput()
                ->with('error', 'Completa las asignaciones pendientes antes de confirmar esta vista.');
        }

        if ($vistaId === 1 && !$isPartialSave) {
            $clienteNuevoValidator = Validator::make(
                ['cliente_nuevo' => $request->input('cliente_nuevo', '0')],
                ['cliente_nuevo' => ['required', 'boolean']],
                ['cliente_nuevo.required' => 'Indica si el cliente es nuevo.', 'cliente_nuevo.boolean' => 'La opción de cliente nuevo no es válida.']
            );
            if ($clienteNuevoValidator->fails()) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()->withErrors($clienteNuevoValidator)->withInput();
            }
        }

        $selectedContactoId = null;
        if ($vistaId === 1) {
            $contactInput = $request->input('contacto_idcontacto');
            if ($isPartialSave && !$request->exists('contacto_idcontacto')) {
                $contactInput = $ticket->contacto_idcontacto ?? null;
            }
            $contactValidator = Validator::make(
                ['contacto_idcontacto' => $contactInput],
                ['contacto_idcontacto' => ['nullable', 'integer', 'exists:contacto,idcontacto']]
            );
            if ($contactValidator->fails()) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()->withErrors($contactValidator)->withInput();
            }

            $selectedContactoId = $contactValidator->validated()['contacto_idcontacto'] ?? null;
            if ($selectedContactoId !== null) {
                $clienteId = $this->resolveTicketClienteId($ticket);
                $allowedContactTypes = $this->clienteService->getAllowedContactTypes($currentUser);
                $contactQuery = DB::table('contacto')
                    ->where('idcontacto', (int) $selectedContactoId)
                    ->where('cliente_idcliente', $clienteId);
                if (!in_array('*', $allowedContactTypes, true)) {
                    $contactQuery->whereIn('tipoContacto_idtipoContacto', $allowedContactTypes);
                }

                if (!$clienteId || !$contactQuery->exists()) {
                    $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                    return redirect()->back()
                        ->withInput()
                        ->with('error', 'El contacto seleccionado no pertenece al cliente de la cotización o no tienes permiso para asignarlo.');
                }
            }
        }

        if ($vistaId === 1 && $request->exists('vehiculo_programacion')) {
            $programmingValidator = Validator::make(
                ['vehiculo_programacion' => $request->input('vehiculo_programacion')],
                [
                    'vehiculo_programacion' => ['array'],
                    'vehiculo_programacion.*' => ['array'],
                    'vehiculo_programacion.*.*' => ['array'],
                    'vehiculo_programacion.*.*.fecha_inicio' => ['nullable', 'date_format:Y-m-d\TH:i'],
                    'vehiculo_programacion.*.*.fecha_fin' => ['nullable', 'date_format:Y-m-d\TH:i'],
                    'vehiculo_programacion.*.*.ubicacion' => ['nullable', 'string', 'max:200'],
                    'vehiculo_programacion.*.*.latitud' => ['nullable', 'numeric', 'between:-90,90'],
                    'vehiculo_programacion.*.*.longitud' => ['nullable', 'numeric', 'between:-180,180'],
                    'vehiculo_programacion.*.*.contacto_idcontacto' => ['nullable', 'integer', 'exists:contacto,idcontacto'],
                ],
                [
                    'vehiculo_programacion.*.*.fecha_inicio.date_format' => 'La fecha de inicio de la programación individual no es válida.',
                    'vehiculo_programacion.*.*.fecha_fin.date_format' => 'La fecha de fin de la programación individual no es válida.',
                    'vehiculo_programacion.*.*.ubicacion.max' => 'La ubicación individual no puede exceder 200 caracteres.',
                    'vehiculo_programacion.*.*.contacto_idcontacto.exists' => 'Uno de los contactos individuales seleccionados ya no está disponible.',
                ]
            );
            if ($programmingValidator->fails()) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()->withErrors($programmingValidator)->withInput();
            }

            $programmingData = $programmingValidator->validated()['vehiculo_programacion'] ?? [];
            $contactIds = [];
            foreach ($programmingData as $units) {
                foreach (is_array($units) ? $units : [] as $unit) {
                    if (!is_array($unit)) {
                        continue;
                    }
                    $start = trim((string) ($unit['fecha_inicio'] ?? ''));
                    $end = trim((string) ($unit['fecha_fin'] ?? ''));
                    if (($start === '') !== ($end === '')
                        || ($start !== '' && \Illuminate\Support\Carbon::parse($end)->lessThanOrEqualTo($start))) {
                        $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                        return redirect()->back()
                            ->withInput()
                            ->with('error', 'Cada programación individual debe tener inicio y fin, y el fin debe ser posterior al inicio.');
                    }

                    $location = trim((string) ($unit['ubicacion'] ?? ''));
                    $latitude = trim((string) ($unit['latitud'] ?? ''));
                    $longitude = trim((string) ($unit['longitud'] ?? ''));
                    $hasAnyLocationValue = $location !== '' || $latitude !== '' || $longitude !== '';
                    if ($hasAnyLocationValue && ($location === '' || $latitude === '' || $longitude === '')) {
                        $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                        return redirect()->back()
                            ->withInput()
                            ->with('error', 'Selecciona la ubicación individual en el mapa para guardar sus coordenadas.');
                    }

                    $contactId = trim((string) ($unit['contacto_idcontacto'] ?? ''));
                    $hasProgrammingValue = $start !== ''
                        || $end !== ''
                        || $hasAnyLocationValue
                        || $contactId !== '';
                    if ($hasProgrammingValue
                        && $contactId === ''
                        && ($location === '' || $latitude === '' || $longitude === '')) {
                        $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                        return redirect()->back()
                            ->withInput()
                            ->with('error', 'Cada programación individual debe incluir un contacto o una ubicación seleccionada en el mapa.');
                    }
                    if ($contactId !== '') {
                        $contactIds[] = (int) $contactId;
                    }
                }
            }

            if ($contactIds !== []) {
                $clientId = $this->resolveTicketClienteId($ticket);
                $allowedContactTypes = $this->clienteService->getAllowedContactTypes($currentUser);
                $contactsQuery = DB::table('contacto')
                    ->whereIn('idcontacto', array_values(array_unique($contactIds)))
                    ->where('cliente_idcliente', $clientId);
                if (!in_array('*', $allowedContactTypes, true)) {
                    $contactsQuery->whereIn('tipoContacto_idtipoContacto', $allowedContactTypes);
                }
                if (!$clientId || $contactsQuery->count() !== count(array_unique($contactIds))) {
                    $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                    return redirect()->back()
                        ->withInput()
                        ->with('error', 'Cada contacto individual debe pertenecer al cliente y estar disponible para tu usuario.');
                }
            }
        }

        if ($vistaId === 5 && !$isPartialSave) {
            $isNewClient = filter_var(
                data_get($viewData, 'tempData.cliente_nuevo', false),
                FILTER_VALIDATE_BOOLEAN
            );
            $credentialServices = $isNewClient ? ($viewData['credentialServices'] ?? []) : [];
            if (!$isNewClient) {
                $request->merge(['credenciales' => []]);
            }
            $credentialRules = [
                'credenciales' => ['sometimes', 'array'],
                'comentario' => ['required', 'string', 'max:100'],
            ];
            $credentialMessages = [
                'required' => 'El comentario / observación es obligatorio.',
                'required_with' => 'Completa el usuario y la clave para guardar las credenciales.',
                'min' => 'El usuario debe tener al menos 2 caracteres y la clave al menos 8.',
                'max' => 'El usuario o la clave exceden la longitud permitida.',
                'regex' => 'El usuario contiene caracteres no permitidos.',
            ];
            foreach ($credentialServices as $credentialService) {
                $detailId = (string) $credentialService['detailId'];
                if ($isNewClient) {
                    $credentialRules["credenciales.{$detailId}.usuario"] = [
                        'required',
                        'string',
                        'min:2',
                        'max:100',
                        'regex:' . self::SAFE_TEXT_REGEX,
                    ];
                    $credentialRules["credenciales.{$detailId}.clave"] = [
                        'required',
                        'string',
                        'min:8',
                        'max:100',
                    ];
                    $credentialMessages["credenciales.{$detailId}.usuario.required"] =
                        'El usuario de la credencial es obligatorio para clientes nuevos.';
                    $credentialMessages["credenciales.{$detailId}.clave.required"] =
                        'La clave de la credencial es obligatoria para clientes nuevos.';
                } else {
                    $credentialRules["credenciales.{$detailId}.usuario"] = [
                        'nullable',
                        'string',
                        'min:2',
                        'max:100',
                        'regex:' . self::SAFE_TEXT_REGEX,
                        "required_with:credenciales.{$detailId}.clave",
                    ];
                    $credentialRules["credenciales.{$detailId}.clave"] = [
                        'nullable',
                        'string',
                        'min:8',
                        'max:100',
                        "required_with:credenciales.{$detailId}.usuario",
                    ];
                }
            }

            $credentialValidator = Validator::make(
                [
                    'credenciales' => $request->input('credenciales', []),
                    'comentario' => $request->input('comentario'),
                ],
                $credentialRules,
                $credentialMessages
            );
            if ($credentialValidator->fails()) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                $safeInput = $request->except('credenciales');
                $safeInput['credenciales'] = [];
                foreach ($credentialServices as $credentialService) {
                    $detailId = (string) $credentialService['detailId'];
                    $safeInput['credenciales'][$detailId]['usuario'] = $request->input("credenciales.{$detailId}.usuario");
                }

                return redirect()->back()->withErrors($credentialValidator)->withInput($safeInput);
            }

            $validatedCredentials = $credentialValidator->validated()['credenciales'] ?? [];
            $credentialsToSave = [];
            foreach ($credentialServices as $credentialService) {
                $detailId = (string) $credentialService['detailId'];
                $credential = $validatedCredentials[$detailId] ?? [];
                if (trim((string) ($credential['usuario'] ?? '')) === ''
                    && trim((string) ($credential['clave'] ?? '')) === '') {
                    continue;
                }

                $credentialsToSave[$detailId] = $credential;
            }
            $request->merge(['credenciales' => $credentialsToSave]);
        }

        if ($vistaId === 5 && $isPartialSave) {
            $isNewClient = filter_var(
                data_get($viewData, 'tempData.cliente_nuevo', false),
                FILTER_VALIDATE_BOOLEAN
            );
            $credentialServices = $isNewClient ? ($viewData['credentialServices'] ?? []) : [];
            $credentialRules = ['credenciales' => ['sometimes', 'array']];
            foreach ($credentialServices as $credentialService) {
                $detailId = (string) $credentialService['detailId'];
                $credentialRules["credenciales.{$detailId}.usuario"] = [
                    'nullable',
                    'string',
                    'min:2',
                    'max:100',
                    'regex:' . self::SAFE_TEXT_REGEX,
                    "required_with:credenciales.{$detailId}.clave",
                ];
                $credentialRules["credenciales.{$detailId}.clave"] = [
                    'nullable',
                    'string',
                    'min:8',
                    'max:100',
                    "required_with:credenciales.{$detailId}.usuario",
                ];
            }

            $credentialValidator = Validator::make(
                ['credenciales' => $request->input('credenciales', [])],
                $credentialRules,
                [
                    'required_with' => 'Completa el usuario y la clave para guardar las credenciales.',
                    'min' => 'El usuario debe tener al menos 2 caracteres y la clave al menos 8.',
                    'max' => 'El usuario o la clave exceden la longitud permitida.',
                    'regex' => 'El usuario contiene caracteres no permitidos.',
                ]
            );
            if ($credentialValidator->fails()) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                $safeInput = $request->except('credenciales');
                $safeInput['credenciales'] = [];
                foreach ($credentialServices as $credentialService) {
                    $detailId = (string) $credentialService['detailId'];
                    $safeInput['credenciales'][$detailId]['usuario'] = $request->input("credenciales.{$detailId}.usuario");
                }

                return redirect()->back()->withErrors($credentialValidator)->withInput($safeInput);
            }

            $validatedCredentials = $credentialValidator->validated()['credenciales'] ?? [];
            $credentialsToSave = [];
            foreach ($credentialServices as $credentialService) {
                $detailId = (string) $credentialService['detailId'];
                $credential = $validatedCredentials[$detailId] ?? [];
                if (trim((string) ($credential['usuario'] ?? '')) === ''
                    && trim((string) ($credential['clave'] ?? '')) === '') {
                    continue;
                }

                $credentialsToSave[$detailId] = $credential;
            }
            $request->merge(['credenciales' => $credentialsToSave]);
        }

        $sessionKey = 'ticket_temp_' . $ticketId;
        if (in_array($vistaId, [1, 2, 3, 4, 5, 6], true)) {
            $comment = $request->input('comentario');
            if (!$request->exists('comentario')) {
                $comment = match ($vistaId) {
                    1 => $storedTempData['comentario_vista1'] ?? null,
                    2 => $storedTempData['comentario_vista2']
                        ?? $storedTempData['comentarios'][1]
                        ?? $storedTempData['comentario']
                        ?? null,
                    3 => $storedTempData['comentario_vista3'] ?? null,
                    4 => $storedTempData['comentario_vista4']
                        ?? $storedTempData['comentarios'][2]
                        ?? null,
                    5 => $storedTempData['comentario_vista5']
                        ?? $storedTempData['comentarios'][2]
                        ?? null,
                    6 => $storedTempData['comentario_vista6']
                        ?? $storedTempData['comentarios'][3]
                        ?? null,
                    default => null,
                };
            }
            $commentRules = $vistaId === 2
                ? ['required', 'string']
                : ['required', 'string', 'max:100'];
            $commentValidator = Validator::make(
                ['comentario' => $comment],
                ['comentario' => $commentRules],
                ['required' => 'El comentario / observación es obligatorio.']
            );
            if ($commentValidator->fails()) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()->withErrors($commentValidator)->withInput();
            }
        }

        if ($isStatusOnlyVista6Save) {
            try {
                DB::transaction(function () use (
                    $request,
                    $sessionKey,
                    $ticketId,
                    $currentUser,
                    $vista6StatusUpdates,
                    $viewData,
                    $programacionService
                ): void {
                    $this->updateVista6AssignmentStatuses(
                        $vista6StatusUpdates,
                        $viewData,
                        $programacionService
                    );

                    $statusSaveRequest = Request::createFrom($request);
                    $statusSaveRequest->request->remove('row_completion_present');
                    $statusSaveRequest->request->remove('row_completion');
                    $this->ticketsService->persistTempSession(
                        $statusSaveRequest,
                        6,
                        $sessionKey,
                        $ticketId,
                        $currentUser
                    );
                    $programacionService->refreshPendingAssignmentStatus($ticketId);
                });
            } catch (ValidationException $exception) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()
                    ->withInput()
                    ->with('error', collect($exception->errors())->flatten()->first()
                        ?? 'No se pudieron guardar los estados de los servicios.');
            }

            $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
            $this->publishResourceEvent('almacen', '*', 'updated');
            $this->publishResourceEvent('ticket', (string) $ticketId, 'updated', [
                'action' => 'service_status_update',
                'vistaId' => $vistaId,
            ]);

            return redirect()->route('modules.tickets.show.vista', [
                'ticketId' => $ticketId,
                'vistaId' => $vistaId,
            ] + $returnQuery)->with(
                'success',
                'Estados actualizados. Los servicios que siguen En proceso permanecen pendientes.'
            );
        }

        if ($isPartialSave && in_array($vistaId, [1, 2, 3, 4, 5], true) && $request->has('comentario')) {
            $commentValidator = Validator::make(
                ['comentario' => $request->input('comentario')],
                ['comentario' => ['nullable', 'string', 'max:100']]
            );
            if ($commentValidator->fails()) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()->withErrors($commentValidator)->withInput();
            }
        }

        $shouldValidateReference = !$isPartialSave;
        if ($isPartialSave && $request->has('referencia_cliente')) {
            $referenceKeys = ['fecha_inicio', 'fecha_fin', 'ubicacion', 'latitud', 'longitud'];
            $submittedReference = $request->input('referencia_cliente', []);
            $storedReference = is_array($storedTempData['referencia_cliente'] ?? null)
                ? $storedTempData['referencia_cliente']
                : [];
            foreach ($referenceKeys as $referenceKey) {
                if (trim((string) ($submittedReference[$referenceKey] ?? ''))
                    !== trim((string) ($storedReference[$referenceKey] ?? ''))) {
                    $shouldValidateReference = true;
                    break;
                }
            }
        }

        if ($vistaId === 1 && $shouldValidateReference) {
            $referenceValidator = Validator::make(
                ['referencia_cliente' => $request->input('referencia_cliente', [])],
                [
                    'referencia_cliente.fecha_inicio' => ['required', 'date_format:Y-m-d\TH:i'],
                    'referencia_cliente.fecha_fin' => [
                        'required',
                        'date_format:Y-m-d\TH:i',
                        'after_or_equal:referencia_cliente.fecha_inicio',
                    ],
                    'referencia_cliente.ubicacion' => ['required', 'string', 'max:200'],
                    'referencia_cliente.latitud' => ['required', 'numeric', 'between:-90,90'],
                    'referencia_cliente.longitud' => ['required', 'numeric', 'between:-180,180'],
                ],
                [
                    'referencia_cliente.fecha_inicio.required' => 'La fecha y hora de inicio son obligatorias.',
                    'referencia_cliente.fecha_fin.required' => 'La fecha y hora de fin son obligatorias.',
                    'referencia_cliente.fecha_fin.after_or_equal' => 'La fecha y hora de fin no puede ser anterior al inicio.',
                    'referencia_cliente.ubicacion.required' => 'La ubicación es obligatoria; selecciónala en el mapa o en las sugerencias.',
                    'referencia_cliente.latitud.required' => 'Selecciona la ubicación en el mapa o en las sugerencias.',
                    'referencia_cliente.longitud.required' => 'Selecciona la ubicación en el mapa o en las sugerencias.',
                ]
            );
            if ($referenceValidator->fails()) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()->withErrors($referenceValidator)->withInput();
            }
        }

        // Vista 7 confirms persisted assignments; their inventory is no longer available stock.
        if (in_array($vistaId, [1, 2, 3], true)
            || ($isPartialSave && $partialEditableFields !== [])) {
            $assignmentValues = $this->assignmentValuesForValidation(
                $vistaId,
                $request,
                $storedTempData,
                $partialEditableFields
            );
            $assignmentErrors = $this->validateVista3Assignments(
                $viewData,
                $assignmentValues['imeis'],
                $assignmentValues['placas'],
                $assignmentValues['numeros'],
                !$isPartialSave && in_array($vistaId, [3, 7], true),
                !$isPartialSave && in_array($vistaId, [3, 7], true),
                $assignmentValues['component_imeis'],
                $assignmentValues['operadores']
            );
            if ($assignmentErrors['messages'] !== []) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()
                    ->withInput()
                    ->with('error', implode(' ', $assignmentErrors['messages']))
                    ->with('invalidImeis', $assignmentErrors['invalidImeis']);
            }
        }

        try {
            DB::transaction(function () use (
                $request,
                $vistaId,
                $sessionKey,
                $ticketId,
                $currentUser,
                $currentRule,
                $ticket,
                $action,
                $isEditSave,
                $isPartialSave,
                $partialEditableFields,
                $completesPartialRows,
                $isPartialVista6Save,
                $isStatusOnlyVista6Save,
                $rowSnapshot,
                $vista6StatusUpdates,
                $viewData,
                $currentRuleIndex,
                $reglas,
                $selectedContactoId,
                $programacionService
            ) {
                if ($vistaId === 6 && $vista6StatusUpdates !== []) {
                    $this->updateVista6AssignmentStatuses(
                        $vista6StatusUpdates,
                        $viewData,
                        $programacionService
                    );
                }

                $data = $vistaId === 7
                    ? $this->decodeTicketTempData($ticket)
                    : $this->ticketsService->persistTempSession(
                        $request,
                        $vistaId,
                        $sessionKey,
                        $ticketId,
                        $currentUser,
                        $partialEditableFields
                    );
                    if ($vistaId === 4 && in_array($action, ['complete', 'partial_save'], true)) {
                        $selectedVista4Rows = $request->input('row_completion.4', []);
                        $selectedVista4Rows = is_array($selectedVista4Rows)
                            ? array_values(array_unique(array_map('strval', array_filter($selectedVista4Rows, 'is_scalar'))))
                            : [];
                        $returnedUnits = is_array($data['returned_equipment_units'] ?? null)
                            ? $data['returned_equipment_units']
                            : [];
                        $approvedAt = now()->format('Y-m-d H:i:s');
                        $changedReturnState = false;
                        foreach ($selectedVista4Rows as $unitKey) {
                            if (($returnedUnits[$unitKey]['status'] ?? '') !== 'reingresado') {
                                continue;
                            }
                            $returnedUnits[$unitKey]['status'] = 'aprobado';
                            $returnedUnits[$unitKey]['approved_at'] = $approvedAt;
                            $changedReturnState = true;
                        }
                        if ($changedReturnState) {
                            $data['returned_equipment_units'] = $returnedUnits;
                            DB::table('ticket')
                                ->where('idticket', $ticketId)
                                ->update(['temp_data' => json_encode($data, JSON_UNESCAPED_UNICODE)]);
                        }
                    }
                    if ($vistaId === 6 && !$isEditSave && !$isPartialSave) {
                        $readyPlates = $programacionService->finalizedAssignmentPlates($ticketId);
                        $selectedRows = $request->input('row_completion.6', []);
                        $selectedPlates = $this->selectedProgrammedAssignmentPlates(
                            $viewData,
                            is_array($selectedRows) ? $selectedRows : []
                        );
                        $readyKeys = $this->readyUnpersistedEquipmentUnitKeys(
                            $viewData,
                            array_fill_keys(array_keys((array) ($data['persisted_units'] ?? [])), true),
                            $readyPlates,
                            $selectedPlates
                        );
                        if ($readyKeys === [] && $vista6StatusUpdates === []) {
                            throw ValidationException::withMessages([
                                'equipment' => 'No hay vehículos nuevos con todos sus servicios finalizados para guardar.',
                            ]);
                        }

                        if ($readyKeys !== []) {
                            $partialData = $this->ticketsService->tempDataForEquipmentUnits($data, $readyKeys);
                            $orderId = $this->ticketsService->persistFinish(
                                $ticket,
                                $ticketId,
                                $partialData,
                                $currentUser,
                                fn ($resource, $id, $event, $payload) => $this->publishResourceEvent($resource, $id, $event, $payload),
                                $readyKeys,
                                isset($data['persisted_pedido_id']) ? (string) $data['persisted_pedido_id'] : null,
                                false
                            );
                            if ($orderId === null) {
                                throw new \RuntimeException('No se pudo crear el pedido con las unidades confirmadas.');
                            }
                            $data['persisted_pedido_id'] = $orderId;
                            foreach ($readyKeys as $unitKey) {
                                $data['persisted_units'][$unitKey] = now()->format('Y-m-d H:i:s');
                            }
                            DB::table('ticket')->where('idticket', $ticketId)->update([
                                'temp_data' => json_encode($data, JSON_UNESCAPED_UNICODE),
                            ]);
                        }
                    }
                if ($vistaId === 1) {
                    DB::table('ticket')
                        ->where('idticket', $ticketId)
                        ->update(['contacto_idcontacto' => $selectedContactoId]);
                }
                if (!$isPartialSave || $completesPartialRows) {
                    DB::table('historialflujo')->insert([
                        'flujoregla_idflujoregla' => (int) $currentRule->idflujoregla,
                        'ticket_idticket' => $ticketId,
                        'usuario_usuario' => $currentUser,
                        'vista_idvista' => $vistaId,
                        'detalle' => $isPartialVista6Save
                            ? 'Avance parcial: ' . count((array) $request->input('row_completion.6', [])) . ' de ' . ($rowSnapshot['total'] ?? 0) . ' filas completadas'
                            : 'Orden ' . $currentRule->orden,
                        'resultado' => $isPartialVista6Save
                            ? self::HISTORIAL_RESULT_PENDIENTE
                            : ($action === 'finish' ? self::HISTORIAL_RESULT_FINALIZADO : self::HISTORIAL_RESULT_COMPLETADO),
                        'fechaejecucion' => now()->format('Y-m-d H:i:s'),
                    ]);
                }

                if (($isEditSave || $isPartialSave) && $currentRuleIndex !== false) {
                    foreach ($reglas->slice($currentRuleIndex + 1)->values() as $laterRule) {
                        $laterVistaId = (int) $laterRule->vista_idvista;
                        DB::table('historialflujo')->insert([
                            'flujoregla_idflujoregla' => (int) $laterRule->idflujoregla,
                            'ticket_idticket' => $ticketId,
                            'usuario_usuario' => $currentUser,
                            'vista_idvista' => $laterVistaId,
                            'detalle' => 'Etapa pendiente por edición de vista anterior',
                            'resultado' => self::HISTORIAL_RESULT_PENDIENTE,
                            'fechaejecucion' => now()->format('Y-m-d H:i:s'),
                        ]);
                        $this->releaseTicketViewLock($ticketId, $laterVistaId, $currentUser);
                    }
                }

                if ($action === 'finish') {
                    $this->ticketsService->finalizeTicketQuoteStatuses(
                        (string) $ticket->pedidoReferencia,
                        fn ($resource, $id, $event, $payload) => $this->publishResourceEvent($resource, $id, $event, $payload)
                    );
                    DB::table('ticket')->where('idticket', $ticketId)->update([
                        'estado' => 'Resuelto',
                        'fechaHoraCierre' => now()->format('Y-m-d H:i:s'),
                    ]);
                } else {
                    DB::table('ticket')->where('idticket', $ticketId)->update(['estado' => 'En proceso']);
                }

                if ($vistaId === 1 && !$isEditSave) {
                    $this->ticketsService->ensureOperationForCompletedVista1($ticketId);
                }
                $programacionService->refreshPendingAssignmentStatus($ticketId);
            });
        } catch (ValidationException $exception) {
            $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
            return redirect()->back()
                ->withInput()
                ->with('error', collect($exception->errors())->flatten()->first()
                    ?? 'No se pudo completar la Vista ' . $vistaId . '.');
        }

        $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
        $returnToDispatch = $request->query('return_to') === 'dispatch';
        if ($isEditSave) {
            $this->publishResourceEvent('ticket', (string) $ticketId, 'updated', [
                'action' => 'edit',
                'vistaId' => $vistaId,
            ]);
            if ($returnToDispatch) {
                return redirect()->route('modules.almacen.despacho.index')
                    ->with('success', 'Cambios guardados. Las vistas posteriores quedaron pendientes de revisión.');
            }

            return redirect()->route('modules.tickets', $returnQuery)
                ->with('success', 'Cambios guardados. Las vistas posteriores quedaron pendientes de revisión.');
        }

        if ($isPartialSave) {
            $this->publishResourceEvent('ticket', (string) $ticketId, 'updated', [
                'action' => 'partial_save',
                'vistaId' => $vistaId,
            ]);
            if ($returnToDispatch) {
                return redirect()->route('modules.almacen.despacho.index')
                    ->with('success', 'Datos pendientes confirmados.');
            }

            $updatedTicket = DB::table('ticket')->where('idticket', $ticketId)->first();
            $updatedProgress = $updatedTicket
                ? $this->getRuleProgress($ticketId, $reglas, $updatedTicket)
                : [];
            $nextRule = $this->resolveNextAvailableRule(
                $currentRule,
                $reglas,
                $updatedProgress,
                $ctx['allowedVistaIds'],
                $ctx['isAdmin'],
                $ticketId,
                $currentUser
            );
            if ($nextRule) {
                $successMessage = $vistaId === 4 && $completesPartialRows
                    ? 'Todas las filas quedaron confirmadas en Vista 4.'
                    : 'Datos pendientes confirmados. Continúa con la siguiente vista.';
                return redirect()->route('modules.tickets.show.vista', [
                    'ticketId' => $ticketId,
                    'vistaId' => (int) $nextRule->vista_idvista,
                ] + $returnQuery)->with('success', $successMessage);
            }
            return redirect()->route('modules.tickets', $returnQuery)
                ->with('success', 'Datos pendientes confirmados. Se guardaron los datos de esta vista.');
        }

        if ($isPartialVista6Save) {
            $this->publishResourceEvent('almacen', '*', 'updated');
            $this->publishResourceEvent('ticket', (string) $ticketId, 'updated', [
                'action' => 'partial_progress',
                'vistaId' => $vistaId,
            ]);

            return redirect()->route('modules.tickets', $returnQuery)->with(
                'success',
                'Se guardaron los servicios seleccionados. Los demás permanecen pendientes.'
            );
        }

        if ($action === 'finish') {
            $this->publishResourceEvent('almacen', '*', 'updated');
            $this->publishResourceEvent('ticket', (string) $ticketId, 'updated', ['action' => 'finish']);
            if ($returnToDispatch) {
                return redirect()->route('modules.almacen.despacho.index')
                    ->with('success', 'Gestión finalizada.');
            }

            return redirect()->route('modules.tickets', $returnQuery)
                ->with('success', 'Gestión finalizada.');
        }

        $this->publishResourceEvent('ticket', (string) $ticketId, 'updated', ['action' => 'complete', 'vistaId' => $vistaId]);
        if ($returnToDispatch) {
            return redirect()->route('modules.almacen.despacho.index')
                ->with('success', 'Despacho completada correctamente.');
        }

        $nextRule = $this->resolveNextAvailableRule(
            $currentRule,
            $reglas,
            $this->getRuleProgress($ticketId, $reglas),
            $ctx['allowedVistaIds'],
            $ctx['isAdmin'],
            $ticketId,
            $currentUser
        );
        if ($nextRule) {
            return redirect()->route('modules.tickets.show.vista', [
                'ticketId' => $ticketId,
                'vistaId' => (int) $nextRule->vista_idvista,
            ] + $returnQuery)->with('success', 'Vista completada correctamente.');
        }

        return redirect()->route('modules.tickets.show', ['ticketId' => $ticketId] + $returnQuery)
            ->with('success', 'Vista completada correctamente.');
    }

    private function updateVista6AssignmentStatuses(
        array $statusUpdates,
        array $viewData,
        OperacionesProgramacionService $programacionService
    ): void {
        $operationId = (int) data_get($viewData, 'programmedOperation.id', 0);
        if ($operationId <= 0) {
            throw ValidationException::withMessages([
                'status' => 'No se encontró la operación para actualizar los estados.',
            ]);
        }

        foreach ($statusUpdates as $assignmentKey => $status) {
            [$serviceId, $plate] = array_pad(explode('|', (string) $assignmentKey, 2), 2, '');
            if (!ctype_digit($serviceId) || trim($plate) === '' || !in_array($status, ['1', '2'], true)) {
                throw ValidationException::withMessages([
                    'status' => 'La selección de estado de los servicios no es válida.',
                ]);
            }

            $programacionService->updateServiceAssignmentStatus(
                $operationId,
                (int) $serviceId,
                trim($plate),
                $status,
                $status !== '1'
            );
        }
    }

    private function isTerminalTicket(object $ticket): bool
    {
        return in_array(
            mb_strtolower(trim((string) ($ticket->estado ?? ''))),
            ['resuelto', 'cancelado', 'anulado'],
            true
        );
    }

    private function expectedEquipmentUnitKeys(array $viewData): array
    {
        $keys = [];
        foreach ($viewData['equipamiento'] ?? [] as $item) {
            $detailId = (string) ($item->iddetalleCotizacion ?? '');
            for ($unitIndex = 0; $unitIndex < (int) ($item->cantidad ?? 0); $unitIndex++) {
                $keys[] = $detailId . ':' . $unitIndex;
            }
        }

        return $keys;
    }

    private function persistedProgrammedAssignmentKeys(array $tempData): array
    {
        $assignmentKeys = [];
        $persistedUnits = (array) ($tempData['persisted_units'] ?? []);

        foreach (array_keys($persistedUnits) as $unitKey) {
            [$equipmentId, $unitIndex] = array_pad(explode(':', (string) $unitKey, 2), 2, '');
            if ($equipmentId === '' || !ctype_digit($unitIndex)) {
                continue;
            }

            $plate = trim((string) ($tempData['placas'][$equipmentId][$unitIndex] ?? ''));
            if ($plate === '') {
                continue;
            }

            $assignedServices = $tempData['planes'][$equipmentId][$unitIndex] ?? [];
            foreach (is_array($assignedServices) ? $assignedServices : [$assignedServices] as $assignment) {
                [$serviceId] = array_pad(explode('_', (string) $assignment, 2), 2, '');
                if ($serviceId !== '') {
                    $assignmentKeys[] = $serviceId . '|' . mb_strtoupper($plate);
                }
            }
        }

        return array_values(array_unique($assignmentKeys));
    }

    private function hasIncompleteUnpersistedEquipmentUnits(
        array $viewData,
        array $persistedUnitKeys,
        int $vistaId
    ): bool
    {
        if ($vistaId === 1) {
            foreach ($viewData['equipamiento'] ?? [] as $item) {
                $detailId = (string) ($item->iddetalleCotizacion ?? '');
                for ($unitIndex = 0; $unitIndex < (int) ($item->cantidad ?? 0); $unitIndex++) {
                    if (isset($persistedUnitKeys[$detailId . ':' . $unitIndex])) {
                        continue;
                    }

                    $plate = $item->placas_seleccionadas[$unitIndex]
                        ?? $viewData['tempData']['placas'][$detailId][$unitIndex]
                        ?? '';
                    $operator = $item->operadores_seleccionados[$unitIndex]
                        ?? $viewData['tempData']['operadores'][$detailId][$unitIndex]
                        ?? '';
                    if (trim((string) $plate) === '' || trim((string) $operator) === '') {
                        return true;
                    }
                }
            }

            return false;
        }

        $completeUnitKeys = array_fill_keys(
            $this->ticketsService->completeEquipmentUnitKeys($viewData),
            true
        );
        $activeUnitKeys = isset($viewData['activeEquipmentUnitKeys'])
            ? array_fill_keys(array_map('strval', $viewData['activeEquipmentUnitKeys']), true)
            : null;
        foreach ($this->expectedEquipmentUnitKeys($viewData) as $unitKey) {
            if ($activeUnitKeys !== null && !isset($activeUnitKeys[$unitKey])) {
                continue;
            }
            if (!isset($persistedUnitKeys[$unitKey]) && !isset($completeUnitKeys[$unitKey])) {
                return true;
            }
        }

        return false;
    }

    private function readyUnpersistedEquipmentUnitKeys(
        array $viewData,
        array $persistedUnitKeys,
        array $readyPlates,
        ?array $selectedPlates = null
    ): array {
        $completeKeys = $this->ticketsService->completeEquipmentUnitKeys($viewData);
        $readyNormalizedPlates = array_fill_keys(array_keys($readyPlates), true);
        $selectedPlateLookup = $selectedPlates === null
            ? null
            : array_fill_keys(array_map(
                fn (string $plate): string => mb_strtoupper(trim($plate)),
                $selectedPlates
            ), true);
        $readyKeys = [];
        foreach ($viewData['equipamiento'] ?? [] as $item) {
            $detailId = (string) ($item->iddetalleCotizacion ?? '');
            for ($unitIndex = 0; $unitIndex < (int) ($item->cantidad ?? 0); $unitIndex++) {
                $unitKey = $detailId . ':' . $unitIndex;
                if (!in_array($unitKey, $completeKeys, true)
                    || isset($persistedUnitKeys[$unitKey])) {
                    continue;
                }

                $plate = mb_strtoupper(trim((string) ($item->placas_seleccionadas[$unitIndex] ?? '')));
                if ($plate !== ''
                    && isset($readyNormalizedPlates[$plate])
                    && ($selectedPlateLookup === null || isset($selectedPlateLookup[$plate]))) {
                    $readyKeys[] = $unitKey;
                }
            }
        }

        return $readyKeys;
    }

    private function selectedProgrammedAssignmentPlates(array $viewData, array $selectedRows): array
    {
        $selectedLookup = array_fill_keys(array_map('strval', $selectedRows), true);
        $plates = [];
        foreach ($viewData['programmedAssignments'] ?? [] as $assignment) {
            $completionKey = (string) ($assignment['completion_key'] ?? '');
            $plate = mb_strtoupper(trim((string) ($assignment['plate'] ?? '')));
            if ($completionKey !== '' && $plate !== '' && isset($selectedLookup[$completionKey])) {
                $plates[$plate] = $plate;
            }
        }

        return array_values($plates);
    }

    private function activeProgrammedAssignmentKeys(?array $rowCompletion, array $persistedKeys): array
    {
        $persistedLookup = array_fill_keys(array_map('strval', $persistedKeys), true);

        return array_values(array_unique(array_filter(
            array_map('strval', (array) ($rowCompletion['keys'] ?? [])),
            fn (string $key): bool => $key !== '' && !isset($persistedLookup[$key])
        )));
    }

    private function incompleteVista4Rows(
        object $ticket,
        int $ticketId,
        Request $request,
        array $selectedRows
    ): array {
        if ($selectedRows === []) {
            return [];
        }

        $viewData = $this->ticketsService->buildShowExtraData($ticket, 4, $ticketId);
        $viewData['activeEquipmentUnitKeys'] = $selectedRows;
        $completeRows = array_fill_keys(
            $this->ticketsService->completeEquipmentUnitKeys($viewData, $request->all()),
            true
        );

        return array_values(array_filter(
            $selectedRows,
            fn (string $unitKey): bool => !isset($completeRows[$unitKey])
        ));
    }

    private function incompleteSelectedEquipmentRows(
        object $ticket,
        int $ticketId,
        int $vistaId,
        Request $request,
        array $selectedRows
    ): array {
        if ($selectedRows === []) {
            return [];
        }

        $viewData = $this->ticketsService->buildShowExtraData($ticket, $vistaId, $ticketId);
        $viewData['activeEquipmentUnitKeys'] = $selectedRows;
        if ($vistaId === 1) {
            $tempData = is_array($viewData['tempData'] ?? null) ? $viewData['tempData'] : [];
            $incomplete = [];
            foreach ($viewData['equipamiento'] ?? [] as $item) {
                $detailId = (string) $item->iddetalleCotizacion;
                for ($unitIndex = 0; $unitIndex < (int) $item->cantidad; $unitIndex++) {
                    $unitKey = $detailId . ':' . $unitIndex;
                    if (!in_array($unitKey, $selectedRows, true)) {
                        continue;
                    }
                    $plate = $request->input("placas.{$detailId}.{$unitIndex}",
                        $tempData['placas'][$detailId][$unitIndex] ?? $item->placas_seleccionadas[$unitIndex] ?? '');
                    $operator = $request->input("operadores.{$detailId}.{$unitIndex}",
                        $tempData['operadores'][$detailId][$unitIndex] ?? $item->operadores_seleccionados[$unitIndex] ?? '');
                    if (trim((string) $plate) === '' || trim((string) $operator) === '') {
                        $incomplete[] = $unitKey;
                    }
                }
            }

            return $incomplete;
        }

        $completeRows = array_fill_keys(
            $this->ticketsService->completeEquipmentUnitKeys($viewData, $request->all()),
            true
        );
        $incomplete = array_values(array_filter(
            $selectedRows,
            fn (string $unitKey): bool => !isset($completeRows[$unitKey])
        ));
        if ($vistaId !== 2 || $incomplete === []) {
            return $incomplete;
        }

        foreach ($viewData['equipamiento'] ?? [] as $item) {
            $detailId = (string) $item->iddetalleCotizacion;
            $operators = $request->input(
                'operadores.' . $detailId,
                $viewData['tempData']['operadores'][$detailId] ?? $item->operadores_seleccionados ?? []
            );
            $operators = is_array($operators) ? $operators : [];
            foreach ($selectedRows as $unitKey) {
                [$selectedDetailId, $unitIndex] = array_pad(explode(':', $unitKey, 2), 2, '');
                if ($selectedDetailId === $detailId
                    && trim((string) ($operators[$unitIndex] ?? '')) === ''
                    && !in_array($unitKey, $incomplete, true)) {
                    $incomplete[] = $unitKey;
                }
            }
        }

        return $incomplete;
    }

    private function returnVista4Rows(
        Request $request,
        int $ticketId,
        string $currentUser,
        Collection $reglas,
        array $rowSnapshot,
        array $returnedRows,
        array $selectedRows,
        array $returnQuery,
        array $ctx,
        string $lockResource,
        bool $returnToTicketList = false
    ): RedirectResponse {
        $allowedRows = array_fill_keys(array_map('strval', $rowSnapshot['keys'] ?? []), true);
        $returnedRows = array_values(array_unique(array_map('strval', $returnedRows)));
        if ($returnedRows === [] || array_diff($returnedRows, array_keys($allowedRows)) !== []) {
            $this->releaseTicketViewLock($ticketId, 4, $currentUser);
            return redirect()->back()->withInput()->with('error', 'La selección de filas para devolver no es válida.');
        }

        $targetRule = $reglas->firstWhere('vista_idvista', 2);
        $targetIndex = $targetRule
            ? $reglas->search(fn ($rule) => (int) $rule->idflujoregla === (int) $targetRule->idflujoregla)
            : false;
        if (!$targetRule || $targetIndex === false) {
            $this->releaseTicketViewLock($ticketId, 4, $currentUser);
            return redirect()->back()->withInput()->with('error', 'No existe una Vista 2 válida para recibir las filas devueltas.');
        }

        foreach ($reglas->slice($targetIndex)->values() as $ruleToReset) {
            $ruleVistaId = (int) $ruleToReset->vista_idvista;
            $activeLock = ResourceLock::status($lockResource, $this->viewLockId($ticketId, $ruleVistaId));
            if ($activeLock && ($activeLock['usuario'] ?? '') !== $currentUser) {
                $this->releaseTicketViewLock($ticketId, 4, $currentUser);
                return redirect()->route('modules.tickets.show', ['ticketId' => $ticketId] + $returnQuery)
                    ->with('error', 'No se pueden devolver las filas mientras otra persona atiende una vista posterior.');
            }
        }

        $commentInput = $request->input('comentario');
        $comment = is_string($commentInput) ? trim($commentInput) : '';
        $request->merge([
            'action' => 'back_to_2',
            'comentario_devolucion' => $comment,
        ]);
        $selectedRows = array_values(array_unique(array_map('strval', $selectedRows)));

        DB::transaction(function () use (
            $request,
            $ticketId,
            $currentUser,
            $reglas,
            $targetIndex,
            $returnedRows,
            $selectedRows,
            $comment
        ): void {
            $originalTempData = json_decode(
                (string) DB::table('ticket')
                    ->where('idticket', $ticketId)
                    ->value('temp_data'),
                true
            );
            $originalRowCompletionUsers = is_array($originalTempData)
                ? (array) ($originalTempData['row_completion_users'] ?? [])
                : [];
            $data = $this->ticketsService->persistTempSession(
                $request,
                4,
                'ticket_temp_' . $ticketId,
                $ticketId,
                $currentUser
            );
            $data['row_completion'] = is_array($data['row_completion'] ?? null)
                ? $data['row_completion']
                : [];
            $data['row_completion_saved'] = is_array($data['row_completion_saved'] ?? null)
                ? $data['row_completion_saved']
                : [];
            $data['row_completion_users'] = is_array($data['row_completion_users'] ?? null)
                ? $data['row_completion_users']
                : [];
            $selectedLookup = array_fill_keys($selectedRows, true);

            foreach ([2, 3, 4, 5, 6] as $vistaId) {
                $completedRows = array_values(array_unique(array_map(
                    'strval',
                    array_filter((array) ($data['row_completion'][$vistaId] ?? []), 'is_scalar')
                )));
                if ($vistaId === 4) {
                    $completedRows = array_values(array_unique(array_merge(
                        $completedRows,
                        array_keys($selectedLookup)
                    )));
                }
                $data['row_completion'][$vistaId] = array_values(array_diff($completedRows, $returnedRows));
                $data['row_completion_saved'][$vistaId] = true;
                if (isset($originalRowCompletionUsers[$vistaId])) {
                    $data['row_completion_users'][$vistaId] = $originalRowCompletionUsers[$vistaId];
                } else {
                    unset($data['row_completion_users'][$vistaId]);
                }
            }

            $data['returned_equipment_units'] = is_array($data['returned_equipment_units'] ?? null)
                ? $data['returned_equipment_units']
                : [];
            $data['comentario_devolucion'] = $comment;
            $returnedAt = now()->format('Y-m-d H:i:s');
            foreach ($returnedRows as $unitKey) {
                $data['returned_equipment_units'][$unitKey] = [
                    'status' => 'returned',
                    'comment' => $comment,
                    'returned_at' => $returnedAt,
                    'returned_by' => $currentUser,
                    'from_view' => 4,
                ];
            }
            foreach (array_keys($selectedLookup) as $unitKey) {
                if (($data['returned_equipment_units'][$unitKey]['status'] ?? '') === 'reingresado') {
                    $data['returned_equipment_units'][$unitKey]['status'] = 'aprobado';
                    $data['returned_equipment_units'][$unitKey]['approved_at'] = $returnedAt;
                }
            }

            DB::table('ticket')
                ->where('idticket', $ticketId)
                ->update(['temp_data' => json_encode($data, JSON_UNESCAPED_UNICODE)]);

            foreach ($reglas->slice($targetIndex)->values() as $ruleToReset) {
                $ruleVistaId = (int) $ruleToReset->vista_idvista;
                DB::table('historialflujo')->insert([
                    'flujoregla_idflujoregla' => (int) $ruleToReset->idflujoregla,
                    'ticket_idticket' => $ticketId,
                    'usuario_usuario' => $currentUser,
                    'vista_idvista' => $ruleVistaId,
                    'detalle' => $ruleVistaId === 2
                        ? 'Filas devueltas desde Vista 4: ' . count($returnedRows)
                        : 'Etapa pendiente por devolución de filas',
                    'resultado' => self::HISTORIAL_RESULT_PENDIENTE,
                    'fechaejecucion' => now()->format('Y-m-d H:i:s'),
                ]);
            }

            DB::table('ticket')->where('idticket', $ticketId)->update(['estado' => 'En proceso']);
        });

        foreach ($reglas->slice($targetIndex)->values() as $ruleToReset) {
            $ruleVistaId = (int) $ruleToReset->vista_idvista;
            if ($ruleVistaId !== 4) {
                $this->releaseTicketViewLock($ticketId, $ruleVistaId, $currentUser);
            }
        }
        $this->releaseTicketViewLock($ticketId, 4, $currentUser);
        $this->publishResourceEvent('ticket', (string) $ticketId, 'updated', [
            'action' => 'return_rows',
            'vistaId' => 4,
            'rows' => $returnedRows,
        ]);

        if ($returnToTicketList) {
            return redirect()->route('modules.tickets', $returnQuery)
                ->with('success', count($returnedRows) . ' devueltos a Despacho; la gestión quedó pendiente en el tablero.');
        }

        $canAttendTarget = $ctx['isAdmin']
            || in_array(2, $ctx['allowedVistaIds'], true);
        if ($canAttendTarget) {
            return redirect()->route('modules.tickets.show.vista', [
                'ticketId' => $ticketId,
                'vistaId' => 2,
            ] + $returnQuery + ['partial' => '1'])
                ->with('success', count($returnedRows) . ' fila(s) devuelta(s) a Despacho para su corrección.');
        }

        $returnedCount = count($returnedRows);
        $deviceLabel = $returnedCount === 1 ? 'dispositivo' : 'dispositivos';
        $returnedLabel = $returnedCount === 1 ? 'devuelto' : 'devueltos';

        return redirect()->route('modules.tickets', $returnQuery)
            ->with('success', $returnedCount . ' ' . $deviceLabel . ' ' . $returnedLabel . ' a Despacho; quedaron pendientes para el usuario autorizado.');
    }

    private function canFinalizeTicket(
        int $ticketId,
        Collection $rules,
        array $progress,
        array $viewData
    ): bool {
        $lastRule = $rules->last();
        if (!$lastRule
            || !TicketFlowProgress::arePreviousRulesComplete($lastRule, $rules, $progress)
            || !$this->ticketsService->canAdvanceView(7, $viewData)) {
            return false;
        }

        $tempData = is_array($viewData['tempData'] ?? null) ? $viewData['tempData'] : [];
        $persisted = array_fill_keys(array_keys((array) ($tempData['persisted_units'] ?? [])), true);
        foreach ($this->expectedEquipmentUnitKeys($viewData) as $unitKey) {
            if (!isset($persisted[$unitKey])) {
                return false;
            }
        }

        if (!DB::table('operacion')->where('ticket_idticket', $ticketId)->exists()) {
            return false;
        }

        try {
            app(OperacionesProgramacionService::class)->validateTicketAssignmentsFinalized($ticketId);
        } catch (ValidationException $exception) {
            return false;
        }

        return true;
    }

    private function partialEditableAssignmentFields(Collection $reglas, array $progress): array
    {
        $fields = [];
        $vista1Rule = $reglas->firstWhere('vista_idvista', 1);
        if ($vista1Rule && TicketFlowProgress::isWithinEditWindow($vista1Rule, $reglas, $progress)) {
            $fields = array_merge($fields, [
                'placas',
                'operadores',
                'planes',
                'contacto_idcontacto',
            ]);
        }

        $vista2Rule = $reglas->firstWhere('vista_idvista', 2);
        if ($vista2Rule && TicketFlowProgress::isWithinEditWindow($vista2Rule, $reglas, $progress)) {
            $fields = array_merge($fields, [
                'imeis',
                'component_imeis',
                'numeros',
                'operadores',
            ]);
        }

        return array_values(array_unique($fields));
    }

    private function partialEditableFieldsForVista(
        int $vistaId,
        Collection $reglas,
        array $progress,
        array $tempData = []
    ): array
    {
        $fields = $this->partialEditableAssignmentFields($reglas, $progress);

        if ($vistaId === 2) {
            $fields = array_values(array_diff($fields, ['placas']));
            $hasReturnedRows = collect($tempData['returned_equipment_units'] ?? [])
                ->contains(fn ($returnInfo): bool => ($returnInfo['status'] ?? '') === 'returned');
            if ($hasReturnedRows) {
                $fields = array_values(array_unique(array_merge($fields, [
                    'imeis',
                    'component_imeis',
                    'numeros',
                    'operadores',
                ])));
            }
        }

        return $fields;
    }

    private function hasPartialSaveChanges(
        Request $request,
        array $storedTempData,
        array $editablePartialFields = [],
        mixed $storedContactId = null,
        bool $canEditCurrentData = false
    ): bool
    {
        $hasNewValue = function ($submitted, $stored) use (&$hasNewValue): bool {
            if (is_array($submitted)) {
                foreach ($submitted as $key => $value) {
                    if ($hasNewValue($value, is_array($stored) ? ($stored[$key] ?? null) : null)) {
                        return true;
                    }
                }

                return false;
            }

            return is_scalar($submitted)
                && trim((string) $submitted) !== ''
                && (!is_scalar($stored) || trim((string) $stored) === '');
        };

        $hasChangedValue = function ($submitted, $stored) use (&$hasChangedValue): bool {
            if (is_array($submitted)) {
                foreach ($submitted as $key => $value) {
                    if ($hasChangedValue($value, is_array($stored) ? ($stored[$key] ?? null) : null)) {
                        return true;
                    }
                }

                return false;
            }

            return is_scalar($submitted)
                && trim((string) $submitted) !== ''
                && (!is_scalar($stored) || trim((string) $submitted) !== trim((string) $stored));
        };

        $hasAllowedChange = function ($submitted, $stored, bool $allowOverwrite) use (
            &$hasAllowedChange,
            $hasNewValue,
            $hasChangedValue
        ): bool {
            if ($hasNewValue($submitted, $stored)) {
                return true;
            }

            if (!$allowOverwrite) {
                return false;
            }

            if (is_array($submitted)) {
                foreach ($submitted as $key => $value) {
                    if ($hasAllowedChange($value, is_array($stored) ? ($stored[$key] ?? null) : null, true)) {
                        return true;
                    }
                }

                return false;
            }

            return $hasChangedValue($submitted, $stored);
        };
        $hasDifferentValue = function ($submitted, $stored) use (&$hasDifferentValue): bool {
            if (is_array($submitted) || is_array($stored)) {
                $submitted = is_array($submitted) ? $submitted : [];
                $stored = is_array($stored) ? $stored : [];
                foreach (array_unique(array_merge(array_keys($submitted), array_keys($stored))) as $key) {
                    if ($hasDifferentValue($submitted[$key] ?? null, $stored[$key] ?? null)) {
                        return true;
                    }
                }

                return false;
            }

            return trim((string) ($submitted ?? '')) !== trim((string) ($stored ?? ''));
        };

        foreach (['imeis', 'component_imeis', 'placas', 'numeros', 'operadores', 'planes'] as $field) {
            if ($hasAllowedChange(
                $request->input($field, []),
                $storedTempData[$field] ?? [],
                in_array($field, $editablePartialFields, true)
            )) {
                return true;
            }
        }

        $vistaId = (int) $request->input('current_vista_id', 0);
        $storedComment = match ($vistaId) {
            1 => $storedTempData['comentario_vista1'] ?? '',
            2 => $storedTempData['comentarios'][1] ?? $storedTempData['comentario'] ?? '',
            3 => $storedTempData['comentario_vista3'] ?? '',
            4 => $storedTempData['comentario_vista4'] ?? '',
            5 => $storedTempData['comentarios'][2] ?? '',
            6 => $storedTempData['comentarios'][3] ?? '',
            default => '',
        };
        if ($hasAllowedChange($request->input('comentario'), $storedComment, $canEditCurrentData)) {
            return true;
        }

        if ($vistaId === 1
            && $hasAllowedChange(
                $request->input('referencia_cliente', []),
                $storedTempData['referencia_cliente'] ?? [],
                $canEditCurrentData
            )) {
            return true;
        }

        if ($vistaId === 1) {
            $submittedProgramming = $request->input('vehiculo_programacion', []);
            $storedProgramming = $storedTempData['vehiculo_programacion'] ?? [];
            if ($hasAllowedChange($submittedProgramming, $storedProgramming, false)
                || (in_array('placas', $editablePartialFields, true)
                    && $hasDifferentValue($submittedProgramming, $storedProgramming))) {
                return true;
            }
        }

        if ($vistaId === 1 && $request->exists('contacto_idcontacto')) {
            $submittedContactId = trim((string) $request->input('contacto_idcontacto', ''));
            $existingContactId = trim((string) ($storedContactId ?? ''));
            if ($submittedContactId !== $existingContactId
                && ($existingContactId === ''
                    || in_array('contacto_idcontacto', $editablePartialFields, true))) {
                return true;
            }
        }

        if ($vistaId === 5
            && $hasAllowedChange(
                $request->input('credenciales', []),
                $storedTempData['credenciales'] ?? [],
                $canEditCurrentData
            )) {
            return true;
        }

        foreach ($request->input('row_completion', []) as $vistaId => $selectedRows) {
            if (!is_array($selectedRows) || empty($storedTempData['row_completion_saved'][$vistaId])) {
                continue;
            }
            $savedRows = (array) ($storedTempData['row_completion'][$vistaId] ?? []);
            if (array_diff(
                array_map('strval', array_filter($selectedRows, 'is_scalar')),
                array_map('strval', array_filter($savedRows, 'is_scalar'))
            ) !== []) {
                return true;
            }
        }

        return false;
    }

    private function hasPartialEditsOutsideEditWindow(
        Request $request,
        array $storedTempData,
        array $editablePartialFields,
        bool $canEditCurrentData,
        mixed $storedContactId
    ): bool {
        $hasExistingChangedValue = function ($submitted, $stored) use (&$hasExistingChangedValue): bool {
            if (is_array($submitted)) {
                foreach ($submitted as $key => $value) {
                    if ($hasExistingChangedValue($value, is_array($stored) ? ($stored[$key] ?? null) : null)) {
                        return true;
                    }
                }

                return false;
            }

            return is_scalar($submitted)
                && is_scalar($stored)
                && trim((string) $submitted) !== ''
                && trim((string) $stored) !== ''
                && trim((string) $submitted) !== trim((string) $stored);
        };

        $vistaId = (int) $request->input('current_vista_id', 0);
        if ($vistaId === 2 && $request->exists('placas')) {
            return true;
        }

        foreach (['imeis', 'component_imeis', 'placas', 'numeros', 'operadores', 'planes'] as $field) {
            if (!in_array($field, $editablePartialFields, true)
                && $hasExistingChangedValue($request->input($field, []), $storedTempData[$field] ?? [])) {
                return true;
            }
        }

        $storedComment = match ($vistaId) {
            1 => $storedTempData['comentario_vista1'] ?? '',
            2 => $storedTempData['comentarios'][1] ?? $storedTempData['comentario'] ?? '',
            3 => $storedTempData['comentario_vista3'] ?? '',
            4 => $storedTempData['comentario_vista4'] ?? '',
            5 => $storedTempData['comentarios'][2] ?? '',
            default => '',
        };
        if (!$canEditCurrentData
            && $hasExistingChangedValue($request->input('comentario'), $storedComment)) {
            return true;
        }

        if ($vistaId === 1
            && !$canEditCurrentData
            && $hasExistingChangedValue(
                $request->input('referencia_cliente', []),
                $storedTempData['referencia_cliente'] ?? []
            )) {
            return true;
        }

        if ($vistaId === 1 && $request->exists('contacto_idcontacto')) {
            $submittedContactId = trim((string) $request->input('contacto_idcontacto', ''));
            $existingContactId = trim((string) ($storedContactId ?? ''));
            if ($submittedContactId !== $existingContactId
                && !in_array('contacto_idcontacto', $editablePartialFields, true)) {
                return true;
            }
        }

        if ($vistaId === 5
            && !$canEditCurrentData
            && $hasExistingChangedValue(
                $request->input('credenciales', []),
                $storedTempData['credenciales'] ?? []
            )) {
            return true;
        }

        return false;
    }

    private function assignmentValuesForValidation(
        int $vistaId,
        Request $request,
        array $storedTempData,
        array $editablePartialFields = []
    ): array
    {
        $isPartialSave = $request->input('action') === 'partial_save';
        $submittedAssignments = function (string $field) use (
            $request,
            $storedTempData,
            $isPartialSave,
            $editablePartialFields
        ): array {
            $incoming = $request->input($field, []);
            $incoming = is_array($incoming) ? $incoming : [];
            if (!$isPartialSave) {
                return $incoming;
            }

            return $this->mergePartialValidationValues(
                is_array($storedTempData[$field] ?? null) ? $storedTempData[$field] : [],
                $incoming,
                in_array($field, $editablePartialFields, true)
            );
        };

        return [
            'imeis' => $vistaId === 1
                ? []
                : ($vistaId === 2 || in_array('imeis', $editablePartialFields, true)
                    ? $submittedAssignments('imeis')
                    : ($storedTempData['imeis'] ?? [])),
            'component_imeis' => $vistaId === 1
                ? []
                : ($vistaId === 2 || in_array('component_imeis', $editablePartialFields, true)
                    ? $submittedAssignments('component_imeis')
                    : ($storedTempData['component_imeis'] ?? [])),
            'placas' => $vistaId === 1 || in_array('placas', $editablePartialFields, true)
                ? $submittedAssignments('placas')
                : ($storedTempData['placas'] ?? []),
            'numeros' => $vistaId === 1
                ? []
                : ($vistaId === 2 || in_array('numeros', $editablePartialFields, true)
                    ? $submittedAssignments('numeros')
                    : ($storedTempData['numeros'] ?? [])),
            'operadores' => $vistaId === 1 || $vistaId === 2 || in_array('operadores', $editablePartialFields, true)
                ? $submittedAssignments('operadores')
                : ($storedTempData['operadores'] ?? []),
        ];
    }

    private function mergePartialValidationValues(array $stored, array $incoming, bool $allowOverwrite = false): array
    {
        foreach ($incoming as $key => $value) {
            $previous = $stored[$key] ?? null;
            if (is_array($value)) {
                $stored[$key] = $this->mergePartialValidationValues(
                    is_array($previous) ? $previous : [],
                    $value,
                    $allowOverwrite
                );
                continue;
            }

            if (is_scalar($previous)
                && trim((string) $previous) !== ''
                && (!$allowOverwrite || !is_scalar($value) || trim((string) $value) === '')) {
                continue;
            }

            $stored[$key] = $value;
        }

        return $stored;
    }

    private function resolveTicketClienteId(object $ticket): ?string
    {
        $reference = trim((string) ($ticket->pedidoReferencia ?? ''));
        if ($reference === '') {
            return null;
        }

        $isBatchReference = DB::table('cotizacion')->where('batch_id', $reference)->exists();
        $query = DB::table('cotizacion')
            ->where($isBatchReference ? 'batch_id' : 'nroCotizacion', $reference);

        $clienteId = $query->value('cliente_idcliente');
        return $clienteId !== null ? (string) $clienteId : null;
    }

    private function createInitialHistorial(int $ticketId, int $tipoOperacionId, ?string $usuario = null): void
    {
        $this->ticketsService->ensureInitialHistorialForTicket($ticketId, $tipoOperacionId, $usuario);
    }

    private function resolveFlujoForTicket(int $tipoOperacionId): ?object
    {
        return DB::table('flujo')
            ->where('tipoOperacion_idtipoOperacion', $tipoOperacionId)
            ->orderBy('idflujo')
            ->first();
    }

    private function getFlujoReglas(int $flujoId): Collection
    {
        return DB::table('flujoregla')
            ->leftJoin('vista', 'flujoregla.vista_idvista', '=', 'vista.idvista')
            ->where('flujoregla.flujo_idflujo', $flujoId)
            ->where('flujoregla.estado', '1')
            ->orderBy('flujoregla.orden')
            ->orderBy('flujoregla.idflujoregla')
            ->select('flujoregla.*', 'vista.nombre as vista_nombre')
            ->get();
    }

    private function rowCompletionSnapshots(
        object $ticket,
        int $ticketId,
        Collection $reglas,
        bool $includeDefaults = false
    ): array
    {
        $viewIds = $reglas->pluck('vista_idvista')->map(fn ($id) => (int) $id)->all();
        $equipmentViewIds = array_values(array_intersect($viewIds, [1, 2, 3, 4, 5]));
        if ($equipmentViewIds === [] && !in_array(6, $viewIds, true)) {
            return [];
        }

        if (empty($ticket->pedidoReferencia)) {
            return [];
        }

        $tempData = $this->decodeTicketTempData($ticket);
        $persistedUnitKeys = array_fill_keys(array_keys((array) ($tempData['persisted_units'] ?? [])), true);
        $hasSavedRows = collect($viewIds)->contains(
            fn (int $vistaId): bool => !empty($tempData['row_completion_saved'][$vistaId])
        );
        $hasAssignmentData = collect(['imeis', 'component_imeis', 'placas', 'numeros', 'planes'])
            ->contains(fn (string $field): bool => !empty($tempData[$field]));
        if (!$includeDefaults && !$hasSavedRows && !$hasAssignmentData) {
            return [];
        }

        $equipmentData = $equipmentViewIds !== []
            ? $this->ticketsService->buildShowExtraData($ticket, 1, $ticketId)
            : [];
        $equipmentKeys = $this->expectedEquipmentUnitKeys($equipmentData);
        $completeEquipmentKeys = $equipmentKeys !== []
            ? $this->ticketsService->completeEquipmentUnitKeys($equipmentData)
            : [];
        $equipmentKeys = array_values(array_filter(
            $equipmentKeys,
            fn (string $key): bool => !isset($persistedUnitKeys[$key])
        ));
        $completeEquipmentKeys = array_values(array_filter(
            $completeEquipmentKeys,
            fn (string $key): bool => !isset($persistedUnitKeys[$key])
        ));
        $programmedKeys = [];
        $completeProgrammedKeys = [];
        $programmedAssignmentsByKey = [];
        if (in_array(6, $viewIds, true)) {
            $programmedData = $this->ticketsService->buildShowExtraData($ticket, 6, $ticketId);
            foreach ($programmedData['programmedAssignments'] ?? [] as $assignment) {
                $key = (string) ($assignment['completion_key'] ?? '');
                if ($key === '') {
                    continue;
                }
                $programmedKeys[] = $key;
                $programmedAssignmentsByKey[$key] = $assignment;
                if ((string) ($assignment['status'] ?? '') === 'Finalizado') {
                    $completeProgrammedKeys[] = $key;
                }
            }
            $persistedProgrammedKeys = array_fill_keys(
                $this->persistedProgrammedAssignmentKeys($tempData),
                true
            );
            $programmedKeys = array_values(array_filter(
                $programmedKeys,
                fn (string $key): bool => !isset($persistedProgrammedKeys[$key])
            ));
            $completeProgrammedKeys = array_values(array_filter(
                $completeProgrammedKeys,
                fn (string $key): bool => !isset($persistedProgrammedKeys[$key])
            ));
        }

        $snapshots = [];
        $selectedEquipmentKeysByVista = [];
        foreach (array_unique($viewIds) as $vistaId) {
            if ($vistaId === 6) {
                $expected = $programmedKeys;
                $defaultSelected = $completeProgrammedKeys;
            } elseif (in_array($vistaId, [1, 2, 3, 4, 5], true)) {
                $expected = $equipmentKeys;
                $defaultSelected = array_values(array_intersect($expected, $completeEquipmentKeys));
            } else {
                continue;
            }

            $isSaved = !empty($tempData['row_completion_saved'][$vistaId]);
            $selected = $isSaved
                ? (array) ($tempData['row_completion'][$vistaId] ?? [])
                : $defaultSelected;
            $expectedLookup = array_fill_keys($expected, true);
            $selected = array_values(array_unique(array_filter(
                array_map('strval', array_filter($selected, 'is_scalar')),
                fn (string $key): bool => isset($expectedLookup[$key])
            )));
            if (in_array($vistaId, [1, 2, 3, 4, 5], true)) {
                $selectedEquipmentKeysByVista[$vistaId] = $selected;
            }
            $completed = count($selected);
            $total = count($expected);
            $snapshots[$vistaId] = [
                'keys' => $expected,
                'completedKeys' => $defaultSelected,
                'selected' => $selected,
                'saved' => $isSaved,
                'total' => $total,
                'completed' => $completed,
                'missing' => max(0, $total - $completed),
            ];
        }

        if (isset($snapshots[6])) {
            $sourceVistaId = null;
            foreach ($viewIds as $candidateVistaId) {
                if ((int) $candidateVistaId === 6) {
                    break;
                }
                if (in_array((int) $candidateVistaId, [1, 2, 3, 4, 5], true)) {
                    $sourceVistaId = (int) $candidateVistaId;
                }
            }

            if ($sourceVistaId !== null) {
                $eligibleProgrammedKeys = [];
                foreach ($selectedEquipmentKeysByVista[$sourceVistaId] ?? [] as $unitKey) {
                    [$detailId, $unitIndex] = array_pad(explode(':', (string) $unitKey, 2), 2, '');
                    $plate = mb_strtoupper(trim((string) ($tempData['placas'][$detailId][$unitIndex] ?? '')));
                    if ($plate === '') {
                        continue;
                    }
                    $plans = $tempData['planes'][$detailId][$unitIndex] ?? [];
                    foreach (is_array($plans) ? $plans : [$plans] as $plan) {
                        [$serviceId] = array_pad(explode('_', (string) $plan, 2), 2, '');
                        $key = $serviceId . '|' . $plate;
                        if ($serviceId !== '' && isset($programmedAssignmentsByKey[$key])) {
                            $eligibleProgrammedKeys[$key] = true;
                        }
                    }
                }

                $snapshot = $snapshots[6];
                $snapshot['keys'] = array_values(array_filter(
                    $snapshot['keys'],
                    fn (string $key): bool => isset($eligibleProgrammedKeys[$key])
                ));
                $snapshot['completedKeys'] = array_values(array_filter(
                    $snapshot['completedKeys'],
                    fn (string $key): bool => isset($eligibleProgrammedKeys[$key])
                ));
                $eligibleLookup = array_fill_keys($snapshot['keys'], true);
                $snapshot['selected'] = array_values(array_filter(
                    $snapshot['selected'],
                    fn (string $key): bool => isset($eligibleLookup[$key])
                ));
                $snapshot['completed'] = count($snapshot['selected']);
                $snapshot['total'] = count($snapshot['keys']);
                $snapshot['missing'] = max(0, $snapshot['total'] - $snapshot['completed']);
                $snapshots[6] = $snapshot;
            }
        }

        return $snapshots;
    }

    private function applyRowCompletionProgress(
        array $progress,
        Collection $reglas,
        array $snapshots,
        int $pendingUnitCount = 0
    ): array
    {
        $lastEquipmentVistaId = $reglas
            ->filter(fn ($rule): bool => in_array((int) $rule->vista_idvista, [1, 2, 3, 4, 5, 6], true))
            ->max('vista_idvista');

        foreach ($reglas as $rule) {
            $vistaId = (int) $rule->vista_idvista;
            $snapshot = $snapshots[$vistaId] ?? null;
            if (!$snapshot) {
                if ($pendingUnitCount > 0 && $vistaId === (int) $lastEquipmentVistaId) {
                    $progress[(int) $rule->idflujoregla] = self::HISTORIAL_RESULT_PENDIENTE;
                }
                continue;
            }
            if ($snapshot['total'] === 0) {
                if ($pendingUnitCount > 0 && $vistaId >= 2 && $vistaId <= 6) {
                    $progress[(int) $rule->idflujoregla] = self::HISTORIAL_RESULT_PENDIENTE;
                }
                continue;
            }
            if (!$snapshot['saved']) {
                if ($snapshot['completed'] > 0 && $snapshot['missing'] > 0) {
                    $progress[(int) $rule->idflujoregla] = 'parcial';
                }
                if ($pendingUnitCount > 0 && $vistaId >= 2 && $vistaId <= 6) {
                    $progress[(int) $rule->idflujoregla] = self::HISTORIAL_RESULT_PENDIENTE;
                }
                continue;
            }
            if ($snapshot['saved'] && $snapshot['completed'] === $snapshot['total']) {
                $progress[(int) $rule->idflujoregla] = self::HISTORIAL_RESULT_COMPLETADO;
            } elseif ($snapshot['missing'] > 0 && ($snapshot['saved'] || $snapshot['completed'] > 0)) {
                $progress[(int) $rule->idflujoregla] = $snapshot['saved'] && $snapshot['completed'] > 0
                    ? 'parcial'
                    : self::HISTORIAL_RESULT_PENDIENTE;
            }
        }

        return $progress;
    }

    private function getRuleProgress(int $ticketId, Collection $reglas, ?object $ticket = null): array
    {
        $ruleIds = $reglas->pluck('idflujoregla')->map(fn ($id) => (int) $id)->all();
        if ($ruleIds === []) {
            return [];
        }

        $progress = DB::table('historialflujo')
            ->where('ticket_idticket', $ticketId)
            ->whereIn('flujoregla_idflujoregla', $ruleIds)
            ->orderBy('idhistorialflujo')
            ->get()
            ->groupBy('flujoregla_idflujoregla')
            ->map(fn ($rows) => (string) $rows->last()->resultado)
            ->all();

        if ($ticket !== null) {
            $progress = $this->applyRowCompletionProgress(
                $progress,
                $reglas,
                $this->rowCompletionSnapshots($ticket, $ticketId, $reglas),
                $this->pendingPartialEquipmentMissingCount($ticket)
            );
        }

        return $progress;
    }

    private function viewLockId(int $ticketId, int $vistaId): string
    {
        return $ticketId . ':' . $vistaId;
    }

    private function releaseTicketViewLock(int $ticketId, int $vistaId, string $currentUser): void
    {
        $resource = 'ticket.vista';
        $lockId = $this->viewLockId($ticketId, $vistaId);
        $lock = ResourceLock::status($resource, $lockId);
        if ($lock && ($lock['usuario'] ?? '') === $currentUser) {
            ResourceLock::release($resource, $lockId, $currentUser);
            $this->publishLockEvent($resource, $lockId, $currentUser, 'released', null);
        }
    }

    private function hasLaterViewLockByOther(
        int $ticketId,
        object $currentRule,
        Collection $reglas,
        string $currentUser
    ): bool {
        $ruleIndex = $reglas->search(
            fn ($rule) => (int) $rule->idflujoregla === (int) $currentRule->idflujoregla
        );
        if ($ruleIndex === false) {
            return true;
        }

        foreach ($reglas->slice($ruleIndex + 1) as $laterRule) {
            $lock = ResourceLock::status(
                'ticket.vista',
                $this->viewLockId($ticketId, (int) $laterRule->vista_idvista)
            );
            if ($lock && ($lock['usuario'] ?? '') !== $currentUser) {
                return true;
            }
        }

        return false;
    }

    private function decodeTicketTempData(object $ticket): array
    {
        $decoded = json_decode((string) ($ticket->temp_data ?? ''), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function getLatestHistorial(int $ticketId): ?object
    {
        return DB::table('historialflujo')
            ->where('ticket_idticket', $ticketId)
            ->orderByDesc('idhistorialflujo')
            ->first();
    }

    private function resolveCurrentRule(?object $historial, Collection $reglas): ?object
    {
        if ($historial && !empty($historial->flujoregla_idflujoregla)) {
            $rule = $reglas->firstWhere('idflujoregla', (int) $historial->flujoregla_idflujoregla);
            if ($rule) {
                return $rule;
            }
        }

        return $reglas->first();
    }

    private function resolveNextRule(object $currentRule, Collection $reglas): ?object
    {
        $values = $reglas->values();
        $index = $values->search(fn($rule) => (int) $rule->idflujoregla === (int) $currentRule->idflujoregla);
        if ($index === false) {
            return null;
        }

        return $values->get($index + 1);
    }

    private function resolveNextAvailableRule(
        object $currentRule,
        Collection $reglas,
        array $progress,
        array $allowedVistaIds,
        bool $isAdmin,
        int $ticketId,
        string $currentUser
    ): ?object {
        $nextRule = $this->resolveNextRule($currentRule, $reglas);
        if (!$nextRule) {
            return null;
        }

        $progress[(int) $currentRule->idflujoregla] = self::HISTORIAL_RESULT_COMPLETADO;
        $nextVistaId = (int) $nextRule->vista_idvista;
        if ((!$isAdmin && !in_array($nextVistaId, $allowedVistaIds, true))
            || TicketFlowProgress::isComplete($nextRule, $progress)) {
            return null;
        }
        if (!TicketFlowProgress::isEligible($nextRule, $reglas, $progress)) {
            if (!in_array($nextVistaId, [6, 7], true)) {
                return null;
            }

            $ticket = DB::table('ticket')->where('idticket', $ticketId)->first();
            if (!$ticket
                || !$this->isViewEligibleForTicket($nextRule, $reglas, $progress, $ticket, $ticketId)) {
                return null;
            }
        }

        $lock = ResourceLock::status('ticket.vista', $this->viewLockId($ticketId, $nextVistaId));
        if ($lock && ($lock['usuario'] ?? '') !== $currentUser) {
            return null;
        }

        return $nextRule;
    }

    private function isViewEligibleForTicket(
        object $rule,
        Collection $reglas,
        array $progress,
        object $ticket,
        int $ticketId
    ): bool {
        if (TicketFlowProgress::isEligible($rule, $reglas, $progress)) {
            return true;
        }

        $vistaId = (int) $rule->vista_idvista;
        $tempData = $this->decodeTicketTempData($ticket);
        if ($vistaId === 6) {
            $vista5Rule = $reglas->firstWhere('vista_idvista', 5);
            if ($vista5Rule && TicketFlowProgress::isComplete($vista5Rule, $progress)) {
                return true;
            }

            if (empty($tempData['row_completion_saved'][5])) {
                return false;
            }

            $persistedUnitKeys = array_fill_keys(
                array_keys((array) ($tempData['persisted_units'] ?? [])),
                true
            );
            foreach ((array) ($tempData['row_completion'][5] ?? []) as $unitKey) {
                if (is_scalar($unitKey) && !isset($persistedUnitKeys[(string) $unitKey])) {
                    return true;
                }
            }

            return false;
        }

        if ($vistaId === 7) {
            return !empty($tempData['persisted_units']);
        }

        return false;
    }

    /**
     * @return array{
     *   messages: array<int, string>,
     *   invalidImeis: array<int, string>,
     *   missingImeis: array<int, string>,
     *   missingComponentImeis: array<int, string>,
     *   missingPlacas: array<int, string>,
     *   missingNumeros: array<int, string>
     * }
     */
    private function validateVista3Assignments(
        array $extraData,
        mixed $submittedImeis,
        mixed $submittedPlacas,
        mixed $submittedNumeros,
        bool $requireAllImeis = false,
        bool $requireVista1Assignments = false,
        mixed $submittedComponentImeis = [],
        mixed $submittedOperators = []
    ): array {
        $submittedImeis = is_array($submittedImeis) ? $submittedImeis : [];
        $submittedPlacas = is_array($submittedPlacas) ? $submittedPlacas : [];
        $submittedNumeros = is_array($submittedNumeros) ? $submittedNumeros : [];
        $submittedComponentImeis = is_array($submittedComponentImeis) ? $submittedComponentImeis : [];
        $submittedOperators = is_array($submittedOperators) ? $submittedOperators : [];
        $invalidImeis = [];
        $duplicateImeis = [];
        $missingImeis = [];
        $missingComponentImeis = [];
        $missingPlacas = [];
        $missingNumeros = [];
        $invalidPlacas = [];
        $duplicatePlacas = [];
        $invalidNumeros = [];
        $duplicateNumeros = [];
        $seenImeis = [];
        $seenPlacas = [];
        $seenNumeros = [];
        $normalize = static fn($value): string => mb_strtoupper(trim((string) $value));
        $storedTempData = is_array($extraData['tempData'] ?? null) ? $extraData['tempData'] : [];
        $activeUnitKeys = isset($extraData['activeEquipmentUnitKeys'])
            ? array_fill_keys(array_map('strval', $extraData['activeEquipmentUnitKeys']), true)
            : null;

        foreach ($submittedImeis as $imeiList) {
            foreach (is_array($imeiList) ? $imeiList : [$imeiList] as $imei) {
                $imei = trim((string) $imei);
                if ($imei === '') {
                    continue;
                }

                $normalizedImei = $normalize($imei);
                if (isset($seenImeis[$normalizedImei])) {
                    $duplicateImeis[] = $imei;
                }
                $seenImeis[$normalizedImei] = true;
            }
        }
        foreach ($submittedComponentImeis as $componentImeis) {
            foreach (is_array($componentImeis) ? $componentImeis : [$componentImeis] as $imei) {
                $imei = trim((string) $imei);
                if ($imei === '') {
                    continue;
                }

                $normalizedImei = $normalize($imei);
                if (isset($seenImeis[$normalizedImei])) {
                    $duplicateImeis[] = $imei;
                }
                $seenImeis[$normalizedImei] = true;
            }
        }

        $allowedExistingPlacas = collect($extraData['vehiculosExistentes'] ?? [])
            ->pluck('placa')
            ->map($normalize)
            ->filter()
            ->unique()
            ->all();
        $allowedPlacas = $allowedExistingPlacas;

        foreach (is_array($extraData['vehiculosTemporales'] ?? null) ? $extraData['vehiculosTemporales'] : [] as $vehiculoTemporal) {
            $placa = trim((string) ($vehiculoTemporal['placa'] ?? ''));
            $normalizedPlaca = $normalize($placa);
            if ($normalizedPlaca === '' || in_array($normalizedPlaca, $allowedExistingPlacas, true)) {
                continue;
            }

            $alreadyRegistered = DB::table('vehiculo')
                ->whereRaw('UPPER(TRIM(placa)) = ?', [$normalizedPlaca])
                ->exists();
            if (!$alreadyRegistered) {
                $allowedPlacas[] = $normalizedPlaca;
            }
        }

        $availableNumeros = collect($extraData['numerosTelefonicos'] ?? [])
            ->pluck('numeroTelefonico')
            ->map($normalize)
            ->filter()
            ->unique()
            ->all();

        foreach ($extraData['equipamiento'] ?? [] as $item) {
            $detailId = (string) $item->iddetalleCotizacion;
            $itemImeis = $submittedImeis[$detailId] ?? [];
            $itemPlacas = $submittedPlacas[$detailId] ?? [];
            $itemNumeros = $submittedNumeros[$detailId] ?? [];
            $availableImeis = is_array($item->availableImeis) ? $item->availableImeis : [];
            $storedItemImeis = is_array($storedTempData['imeis'][$detailId] ?? null)
                ? $storedTempData['imeis'][$detailId]
                : [];
            $storedItemNumeros = is_array($storedTempData['numeros'][$detailId] ?? null)
                ? $storedTempData['numeros'][$detailId]
                : [];
            $storedItemOperators = is_array($storedTempData['operadores'][$detailId] ?? null)
                ? $storedTempData['operadores'][$detailId]
                : [];
            $unitCount = (int) ($item->cantidad ?? 0);
            if ($unitCount === 0) {
                $knownUnitIndices = array_merge(
                    array_keys(is_array($itemImeis) ? $itemImeis : []),
                    array_keys(is_array($itemPlacas) ? $itemPlacas : []),
                    array_keys(is_array($itemNumeros) ? $itemNumeros : []),
                    array_keys($storedItemImeis),
                    array_keys($storedItemNumeros),
                    array_keys($storedItemOperators)
                );
                $knownUnitIndices = array_values(array_filter(
                    $knownUnitIndices,
                    fn ($index): bool => is_numeric($index) && (int) $index >= 0
                ));
                if ($knownUnitIndices !== []) {
                    $unitCount = max(array_map('intval', $knownUnitIndices)) + 1;
                }
            }
            $activeUnitIndices = [];
            for ($unitIndex = 0; $unitIndex < $unitCount; $unitIndex++) {
                if ($activeUnitKeys === null || isset($activeUnitKeys[$detailId . ':' . $unitIndex])) {
                    $activeUnitIndices[] = $unitIndex;
                }
            }
            if ($activeUnitIndices === []) {
                continue;
            }
            $validItemImeis = array_values(array_filter(
                array_map(
                    fn (int $unitIndex) => $itemImeis[$unitIndex] ?? '',
                    $activeUnitIndices
                ),
                static fn ($imei) => trim((string) $imei) !== ''
            ));

            if ($requireAllImeis && count($validItemImeis) < count($activeUnitIndices)) {
                $missingImeis[] = (string) $item->producto;
            }
            if ($requireVista1Assignments) {
                foreach ($activeUnitIndices as $index) {
                    if (trim((string) ($itemPlacas[$index] ?? '')) === '') {
                        $missingPlacas[] = (string) $item->producto;
                    }
                    if (trim((string) ($itemNumeros[$index] ?? '')) === '') {
                        $missingNumeros[] = (string) $item->producto;
                    }
                }
            }

            foreach (is_array($itemImeis) ? $itemImeis : [] as $unitIndex => $imei) {
                $imei = trim((string) $imei);
                if ($imei === '') {
                    continue;
                }

                $storedImeiValue = $storedItemImeis[$unitIndex] ?? '';
                $storedImei = is_scalar($storedImeiValue) ? trim((string) $storedImeiValue) : '';
                if (!in_array($imei, $availableImeis, true) && $imei !== $storedImei) {
                    $invalidImeis[] = $imei;
                }

            }

            foreach (is_array($itemPlacas) ? $itemPlacas : [] as $placa) {
                $placa = trim((string) $placa);
                if ($placa === '') {
                    continue;
                }

                $normalizedPlaca = $normalize($placa);
                $productKey = (string) ($item->almacen_idalmacen ?? $detailId);
                if (!in_array($normalizedPlaca, $allowedPlacas, true)) {
                    $invalidPlacas[] = $placa;
                }

                if (isset($seenPlacas[$productKey][$normalizedPlaca])) {
                    $duplicatePlacas[] = $placa;
                }
                $seenPlacas[$productKey][$normalizedPlaca] = true;
            }

            $itemOperators = $submittedOperators[$detailId] ?? $item->operadores_seleccionados ?? [];
            $itemOperators = is_array($itemOperators) ? $itemOperators : [];
            foreach (is_array($itemNumeros) ? $itemNumeros : [] as $unitIndex => $numero) {
                $numero = trim((string) $numero);
                if ($numero === '') {
                    continue;
                }

                $normalizedNumero = $normalize($numero);
                $numbersByOperator = $item->numeros_disponibles_por_operador ?? [];
                $operatorId = (string) ($itemOperators[$unitIndex] ?? '');
                $unitNumbers = is_array($numbersByOperator) && array_key_exists($operatorId, $numbersByOperator)
                    ? collect($numbersByOperator[$operatorId])->map($normalize)->all()
                    : $availableNumeros;
                $storedNumeroValue = $storedItemNumeros[$unitIndex] ?? '';
                $storedNumero = is_scalar($storedNumeroValue) ? $normalize($storedNumeroValue) : '';
                $storedOperatorValue = $storedItemOperators[$unitIndex] ?? '';
                $storedOperator = is_scalar($storedOperatorValue) ? (string) $storedOperatorValue : '';
                $isSameStoredAssignment = $normalizedNumero === $storedNumero
                    && $operatorId === $storedOperator;
                if (!in_array($normalizedNumero, $unitNumbers, true) && !$isSameStoredAssignment) {
                    $invalidNumeros[] = $numero;
                }

                if (isset($seenNumeros[$normalizedNumero])) {
                    $duplicateNumeros[] = $numero;
                }
                $seenNumeros[$normalizedNumero] = true;
            }
        }

        foreach (array_merge(
            $extraData['componentAssignments']['products'] ?? [],
            $extraData['componentAssignments']['sensors'] ?? [],
            $extraData['componentAssignments']['accessories'] ?? []
        ) as $component) {
            $equipmentUnitKey = (string) ($component['equipmentDetailId'] ?? '')
                . ':' . (int) ($component['equipmentIndex'] ?? -1);
            if ($activeUnitKeys !== null && !isset($activeUnitKeys[$equipmentUnitKey])) {
                continue;
            }
            $detailId = (string) $component['detailId'];
            $unitIndex = (string) $component['unitIndex'];
            $componentValues = $submittedComponentImeis[$detailId] ?? [];
            $imei = trim((string) (is_array($componentValues) ? ($componentValues[$unitIndex] ?? '') : ''));
            if ($imei === '') {
                if ($requireAllImeis) {
                    $categoryLabel = match ($component['category']) {
                        'product' => 'Producto',
                        'sensor' => 'Sensor',
                        default => 'Accesorio',
                    };
                    $missingComponentImeis[] = $categoryLabel . ': ' . $component['producto'];
                }
                continue;
            }

            $storedComponentImeis = is_array($storedTempData['component_imeis'][$detailId] ?? null)
                ? $storedTempData['component_imeis'][$detailId]
                : [];
            $storedComponentImei = $storedComponentImeis[$unitIndex] ?? '';
            $isSameStoredComponentImei = is_scalar($storedComponentImei)
                && $imei === trim((string) $storedComponentImei);
            if (!in_array($imei, $component['availableImeis'] ?? [], true) && !$isSameStoredComponentImei) {
                $invalidImeis[] = $imei;
            }
        }

        $messages = [];
        if ($invalidImeis !== []) {
            $messages[] = 'Uno o más IMEIs no están disponibles para este producto o están en uso: ' . implode(', ', array_unique($invalidImeis));
        }
        if ($duplicateImeis !== []) {
            $messages[] = 'No puedes asignar el mismo IMEI a más de un equipo, producto, sensor o accesorio: ' . implode(', ', array_unique($duplicateImeis));
        }
        if ($missingImeis !== []) {
            $messages[] = 'Asigna un IMEI válido a cada equipo desde la vista 2. Falta completar: ' . implode(', ', array_unique($missingImeis));
        }
        if ($missingComponentImeis !== []) {
            $messages[] = 'Asigna un IMEI válido a cada producto, sensor y accesorio seleccionado desde la vista 2. Falta completar: ' . implode(', ', array_unique($missingComponentImeis));
        }
        if ($missingPlacas !== []) {
            $messages[] = 'Asigna una placa a cada equipo desde la vista 1. Falta completar: ' . implode(', ', array_unique($missingPlacas));
        }
        if ($missingNumeros !== []) {
            $messages[] = 'Asigna un número telefónico a cada equipo desde la vista 2. Falta completar: ' . implode(', ', array_unique($missingNumeros));
        }
        if ($invalidPlacas !== []) {
            $messages[] = 'Una o más placas no pertenecen al cliente o grupo de esta gestión, o ya no están disponibles: ' . implode(', ', array_unique($invalidPlacas));
        }
        if ($duplicatePlacas !== []) {
            $messages[] = 'No puedes asignar la misma placa más de una vez al mismo producto: ' . implode(', ', array_unique($duplicatePlacas));
        }
        if ($invalidNumeros !== []) {
            $messages[] = 'Uno o más números telefónicos ya no están disponibles; solo se permiten números en estado Disponible: ' . implode(', ', array_unique($invalidNumeros));
        }
        if ($duplicateNumeros !== []) {
            $messages[] = 'No puedes asignar el mismo número telefónico a más de un equipo: ' . implode(', ', array_unique($duplicateNumeros));
        }

        return [
            'messages' => $messages,
            'invalidImeis' => array_values(array_unique(array_merge($invalidImeis, $duplicateImeis))),
            'missingImeis' => array_values(array_unique($missingImeis)),
            'missingComponentImeis' => array_values(array_unique($missingComponentImeis)),
            'missingPlacas' => array_values(array_unique($missingPlacas)),
            'missingNumeros' => array_values(array_unique($missingNumeros)),
        ];
    }

    private function resolveViewName(int $vistaId): ?string
    {
        $primary = 'vistas.vista_' . $vistaId;
        if (view()->exists($primary)) {
            return $primary;
        }

        $fallback = 'vistas.vista' . $vistaId;
        if (view()->exists($fallback)) {
            return $fallback;
        }

        return null;
    }

    public function storeVehiculo(Request $request)
    {
        $request->validate([
            'ticket_id' => 'required|integer|exists:ticket,idticket',
            'placa' => 'required|string|max:20',
            'cliente_idcliente' => 'required|string|max:20|exists:cliente,idcliente',
            'tipoUnidad_idtable1' => 'required|exists:tipovehiculo,idtipoVehiculo',
            'anio' => 'nullable|integer|min:1900|max:2100',
            'marca' => 'nullable|string|max:100',
            'modelo' => 'nullable|string|max:100',
            'color' => 'nullable|string|max:100',
            'tracto' => 'nullable|in:Si,No',
        ]);

        $ticketId = (int) $request->input('ticket_id');
        $placa = strtoupper(trim($request->input('placa')));
        $clienteId = $request->input('cliente_idcliente');
        $tipoUnidad = $request->input('tipoUnidad_idtable1');
        $anio = $request->input('anio');
        $marca = $request->input('marca');
        $modelo = $request->input('modelo');
        $color = $request->input('color');
        $tracto = $request->input('tracto');

        $ticket = DB::table('ticket')->where('idticket', $ticketId)->first();
        if (!$ticket) {
            return response()->json(['success' => false, 'message' => 'Ticket no encontrado.'], 404);
        }
        if (in_array(mb_strtolower(trim((string) ($ticket->estado ?? ''))), ['resuelto', 'cancelado', 'anulado'], true)) {
            return response()->json(['success' => false, 'message' => 'Esta gestión ya está finalizada.'], 409);
        }

        $reference = (string) ($ticket->pedidoReferencia ?? '');
        $isBatchReference = DB::table('cotizacion')->where('batch_id', $reference)->exists();
        $ticketCotizaciones = DB::table('cotizacion')
            ->when(
                $isBatchReference,
                fn($query) => $query->where('batch_id', $reference),
                fn($query) => $query->where('nroCotizacion', $reference)
            )
            ->pluck('cliente_idcliente')
            ->filter()
            ->unique()
            ->values()
            ->all();
        $groupIds = empty($ticketCotizaciones)
            ? []
            : DB::table('detallegrupocliente')
                ->whereIn('cliente_idcliente', $ticketCotizaciones)
                ->pluck('grupoCliente_idgrupoCliente')
                ->filter()
                ->unique()
                ->values()
                ->all();
        $groupClientIds = empty($groupIds)
            ? []
            : DB::table('detallegrupocliente')
                ->whereIn('grupoCliente_idgrupoCliente', $groupIds)
                ->pluck('cliente_idcliente')
                ->filter()
                ->unique()
                ->values()
                ->all();
        $allowedClientIds = array_map(
            'strval',
            array_unique(array_merge($ticketCotizaciones, $groupClientIds))
        );
        if (!in_array((string) $clienteId, $allowedClientIds, true)) {
            return response()->json([
                'success' => false,
                'message' => 'Solo puedes registrar el vehículo para un cliente de esta cotización o de su grupo.',
            ], 422);
        }

        $existe = DB::table('vehiculo')
            ->whereRaw('UPPER(TRIM(placa)) = ?', [$placa])
            ->exists();

        if ($existe) {
            return response()->json(['success' => false, 'message' => 'Esta placa ya está registrada en el sistema.']);
        }

        $newVehiculo = [
            'placa' => $placa,
            'cliente_idcliente' => $clienteId,
            'tipoUnidad_idtable1' => $tipoUnidad,
            'anio' => $anio,
            'marca' => $marca,
            'modelo' => $modelo,
            'color' => $color,
            'tracto' => $tracto,
        ];

        $savedVehiculo = DB::transaction(function () use ($ticketId, $placa, $newVehiculo): ?array {
            $lockedTicket = DB::table('ticket')
                ->where('idticket', $ticketId)
                ->lockForUpdate()
                ->first(['temp_data']);
            if (!$lockedTicket) {
                throw new \RuntimeException('No se encontró el ticket para guardar el vehículo temporal.');
            }

            $decodedTempData = json_decode((string) ($lockedTicket->temp_data ?? ''), true);
            $tempData = is_array($decodedTempData) ? $decodedTempData : [];
            $tempData['vehiculos'] = $tempData['vehiculos'] ?? [];
            $alreadyTemp = collect($tempData['vehiculos'])->contains(function ($vehiculo) use ($placa) {
                return mb_strtoupper(trim((string) ($vehiculo['placa'] ?? ''))) === $placa;
            });
            if ($alreadyTemp) {
                return null;
            }

            $tempData['vehiculos'][] = $newVehiculo;
            DB::table('ticket')
                ->where('idticket', $ticketId)
                ->update(['temp_data' => json_encode($tempData, JSON_UNESCAPED_UNICODE)]);

            return $newVehiculo;
        });
        if ($savedVehiculo === null) {
            return response()->json(['success' => false, 'message' => 'Esta placa ya está registrada en la gestión.']);
        }

        return response()->json([
            'success' => true,
            'vehiculo' => $savedVehiculo,
        ]);
    }
}
