<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Permission\HandlesResourceLock;
use App\Services\ClienteService;
use App\Services\OperacionesProgramacionService;
use App\Services\TicketFuelCsvService;
use App\Services\TicketViewNotificationService;
use App\Services\TicketsService;
use App\Support\ResourceLock;
use App\Support\TicketFlowProgress;
use App\Support\TicketTempDataReservations;
use App\Support\TicketVista6Exclusions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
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
        private readonly ClienteService $clienteService,
        private readonly TicketViewNotificationService $ticketViewNotificationService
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
            'canSeeFlow' => $context['canSeeFlow'],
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

    private function persistVista6EquipmentUnitImages(
        int $ticketId,
        int $operationId,
        array $requiredUnitKeys,
        array $submittedImages,
        array &$storedImagePaths
    ): void {
        $requiredLookup = [];
        foreach ($requiredUnitKeys as $unitKey) {
            $unitKey = trim((string) $unitKey);
            if ($unitKey !== '' && str_contains($unitKey, ':')) {
                $requiredLookup[$unitKey] = true;
            }
        }
        if ($requiredLookup === []) {
            throw ValidationException::withMessages([
                'vehicle_images' => 'No se pudo identificar los equipamientos finalizados.',
            ]);
        }

        $ticketTempData = DB::table('ticket')->where('idticket', $ticketId)->value('temp_data');
        $tempData = is_string($ticketTempData) ? json_decode($ticketTempData, true) : [];
        $tempData = is_array($tempData) ? $tempData : [];
        $assignmentKeysByUnit = [];
        $unitKeysByServiceAndPlate = [];
        $assignmentOccurrences = [];
        foreach (($tempData['planes'] ?? []) as $equipmentId => $units) {
            if (!is_array($units)) {
                continue;
            }
            foreach ($units as $unitIndex => $assignedServices) {
                $unitKey = (string) $equipmentId . ':' . (string) $unitIndex;
                if (!isset($requiredLookup[$unitKey])) {
                    continue;
                }
                foreach (is_array($assignedServices) ? $assignedServices : [$assignedServices] as $assignedService) {
                    [$serviceId] = array_pad(explode('_', (string) $assignedService, 2), 2, '');
                    $plate = mb_strtoupper(trim((string) ($tempData['placas'][$equipmentId][$unitIndex] ?? '')));
                    if ($serviceId !== '' && $plate !== '') {
                        $unitKeysByServiceAndPlate[$serviceId.'|'.$plate][] = $unitKey;
                    }
                    $assignedServiceKey = (string) $assignedService;
                    $occurrence = $assignmentOccurrences[$unitKey][$assignedServiceKey] ?? 0;
                    $assignmentOccurrences[$unitKey][$assignedServiceKey] = $occurrence + 1;
                    $assignmentKey = hash('sha256', implode('|', [
                        'vista1',
                        (string) $equipmentId,
                        (string) $unitIndex,
                        $assignedServiceKey,
                        (string) $occurrence,
                    ]));
                    $assignmentKeysByUnit[$unitKey][$assignmentKey] = true;
                }
            }
        }

        $detailRows = DB::table('detalleOperacion')
            ->where('operacion_idoperacion', $operationId)
            ->get([
                'iddetalleOperacion',
                'detalleCotizacion_iddetalleCotizacion as serviceId',
                'assignment',
                'vehiculo_placa',
                'imagen',
            ]);
        $detailIdsByUnit = [];
        $unmatchedDetailsByServiceAndPlate = [];
        foreach ($detailRows as $detailRow) {
            $assignmentKey = trim((string) ($detailRow->assignment ?? ''));
            $matchedAssignment = false;
            foreach ($assignmentKeysByUnit as $unitKey => $assignmentKeys) {
                if ($assignmentKey !== '' && isset($assignmentKeys[$assignmentKey])) {
                    $detailIdsByUnit[$unitKey][] = (int) $detailRow->iddetalleOperacion;
                    $matchedAssignment = true;
                    break;
                }
            }
            if (!$matchedAssignment) {
                $serviceId = trim((string) ($detailRow->serviceId ?? ''));
                $plate = mb_strtoupper(trim((string) ($detailRow->vehiculo_placa ?? '')));
                if ($serviceId !== '' && $plate !== '') {
                    $unmatchedDetailsByServiceAndPlate[$serviceId.'|'.$plate][] = $detailRow;
                }
            }
        }

        foreach ($unmatchedDetailsByServiceAndPlate as $servicePlateKey => $unmatchedDetails) {
            $candidateUnitKeys = array_values(array_unique(
                $unitKeysByServiceAndPlate[$servicePlateKey] ?? []
            ));
            if (count($candidateUnitKeys) === 1) {
                foreach ($unmatchedDetails as $detailRow) {
                    $detailIdsByUnit[$candidateUnitKeys[0]][] = (int) $detailRow->iddetalleOperacion;
                }
                continue;
            }

            $orderedCandidateUnitKeys = $unitKeysByServiceAndPlate[$servicePlateKey] ?? [];
            $orderedDetails = collect($unmatchedDetails)->sortBy('iddetalleOperacion')->values();
            if ($orderedCandidateUnitKeys !== [] && count($orderedCandidateUnitKeys) === $orderedDetails->count()) {
                foreach ($orderedDetails as $index => $detailRow) {
                    $detailIdsByUnit[$orderedCandidateUnitKeys[$index]][] =
                        (int) $detailRow->iddetalleOperacion;
                }
            }
        }

        $uploadedImagesByUnit = [];
        foreach ($submittedImages as $unitKey => $file) {
            if ($file === null) {
                continue;
            }
            $unitKey = trim((string) $unitKey);
            if (!isset($requiredLookup[$unitKey])) {
                throw ValidationException::withMessages([
                    'vehicle_images' => 'Solo puedes adjuntar imágenes a equipamientos finalizados que se van a guardar.',
                ]);
            }
            if (!$file instanceof UploadedFile) {
                throw ValidationException::withMessages([
                    'vehicle_images' => 'La selección de imágenes de equipamientos no es válida.',
                ]);
            }
            if (isset($uploadedImagesByUnit[$unitKey])) {
                throw ValidationException::withMessages([
                    'vehicle_images' => 'Solo se permite una imagen por equipamiento.',
                ]);
            }
            $imageValidator = Validator::make(
                ['image' => $file],
                ['image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120']],
                [
                    'image.image' => 'El archivo del equipamiento debe ser una imagen válida.',
                    'image.mimes' => 'Las imágenes permitidas son JPG, JPEG, PNG o WEBP.',
                    'image.max' => 'Cada imagen de equipamiento debe pesar como máximo 5 MB.',
                ]
            );
            if ($imageValidator->fails()) {
                throw ValidationException::withMessages([
                    'vehicle_images' => $imageValidator->errors()->all(),
                ]);
            }
            $uploadedImagesByUnit[$unitKey] = $file;
        }

        foreach (array_keys($requiredLookup) as $unitKey) {
            $detailIds = $detailIdsByUnit[$unitKey] ?? [];
            if ($detailIds === []) {
                throw ValidationException::withMessages([
                    'vehicle_images' => 'No se encontró el detalle de operación del equipamiento '.$unitKey.'.',
                ]);
            }
            $existingPaths = DB::table('detalleOperacion')
                ->whereIn('iddetalleOperacion', $detailIds)
                ->whereNotNull('imagen')
                ->where('imagen', '<>', '')
                ->pluck('imagen')
                ->filter()
                ->unique()
                ->values();
            if ($existingPaths->count() > 1) {
                throw ValidationException::withMessages([
                    'vehicle_images' => 'Los registros del equipamiento '.$unitKey.' tienen imágenes distintas; revisa esos datos antes de continuar.',
                ]);
            }
            if ($existingPaths->isNotEmpty()) {
                if (isset($uploadedImagesByUnit[$unitKey])) {
                    throw ValidationException::withMessages([
                        'vehicle_images' => 'El equipamiento '.$unitKey.' ya tiene una imagen guardada y no se puede reemplazar.',
                    ]);
                }
                DB::table('detalleOperacion')
                    ->whereIn('iddetalleOperacion', $detailIds)
                    ->where(function ($query): void {
                        $query->whereNull('imagen')->orWhere('imagen', '');
                    })
                    ->update(['imagen' => $existingPaths->first()]);
                continue;
            }
            if (!isset($uploadedImagesByUnit[$unitKey])) {
                throw ValidationException::withMessages([
                    'vehicle_images' => 'Debes cargar una imagen para el equipamiento '.$unitKey.' antes de continuar.',
                ]);
            }
        }

        foreach ($uploadedImagesByUnit as $unitKey => $file) {
            $filename = 'equipamiento_'.Str::lower(Str::random(24)).'.'.$file->extension();
            $path = $file->storePubliclyAs('gestion', $filename, 'public');
            if (!is_string($path) || $path === '') {
                throw ValidationException::withMessages([
                    'vehicle_images' => 'No se pudo guardar la imagen del equipamiento '.$unitKey.'.',
                ]);
            }
            $storedImagePaths[] = $path;
            $updatedRows = DB::table('detalleOperacion')
                ->whereIn('iddetalleOperacion', $detailIdsByUnit[$unitKey] ?? [])
                ->where(function ($query): void {
                    $query->whereNull('imagen')->orWhere('imagen', '');
                })
                ->update(['imagen' => $path]);
            if ($updatedRows === 0) {
                Storage::disk('public')->delete($path);
                array_pop($storedImagePaths);
                throw ValidationException::withMessages([
                    'vehicle_images' => 'No se pudo vincular la imagen con el equipamiento '.$unitKey.'.',
                ]);
            }
        }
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
        if (!$context['isAdmin'] && !($context['canSeeFlow'] ?? false) && !$includeCompletedStages) {
            $baseQuery->whereNotIn(DB::raw('LOWER(t.estado)'), $this->closedTicketEstadoAliases());
        }

        return $baseQuery;
    }

    private function applyTicketIndexVisibilityFilter($query, array $context): void
    {
        if ($context['isAdmin'] || ($context['canSeeFlow'] ?? false)) {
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

            if (!$context['isAdmin'] && !($context['canSeeFlow'] ?? false)) {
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
        $hasExplicitEstado = $estado !== '' && mb_strtolower($estado) !== 'todos';
        $normalizedEstado = $hasExplicitEstado
            ? $this->normalizeEstadoValue($estado)
            : null;
        if ($hasExplicitEstado) {
            $baseQuery->whereIn(DB::raw('LOWER(t.estado)'), $this->estadoAliases($normalizedEstado));
        }

        $isExplicitClosedEstado = in_array($normalizedEstado, ['Resuelto', 'Anulado'], true);
        $defaultProInterno = '1';
        if ($request->input('pro_interno', $defaultProInterno) !== '0' && !$isExplicitClosedEstado) {
            if (!$hasExplicitEstado) {
                $baseQuery->whereNotIn(DB::raw('LOWER(t.estado)'), $this->closedTicketEstadoAliases());
            }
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

                if (!$context['isAdmin'] && !($context['canSeeFlow'] ?? false)) {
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

            if (!$context['isAdmin'] && !($context['canSeeFlow'] ?? false)) {
                $historyQuery->whereIn('completed_rule.vista_idvista', $context['allowedVistaIds']);
            }

            if (!$context['isAdmin'] && !($context['canSeeFlow'] ?? false)) {
                $historyQuery->where('completed_history.usuario_usuario', $context['currentUser']);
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

        if (!$context['isAdmin'] && !($context['canSeeFlow'] ?? false)) {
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

        // Notificar inmediatamente a los usuarios responsables de la primera vista.
        $notifiedUsers = [];
        $flujo = $this->resolveFlujoForTicket((int) $validated['tipoOperacion_idtipoOperacion']);
        if ($flujo) {
            $reglas = $this->getFlujoReglas((int) $flujo->idflujo);
            $firstRule = $reglas->first();
            if ($firstRule) {
                $notifiedUsers = $this->notifyTicketViewUsers(
                    $ticketId,
                    (int) $firstRule->vista_idvista,
                    (string) ($firstRule->vista_nombre ?? 'Vista ' . $firstRule->vista_idvista)
                );
            }
        }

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

        // Si el ticket tiene un usuario receptor asignado, enviar una notificación
        // dirigida específicamente a ese usuario para avisarle que debe atenderlo.
        $receptor = trim((string) ($validated['usuarioReceptor'] ?? ''));
        if ($receptor !== '' && !in_array($receptor, $notifiedUsers, true)) {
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
            'canSeeFlow' => $ctx['canSeeFlow'],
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
        if (!$ctx['isAdmin'] && !$ctx['canAttendTickets'] && !$ctx['canSeeFlow']) {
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
        $vista3RealizadaOParcial = ($ctx['canSeeFlow'] && !$ctx['isAdmin']) || ($vista3Rule !== null && (
            TicketFlowProgress::isComplete($vista3Rule, $progress)
            || ($progress[(int) $vista3Rule->idflujoregla] ?? null) === 'parcial'
            || ($pendingEquipmentUnits > 0 && (int) $vista3Rule->vista_idvista === (int) $fallbackPendingVistaId)
        ));
        $allowedRules = $reglas->filter(function ($rule) use ($ctx) {
            return $ctx['isAdmin']
                || $ctx['canSeeFlow']
                || in_array((int) $rule->vista_idvista, $ctx['allowedVistaIds'], true);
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
                'disponible' => $ctx['canSeeFlow'] || $isComplete || (!$isTerminalTicket && $reason === null),
                'motivo' => $reason,
                'url' => route('modules.tickets.show.vista', ['ticketId' => $ticketId, 'vistaId' => $vistaId] + $returnQuery),
            ];
        });

        return response()->json([
            'ticketId' => $ticketId,
            'vista3RealizadaOParcial' => $vista3RealizadaOParcial,
            'isAccessoryInstallation' => (int) $ticket->tipoOperacion_idtipoOperacion
                === TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID,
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
            ->map(fn ($history) => (string) $history->resultado === 'pendiente'
                && str_starts_with(trim((string) ($history->detalle ?? '')), 'Avance parcial:')
                ? 'parcial'
                : (string) $history->resultado)
            ->all();
        $rowCompletion = $this->rowCompletionSnapshots($ticket, $ticketId, $reglas);
        $legacyMissingRows = $this->pendingPartialEquipmentMissingCount($ticket);
        $fallbackPendingVistaId = $reglas
            ->filter(fn ($rule): bool => in_array((int) $rule->vista_idvista, [1, 2, 3, 4, 5, 6], true))
            ->max('vista_idvista');
        $progress = $this->applyRowCompletionProgress($progress, $reglas, $rowCompletion, $legacyMissingRows);
        $tempData = $this->decodeTicketTempData($ticket);
        $progress = $this->applyAccessoryInstallationPartialProgress($progress, $reglas, $tempData, $ticket);
        $hasPersistedUnits = !empty($tempData['persisted_units']);
        $vistas = $reglas->map(function ($rule) use (
            $progress,
            $latestHistories,
            $legacyMissingRows,
            $fallbackPendingVistaId,
            $rowCompletion,
            $tempData,
            $ctx,
            $ticketId,
            $returnQuery,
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
            if ($history
                && (string) ($history->resultado ?? '') === 'pendiente'
                && str_starts_with(trim((string) ($history->detalle ?? '')), 'Avance parcial:')) {
                $hasPartialProgress = true;
                $isComplete = false;
            }
            if (!$isComplete && ($progress[(int) $rule->idflujoregla] ?? null) === 'parcial') {
                $hasPartialProgress = true;
            }
            if ($vistaId === (int) $fallbackPendingVistaId
                && $legacyMissingRows > 0) {
                $isComplete = false;
                $hasPartialProgress = true;
                $missingRows = $legacyMissingRows;
            }
            if ($rowState
                && $rowState['total'] > 0
                && ($rowState['saved']
                    || ($rowState['completed'] > 0 && $rowState['missing'] > 0)
                    || ($rowState['persistedCompleted'] > 0 && $rowState['missing'] > 0))) {
                $missingRows = $rowState['missing'];
                $hasPartialProgress = $missingRows > 0
                    && (TicketFlowProgress::hasCompletedRows($rowState)
                        || ($vistaId === 5 && (int) ($rowState['pending'] ?? 0) > 0));
                if ($missingRows > 0) {
                    $isComplete = false;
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
            $hasLaterProgress = $laterRules->contains(function ($laterRule) use ($progress): bool {
                $laterProgress = $progress[(int) $laterRule->idflujoregla] ?? null;
                return in_array($laterProgress, [
                    self::HISTORIAL_RESULT_ATENDIENDO,
                    self::HISTORIAL_RESULT_COMPLETADO,
                    self::HISTORIAL_RESULT_FINALIZADO,
                    'parcial',
                ], true);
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
            if (!$this->hasLaterTicketProgress($laterRules, $progress)) {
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
            $deletedFuelPaths = [];
            if (in_array(5, $laterRules->pluck('vista_idvista')->map(fn ($id): int => (int) $id)->all(), true)) {
                $fuelCsvService = app(TicketFuelCsvService::class);
                $fuelCleanup = $fuelCsvService->cleanupRegressionUploads(
                    $tempData,
                    array_keys($persistedUnitKeys)
                );
                $tempData = $fuelCleanup['tempData'];
                $deletedFuelPaths = $fuelCleanup['paths'];
                $fuelCsvService->clearEvidencePaths($deletedFuelPaths);
            }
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

            return [
                'url' => route('modules.tickets', $this->ticketWorkflowReturnQuery($request)),
                'laterVistaIds' => $laterRules->pluck('vista_idvista')->map(fn ($id): int => (int) $id)->all(),
                'deletedFuelPaths' => $deletedFuelPaths,
            ];
        });

        app(TicketFuelCsvService::class)->deleteStoredFiles($regression['deletedFuelPaths']);

        foreach ($regression['laterVistaIds'] as $laterVistaId) {
            $this->releaseTicketViewLock($ticketId, $laterVistaId, $ctx['currentUser']);
        }
        $this->publishResourceEvent('ticket', (string) $ticketId, 'updated', [
            'action' => 'regress',
            'vistaId' => $vistaId,
        ]);

        $request->session()->flash('success', 'Se regresó correctamente.');

        return response()->json([
            'message' => 'Se limpiaron las etapas posteriores.',
            'url' => $regression['url'],
        ]);
    }

    private function hasLaterTicketProgress(Collection $laterRules, array $progress): bool
    {
        return $laterRules->contains(function ($rule) use ($progress): bool {
            $laterProgress = $progress[(int) $rule->idflujoregla] ?? null;
            return in_array($laterProgress, [
                self::HISTORIAL_RESULT_ATENDIENDO,
                self::HISTORIAL_RESULT_COMPLETADO,
                self::HISTORIAL_RESULT_FINALIZADO,
                'parcial',
            ], true);
        });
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

        foreach (['row_completion', 'row_completion_saved', 'row_completion_users', 'row_completion_pending'] as $field) {
            foreach ($laterVistaIds as $laterVistaId) {
                unset($tempData[$field][$laterVistaId], $tempData[$field][(string) $laterVistaId]);
            }
            if (($tempData[$field] ?? []) === []) {
                unset($tempData[$field]);
            }
        }

        $fieldsByVista = [
            2 => ['comentario_vista2', 'comentario', 'numeros', 'imeis', 'component_imeis', 'personalReceptor', 'fechaHoraRecepcion'],
            3 => ['comentario_vista3', 'comentario_devolucion_vista3'],
            4 => ['comentario_vista4', 'comentario_devolucion', 'comentario_devolucion_vista4', 'returned_equipment_units'],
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
        return $this->ticketsService->pendingPartialEquipmentMissingCount($ticket);
    }

    public function downloadFuelCsv(Request $request, int $ticketId, string $componentKey)
    {
        $authData = $request->session()->get('erp_auth', []);
        $ctx = $this->ticketsService->resolveAuthContext($authData);
        if (!$ctx['isAdmin'] && !$ctx['canSeeFlow']
            && (!$ctx['canAttendTickets']
                || (!in_array(5, $ctx['allowedVistaIds'], true)
                    && !in_array(7, $ctx['allowedVistaIds'], true)))) {
            abort(403, 'No tienes permiso para descargar esta tabla de combustible.');
        }

        $ticket = DB::table('ticket')->where('idticket', $ticketId)->first();
        if (!$ticket) {
            abort(404, 'Ticket no encontrado.');
        }

        $fuelCsvService = app(TicketFuelCsvService::class);
        $isNia = (int) ($ticket->tipoOperacion_idtipoOperacion ?? 0)
            === TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID;
        $viewData = $this->ticketsService->buildShowExtraData(
            $ticket,
            $isNia ? 11 : 5,
            $ticketId
        );
        $requirements = $isNia
            ? $fuelCsvService->niaRequirements($viewData)
            : $fuelCsvService->requirements($viewData);
        $requirement = collect($requirements)->firstWhere('key', $componentKey);
        if (!$requirement) {
            abort(404, 'No se encontró el sensor de combustible solicitado.');
        }

        $files = $fuelCsvService->availableFiles(
            $ticketId,
            $requirements,
            (array) ($viewData['tempData'] ?? [])
        );
        $file = $files[$componentKey] ?? null;
        if (!$file || !Storage::disk('local')->exists($file['path'])) {
            abort(404, 'No se encontró el archivo CSV.');
        }

        $extension = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        $contentType = $extension === 'xlsx'
            ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
            : 'text/csv; charset=UTF-8';
        return Storage::disk('local')->download(
            $file['path'],
            $file['name'],
            ['Content-Type' => $contentType]
        );
    }

    public function downloadCredentialReport(Request $request, int $ticketId, string $detailId)
    {
        $authData = $request->session()->get('erp_auth', []);
        $ctx = $this->ticketsService->resolveAuthContext($authData);
        if (!$ctx['isAdmin'] && !$ctx['canSeeFlow']
            && (!$ctx['canAttendTickets']
                || (!in_array(5, $ctx['allowedVistaIds'], true)
                    && !in_array(7, $ctx['allowedVistaIds'], true)))) {
            abort(403, 'No tienes permiso para descargar este informe.');
        }

        $ticket = DB::table('ticket')->where('idticket', $ticketId)->first();
        if (!$ticket) {
            abort(404, 'Ticket no encontrado.');
        }

        $isNia = (int) ($ticket->tipoOperacion_idtipoOperacion ?? 0)
            === TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID;
        $viewData = $this->ticketsService->buildShowExtraData(
            $ticket,
            $isNia ? 11 : 7,
            $ticketId
        );
        $credentialService = collect($viewData['credentialServices'] ?? [])
            ->first(fn ($service) => (string) ($service['detailId'] ?? '') === $detailId);
        if (!$credentialService) {
            abort(404, 'No se encontraron las credenciales solicitadas.');
        }

        $credential = (array) data_get(
            $viewData,
            'tempData.credenciales.' . $detailId,
            []
        );
        $usuario = trim((string) ($credential['usuario'] ?? ''));
        $clave = trim((string) ($credential['clave'] ?? ''));
        if ($usuario === '' || $clave === '') {
            abort(422, 'Debes registrar el usuario y la clave antes de descargar el informe.');
        }

        $template = $this->resolveCredentialReportTemplate(
            (string) ($credentialService['label'] ?? ''),
            (string) ($credentialService['platform'] ?? '')
        );
        if ($template === null) {
            abort(422, 'No hay una plantilla de informe configurada para esta plataforma o plan.');
        }

        $apiUrl = env('SEGURTRACK_API_INFORME', 'https://tools.segurtrack.com/autoInfo/generadorInformes.php');
        $token = env('SEGURTRACK_TOKEN_INFORME');
        if ($apiUrl === '' || $token === '') {
            abort(500, 'La configuración del API de informes no está disponible.');
        }

        $response = Http::timeout(60)->get($apiUrl, [
            'clave' => $token,
            'formato' => 'pdf',
            'informe' => $template,
            'xusuario' => $usuario,
            'xcontrasena' => $clave,
        ]);
        if (!$response->successful()) {
            abort(502, 'El servicio de informes no pudo generar el PDF.');
        }

        $body = $response->body();
        if ($body === '') {
            abort(502, 'El servicio de informes devolvió un archivo vacío.');
        }

        $filename = pathinfo($template, PATHINFO_FILENAME) . '.pdf';
        $contentType = (string) $response->header('Content-Type');
        if (!str_contains(strtolower($contentType), 'pdf') && str_starts_with($body, '%PDF')) {
            $contentType = 'application/pdf';
        } elseif (!str_contains(strtolower($contentType), 'pdf')) {
            $contentType = 'application/pdf';
        }

        return response()->streamDownload(
            function () use ($body) {
                echo $body;
            },
            $filename,
            ['Content-Type' => $contentType]
        );
    }

    private function resolveCredentialReportTemplate(string $plan, string $platform): ?string
    {
        $text = mb_strtoupper($plan . ' ' . $platform, 'UTF-8');
        $text = strtr($text, [
            'Á' => 'A',
            'É' => 'E',
            'Í' => 'I',
            'Ó' => 'O',
            'Ú' => 'U',
            'Ñ' => 'N',
        ]);

        if (str_contains($text, 'SERVICIO DE RASTREO GPS CORPORATIVO')
            || str_contains($text, 'RASTREO SEGURTRACK')) {
            return 'CREDENCIALES.SERVICIO.DE.RASTREO.GPS.CORPORATIVO.docx';
        }
        if (str_contains($text, 'SERVICIO DE RASTREO GPS PLUS')
            || preg_match('/(^|[^A-Z])WOX([^A-Z]|$)/', $text)) {
            return 'CREDENCIALES.SERVICIO.DE.RASTREO.GPS.PLUS.docx';
        }
        if (str_contains($text, 'SERVICIO DE TRANSMISION DE VIDEO')
            || str_contains($text, 'VIDEO SEGURTRACK')) {
            return 'CREDENCIALES.SERVICIO.DE.TRANSMISION.DE.VIDEO.docx';
        }

        return null;
    }

    public function showVista(Request $request, int $ticketId, int $vistaId): View|RedirectResponse
    {
        $returnQuery = $this->ticketWorkflowReturnQuery($request);
        $authData = $request->session()->get('erp_auth', []);
        $ctx = $this->ticketsService->resolveAuthContext($authData);
        $canAttendView = $ctx['isAdmin']
            || ($ctx['canAttendTickets'] && in_array($vistaId, $ctx['allowedVistaIds'], true));
        if (!$canAttendView && !$ctx['canSeeFlow']) {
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
        $canEditView = $canAttendView && (!$ctx['canSeeFlow'] || !$isTerminalTicket);

        $flujo = $this->resolveFlujoForTicket((int) $ticket->tipoOperacion_idtipoOperacion);
        $reglas = $flujo ? $this->getFlujoReglas((int) $flujo->idflujo) : collect();
        $currentRule = $reglas->firstWhere('vista_idvista', $vistaId);
        if (!$currentRule) {
            return redirect()->route('modules.tickets.show', ['ticketId' => $ticketId] + $returnQuery)
                ->with('error', 'La vista no pertenece al flujo de esta gestión.');
        }

        if ($canEditView && !$this->getLatestHistorial($ticketId)) {
            $this->createInitialHistorial($ticketId, (int) $ticket->tipoOperacion_idtipoOperacion, $ctx['currentUser']);
        }
        $progress = $this->getRuleProgress($ticketId, $reglas, $ticket);
        $isComplete = TicketFlowProgress::isComplete($currentRule, $progress);
        $stepIndex = $reglas->search(
            fn ($rule) => (int) $rule->idflujoregla === (int) $currentRule->idflujoregla
        );
        $canEditCompletedView = $canEditView
            && $isComplete
            && !$isTerminalTicket
            && TicketFlowProgress::canEditCompletedRule($currentRule, $reglas, $progress);
        $editingCompletedView = false;
        $readerMode = !$canEditView || $isComplete;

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
        } elseif (!$readerMode && !$isComplete && ($isTerminalTicket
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
        $extraData['vista6ExcludedAssignments'] = TicketVista6Exclusions::assignments(
            (array) ($extraData['tempData'] ?? [])
        );
        $fuelCsvService = app(TicketFuelCsvService::class);
        $isNia = (int) ($ticket->tipoOperacion_idtipoOperacion ?? 0)
            === TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID;
        $fuelRequirements = in_array($vistaId, [5, 6, 7], true)
            ? $fuelCsvService->requirements($extraData)
            : ($isNia && in_array($vistaId, [11, 12, 13], true)
                ? $fuelCsvService->niaRequirements($extraData)
                : []);
        $fuelCsvFiles = $fuelRequirements === []
            ? []
            : $fuelCsvService->availableFiles(
                $ticketId,
                $fuelRequirements,
                (array) ($extraData['tempData'] ?? [])
            );
        if ($canEditView && in_array($vistaId, [6, 12], true) && $fuelRequirements !== []) {
            $fuelCsvService->syncPendingEvidence(
                $ticketId,
                $fuelRequirements,
                (array) ($extraData['tempData'] ?? [])
            );
            $fuelCsvFiles = $fuelCsvService->availableFiles(
                $ticketId,
                $fuelRequirements,
                (array) ($extraData['tempData'] ?? [])
            );
        }
        if (in_array($vistaId, [5, 6, 7, 11, 12, 13], true)) {
            $fuelCsvByEquipmentUnit = [];
            foreach ($fuelRequirements as $requirement) {
                $file = $fuelCsvFiles[$requirement['key']] ?? null;
                $fuelMapKey = in_array($vistaId, [11, 12, 13], true)
                    ? mb_strtoupper(trim((string) $requirement['plate']))
                    : $requirement['equipmentUnitKey'];
                $fuelCsvByEquipmentUnit[$fuelMapKey][] = [
                    'key' => $requirement['key'],
                    'label' => $requirement['label'],
                    'fileName' => $file['name'] ?? null,
                    'downloadUrl' => $file
                        ? route('modules.tickets.fuel-csv.download', [
                            'ticketId' => $ticketId,
                            'componentKey' => $requirement['key'],
                        ])
                        : null,
                ];
            }
            $extraData['fuelCsvByEquipmentUnit'] = $fuelCsvByEquipmentUnit;
            $extraData['fuelCsvByPlate'] = $fuelCsvByEquipmentUnit;
            $extraData['fuelCsvPendingPlates'] = $fuelCsvService->platesMissingCsv(
                $fuelRequirements,
                $fuelCsvFiles
            );
        }
        if (in_array($vistaId, [6, 12], true) && $fuelRequirements !== []) {
            $pendingFuelPlateLookup = array_fill_keys(
                array_keys((array) ($extraData['fuelCsvPendingPlates'] ?? [])),
                true
            );
            $extraData['programmedAssignments'] = collect($extraData['programmedAssignments'] ?? [])
                ->map(function (array $assignment) use ($pendingFuelPlateLookup): array {
                    $plateKey = mb_strtoupper(trim((string) ($assignment['plate'] ?? '')));
                    $assignment['fuel_csv_pending'] = isset($pendingFuelPlateLookup[$plateKey]);
                    if ($assignment['fuel_csv_pending']) {
                        $assignment['status'] = 'En proceso';
                    }

                    return $assignment;
                })
                ->all();
        }
        if ($vistaId === 12 && $fuelRequirements !== []) {
            $pendingFuelPlateLookup = array_fill_keys(
                array_keys((array) ($extraData['fuelCsvPendingPlates'] ?? [])),
                true
            );
            $extraData['accessoryInstallationScheduledRows'] = collect(
                $extraData['accessoryInstallationScheduledRows'] ?? []
            )
                ->map(function (array $assignment) use ($pendingFuelPlateLookup): array {
                    $plateKey = mb_strtoupper(trim((string) ($assignment['plate'] ?? '')));
                    $assignment['fuel_csv_pending'] = isset($pendingFuelPlateLookup[$plateKey]);
                    return $assignment;
                })
                ->all();
        }
        if ($vistaId === 12 && $isNia) {
            $view11SelectedPlateLookup = array_fill_keys(array_map(
                static fn ($plate): string => mb_strtoupper(trim((string) $plate)),
                (array) data_get(
                    $extraData,
                    'tempData.operation_' . TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID
                        . '.view_11.selected_vehicle_plates',
                    []
                )
            ), true);
            $markView11Pending = static function (array $assignment) use ($view11SelectedPlateLookup): array {
                $plateKey = mb_strtoupper(trim((string) ($assignment['plate'] ?? '')));
                $assignment['view_11_pending'] = !isset($view11SelectedPlateLookup[$plateKey]);
                if ($assignment['view_11_pending']) {
                    $assignment['status'] = 'En proceso';
                    $assignment['status_value'] = '1';
                }

                return $assignment;
            };
            $extraData['programmedAssignments'] = collect($extraData['programmedAssignments'] ?? [])
                ->map($markView11Pending)
                ->all();
            $extraData['accessoryInstallationScheduledRows'] = collect(
                $extraData['accessoryInstallationScheduledRows'] ?? []
            )
                ->map($markView11Pending)
                ->all();
        }
        $extraData['persistedProgrammedAssignmentKeys'] = $this->persistedProgrammedAssignmentKeys(
            (array) ($extraData['tempData'] ?? [])
        );
        $rowCompletion = $this->rowCompletionSnapshots($ticket, $ticketId, $reglas, true);
        $currentRowCompletion = $rowCompletion[$vistaId] ?? null;
        $extraData['rowCompletionSaved'] = (bool) ($currentRowCompletion['saved']
            ?? data_get($extraData, 'tempData.row_completion_saved.' . $vistaId, false));
        $extraData['showRowConfirmationStatus'] = $isComplete
            || ($progress[(int) $currentRule->idflujoregla] ?? null) === 'parcial';
        $extraData['rowCompletionSelected'] = $currentRowCompletion['selected']
            ?? (array) data_get($extraData, 'tempData.row_completion.' . $vistaId, []);
        $extraData['rowCompletionTotal'] = $currentRowCompletion['total'] ?? 0;
        $extraData['canSaveRowProgress'] = $canEditView && ($currentRowCompletion['total'] ?? 0) > 0;
        if ($currentRowCompletion !== null && in_array($vistaId, [1, 2, 3, 4, 5], true)) {
            $extraData['activeEquipmentUnitKeys'] = $currentRowCompletion['keys'];
        } elseif ($vistaId === 6) {
            $extraData['activeProgrammedAssignmentKeys'] = $this->activeProgrammedAssignmentKeys(
                $currentRowCompletion,
                (array) ($extraData['persistedProgrammedAssignmentKeys'] ?? [])
            );
        } elseif ($vistaId === 12 && $isNia) {
            $extraData['activeProgrammedAssignmentKeys'] = collect($extraData['programmedAssignments'] ?? [])
                ->pluck('completion_key')
                ->filter()
                ->values()
                ->all();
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
        $blockedUnitKeys = in_array($vistaId, [3, 4, 5], true) && $currentRowCompletion !== null
            ? $this->blockedEquipmentUnitKeysForVista(
                $vistaId,
                $reglas,
                $rowCompletion,
                (array) ($extraData['tempData'] ?? [])
            )
            : [];
        $extraData['blockedEquipmentUnitKeys'] = $blockedUnitKeys;
        $hasSavedPartialRowProgress = $currentRowCompletion
            && $currentRowCompletion['saved']
            && $currentRowCompletion['completed'] > 0
            && $currentRowCompletion['missing'] > 0;
        $isPartialRowsProgress = in_array($vistaId, [1, 2, 3, 4, 5], true)
            && !$isComplete
            && $hasSavedPartialRowProgress;
        $isNiaPartialRowsProgress = $isNia
            && in_array($vistaId, [9, 11], true)
            && !$isComplete
            && ($progress[(int) $currentRule->idflujoregla] ?? '') === 'parcial'
            && (int) ($extraData['accessoryInstallationPendingCount'] ?? 0) > 0;
        $extraData['previousViewComments'] = $this->ticketsService->previousViewComments(
            (array) ($extraData['tempData'] ?? []),
            $reglas->take($stepIndex === false ? 0 : $stepIndex)
        );
        $persistedUnitKeys = array_fill_keys((array) ($extraData['persistedUnits'] ?? []), true);
        $hasBlockedOnlyPartialRows = in_array($vistaId, [3, 4, 5], true)
            && $isPartialRowsProgress
            && array_diff(
                array_diff($currentRowCompletion['keys'] ?? [], $currentRowCompletion['selected'] ?? []),
                array_keys($blockedUnitKeys)
            ) === [];
        $niaPendingRows = $vistaId === 9
            ? (array) ($extraData['accessoryInstallationDispatchRows'] ?? [])
            : (array) ($extraData['accessoryInstallationReviewRows'] ?? []);
        $niaSelectedPlateLookup = array_fill_keys(array_map(
            static fn ($plate): string => mb_strtoupper(trim((string) $plate)),
            (array) data_get(
                $extraData,
                'tempData.operation_' . TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID
                    . '.view_' . $vistaId . '.selected_vehicle_plates',
                []
            )
        ), true);
        $hasUnselectedNiaRows = collect($niaPendingRows)->contains(fn ($row): bool =>
            is_array($row)
            && trim((string) ($row['vehicle_plate'] ?? '')) !== ''
            && !isset($niaSelectedPlateLookup[
                mb_strtoupper(trim((string) $row['vehicle_plate']))
            ])
        );
        $canAddPartial = $canEditView
            && !$isTerminalTicket
            && (
                (in_array($vistaId, [1, 2, 3, 4, 5], true)
                    && ($isComplete || $isPartialRowsProgress)
                    && !$hasBlockedOnlyPartialRows
                    && ($isPartialRowsProgress
                        || $this->hasIncompleteUnpersistedEquipmentUnits($extraData, $persistedUnitKeys, $vistaId)))
                || ($isNiaPartialRowsProgress && $hasUnselectedNiaRows)
            );
        $partialMode = $canEditView && $request->boolean('partial') && $canAddPartial;
        if ($partialMode) {
            $readerMode = false;
        } elseif ($isPartialRowsProgress || $isNiaPartialRowsProgress) {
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
            foreach ((array) ($extraData['fuelCsvPendingPlates'] ?? []) as $plate) {
                unset($readyPlates[mb_strtoupper(trim((string) $plate))]);
            }
            $readyUnitKeys = $this->readyUnpersistedEquipmentUnitKeys(
                $extraData,
                $persistedUnitKeys,
                $readyPlates
            );
            $extraData['readyEquipmentUnitKeys'] = $readyUnitKeys;
        } elseif ($isFinalRule = $stepIndex !== false && $stepIndex === $reglas->count() - 1) {
            $canFinalizeTicket = $this->canFinalizeTicket($ticketId, $reglas, $progress, $extraData);
        }
        if (($vistaId === 1 || ($vistaId === 8
                && (int) $ticket->tipoOperacion_idtipoOperacion === TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID))
            && !empty($extraData['clienteId'])) {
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
            $draftContacts = collect(data_get($extraData, 'tempData.contactos_temporales', []))
                ->filter(fn ($contacto) => is_array($contacto) && !empty($contacto['tempId']))
                ->map(function (array $contacto): array {
                    $nombre = trim((string) ($contacto['nombreApellido'] ?? ''));
                    $tipo = trim((string) ($contacto['tipoDetalle'] ?? ''));
                    $numero = trim((string) ($contacto['numero'] ?? ''));
                    $label = $nombre;
                    if ($tipo !== '') {
                        $label .= ' (' . $tipo . ')';
                    }
                    if ($numero !== '') {
                        $label .= ' - ' . $numero;
                    }

                    return [
                        'id' => (string) $contacto['tempId'],
                        'label' => $label,
                        'nombreApellido' => $nombre,
                        'tipoDetalle' => $tipo,
                        'numero' => $numero,
                        'isTemporary' => true,
                    ];
                })
                ->values();
            $extraData['contactosCliente'] = collect($extraData['contactosCliente'])
                ->concat($draftContacts)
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
        if (!$ticketContacto) {
            $generalContactId = (string) data_get(
                $extraData,
                'tempData.contacto_general_id',
                ''
            );
            $draftContact = collect(data_get($extraData, 'tempData.contactos_temporales', []))
                ->first(fn ($contacto) => is_array($contacto)
                    && (string) ($contacto['tempId'] ?? '') === $generalContactId);
            if ($draftContact) {
                $ticketContacto = (object) [
                    'nombreApellido' => (string) ($draftContact['nombreApellido'] ?? ''),
                    'tipoDetalle' => (string) ($draftContact['tipoDetalle'] ?? ''),
                    'numero' => (string) ($draftContact['numero'] ?? ''),
                    'correo' => (string) ($draftContact['correo'] ?? ''),
                ];
            }
        }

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
            'canAdvance' => $canEditView && ($vistaId === 6
                ? !empty($extraData['activeProgrammedAssignmentKeys'])
                : ($vistaId === 7
                    ? $canFinalizeTicket
                    : $this->ticketsService->canAdvanceView(
                        $vistaId,
                        $extraData,
                        in_array($vistaId, [8, 9], true)
                            ? []
                            : $request->session()->get('_old_input', [])
                    ))),
        ], $extraData));
    }

    public function refreshAssignmentOptions(Request $request, int $ticketId, int $vistaId): JsonResponse
    {
        if (!in_array($vistaId, [1, 2, 9], true)) {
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
        if (
            $vistaId === 9
            && (int) ($ticket->tipoOperacion_idtipoOperacion ?? 0)
                !== TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID
        ) {
            abort(404);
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
        if (($viewData['operationFlow'] ?? null) === 'accessory_installation') {
            foreach ($viewData['accessoryInstallationDispatchComponents'] ?? [] as $component) {
                $addImeis($component['almacenId'] ?? '', $component['availableImeis'] ?? []);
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

        $contactVistaId = (int) ($ticket->tipoOperacion_idtipoOperacion ?? 0)
            === TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID ? 8 : 1;
        $lock = ResourceLock::status('ticket.vista', $this->viewLockId($ticketId, $contactVistaId));
        if (!$lock || ($lock['usuario'] ?? '') !== $ctx['currentUser']) {
            return response()->json([
                'ok' => false,
                'message' => "Debes tener abierta la Vista {$contactVistaId} para crear un contacto.",
            ], 409);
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

        if (in_array($contactVistaId, [1, 8], true)) {
            $tempId = 'tmp_' . Str::uuid();
            $contactType = DB::table('tipocontacto')
                ->where('idtipoContacto', $validated['tipoContacto_idtipoContacto'])
                ->value('detalle');
            $draftType = trim((string) ($contactType ?? ''));
            $draftLabel = trim((string) $validated['nombreApellido']);
            if ($draftType !== '') {
                $draftLabel .= ' (' . $draftType . ')';
            }
            if (trim((string) $validated['numero']) !== '') {
                $draftLabel .= ' - ' . trim((string) $validated['numero']);
            }
            $draftContact = [
                'tempId' => $tempId,
                'tipoContacto_idtipoContacto' => (int) $validated['tipoContacto_idtipoContacto'],
                'nombreApellido' => $validated['nombreApellido'],
                'cargo' => $validated['cargo'] ?? null,
                'correo' => $validated['correo'],
                'correo2' => $validated['correo2'] ?? null,
                'numero' => $validated['numero'],
                'numero2' => $validated['numero2'] ?? null,
                'label' => $draftLabel,
                'tipoDetalle' => $draftType,
            ];

            DB::transaction(function () use ($ticketId, $draftContact): void {
                $lockedTicket = DB::table('ticket')
                    ->where('idticket', $ticketId)
                    ->lockForUpdate()
                    ->first(['estado', 'temp_data']);
                if (!$lockedTicket) {
                    abort(404, 'Ticket no encontrado.');
                }
                if (in_array(mb_strtolower(trim((string) $lockedTicket->estado)), ['resuelto', 'cancelado', 'anulado'], true)) {
                    abort(409, 'Esta gestión ya está finalizada.');
                }

                $tempData = json_decode((string) ($lockedTicket->temp_data ?? ''), true);
                $tempData = is_array($tempData) ? $tempData : [];
                $draftContacts = is_array($tempData['contactos_temporales'] ?? null)
                    ? $tempData['contactos_temporales']
                    : [];
                $draftContacts[] = $draftContact;
                $tempData['contactos_temporales'] = array_values($draftContacts);

                DB::table('ticket')
                    ->where('idticket', $ticketId)
                    ->update(['temp_data' => json_encode($tempData, JSON_UNESCAPED_UNICODE)]);
            });

            return response()->json([
                'ok' => true,
                'message' => 'Contacto guardado temporalmente en la gestión.',
                'data' => [
                    'id' => $tempId,
                    'label' => (string) $draftContact['label'],
                    'nombreApellido' => (string) $draftContact['nombreApellido'],
                    'tipoDetalle' => (string) $draftContact['tipoDetalle'],
                    'numero' => (string) $draftContact['numero'],
                    'isTemporary' => true,
                ],
            ], 201);
        }

        return response()->json([
            'ok' => false,
            'message' => 'No es posible crear contactos en esta vista.',
        ], 409);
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
        $isAccessoryInstallationTicket = (int) $ticket->tipoOperacion_idtipoOperacion
            === TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID;
        $niaAssignments = data_get(
            $storedTempData,
            'operation_' . TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID . '.view_8.assignments',
            []
        );
        $niaPartialSaveAllowed = $isAccessoryInstallationTicket
            && in_array($vistaId, [9, 11], true)
            && ($progress[(int) $currentRule->idflujoregla] ?? '') === 'parcial'
            && $this->ticketsService->accessoryInstallationHasPendingAssignments(
                is_array($niaAssignments) ? $niaAssignments : []
            );
        $isNiaPartialSave = $isPartialSave && $niaPartialSaveAllowed;
        $persistedUnitKeys = array_fill_keys(array_keys((array) ($storedTempData['persisted_units'] ?? [])), true);
        $rowSnapshots = $vistaId === 7
            ? []
            : $this->rowCompletionSnapshots($ticket, $ticketId, $reglas, true);
        $rowSnapshot = $rowSnapshots[$vistaId] ?? null;
        $blockedUnitKeys = in_array($vistaId, [3, 4, 5], true) && $rowSnapshot !== null
            ? $this->blockedEquipmentUnitKeysForVista(
                $vistaId,
                $reglas,
                $rowSnapshots,
                $storedTempData
            )
            : [];
        $fuelCsvService = app(TicketFuelCsvService::class);
        $fuelRequirements = [];
        $fuelCsvFiles = [];
        $fuelCsvPendingPlates = [];
        $fuelAssignmentStatusLookup = [];
        $fuelAssignmentPlateLookup = [];
        $fuelViewData = [];
        if ($vistaId === 6) {
            $fuelViewData = $this->ticketsService->buildShowExtraData($ticket, 6, $ticketId);
            $fuelRequirements = $fuelCsvService->requirements($fuelViewData);
            $fuelCsvFiles = $fuelCsvService->availableFiles($ticketId, $fuelRequirements, $storedTempData);
            $fuelCsvPendingPlates = $fuelCsvService->platesMissingCsv($fuelRequirements, $fuelCsvFiles);
            foreach ($fuelViewData['programmedAssignments'] ?? [] as $assignment) {
                $assignmentKey = (string) ($assignment['completion_key'] ?? '');
                $fuelAssignmentStatusLookup[$assignmentKey] = (string) ($assignment['status'] ?? '');
                $fuelAssignmentPlateLookup[$assignmentKey] = mb_strtoupper(
                    trim((string) ($assignment['plate'] ?? ''))
                );
            }
        }
        $pendingVista6Exclusions = [];
        $acceptVista6Exclusions = $vistaId === 6
            && in_array($action, ['complete', 'confirm', 'next', 'save', 'finish'], true);
        if ($acceptVista6Exclusions && $request->exists('vista6_exclusion_comments')) {
            $submittedComments = $request->input('vista6_exclusion_comments');
            $assignmentsByKey = collect($fuelViewData['programmedAssignments'] ?? [])
                ->keyBy(fn (array $assignment): string => (string) ($assignment['completion_key'] ?? ''));
            $activeKeys = array_fill_keys(array_map('strval', (array) ($rowSnapshot['keys'] ?? [])), true);
            $persistedKeys = array_fill_keys($this->persistedProgrammedAssignmentKeys($storedTempData), true);
            $persistedUnits = array_fill_keys(array_map(
                'strval',
                array_keys((array) ($storedTempData['persisted_units'] ?? []))
            ), true);
            if (!is_array($submittedComments)) {
                return redirect()->route('modules.tickets.show.vista', [
                    'ticketId' => $ticketId,
                    'vistaId' => 6,
                ] + $returnQuery)->with('error', 'Los comentarios para excluir filas no son válidos.');
            }

            foreach ($submittedComments as $key => $submittedComment) {
                $assignmentKey = (string) $key;
                $comment = is_string($submittedComment) ? trim($submittedComment) : '';
                $assignment = $assignmentsByKey->get($assignmentKey);
                $plate = is_array($assignment)
                    ? mb_strtoupper(trim((string) ($assignment['plate'] ?? '')))
                    : '';
                $assignmentUnitKey = is_array($assignment)
                    ? (string) ($assignment['unit_key'] ?? '')
                    : '';
                if ($assignmentKey === ''
                    || !isset($activeKeys[$assignmentKey])
                    || !is_array($assignment)
                    || $comment === ''
                    || mb_strlen($comment) > 1000) {
                    return redirect()->route('modules.tickets.show.vista', [
                        'ticketId' => $ticketId,
                        'vistaId' => 6,
                    ] + $returnQuery)->with('error', 'Revisa el comentario y la fila seleccionada para excluir.');
                }
                if (($assignmentUnitKey !== '' && isset($persistedUnits[$assignmentUnitKey]))
                    || isset($persistedKeys[$assignmentKey])
                    || ($assignmentUnitKey === '' && $plate !== '' && isset($persistedKeys[$plate]))) {
                    return redirect()->route('modules.tickets.show.vista', [
                        'ticketId' => $ticketId,
                        'vistaId' => 6,
                    ] + $returnQuery)->with('error', 'No se puede excluir una fila que ya fue guardada en Servicio al Cliente.');
                }

                $unitKeys = [];
                if ($assignmentUnitKey !== '') {
                    if (!isset($persistedUnits[$assignmentUnitKey])) {
                        $unitKeys[] = $assignmentUnitKey;
                    }
                } else {
                    foreach ((array) ($storedTempData['placas'] ?? []) as $equipmentId => $plates) {
                        if (!is_array($plates)) {
                            continue;
                        }
                        foreach ($plates as $unitIndex => $unitPlate) {
                            if (!is_scalar($unitPlate)
                                || mb_strtoupper(trim((string) $unitPlate)) !== $plate) {
                                continue;
                            }
                            $unitKey = (string) $equipmentId . ':' . (string) $unitIndex;
                            if (!isset($persistedUnits[$unitKey])) {
                                $unitKeys[] = $unitKey;
                            }
                        }
                    }
                }
                if ($plate === '' || $unitKeys === []) {
                    return redirect()->route('modules.tickets.show.vista', [
                        'ticketId' => $ticketId,
                        'vistaId' => 6,
                    ] + $returnQuery)->with('error', 'No se encontraron unidades pendientes asociadas a esta fila.');
                }

                $pendingVista6Exclusions[$assignmentKey] = [
                    'comment' => $comment,
                    'plate' => $plate,
                    'unit_keys' => array_values(array_unique($unitKeys)),
                    'excluded_by' => $currentUser,
                    'excluded_at' => now()->format('Y-m-d H:i:s'),
                ];
            }
        }
        $vista6StatusUpdates = [];
        $vista6FinalizedKeys = array_values((array) ($rowSnapshot['completedKeys'] ?? []));
        $storedVista6Exclusions = TicketVista6Exclusions::assignments($storedTempData);
        $currentAssignmentKeysByLegacyKey = [];
        foreach ($fuelViewData['programmedAssignments'] ?? [] as $assignment) {
            $currentKey = (string) ($assignment['completion_key'] ?? '');
            $plate = mb_strtoupper(trim((string) ($assignment['plate'] ?? '')));
            if ($currentKey === '' || $plate === '') {
                continue;
            }
            $currentAssignmentKeysByLegacyKey[$plate][] = $currentKey;
            foreach ((array) ($assignment['service_ids'] ?? []) as $serviceId) {
                $currentAssignmentKeysByLegacyKey[(string) $serviceId . '|' . $plate][] = $currentKey;
            }
        }
        $normalizedStoredVista6ExclusionKeys = [];
        foreach ($storedVista6Exclusions as $excludedKey => $excludedAssignment) {
            $excludedKey = (string) $excludedKey;
            if (in_array($excludedKey, (array) ($rowSnapshot['keys'] ?? []), true)) {
                $normalizedStoredVista6ExclusionKeys[] = $excludedKey;
                continue;
            }
            $legacyPlate = mb_strtoupper(trim((string) ($excludedAssignment['plate'] ?? $excludedKey)));
            $normalizedStoredVista6ExclusionKeys = array_merge(
                $normalizedStoredVista6ExclusionKeys,
                $currentAssignmentKeysByLegacyKey[$legacyPlate] ?? []
            );
        }
        $vista6ExcludedAssignmentKeys = array_values(array_unique(array_merge(
            $normalizedStoredVista6ExclusionKeys,
            array_keys($pendingVista6Exclusions)
        )));
        $vista6FinalizedKeys = array_values(array_unique(array_merge(
            $vista6FinalizedKeys,
            $vista6ExcludedAssignmentKeys
        )));
        $blockedFuelCsvAssignments = [];
        if ($vistaId === 6 && $request->exists('assignment_status')) {
            $submittedStatuses = $request->input('assignment_status');
            if (is_array($submittedStatuses)) {
                foreach ($vista6ExcludedAssignmentKeys as $excludedKey) {
                    unset($submittedStatuses[$excludedKey]);
                }
                $request->merge(['assignment_status' => $submittedStatuses]);
            }
            $activeAssignmentKeys = array_fill_keys(array_values(array_diff(
                (array) ($rowSnapshot['keys'] ?? []),
                $vista6ExcludedAssignmentKeys
            )), true);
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
                $normalizedPlate = $fuelAssignmentPlateLookup[$assignmentKey] ?? '';
                if ($shouldBeFinalized && isset($fuelCsvPendingPlates[$normalizedPlate])) {
                    $shouldBeFinalized = false;
                    $submittedStatuses[$assignmentKey] = '1';
                    $blockedFuelCsvAssignments[] = $assignmentKey;
                    if (($fuelAssignmentStatusLookup[$assignmentKey] ?? '') === 'Finalizado') {
                        $vista6StatusUpdates[$assignmentKey] = '1';
                    }
                }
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
            if ($blockedFuelCsvAssignments !== []) {
                $request->merge(['assignment_status' => $submittedStatuses]);
                $rowCompletion = $request->input('row_completion', []);
                $selectedAssignments = is_array($rowCompletion[6] ?? null)
                    ? $rowCompletion[6]
                    : [];
                $rowCompletion[6] = array_values(array_diff(
                    array_map('strval', $selectedAssignments),
                    $blockedFuelCsvAssignments
                ));
                $request->merge(['row_completion' => $rowCompletion]);
                $request->session()->flash(
                    'warning',
                    'Los servicios de las placas ' . implode(', ', array_values($fuelCsvPendingPlates))
                    . ' permanecen En proceso hasta cargar todos los CSV de combustible.'
                );
            }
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
        $hasBlockedOnlyPartialRows = in_array($vistaId, [3, 4, 5], true)
            && $hasSavedPartialRowProgress
            && array_diff(
                array_diff($rowSnapshot['keys'] ?? [], $rowSnapshot['selected'] ?? []),
                array_keys($blockedUnitKeys)
            ) === [];
        $partialAllowed = !$this->isTerminalTicket($ticket)
            && (
                (($isComplete || $hasSavedPartialRowProgress)
                    && in_array($vistaId, [1, 2, 3, 4, 5], true)
                    && !$hasBlockedOnlyPartialRows
                    && ($hasSavedPartialRowProgress
                        || $this->hasIncompleteUnpersistedEquipmentUnits(
                            $this->ticketsService->buildShowExtraData($ticket, $vistaId, $ticketId),
                            $persistedUnitKeys,
                            $vistaId
                        )
                        || $hasUnpersistedEquipmentUnits))
                || $niaPartialSaveAllowed
            );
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
            && in_array($vistaId, [3, 4], true)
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
        if ($isPartialSave && ($partialEditableFields !== [] || $isNiaPartialSave)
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

        if ($vistaId === 5 && $request->hasFile('combustible_csv')) {
            $fuelViewData = $this->ticketsService->buildShowExtraData($ticket, 5, $ticketId);
            $fuelRequirements = $fuelCsvService->requirements($fuelViewData);
            try {
                $fuelCsvService->saveUploads(
                    $ticketId,
                    $currentUser,
                    $fuelRequirements,
                    $request->file('combustible_csv', [])
                );
            } catch (ValidationException $exception) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()
                    ->withInput()
                    ->with('error', collect($exception->errors())->flatten()->first()
                        ?? 'No se pudo guardar el archivo CSV de combustible.');
            }

            $ticket = DB::table('ticket')->where('idticket', $ticketId)->first();
            $storedTempData = $this->decodeTicketTempData($ticket);
        }
        if ($vistaId === 11 && $request->hasFile('combustible_csv')) {
            $isNia = (int) ($ticket->tipoOperacion_idtipoOperacion ?? 0)
                === TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID;
            if ($isNia) {
                $fuelViewData = $this->ticketsService->buildShowExtraData($ticket, 11, $ticketId);
                $fuelRequirements = $fuelCsvService->niaRequirements($fuelViewData);
                try {
                    $fuelCsvService->saveUploads(
                        $ticketId,
                        $currentUser,
                        $fuelRequirements,
                        $request->file('combustible_csv', [])
                    );
                } catch (ValidationException $exception) {
                    $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                    return redirect()->back()
                        ->withInput()
                        ->with('error', collect($exception->errors())->flatten()->first()
                            ?? 'No se pudo guardar el archivo CSV de combustible.');
                }

                $ticket = DB::table('ticket')->where('idticket', $ticketId)->first();
                $storedTempData = $this->decodeTicketTempData($ticket);
            }
        }

        $blockedFuelCsvRows = [];
        $fuelPendingSelectionChanged = false;
        if ($vistaId === 5) {
            $fuelViewData = $this->ticketsService->buildShowExtraData($ticket, 5, $ticketId);
            $fuelRequirements = $fuelCsvService->requirements($fuelViewData);
            $fuelCsvFiles = $fuelCsvService->availableFiles(
                $ticketId,
                $fuelRequirements,
                $this->decodeTicketTempData($ticket)
            );
            $submittedRows = $request->input('row_completion.5', []);
            if (is_array($submittedRows)
                && !collect($submittedRows)->contains(fn ($key): bool => !is_scalar($key))) {
                $selectedRows = array_values(array_unique(array_map('strval', $submittedRows)));
                $missingFuelRows = $fuelCsvService->missingEquipmentUnitKeys(
                    $fuelRequirements,
                    $fuelCsvFiles
                );
                $blockedFuelCsvRows = array_values(array_intersect($selectedRows, $missingFuelRows));
                if ($request->exists('row_completion_present') || $request->exists('row_completion.5')) {
                    $storedPendingRows = array_values(array_unique(array_map(
                        'strval',
                        array_filter((array) data_get($storedTempData, 'row_completion_pending.5', []), 'is_scalar')
                    )));
                    $currentPendingRows = $blockedFuelCsvRows;
                    sort($storedPendingRows);
                    sort($currentPendingRows);
                    $fuelPendingSelectionChanged = $storedPendingRows !== $currentPendingRows;

                    $rowCompletion = $request->input('row_completion', []);
                    $rowCompletion[5] = array_values(array_diff($selectedRows, $blockedFuelCsvRows));
                    $pendingRowSelections = $request->input('row_completion_pending', []);
                    $pendingRowSelections = is_array($pendingRowSelections) ? $pendingRowSelections : [];
                    $pendingRowSelections[5] = $blockedFuelCsvRows;
                    $request->merge([
                        'row_completion' => $rowCompletion,
                        'row_completion_pending' => $pendingRowSelections,
                    ]);
                    if ($blockedFuelCsvRows !== []) {
                        $request->session()->flash(
                            'warning',
                            'Las filas con combustible permanecen pendientes hasta cargar sus archivos CSV.'
                        );
                    }
                }
            }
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
                    if ($blockedUnitKeys !== []) {
                        $blockedSelectedRows = array_values(array_intersect(
                            $selectedRows,
                            array_keys($blockedUnitKeys)
                        ));
                        if ($blockedSelectedRows !== []) {
                            $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                            return redirect()->back()
                                ->withInput()
                                ->with('error', 'No puedes confirmar unidades devueltas o pendientes de una etapa anterior hasta que sean corregidas y confirmadas.');
                        }
                    }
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
            if (!in_array($vistaId, [3, 4], true) || !$rowSnapshot || $rowSnapshot['total'] === 0) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->route('modules.tickets.show', ['ticketId' => $ticketId] + $returnQuery)
                    ->with('error', 'Solo las vistas 3 y 4 pueden devolver filas en este flujo.');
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
            $passedRows = $vistaId === 4
                ? array_values(array_diff($selectedRows, $returnRows))
                : array_values(array_diff($rowSnapshot['keys'], $returnRows));
            $incompletePassedRows = $vistaId === 4
                ? $this->incompleteVista4Rows($ticket, $ticketId, $request, $passedRows)
                : [];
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
                $passedRows,
                $returnQuery,
                $ctx,
                $lockResource,
                false,
                $vistaId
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
            if ($selectedRows === []
                && !($vistaId === 6 && $vista6StatusUpdates !== [])
                && !($vistaId === 5 && $blockedFuelCsvRows !== [])) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                if ($vistaId === 6 && $blockedFuelCsvAssignments !== []) {
                    return redirect()->back()
                        ->withInput()
                        ->with('error', 'No se guardaron filas: carga primero los CSV de combustible requeridos en la Vista 5.');
                }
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

                if ($vistaId === 4) {
                    return redirect()
                        ->route('modules.tickets', $returnQuery)
                        ->with('success', 'Avance parcial guardado.');
                }
                if ($vistaId === 5 && $blockedFuelCsvRows !== [] && $selectedRows === []) {
                    return redirect()
                        ->route('modules.tickets', $returnQuery)
                        ->with('success', 'Avance parcial guardado. Las filas con combustible siguen pendientes hasta cargar sus archivos CSV.');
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
        if ($vistaId === 6 && $pendingVista6Exclusions !== []) {
            $viewTempData = is_array($viewData['tempData'] ?? null)
                ? $viewData['tempData']
                : [];
            $viewTempData['vista6_excluded_assignments'] = array_replace(
                TicketVista6Exclusions::assignments($viewTempData),
                $pendingVista6Exclusions
            );
            $viewData['tempData'] = $viewTempData;
        }
        if ($rowSnapshot !== null && in_array($vistaId, [1, 2, 3, 4, 5], true)) {
            $viewData['activeEquipmentUnitKeys'] = $rowSnapshot['keys'];
        } elseif ($rowSnapshot !== null && $vistaId === 6) {
            $viewData['activeProgrammedAssignmentKeys'] = $rowSnapshot['keys'];
        }
        if ($vistaId === 6 && $fuelRequirements !== []) {
            $fuelCsvService->syncPendingEvidence(
                $ticketId,
                $fuelRequirements,
                (array) ($viewData['tempData'] ?? [])
            );
            $fuelCsvFiles = $fuelCsvService->availableFiles(
                $ticketId,
                $fuelRequirements,
                (array) ($viewData['tempData'] ?? [])
            );
            $fuelCsvPendingPlates = $fuelCsvService->platesMissingCsv($fuelRequirements, $fuelCsvFiles);
            $pendingFuelPlateLookup = array_fill_keys(array_keys($fuelCsvPendingPlates), true);
            $viewData['programmedAssignments'] = collect($viewData['programmedAssignments'] ?? [])
                ->map(function (array $assignment) use ($pendingFuelPlateLookup): array {
                    $plateKey = mb_strtoupper(trim((string) ($assignment['plate'] ?? '')));
                    $assignment['fuel_csv_pending'] = isset($pendingFuelPlateLookup[$plateKey]);
                    if ($assignment['fuel_csv_pending']) {
                        $assignment['status'] = 'En proceso';
                    }

                    return $assignment;
                })
                ->all();
        }
        if ($isPartialSave
            && !($vistaId === 5 && $request->hasFile('combustible_csv'))
            && !($vistaId === 5 && ($blockedFuelCsvRows !== [] || $fuelPendingSelectionChanged))
            && !$this->hasPartialSaveChanges(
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
        if ($vistaId === 8
            && (int) $ticket->tipoOperacion_idtipoOperacion === TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID
            && $action !== 'reject') {
            $commentInput = $request->input('comentario', '');
            $commentValidator = Validator::make(
                ['comentario' => is_string($commentInput) ? trim($commentInput) : ''],
                ['comentario' => ['required', 'string', 'max:300']],
                [
                    'comentario.required' => 'El comentario / observación es obligatorio para continuar.',
                    'comentario.max' => 'El comentario / observación no puede superar los 300 caracteres.',
                ]
            );
            if ($commentValidator->fails()) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()
                    ->withErrors($commentValidator)
                    ->withInput()
                    ->with('error', 'Escribe un comentario / observación antes de continuar.');
            }

            $generalContactId = data_get(
                $request->input('referencia_cliente', []),
                'contacto_idcontacto',
                ''
            );
            if (!is_scalar($generalContactId) || trim((string) $generalContactId) === '') {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()
                    ->withInput()
                    ->with('error', 'Selecciona el contacto general antes de continuar.');
            }
        }
        if ($vistaId === 8
            && (int) $ticket->tipoOperacion_idtipoOperacion === TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID
            && !$isPartialSave) {
            $submittedAssignments = $request->input('assignments');
            $assignmentError = !is_array($submittedAssignments) || $submittedAssignments === []
                ? 'Agrega y completa las filas de asignación antes de continuar.'
                : $this->ticketsService->accessoryInstallationAdvanceError($viewData, $request->all());
            if ($assignmentError !== null) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()
                    ->withInput()
                    ->with('error', $assignmentError);
            }

            $assignmentContactIds = collect($request->input('assignments', []))
                ->filter(fn ($assignment) => is_array($assignment))
                ->map(function ($assignment): string {
                    $contactId = data_get($assignment, 'vehicle_programming.contacto_idcontacto', '');
                    return is_scalar($contactId) ? trim((string) $contactId) : '';
                })
                ->filter()
                ->merge([(string) ($viewData['ticketContactId'] ?? '')])
                ->merge([trim((string) $generalContactId)])
                ->filter()
                ->unique()
                ->values();
            if ($assignmentContactIds->isNotEmpty()) {
                $clientId = trim((string) ($viewData['clienteId'] ?? ''));
                $allowedContactTypes = $this->clienteService->getAllowedContactTypes($currentUser);
                $temporaryContactIds = $assignmentContactIds
                    ->filter(fn (string $contactId): bool => str_starts_with($contactId, 'tmp_'))
                    ->values();
                $persistedAssignmentContactIds = $assignmentContactIds
                    ->reject(fn (string $contactId): bool => str_starts_with($contactId, 'tmp_'));
                $storedTemporaryContacts = is_array($storedTempData['contactos_temporales'] ?? null)
                    ? $storedTempData['contactos_temporales']
                    : [];
                $validTemporaryContactCount = collect($storedTemporaryContacts)
                    ->filter(function ($contact) use ($temporaryContactIds, $allowedContactTypes): bool {
                        if (!is_array($contact)
                            || !in_array((string) ($contact['tempId'] ?? ''), $temporaryContactIds->all(), true)) {
                            return false;
                        }
                        $contactTypeId = (int) ($contact['tipoContacto_idtipoContacto'] ?? 0);
                        return in_array('*', $allowedContactTypes, true)
                            || in_array($contactTypeId, array_map('intval', $allowedContactTypes), true);
                    })
                    ->count();
                if ($validTemporaryContactCount !== $temporaryContactIds->count()) {
                    $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                    return redirect()->back()
                        ->withInput()
                        ->with('error', 'Uno de los contactos temporales no pertenece al cliente o no está permitido.');
                }
                $validContactIds = DB::table('contacto')
                    ->where('cliente_idcliente', $clientId)
                    ->whereIn('idcontacto', $persistedAssignmentContactIds->all())
                    ->when(!in_array('*', $allowedContactTypes, true), fn ($query) =>
                        $query->whereIn('tipoContacto_idtipoContacto', $allowedContactTypes))
                    ->pluck('idcontacto')
                    ->map(fn ($id) => (string) $id)
                    ->unique();
                if ($validContactIds->count() !== $persistedAssignmentContactIds->count()) {
                    $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                    return redirect()->back()
                        ->withInput()
                        ->with('error', 'Uno de los contactos no pertenece al cliente o no está permitido.');
                }
            }
        }
        if ($vistaId === 9
            && (int) $ticket->tipoOperacion_idtipoOperacion === TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID) {
            $dispatchImeis = $request->input('operation_13_imeis', []);
            $dispatchImeis = is_array($dispatchImeis) ? $dispatchImeis : [];
            $selectedPlates = $request->input('operation_13_selected_plates', []);
            $selectedPlates = is_array($selectedPlates)
                ? array_values(array_filter(array_map('strval', $selectedPlates), 'is_scalar'))
                : [];
            $availablePlates = collect($viewData['accessoryInstallationDispatchRows'] ?? [])
                ->pluck('vehicle_plate')
                ->map(fn ($plate) => mb_strtoupper(trim((string) $plate)))
                ->filter()
                ->all();
            $normalizedSelectedPlates = array_values(array_unique(array_map(
                fn ($plate) => mb_strtoupper(trim((string) $plate)),
                $selectedPlates
            )));
            if ($normalizedSelectedPlates === []
                || array_diff($normalizedSelectedPlates, $availablePlates) !== []) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()
                    ->withInput()
                    ->with('error', 'Selecciona al menos una fila válida antes de continuar.');
            }
            $dispatchError = $this->ticketsService->accessoryInstallationView9Error(
                $viewData,
                $dispatchImeis,
                $normalizedSelectedPlates
            );
            if ($dispatchError !== null) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()
                    ->withInput()
                    ->with('error', $dispatchError);
            }
        }

        $isAccessoryInstallationTicket = (int) $ticket->tipoOperacion_idtipoOperacion
            === TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID;
        if ($isAccessoryInstallationTicket && in_array($vistaId, [9, 10, 11, 12], true)) {
            $commentValidator = Validator::make(
                    ['comentario' => is_string($request->input('comentario')) ? trim($request->input('comentario')) : ''],
                    ['comentario' => ['required', 'string', 'max:300']],
                    [
                        'comentario.required' => 'El comentario / observación es obligatorio para continuar.',
                        'comentario.max' => 'El comentario / observación no puede superar los 300 caracteres.',
                    ]
            );
            if ($commentValidator->fails()) {
                    $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                    return redirect()->back()
                        ->withErrors($commentValidator)
                        ->withInput()
                        ->with('error', 'Escribe un comentario / observación antes de continuar.');
            }
        }

        $niaSelectedPlates = [];
        $niaSelectedRowKeys = [];
        $niaStatusUpdates = [];
        $isStatusOnlyNiaView12Save = false;
        $isPartialNiaBatch = false;
        if ($isAccessoryInstallationTicket && in_array($vistaId, [10, 11, 12], true)) {
            $activeRows = $vistaId === 12
                ? collect($viewData['accessoryInstallationScheduledRows'] ?? [])
                : collect($viewData['accessoryInstallationReviewRows'] ?? []);
            $activePlateKeys = $activeRows
                ->map(fn ($row) => mb_strtoupper(trim((string) (
                    $vistaId === 12 ? ($row['plate'] ?? '') : ($row['vehicle_plate'] ?? '')
                ))))
                ->filter()
                ->unique()
                ->values()
                ->all();
            if ($vistaId === 12) {
                $activeRowsByKey = $activeRows->keyBy(
                    fn (array $row): string => (string) ($row['completion_key'] ?? '')
                );
                $submittedRows = $request->input('row_completion.12', []);
                $submittedStatuses = $request->input('assignment_status', []);
                if (!is_array($submittedRows)
                    || collect($submittedRows)->contains(fn ($key): bool => !is_scalar($key))
                    || !is_array($submittedStatuses)
                    || collect($submittedStatuses)->contains(fn ($status): bool => !is_scalar($status))) {
                    $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                    return redirect()->back()
                        ->withInput()
                        ->with('error', 'La selección de servicios NIA no es válida.');
                }

                $niaSelectedRowKeys = collect($submittedRows)
                    ->map(fn ($key): string => (string) $key)
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();
                $activeCompletionKeys = $activeRowsByKey->keys()
                    ->filter()
                    ->values()
                    ->all();
                $submittedStatusKeys = array_map('strval', array_keys($submittedStatuses));
                if ($activeCompletionKeys === []
                    || array_diff($niaSelectedRowKeys, $activeCompletionKeys) !== []
                    || array_diff($submittedStatusKeys, $activeCompletionKeys) !== []
                    || array_diff($activeCompletionKeys, $submittedStatusKeys) !== []
                    || collect($submittedStatuses)->contains(
                        fn ($status): bool => !in_array((string) $status, ['1', '2'], true)
                    )) {
                    $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                    return redirect()->back()
                        ->withInput()
                        ->with('error', 'Selecciona estados válidos para los servicios.');
                }

                $hasNiaStatusChanges = false;
                foreach ($activeRowsByKey as $completionKey => $assignmentRow) {
                    $status = (string) $submittedStatuses[$completionKey];
                    if (in_array($completionKey, $niaSelectedRowKeys, true) && $status !== '2') {
                        $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                        return redirect()->back()
                            ->withInput()
                            ->with('error', 'Solo puedes seleccionar servicios con estado Finalizado.');
                    }
                    $originalStatus = !empty($assignmentRow['fuel_csv_pending'])
                        ? '1'
                        : (string) ($assignmentRow['status_value'] ?? '1');
                    if ($status !== $originalStatus) {
                        $hasNiaStatusChanges = true;
                    }
                    if ($status !== $originalStatus || in_array($completionKey, $niaSelectedRowKeys, true)) {
                        $niaStatusUpdates[$completionKey] = $status;
                    }
                }
                if ($niaSelectedRowKeys === [] && !$hasNiaStatusChanges) {
                    $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                    return redirect()->back()
                        ->withInput()
                        ->with('error', 'Marca un servicio Finalizado o cambia el estado de algún servicio.');
                }
                $isStatusOnlyNiaView12Save = $niaSelectedRowKeys === [] && $hasNiaStatusChanges;

                $selectedRowLookup = $activeRowsByKey->only($niaSelectedRowKeys);
                $niaSelectedPlates = $selectedRowLookup
                    ->pluck('plate')
                    ->map(fn ($plate): string => mb_strtoupper(trim((string) $plate)))
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();
            } else {
                $submittedPlates = $request->input('operation_13_selected_plates', []);
                if (!is_array($submittedPlates)
                    || collect($submittedPlates)->contains(fn ($plate): bool => !is_scalar($plate))) {
                    $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                    return redirect()->back()
                        ->withInput()
                        ->with('error', 'La selección de vehículos NIA no es válida.');
                }
                $niaSelectedPlates = collect($submittedPlates)
                    ->map(fn ($plate) => mb_strtoupper(trim((string) $plate)))
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();
            }
            if ($activePlateKeys === []
                || ($niaSelectedPlates === [] && !$isStatusOnlyNiaView12Save)
                || array_diff($niaSelectedPlates, $activePlateKeys) !== []) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()
                    ->withInput()
                    ->with('error', 'Selecciona al menos un vehículo activo de este lote.');
            }
        }

        if ($isAccessoryInstallationTicket && $vistaId === 11) {
            $niaFuelRequirements = $fuelCsvService->niaRequirements($viewData);
            $niaFuelFiles = $fuelCsvService->availableFiles(
                $ticketId,
                $niaFuelRequirements,
                $this->decodeTicketTempData($ticket)
            );
            $niaPendingFuelPlates = $fuelCsvService->platesMissingCsv(
                $niaFuelRequirements,
                $niaFuelFiles
            );
            $selectedNiaPlateLookup = array_fill_keys($niaSelectedPlates, true);
            $selectedPendingFuelPlates = array_intersect_key(
                $niaPendingFuelPlates,
                $selectedNiaPlateLookup
            );
            if ($selectedPendingFuelPlates !== []) {
                $niaSelectedPlates = array_values(array_diff(
                    $niaSelectedPlates,
                    array_keys($selectedPendingFuelPlates)
                ));
                $request->merge(['operation_13_selected_plates' => $niaSelectedPlates]);
                $request->session()->flash(
                    'warning',
                    'Las placas con combustible permanecen pendientes hasta cargar sus archivos CSV.'
                );
            }
        }

        if ($isAccessoryInstallationTicket && $vistaId === 12) {
            $decodedNiaTempData = $this->decodeTicketTempData($ticket);
            $view11SelectedPlateLookup = array_fill_keys(array_map(
                static fn ($plate): string => mb_strtoupper(trim((string) $plate)),
                (array) data_get(
                    $decodedNiaTempData,
                    'operation_' . TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID
                        . '.view_11.selected_vehicle_plates',
                    []
                )
            ), true);
            $niaFuelRequirements = $fuelCsvService->niaRequirements($viewData);
            $niaFuelFiles = $fuelCsvService->availableFiles(
                $ticketId,
                $niaFuelRequirements,
                $decodedNiaTempData
            );
            $niaPendingFuelPlates = $fuelCsvService->platesMissingCsv(
                $niaFuelRequirements,
                $niaFuelFiles
            );
            foreach ($viewData['accessoryInstallationScheduledRows'] ?? [] as $assignmentRow) {
                $plateKey = mb_strtoupper(trim((string) ($assignmentRow['plate'] ?? '')));
                $completionKey = (string) ($assignmentRow['completion_key'] ?? '');
                if (($niaStatusUpdates[$completionKey] ?? '1') !== '2') {
                    continue;
                }
                if (!isset($view11SelectedPlateLookup[$plateKey])) {
                    $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                    return redirect()->back()
                        ->withInput()
                        ->with('error', 'Falta confirmar la placa '
                            . $plateKey
                            . ' en Vista 11 antes de finalizarla en Vista 12.');
                }
                if (isset($niaPendingFuelPlates[$plateKey])) {
                    $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                    return redirect()->back()
                        ->withInput()
                        ->with('error', 'Falta cargar el CSV de combustible para la placa '
                            . $plateKey
                            . ' antes de finalizarla en Vista 12.');
                }
            }
        }

        if (! $this->ticketsService->canAdvanceView($vistaId, $viewData, $request->all())) {
            $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
            return redirect()->back()
                ->withInput()
                ->with('error', 'Completa las asignaciones pendientes antes de confirmar esta vista.');
        }

        if ($isAccessoryInstallationTicket && $vistaId === 8) {
            $submittedAssignments = $request->input('assignments', []);
            $readyCount = collect(is_array($submittedAssignments) ? $submittedAssignments : [])
                ->filter(fn ($assignment) => is_array($assignment)
                    && is_scalar($assignment['ready'] ?? null)
                    && filter_var($assignment['ready'], FILTER_VALIDATE_BOOLEAN))
                ->count();
            $isPartialNiaBatch = $readyCount < count((array) ($viewData['assignmentRows'] ?? []));
        } elseif ($isAccessoryInstallationTicket && in_array($vistaId, [9, 10, 11, 12], true)) {
            $selectedPlates = $vistaId === 9
                ? (array) $request->input('operation_13_selected_plates', [])
                : $niaSelectedPlates;
            $selectedCount = count(array_unique(array_map(
                fn ($plate) => mb_strtoupper(trim((string) $plate)),
                $selectedPlates
            )));
            $isPartialNiaBatch = !$isStatusOnlyNiaView12Save
                && $selectedCount < (int) ($viewData['accessoryInstallationPendingVehicleCount'] ?? 0);
        }

        if ($isAccessoryInstallationTicket && $vistaId === 9) {
            $submittedAssignments = $request->input('assignments', []);
            $allowedView8ContactTypes = $this->clienteService->getAllowedContactTypes($currentUser);
            foreach (is_array($submittedAssignments) ? $submittedAssignments : [] as $assignmentIndex => $assignment) {
                if (!is_array($assignment)) {
                    continue;
                }
                $programming = is_array($assignment['vehicle_programming'] ?? null)
                    ? $assignment['vehicle_programming']
                    : [];
                $contactId = trim((string) ($programming['contacto_idcontacto'] ?? ''));
                if ($contactId === '' || ctype_digit($contactId)) {
                    continue;
                }
                $resolvedContactId = $this->resolveTemporaryTicketContactReference(
                    $contactId,
                    $storedTempData,
                    $allowedView8ContactTypes
                );
                if ($resolvedContactId !== $contactId) {
                    $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                    return redirect()->back()
                        ->withInput()
                        ->with('error', 'El contacto temporal seleccionado ya no está disponible.');
                }
            }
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
        $selectedContactoIsTemporary = false;
        $allowedContactTypes = [];
        if ($vistaId === 1) {
            $contactInput = $request->input('contacto_idcontacto');
            if ($isPartialSave && !$request->exists('contacto_idcontacto')) {
                $contactInput = data_get(
                    $storedTempData,
                    'contacto_general_id',
                    $ticket->contacto_idcontacto ?? null
                );
            }
            $allowedContactTypes = $this->clienteService->getAllowedContactTypes($currentUser);
            $resolvedContactInput = is_scalar($contactInput)
                ? $this->resolveTemporaryTicketContactReference(
                    trim((string) $contactInput),
                    $storedTempData,
                    $allowedContactTypes
                )
                : null;
            if ($resolvedContactInput !== null) {
                $contactInput = $resolvedContactInput;
                $request->merge(['contacto_idcontacto' => $contactInput]);
            }

            if ($action !== 'reject'
                && (!is_scalar($contactInput) || trim((string) $contactInput) === '')) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()
                    ->withInput()
                    ->with('error', 'Selecciona el contacto general antes de continuar.');
            }

            if ($contactInput === null || $contactInput === '') {
                $selectedContactoId = null;
            } elseif (is_string($contactInput) && str_starts_with($contactInput, 'tmp_')) {
                $selectedContactoIsTemporary = $resolvedContactInput === $contactInput;
                if (!$selectedContactoIsTemporary) {
                    $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                    return redirect()->back()
                        ->withInput()
                        ->with('error', 'El contacto temporal seleccionado ya no está disponible.');
                }
                $selectedContactoId = $contactInput;
            } else {
                $contactValidator = Validator::make(
                    ['contacto_idcontacto' => $contactInput],
                    ['contacto_idcontacto' => ['nullable', 'integer', 'exists:contacto,idcontacto']]
                );
                if ($contactValidator->fails()) {
                    $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                    return redirect()->back()->withErrors($contactValidator)->withInput();
                }
                $selectedContactoId = $contactValidator->validated()['contacto_idcontacto'] ?? null;
            }

            if ($selectedContactoId !== null) {
                $clienteId = $this->resolveTicketClienteId($ticket);
                if ($selectedContactoIsTemporary) {
                    if (!$clienteId) {
                        $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                        return redirect()->back()
                            ->withInput()
                            ->with('error', 'No se encontró el cliente de la cotización.');
                    }
                } else {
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
                    'vehiculo_programacion.*.*.contacto_idcontacto' => ['nullable', 'string', 'max:80'],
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
            foreach ($programmingData as $equipmentId => $units) {
                foreach (is_array($units) ? $units : [] as $unitIndex => $unit) {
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
                        $resolvedContactId = $this->resolveTemporaryTicketContactReference(
                            $contactId,
                            $storedTempData,
                            $allowedContactTypes
                        );
                        if ($resolvedContactId !== null) {
                            $contactId = $resolvedContactId;
                            $programmingData[$equipmentId][$unitIndex]['contacto_idcontacto'] = $contactId;
                        } elseif (!ctype_digit($contactId)) {
                            $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                            return redirect()->back()
                                ->withInput()
                                ->with('error', 'Uno de los contactos temporales ya no está disponible.');
                        }

                        if (!str_starts_with($contactId, 'tmp_')) {
                            $contactIds[] = (int) $contactId;
                        }
                    }
                }
            }
            $request->merge(['vehiculo_programacion' => $programmingData]);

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
            } else {
                $incomingCredentials = $request->input('credenciales', []);
                $incomingCredentials = is_array($incomingCredentials) ? $incomingCredentials : [];
                foreach ($credentialServices as $credentialService) {
                    $detailId = (string) $credentialService['detailId'];
                    $credential = is_array($incomingCredentials[$detailId] ?? null)
                        ? $incomingCredentials[$detailId]
                        : [];
                    $incomingUser = trim((string) ($credential['usuario'] ?? ''));
                    $incomingPassword = (string) ($credential['clave'] ?? '');
                    $incomingCredentials[$detailId] = [
                        'usuario' => $incomingUser !== ''
                            ? $incomingUser
                            : trim((string) ($credentialService['suggestedUser'] ?? '')),
                        'clave' => $incomingPassword !== ''
                            ? $incomingPassword
                            : (string) ($credentialService['suggestedPassword'] ?? ''),
                    ];
                }
                $request->merge(['credenciales' => $incomingCredentials]);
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
                : ['required', 'string', 'max:300'];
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

        if ($isStatusOnlyNiaView12Save && $request->hasFile('vehicle_images')) {
            $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
            return redirect()->back()
                ->withInput()
                ->with('error', 'Selecciona los servicios finalizados para guardar las imágenes de sus vehículos.');
        }

        if ($isStatusOnlyNiaView12Save) {
            try {
                DB::transaction(function () use (
                    $ticketId,
                    $viewData,
                    $niaStatusUpdates,
                    $request
                ): void {
                    $this->ticketsService->persistAccessoryInstallationView12Statuses(
                        $ticketId,
                        (array) ($viewData['accessoryInstallationScheduledRows'] ?? []),
                        $niaStatusUpdates,
                        trim((string) $request->input('comentario', '')),
                        []
                    );
                });
            } catch (ValidationException $exception) {
                $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
                return redirect()->back()
                    ->withInput()
                    ->with('error', collect($exception->errors())->flatten()->first()
                        ?? 'No se pudieron guardar los estados de los servicios.');
            }

            $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
            $this->publishResourceEvent('ticket', (string) $ticketId, 'updated', [
                'action' => 'service_status_update',
                'vistaId' => $vistaId,
            ]);

            return redirect()->route('modules.tickets.show.vista', [
                'ticketId' => $ticketId,
                'vistaId' => $vistaId,
            ] + $returnQuery)->with('success', 'Estados de los servicios actualizados.');
        }

        if ($isStatusOnlyVista6Save && $request->hasFile('vehicle_images')) {
            $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
            return redirect()->back()
                ->withInput()
                ->with('error', 'Selecciona los servicios finalizados para guardar las imágenes de sus vehículos.');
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
                    'referencia_cliente.ubicacion' => [
                        'nullable',
                        'required_with:referencia_cliente.latitud,referencia_cliente.longitud',
                        'string',
                        'max:200',
                    ],
                    'referencia_cliente.latitud' => [
                        'nullable',
                        'required_with:referencia_cliente.ubicacion,referencia_cliente.longitud',
                        'numeric',
                        'between:-90,90',
                    ],
                    'referencia_cliente.longitud' => [
                        'nullable',
                        'required_with:referencia_cliente.ubicacion,referencia_cliente.latitud',
                        'numeric',
                        'between:-180,180',
                    ],
                ],
                [
                    'referencia_cliente.fecha_inicio.required' => 'La fecha y hora de inicio son obligatorias.',
                    'referencia_cliente.fecha_fin.required' => 'La fecha y hora de fin son obligatorias.',
                    'referencia_cliente.fecha_fin.after_or_equal' => 'La fecha y hora de fin no puede ser anterior al inicio.',
                    'referencia_cliente.ubicacion.required_with' => 'Completa la ubicación y sus coordenadas, o deja vacíos todos los campos de ubicación.',
                    'referencia_cliente.latitud.required_with' => 'Selecciona la ubicación en el mapa o en las sugerencias.',
                    'referencia_cliente.longitud.required_with' => 'Selecciona la ubicación en el mapa o en las sugerencias.',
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

        $storedVista6VehicleImages = [];
        $niaHasPendingAfterView12 = false;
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
                $isNiaPartialSave,
                $partialEditableFields,
                $completesPartialRows,
                $isPartialVista6Save,
                $isStatusOnlyVista6Save,
                $rowSnapshot,
                $vista6StatusUpdates,
                $fuelCsvPendingPlates,
                $vista6ExcludedAssignmentKeys,
                $pendingVista6Exclusions,
                $isAccessoryInstallationTicket,
                $niaSelectedPlates,
                $niaSelectedRowKeys,
                $niaStatusUpdates,
                $isPartialNiaBatch,
                $viewData,
                $currentRuleIndex,
                $reglas,
                $selectedContactoId,
                $programacionService,
                &$niaHasPendingAfterView12,
                &$storedVista6VehicleImages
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
                    if ($vistaId === 6
                        && !$isEditSave
                        && !$isPartialSave
                        && !$isStatusOnlyVista6Save
                        && in_array($action, ['complete', 'confirm', 'next', 'save', 'finish'], true)) {
                        $data = $this->applyConfirmedVista6VehicleChanges(
                            $request,
                            $ticketId,
                            $ticket,
                            $data,
                            $viewData
                        );
                    }
                    if ($vistaId === 6 && $pendingVista6Exclusions !== []) {
                        $data['vista6_excluded_assignments'] = array_replace(
                            TicketVista6Exclusions::assignments($data),
                            $pendingVista6Exclusions
                        );
                        $viewTempData = is_array($viewData['tempData'] ?? null)
                            ? $viewData['tempData']
                            : [];
                        $viewTempData['vista6_excluded_assignments'] = $data['vista6_excluded_assignments'];
                        $viewData['tempData'] = $viewTempData;
                        DB::table('ticket')->where('idticket', $ticketId)->update([
                            'temp_data' => json_encode($data, JSON_UNESCAPED_UNICODE),
                        ]);
                    }
                    if ($vistaId === 6 && !$isEditSave && !$isPartialSave) {
                        $programacionService->excludeVista6Assignments(
                            $ticketId,
                            TicketVista6Exclusions::assignments($data)
                        );
                    }
                    if ($vistaId === 1) {
                        $data['contacto_general_id'] = $selectedContactoId;
                    }
                    if ($vistaId === 9
                        && (int) $ticket->tipoOperacion_idtipoOperacion === TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID) {
                        $dispatchImeis = $request->input('operation_13_imeis', []);
                        $this->ticketsService->persistAccessoryInstallationView9Imeis(
                            $ticketId,
                            $viewData,
                            is_array($dispatchImeis) ? $dispatchImeis : [],
                            array_values(array_unique(array_map(
                                'strval',
                                (array) $request->input('operation_13_selected_plates', [])
                            )))
                        );
                    }
                    if (in_array($vistaId, [10, 11], true)
                        && (int) $ticket->tipoOperacion_idtipoOperacion === TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID) {
                        $this->ticketsService->persistAccessoryInstallationViewSelectedPlates(
                            $ticketId,
                            $vistaId,
                            $niaSelectedPlates
                        );
                    }
                    if ($vistaId === 12
                        && (int) $ticket->tipoOperacion_idtipoOperacion === TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID) {
                        $data = $this->persistTemporaryTicketContacts(
                            $ticketId,
                            $ticket,
                            $data,
                            $currentUser
                        );
                        if ($niaSelectedPlates !== []) {
                            $submittedVehicleImages = $request->file('vehicle_images', []);
                            if (!is_array($submittedVehicleImages)) {
                                throw ValidationException::withMessages([
                                    'vehicle_images' => 'La selección de imágenes de vehículos no es válida.',
                                ]);
                            }
                            $this->persistVista6VehicleImages(
                                $ticketId,
                                $niaSelectedPlates,
                                $submittedVehicleImages,
                                $storedVista6VehicleImages
                            );
                        }
                        $this->ticketsService->persistAccessoryInstallationView12Statuses(
                            $ticketId,
                            (array) ($viewData['accessoryInstallationScheduledRows'] ?? []),
                            $niaStatusUpdates,
                            trim((string) $request->input('comentario', '')),
                            $niaSelectedRowKeys
                        );
                        $updatedTempData = json_decode(
                            (string) DB::table('ticket')->where('idticket', $ticketId)->value('temp_data'),
                            true
                        );
                        $niaAssignments = (array) data_get(
                            is_array($updatedTempData) ? $updatedTempData : [],
                            'operation_' . TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID . '.view_8.assignments',
                            []
                        );
                        $niaHasPendingAfterView12 = $this->ticketsService
                            ->accessoryInstallationHasPendingAssignments($niaAssignments);
                    }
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
                        foreach ($fuelCsvPendingPlates as $plate) {
                            unset($readyPlates[mb_strtoupper(trim((string) $plate))]);
                        }
                        $selectedRows = $request->input('row_completion.6', []);
                        $selectedUnitKeys = $this->selectedProgrammedAssignmentUnitKeys(
                            $viewData,
                            is_array($selectedRows) ? $selectedRows : []
                        );
                        $readyKeys = $this->readyUnpersistedEquipmentUnitKeys(
                            $viewData,
                            array_fill_keys(array_keys((array) ($data['persisted_units'] ?? [])), true),
                            $readyPlates,
                            $selectedUnitKeys
                        );
                        $selectedRows = is_array($selectedRows) ? array_map('strval', $selectedRows) : [];
                        $onlyExcludedRowsSelected = $selectedRows !== []
                            && count($selectedRows) === (int) ($rowSnapshot['total'] ?? 0)
                            && array_diff($selectedRows, $vista6ExcludedAssignmentKeys) === [];
                        $noPendingRowsRemain = (int) ($rowSnapshot['total'] ?? 0) === 0
                            && (int) ($rowSnapshot['persistedCompleted'] ?? 0) > 0;
                        if ($readyKeys === []
                            && $vista6StatusUpdates === []
                            && !$onlyExcludedRowsSelected
                            && !$noPendingRowsRemain) {
                            throw ValidationException::withMessages([
                                'equipment' => 'No hay vehículos nuevos finalizados para guardar.',
                            ]);
                        }

                        if ($readyKeys === [] && $request->hasFile('vehicle_images')) {
                            throw ValidationException::withMessages([
                                'vehicle_images' => 'No hay vehículos finalizados seleccionados para guardar sus imágenes.',
                            ]);
                        }

                        if ($readyKeys !== []) {
                            $data = $this->persistTemporaryTicketContacts(
                                $ticketId,
                                $ticket,
                                $data,
                                $currentUser
                            );
                            $readyKeyLookup = array_fill_keys($readyKeys, true);
                            $readyUnitKeys = [];
                            foreach ($viewData['equipamiento'] ?? [] as $equipment) {
                                $detailId = (string) ($equipment->iddetalleCotizacion ?? '');
                                for ($unitIndex = 0; $unitIndex < (int) ($equipment->cantidad ?? 0); $unitIndex++) {
                                    if (!isset($readyKeyLookup[$detailId.':'.$unitIndex])) {
                                        continue;
                                    }
                                    $readyUnitKeys[$detailId.':'.$unitIndex] = true;
                                }
                            }
                            $submittedVehicleImages = $request->file('vehicle_images', []);
                            if (!is_array($submittedVehicleImages)) {
                                throw ValidationException::withMessages([
                                    'vehicle_images' => 'La selección de imágenes de vehículos no es válida.',
                                ]);
                            }
                            $this->persistVista6VehicleImages(
                                $ticketId,
                                array_keys($readyUnitKeys),
                                $submittedVehicleImages,
                                $storedVista6VehicleImages
                            );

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
                            ->update([
                                'contacto_idcontacto' => is_string($selectedContactoId)
                                    && str_starts_with($selectedContactoId, 'tmp_')
                                        ? null
                                        : $selectedContactoId,
                                'temp_data' => json_encode($data, JSON_UNESCAPED_UNICODE),
                            ]);
                }
                if (!$isPartialSave || $completesPartialRows || $isNiaPartialSave) {
                    DB::table('historialflujo')->insert([
                        'flujoregla_idflujoregla' => (int) $currentRule->idflujoregla,
                        'ticket_idticket' => $ticketId,
                        'usuario_usuario' => $currentUser,
                        'vista_idvista' => $vistaId,
                        'detalle' => $isPartialVista6Save
                            ? 'Avance parcial: ' . count((array) $request->input('row_completion.6', [])) . ' de ' . ($rowSnapshot['total'] ?? 0) . ' filas completadas'
                            : ($isPartialNiaBatch && $isAccessoryInstallationTicket && in_array($vistaId, [8, 9, 10, 11, 12], true)
                                ? 'Avance parcial: lote de vehículos NIA'
                                : 'Orden ' . $currentRule->orden),
                        'resultado' => $isPartialVista6Save
                            || ($isPartialNiaBatch && $isAccessoryInstallationTicket && in_array($vistaId, [8, 9, 10, 11, 12], true))
                            ? self::HISTORIAL_RESULT_PENDIENTE
                            : ($action === 'finish' ? self::HISTORIAL_RESULT_FINALIZADO : self::HISTORIAL_RESULT_COMPLETADO),
                        'fechaejecucion' => now()->format('Y-m-d H:i:s'),
                    ]);
                }

                if ($vistaId === 12 && $niaHasPendingAfterView12) {
                    foreach ($reglas->filter(fn ($rule) => (int) $rule->vista_idvista >= 9) as $pendingRule) {
                        $pendingVistaId = (int) $pendingRule->vista_idvista;
                        $isPendingNiaSelectionStage = in_array($pendingVistaId, [9, 11], true);
                        DB::table('historialflujo')->insert([
                            'flujoregla_idflujoregla' => (int) $pendingRule->idflujoregla,
                            'ticket_idticket' => $ticketId,
                            'usuario_usuario' => $currentUser,
                            'vista_idvista' => $pendingVistaId,
                            'detalle' => $isPendingNiaSelectionStage
                                ? 'Avance parcial: lote de vehículos NIA'
                                : 'Pendiente por procesamiento del siguiente lote NIA',
                            'resultado' => self::HISTORIAL_RESULT_PENDIENTE,
                            'fechaejecucion' => now()->format('Y-m-d H:i:s'),
                        ]);
                    }
                }

                if (($isEditSave || ($isPartialSave && !$isNiaPartialSave)) && $currentRuleIndex !== false) {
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
                    $data = $this->persistTemporaryTicketContacts(
                        $ticketId,
                        $ticket,
                        $data,
                        $currentUser
                    );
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

                if ($vistaId === 1) {
                    $this->ticketsService->ensureOperationForCompletedVista1($ticketId);
                }
                if ($vistaId === 8
                    && (int) $ticket->tipoOperacion_idtipoOperacion === TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID
                    && !$isEditSave
                    && !$isPartialSave) {
                    $this->ticketsService->ensureOperationForCompletedAccessoryInstallationView8($ticketId);
                }
                $programacionService->refreshPendingAssignmentStatus($ticketId);
            });
        } catch (ValidationException $exception) {
            foreach ($storedVista6VehicleImages as $storedImagePath) {
                Storage::disk('public')->delete($storedImagePath);
            }
            $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
            return redirect()->back()
                ->withInput()
                ->with('error', collect($exception->errors())->flatten()->first()
                    ?? 'No se pudo completar la Vista ' . $vistaId . '.');
        } catch (\Throwable $exception) {
            foreach ($storedVista6VehicleImages as $storedImagePath) {
                Storage::disk('public')->delete($storedImagePath);
            }
            throw $exception;
        }

        $this->releaseTicketViewLock($ticketId, $vistaId, $currentUser);
        $returnToDispatch = $request->query('return_to') === 'dispatch';
        if ($vistaId === 12
            && (int) $ticket->tipoOperacion_idtipoOperacion === TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID
            && $niaHasPendingAfterView12) {
            $this->publishResourceEvent('ticket', (string) $ticketId, 'updated', [
                'action' => 'partial_progress',
                'vistaId' => $vistaId,
            ]);

            return redirect()->route('modules.tickets', $returnQuery)->with(
                'success',
                'Se guardaron los servicios seleccionados. Los demás permanecen pendientes.'
            );
        }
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

            if ($vistaId === 4) {
                return redirect()
                    ->route('modules.tickets', $returnQuery)
                    ->with(
                        'success',
                        $completesPartialRows
                            ? 'Todas las filas quedaron confirmadas.'
                            : 'Avance parcial guardado.'
                    );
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
                    ? 'Todas las filas quedaron confirmadas.'
                    : 'Datos pendientes confirmados. Continúa con la siguiente gestión.';
                return redirect()->route('modules.tickets.show.vista', [
                    'ticketId' => $ticketId,
                    'vistaId' => (int) $nextRule->vista_idvista,
                ] + $returnQuery)->with('success', $successMessage);
            }
            if ($vistaId === 4 && $completesPartialRows) {
                return redirect()
                    ->route('modules.tickets', $returnQuery)
                    ->with('success', 'Todas las filas quedaron confirmadas.');
            }
            return redirect()->route('modules.tickets', $returnQuery)
                ->with('success', 'Datos pendientes confirmados.');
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
            $this->ticketViewNotificationService->markViewNotificationsAsRead($ticketId, $vistaId);
            $this->publishResourceEvent('almacen', '*', 'updated');
            $this->publishResourceEvent('ticket', (string) $ticketId, 'updated', ['action' => 'finish']);
            if ($returnToDispatch) {
                return redirect()->route('modules.almacen.despacho.index')
                    ->with('success', 'Gestión finalizada.');
            }

            return redirect()->route('modules.tickets', $returnQuery)
                ->with('success', 'Gestión finalizada.');
        }

        $this->ticketViewNotificationService->markViewNotificationsAsRead($ticketId, $vistaId);
        $this->publishResourceEvent('ticket', (string) $ticketId, 'updated', ['action' => 'complete', 'vistaId' => $vistaId]);
        $nextNotificationRule = $this->resolveNextNotificationRule($ticketId, $currentRule, $reglas);
        if ($nextNotificationRule) {
            $this->notifyTicketViewUsers(
                $ticketId,
                (int) $nextNotificationRule->vista_idvista,
                (string) ($nextNotificationRule->vista_nombre ?? 'Vista ' . $nextNotificationRule->vista_idvista)
            );
        }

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

    /**
     * Save one public image for each vehicle being persisted from Vista 6.
     *
     * @param  array<int, string>  $requiredPlates
     * @param  array<string, UploadedFile|null>  $submittedImages
     * @param  array<int, string>  $storedImagePaths
     */
    private function persistVista6VehicleImages(
        int $ticketId,
        array $requiredPlates,
        array $submittedImages,
        array &$storedImagePaths
    ): void {
        if (!Schema::hasColumn('detalleOperacion', 'imagen')) {
            throw ValidationException::withMessages([
                'vehicle_images' => 'No existe la columna detalleOperacion.imagen para guardar las imágenes.',
            ]);
        }

        $operationId = DB::table('operacion')
            ->where('ticket_idticket', $ticketId)
            ->value('idoperacion');
        if (!$operationId) {
            throw ValidationException::withMessages([
                'vehicle_images' => 'No se encontró la operación asociada a los vehículos seleccionados.',
            ]);
        }

        $hasUnitKeys = collect($requiredPlates)
            ->contains(fn ($requiredKey): bool => str_contains((string) $requiredKey, ':'));
        if ($hasUnitKeys) {
            $this->persistVista6EquipmentUnitImages(
                $ticketId,
                (int) $operationId,
                $requiredPlates,
                $submittedImages,
                $storedImagePaths
            );
            return;
        }

        $requiredPlateLookup = [];
        foreach ($requiredPlates as $plate) {
            $normalizedPlate = mb_strtoupper(trim((string) $plate));
            if ($normalizedPlate !== '') {
                $requiredPlateLookup[$normalizedPlate] = true;
            }
        }
        if ($requiredPlateLookup === []) {
            throw ValidationException::withMessages([
                'vehicle_images' => 'No se pudo identificar la placa de los vehículos finalizados.',
            ]);
        }

        $uploadedImagesByPlate = [];
        foreach ($submittedImages as $plate => $file) {
            if ($file === null) {
                continue;
            }
            if (!$file instanceof UploadedFile || !is_scalar($plate)) {
                throw ValidationException::withMessages([
                    'vehicle_images' => 'La selección de imágenes de vehículos no es válida.',
                ]);
            }

            $normalizedPlate = mb_strtoupper(trim((string) $plate));
            if (!isset($requiredPlateLookup[$normalizedPlate])) {
                throw ValidationException::withMessages([
                    'vehicle_images' => 'Solo puedes adjuntar imágenes a vehículos finalizados que se van a guardar.',
                ]);
            }
            if (isset($uploadedImagesByPlate[$normalizedPlate])) {
                throw ValidationException::withMessages([
                    'vehicle_images' => 'Solo se permite una imagen por vehículo.',
                ]);
            }

            $imageValidator = Validator::make(
                ['image' => $file],
                ['image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120']],
                [
                    'image.image' => 'El archivo del vehículo debe ser una imagen válida.',
                    'image.mimes' => 'Las imágenes permitidas son JPG, JPEG, PNG o WEBP.',
                    'image.max' => 'Cada imagen de vehículo debe pesar como máximo 5 MB.',
                ]
            );
            if ($imageValidator->fails()) {
                throw ValidationException::withMessages([
                    'vehicle_images' => $imageValidator->errors()->all(),
                ]);
            }

            $uploadedImagesByPlate[$normalizedPlate] = $file;
        }

        $detailRows = DB::table('detalleOperacion')
            ->where('operacion_idoperacion', $operationId)
            ->whereIn('vehiculo_placa', array_keys($requiredPlateLookup))
            ->get(['iddetalleOperacion', 'vehiculo_placa', 'imagen']);
        $existingImagesByPlate = [];
        foreach ($detailRows as $detailRow) {
            $plate = mb_strtoupper(trim((string) $detailRow->vehiculo_placa));
            $path = trim((string) ($detailRow->imagen ?? ''));
            if ($plate !== '' && $path !== '') {
                $existingImagesByPlate[$plate][$path] = true;
            }
        }

        foreach (array_keys($requiredPlateLookup) as $plate) {
            $existingPaths = array_keys($existingImagesByPlate[$plate] ?? []);
            if (count($existingPaths) > 1) {
                throw ValidationException::withMessages([
                    'vehicle_images' => 'Los registros de la placa '.$plate.' tienen imágenes distintas; revisa esos datos antes de continuar.',
                ]);
            }
            if ($existingPaths !== []) {
                if (isset($uploadedImagesByPlate[$plate])) {
                    throw ValidationException::withMessages([
                        'vehicle_images' => 'La placa '.$plate.' ya tiene una imagen guardada y no se puede reemplazar.',
                    ]);
                }

                DB::table('detalleOperacion')
                    ->where('operacion_idoperacion', $operationId)
                    ->where('vehiculo_placa', $plate)
                    ->where(function ($query): void {
                        $query->whereNull('imagen')->orWhere('imagen', '');
                    })
                    ->update(['imagen' => $existingPaths[0]]);
                continue;
            }

            if (!isset($uploadedImagesByPlate[$plate])) {
                throw ValidationException::withMessages([
                    'vehicle_images' => 'Debes cargar una imagen para el vehículo con placa '.$plate.' antes de continuar.',
                ]);
            }
        }

        foreach ($uploadedImagesByPlate as $plate => $file) {
            $filename = 'vehiculo_'.Str::lower(Str::random(24)).'.'.$file->extension();
            $path = $file->storePubliclyAs('gestion', $filename, 'public');
            if (!is_string($path) || $path === '') {
                throw ValidationException::withMessages([
                    'vehicle_images' => 'No se pudo guardar la imagen de la placa '.$plate.'.',
                ]);
            }

            $storedImagePaths[] = $path;
            $updatedRows = DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->where('vehiculo_placa', $plate)
                ->where(function ($query): void {
                    $query->whereNull('imagen')->orWhere('imagen', '');
                })
                ->update(['imagen' => $path]);

            if ($updatedRows === 0) {
                Storage::disk('public')->delete($path);
                array_pop($storedImagePaths);
                throw ValidationException::withMessages([
                    'vehicle_images' => 'No se pudo vincular la imagen con el detalle de la placa '.$plate.'.',
                ]);
            }
        }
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

        $assignmentsByKey = collect($viewData['programmedAssignments'] ?? [])
            ->keyBy(fn (array $assignment): string => (string) ($assignment['completion_key'] ?? ''));

        foreach ($statusUpdates as $assignmentKey => $status) {
            $assignmentKey = (string) $assignmentKey;
            if (!in_array($status, ['1', '2'], true)) {
                throw ValidationException::withMessages([
                    'status' => 'La selección de estado de los servicios no es válida.',
                ]);
            }

            $assignment = $assignmentsByKey->get($assignmentKey);
            if ($assignment) {
                $plate = trim((string) ($assignment['plate'] ?? $assignmentKey));
                $serviceIds = array_values(array_filter(array_map(
                    'intval',
                    (array) ($assignment['service_ids'] ?? [$assignment['service_id'] ?? 0])
                )));
                $detailIds = array_values(array_filter(array_map(
                    'intval',
                    (array) ($assignment['detail_ids'] ?? [])
                )));
                if ($plate === '' || $serviceIds === [] || $detailIds === []) {
                    throw ValidationException::withMessages([
                        'status' => 'La selección de estado de los servicios no es válida.',
                    ]);
                }

                foreach ($serviceIds as $serviceId) {
                    $programacionService->updateServiceAssignmentStatus(
                        $operationId,
                        $serviceId,
                        $plate,
                        $status,
                        $status !== '1',
                        null,
                        $detailIds,
                        preg_match('/^\d+:\d+$/', (string) ($assignment['unit_key'] ?? '')) === 1
                            ? (string) $assignment['unit_key']
                            : null
                    );
                }
                continue;
            }

            [$serviceId, $plate] = array_pad(explode('|', $assignmentKey, 2), 2, '');
            if (!ctype_digit($serviceId) || trim($plate) === '') {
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

    private function blockedEquipmentUnitKeysForVista(
        int $vistaId,
        Collection $reglas,
        array $rowCompletion,
        array $tempData
    ): array {
        if (!in_array($vistaId, [3, 4, 5], true)) {
            return [];
        }

        $unitKeys = $rowCompletion[$vistaId]['keys'] ?? [];
        if ($unitKeys === []) {
            return [];
        }

        $prevVistaId = null;
        $hasVista2Before = false;
        foreach ($reglas as $rule) {
            $ruleVistaId = (int) ($rule->vista_idvista ?? 0);
            if ($ruleVistaId === $vistaId) {
                break;
            }
            if ($ruleVistaId === 2) {
                $hasVista2Before = true;
            }
            if (in_array($ruleVistaId, [1, 2, 3, 4], true)) {
                $prevVistaId = $ruleVistaId;
            }
        }
        if ($vistaId === 5 && $hasVista2Before) {
            $prevVistaId = 2;
        }

        $prevSaved = $prevVistaId !== null && !empty($tempData['row_completion_saved'][$prevVistaId]);
        $prevSelectedLookup = $prevVistaId !== null
            ? array_fill_keys($rowCompletion[$prevVistaId]['selected'] ?? [], true)
            : [];
        $returnedUnits = (array) ($tempData['returned_equipment_units'] ?? []);
        $blocked = [];

        foreach ($unitKeys as $unitKey) {
            $unitKey = (string) $unitKey;
            $returnInfo = (array) ($returnedUnits[$unitKey] ?? []);
            $returnStatus = (string) ($returnInfo['status'] ?? '');
            $returnFromView = (int) ($returnInfo['from_view'] ?? 0);

            if ($returnStatus === 'returned' && !($vistaId === 3 && $returnFromView === 4)) {
                $blocked[$unitKey] = 'Pendiente en Despacho';
                continue;
            }

            if ($prevVistaId !== null && $prevSaved && !isset($prevSelectedLookup[$unitKey])) {
                $blocked[$unitKey] = $prevVistaId === 2
                    ? 'Pendiente en Despacho'
                    : 'Pendiente en Vista ' . $prevVistaId;
            }
        }

        return $blocked;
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
            $assignmentKeys[] = mb_strtoupper($plate);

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
        ?array $selectedUnitKeys = null
    ): array {
        $completeKeys = $this->ticketsService->completeEquipmentUnitKeys($viewData);
        $excludedUnitKeys = array_fill_keys(
            TicketVista6Exclusions::equipmentUnitKeys((array) ($viewData['tempData'] ?? [])),
            true
        );
        $readyNormalizedPlates = array_fill_keys(array_keys($readyPlates), true);
        $selectedUnitLookup = $selectedUnitKeys === null
            ? null
            : array_fill_keys(array_map('strval', $selectedUnitKeys), true);
        $readyKeys = [];
        foreach ($viewData['equipamiento'] ?? [] as $item) {
            $detailId = (string) ($item->iddetalleCotizacion ?? '');
            for ($unitIndex = 0; $unitIndex < (int) ($item->cantidad ?? 0); $unitIndex++) {
                $unitKey = $detailId . ':' . $unitIndex;
                if (!in_array($unitKey, $completeKeys, true)
                    || isset($persistedUnitKeys[$unitKey])
                    || isset($excludedUnitKeys[$unitKey])) {
                    continue;
                }

                $plate = mb_strtoupper(trim((string) ($item->placas_seleccionadas[$unitIndex] ?? '')));
                if ($plate !== ''
                    && isset($readyNormalizedPlates[$plate])
                    && ($selectedUnitLookup === null
                        || isset($selectedUnitLookup[$unitKey])
                        || isset($selectedUnitLookup['plate:' . $plate]))) {
                    $readyKeys[] = $unitKey;
                }
            }
        }

        return $readyKeys;
    }

    private function selectedProgrammedAssignmentUnitKeys(array $viewData, array $selectedRows): array
    {
        $selectedLookup = array_fill_keys(array_map('strval', $selectedRows), true);
        $excludedAssignmentLookup = array_fill_keys(
            array_keys(TicketVista6Exclusions::assignments((array) ($viewData['tempData'] ?? []))),
            true
        );
        $unitKeys = [];
        foreach ($viewData['programmedAssignments'] ?? [] as $assignment) {
            $completionKey = (string) ($assignment['completion_key'] ?? '');
            $plate = mb_strtoupper(trim((string) ($assignment['plate'] ?? '')));
            if ($completionKey !== ''
                && $plate !== ''
                && isset($selectedLookup[$completionKey])
                && !isset($excludedAssignmentLookup[$completionKey])) {
                $unitKey = trim((string) ($assignment['unit_key'] ?? ''));
                $unitKeys[$unitKey !== '' ? $unitKey : 'plate:' . $plate] = true;
            }
        }

        return array_keys($unitKeys);
    }

    private function activeProgrammedAssignmentKeys(?array $rowCompletion, array $persistedKeys): array
    {
        return array_values(array_unique(array_filter(
            array_map(
                'strval',
                (array) ($rowCompletion['displayKeys'] ?? $rowCompletion['keys'] ?? [])
            ),
            fn (string $key): bool => $key !== ''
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
                    $operator = $request->input("operadores.{$detailId}.{$unitIndex}",
                        $tempData['operadores'][$detailId][$unitIndex] ?? $item->operadores_seleccionados[$unitIndex] ?? '');
                    if (trim((string) $operator) === '') {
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
        bool $returnToTicketList = false,
        int $sourceVistaId = 4
    ): RedirectResponse {
        $allowedRows = array_fill_keys(array_map('strval', $rowSnapshot['keys'] ?? []), true);
        $returnedRows = array_values(array_unique(array_map('strval', $returnedRows)));
        if ($returnedRows === [] || array_diff($returnedRows, array_keys($allowedRows)) !== []) {
            $this->releaseTicketViewLock($ticketId, $sourceVistaId, $currentUser);
            return redirect()->back()->withInput()->with('error', 'La selección de filas para devolver no es válida.');
        }

        $targetVistaId = $sourceVistaId === 4 ? 3 : 2;
        $targetRule = $reglas->firstWhere('vista_idvista', $targetVistaId);
        $targetIndex = $targetRule
            ? $reglas->search(fn ($rule) => (int) $rule->idflujoregla === (int) $targetRule->idflujoregla)
            : false;
        if (!$targetRule || $targetIndex === false) {
            $this->releaseTicketViewLock($ticketId, $sourceVistaId, $currentUser);
            return redirect()->back()->withInput()->with('error', 'No existe una Vista ' . $targetVistaId . ' válida para recibir las filas devueltas.');
        }

        foreach ($reglas->slice($targetIndex)->values() as $ruleToReset) {
            $ruleVistaId = (int) $ruleToReset->vista_idvista;
            $activeLock = ResourceLock::status($lockResource, $this->viewLockId($ticketId, $ruleVistaId));
            if ($activeLock && ($activeLock['usuario'] ?? '') !== $currentUser) {
                $this->releaseTicketViewLock($ticketId, $sourceVistaId, $currentUser);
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
            $comment,
            $sourceVistaId,
            $targetVistaId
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
                $sourceVistaId,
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

            foreach (range($targetVistaId, 6) as $vistaId) {
                $completedRows = array_values(array_unique(array_map(
                    'strval',
                    array_filter((array) ($data['row_completion'][$vistaId] ?? []), 'is_scalar')
                )));
                if ($vistaId === $sourceVistaId) {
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
                    'from_view' => $sourceVistaId,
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
                        ? 'Filas devueltas desde Vista ' . $sourceVistaId . ': ' . count($returnedRows)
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
        $this->releaseTicketViewLock($ticketId, $sourceVistaId, $currentUser);
        $this->publishResourceEvent('ticket', (string) $ticketId, 'updated', [
            'action' => 'return_rows',
            'vistaId' => $sourceVistaId,
            'rows' => $returnedRows,
        ]);

        if ($returnToTicketList) {
            $targetLabel = $targetVistaId === 3 ? 'Vista 3' : 'Despacho';
            return redirect()->route('modules.tickets', $returnQuery)
                ->with('success', count($returnedRows) . ' devueltos a ' . $targetLabel . '; la gestión quedó pendiente en el tablero.');
        }

        $canAttendTarget = $ctx['isAdmin']
            || in_array($targetVistaId, $ctx['allowedVistaIds'], true);
        if ($canAttendTarget) {
            $targetLabel = $targetVistaId === 3 ? 'Vista 3' : 'Despacho';
            return redirect()->route('modules.tickets.show.vista', [
                'ticketId' => $ticketId,
                'vistaId' => $targetVistaId,
            ] + $returnQuery + ['partial' => '1'])
                ->with('success', count($returnedRows) . ' fila(s) devuelta(s) a ' . $targetLabel . ' para su corrección.');
        }

        $returnedCount = count($returnedRows);
        $deviceLabel = $returnedCount === 1 ? 'dispositivo' : 'dispositivos';
        $returnedLabel = $returnedCount === 1 ? 'devuelto' : 'devueltos';

        return redirect()->route('modules.tickets', $returnQuery)
            ->with('success', $returnedCount . ' ' . $deviceLabel . ' ' . $returnedLabel . ' ; quedaron pendientes para el usuario autorizado.');
    }

    private function canFinalizeTicket(
        int $ticketId,
        Collection $rules,
        array $progress,
        array $viewData
    ): bool {
        if (($viewData['operationFlow'] ?? null) === 'accessory_installation') {
            return TicketFlowProgress::arePreviousRulesComplete($rules->last() ?? (object) [], $rules, $progress)
                && $this->ticketsService->canAdvanceView(13, $viewData)
                && DB::table('operacion')->where('ticket_idticket', $ticketId)->exists();
        }

        $lastRule = $rules->last();
        if (!$lastRule
            || !TicketFlowProgress::arePreviousRulesComplete($lastRule, $rules, $progress)
            || !$this->ticketsService->canAdvanceView(7, $viewData)) {
            return false;
        }

        $tempData = is_array($viewData['tempData'] ?? null) ? $viewData['tempData'] : [];
        $persisted = array_fill_keys(array_keys((array) ($tempData['persisted_units'] ?? [])), true);
        $excludedUnitKeys = array_fill_keys(
            TicketVista6Exclusions::equipmentUnitKeys($tempData),
            true
        );
        foreach ($this->expectedEquipmentUnitKeys($viewData) as $unitKey) {
            if (!isset($persisted[$unitKey]) && !isset($excludedUnitKeys[$unitKey])) {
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

        if ($vistaId === 5) {
            $fields = array_values(array_unique(array_merge($fields, ['credenciales'])));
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

        foreach (['imeis', 'component_imeis', 'placas', 'numeros', 'operadores', 'planes', 'credenciales'] as $field) {
            if ($hasAllowedChange(
                $request->input($field, []),
                $storedTempData[$field] ?? [],
                in_array($field, $editablePartialFields, true)
            )) {
                return true;
            }
        }

        $vistaId = (int) $request->input('current_vista_id', 0);
        if (in_array($vistaId, [9, 11], true)) {
            $selectedPlates = $request->input('operation_13_selected_plates', []);
            if (!is_array($selectedPlates)) {
                return false;
            }
            $normalizePlates = static fn (array $plates): array => array_values(array_unique(array_filter(
                array_map(
                    static fn ($plate): string => is_scalar($plate)
                        ? mb_strtoupper(trim((string) $plate))
                        : '',
                    $plates
                )
            )));
            $submittedPlates = $normalizePlates($selectedPlates);
            $storedPlates = $normalizePlates((array) data_get(
                $storedTempData,
                'operation_' . TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID . '.view_' . $vistaId . '.selected_vehicle_plates',
                []
            ));
            if (array_diff($submittedPlates, $storedPlates) !== []) {
                return true;
            }
        }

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

        foreach (['imeis', 'component_imeis', 'placas', 'numeros', 'operadores', 'planes', 'credenciales'] as $field) {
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
        $hasAccessoryInstallationView = (int) ($ticket->tipoOperacion_idtipoOperacion ?? 0)
            === TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID
            && in_array(8, $viewIds, true);
        if ($equipmentViewIds === [] && !in_array(6, $viewIds, true) && !$hasAccessoryInstallationView) {
            return [];
        }

        if (empty($ticket->pedidoReferencia)) {
            return [];
        }

        $tempData = $this->decodeTicketTempData($ticket);
        $niaAssignments = (array) data_get(
            $tempData,
            'operation_' . TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID . '.view_8.assignments',
            []
        );
        $hasNiaAssignments = $hasAccessoryInstallationView && $niaAssignments !== [];
        $persistedUnitKeys = array_fill_keys(array_keys((array) ($tempData['persisted_units'] ?? [])), true);
        $hasPersistedUnits = !empty($tempData['persisted_units']);
        $hasSavedRows = collect($viewIds)->contains(
            fn (int $vistaId): bool => !empty($tempData['row_completion_saved'][$vistaId])
        );
        $hasAssignmentData = collect(['imeis', 'component_imeis', 'placas', 'numeros', 'planes'])
            ->contains(fn (string $field): bool => !empty($tempData[$field]));
        if (!$includeDefaults
            && !$hasSavedRows
            && !$hasAssignmentData
            && !$hasNiaAssignments
            && !($hasPersistedUnits && in_array(6, $viewIds, true))) {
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
        $pendingProgrammedKeys = [];
        $completeProgrammedKeys = [];
        $legacyProgrammedKeyMap = [];
        $excludedProgrammedKeys = array_fill_keys(
            array_keys(TicketVista6Exclusions::assignments($tempData)),
            true
        );
        $programmedAssignmentsByKey = [];
        if (in_array(6, $viewIds, true)) {
            $programmedData = $this->ticketsService->buildShowExtraData($ticket, 6, $ticketId);
            $fuelCsvService = app(TicketFuelCsvService::class);
            $fuelRequirements = $fuelCsvService->requirements($programmedData);
            $fuelCsvFiles = $fuelCsvService->availableFiles($ticketId, $fuelRequirements, $tempData);
            $fuelCsvPendingPlates = array_fill_keys(
                array_keys($fuelCsvService->platesMissingCsv($fuelRequirements, $fuelCsvFiles)),
                true
            );
            foreach ($programmedData['programmedAssignments'] ?? [] as $assignment) {
                $key = (string) ($assignment['completion_key'] ?? '');
                if ($key === '') {
                    continue;
                }
                $programmedKeys[] = $key;
                $programmedAssignmentsByKey[$key] = $assignment;
                $plateKey = mb_strtoupper(trim((string) ($assignment['plate'] ?? '')));
                if ($plateKey !== '') {
                    $legacyProgrammedKeyMap[$plateKey][] = $key;
                    foreach ((array) ($assignment['service_ids'] ?? []) as $serviceId) {
                        $legacyProgrammedKeyMap[(string) $serviceId . '|' . $plateKey][] = $key;
                    }
                }
                if ((string) ($assignment['status'] ?? '') === 'Finalizado'
                    && !isset($fuelCsvPendingPlates[$plateKey])) {
                    $completeProgrammedKeys[] = $key;
                }
            }
            $legacyPersistedProgrammedKeys = array_fill_keys(
                $this->persistedProgrammedAssignmentKeys($tempData),
                true
            );
            $persistedProgrammedKeys = [];
            foreach ($programmedAssignmentsByKey as $key => $assignment) {
                $unitKey = (string) ($assignment['unit_key'] ?? '');
                $plateKey = mb_strtoupper(trim((string) ($assignment['plate'] ?? '')));
                $isPersisted = $unitKey !== ''
                    ? isset($persistedUnitKeys[$unitKey])
                    : isset($legacyPersistedProgrammedKeys[$key]) || isset($legacyPersistedProgrammedKeys[$plateKey]);
                if ($isPersisted) {
                    $persistedProgrammedKeys[$key] = true;
                }
            }
            $pendingProgrammedKeys = array_values(array_filter(
                $programmedKeys,
                fn (string $key): bool => !isset($persistedProgrammedKeys[$key])
            ));
            $completeProgrammedKeys = array_values(array_filter(
                $completeProgrammedKeys,
                fn (string $key): bool => !isset($persistedProgrammedKeys[$key])
            ));
        }

        $snapshots = [];
        if ($hasAccessoryInstallationView && $niaAssignments !== []) {
            $niaRows = collect($niaAssignments)
                ->filter(fn ($assignment) => is_array($assignment)
                    && trim((string) ($assignment['vehicle_plate'] ?? '')) !== '')
                ->values();
            $allKeys = $niaRows
                ->map(fn ($assignment) => mb_strtoupper(trim((string) $assignment['vehicle_plate'])))
                ->unique()
                ->values()
                ->all();
            $processedKeys = $niaRows
                ->filter(fn ($assignment) => !empty($assignment['processed']))
                ->map(fn ($assignment) => mb_strtoupper(trim((string) $assignment['vehicle_plate'])))
                ->unique()
                ->values()
                ->all();
            $readyKeys = $niaRows
                ->filter(fn ($assignment) => !empty($assignment['ready'])
                    || !empty($assignment['processed']))
                ->map(fn ($assignment) => mb_strtoupper(trim((string) $assignment['vehicle_plate'])))
                ->unique()
                ->values()
                ->all();
            $completedKeys = collect($readyKeys)
                ->merge($processedKeys)
                ->unique()
                ->values()
                ->all();
            $snapshots[8] = [
                'keys' => $allKeys,
                'displayKeys' => $allKeys,
                'completedKeys' => $completedKeys,
                'selected' => $completedKeys,
                'saved' => true,
                'total' => count($allKeys),
                'completed' => count($completedKeys),
                'persistedCompleted' => count($processedKeys),
                'missing' => max(0, count($allKeys) - count($completedKeys)),
            ];
        }
        $selectedEquipmentKeysByVista = [];
        foreach (array_unique($viewIds) as $vistaId) {
            if ($vistaId === 6) {
                $expected = $pendingProgrammedKeys;
                $defaultSelected = $completeProgrammedKeys;
            } elseif (in_array($vistaId, [1, 2, 3, 4, 5], true)) {
                $expected = $equipmentKeys;
                $defaultSelected = $vistaId === 5
                    ? []
                    : array_values(array_intersect($expected, $completeEquipmentKeys));
            } else {
                continue;
            }

            $isSaved = !empty($tempData['row_completion_saved'][$vistaId]);
            $rawSelected = $isSaved
                ? (array) ($tempData['row_completion'][$vistaId] ?? [])
                : $defaultSelected;
            if ($vistaId === 6) {
                $rawSelected = array_merge(
                    $rawSelected,
                    array_keys($excludedProgrammedKeys)
                );
            }
            $rawSelected = array_values(array_unique(array_filter(
                array_map('strval', array_filter($rawSelected, 'is_scalar'))
            )));
            if ($vistaId === 6) {
                $normalizedSelected = [];
                foreach ($rawSelected as $key) {
                    if (isset($programmedAssignmentsByKey[$key])) {
                        $normalizedSelected[] = $key;
                    } else {
                        $normalizedSelected = array_merge(
                            $normalizedSelected,
                            $legacyProgrammedKeyMap[$key] ?? []
                        );
                    }
                }
                $rawSelected = array_values(array_unique($normalizedSelected));
            }
            $persistedCompleted = $vistaId === 6
                ? count(array_intersect($programmedKeys, array_keys($persistedProgrammedKeys)))
                : ($isSaved
                    ? count(array_intersect($rawSelected, array_keys($persistedUnitKeys)))
                    : 0);
            $expectedLookup = array_fill_keys($expected, true);
            $selected = array_values(array_unique(array_filter(
                $rawSelected,
                fn (string $key): bool => isset($expectedLookup[$key])
            )));
            $pendingRows = [];
            if ($vistaId === 5) {
                $pendingRows = $tempData['row_completion_pending'][5] ?? [];
                $pendingRows = is_array($pendingRows) ? $pendingRows : [];
                $pendingRows = array_values(array_unique(array_filter(
                    array_map('strval', array_filter($pendingRows, 'is_scalar')),
                    fn (string $key): bool => isset($expectedLookup[$key])
                )));
            }
            if (in_array($vistaId, [1, 2, 3, 4, 5], true)) {
                $selectedEquipmentKeysByVista[$vistaId] = $selected;
            }
            $completed = count($selected);
            $total = count($expected);
            $snapshots[$vistaId] = [
                'keys' => $expected,
                'displayKeys' => $vistaId === 6 ? $programmedKeys : $expected,
                'completedKeys' => $defaultSelected,
                'selected' => $selected,
                'saved' => $isSaved,
                'total' => $total,
                'completed' => $completed,
                'persistedCompleted' => $persistedCompleted,
                'missing' => max(0, $total - $completed),
                'pending' => count($pendingRows),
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
                    if (isset($programmedAssignmentsByKey[$unitKey])) {
                        $eligibleProgrammedKeys[$unitKey] = true;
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
                if (($snapshot['completed'] > 0 || $snapshot['persistedCompleted'] > 0)
                    && $snapshot['missing'] > 0) {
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
                $progress[(int) $rule->idflujoregla] = $snapshot['saved']
                    && (TicketFlowProgress::hasCompletedRows($snapshot)
                        || ($vistaId === 5 && (int) ($snapshot['pending'] ?? 0) > 0))
                    ? 'parcial'
                    : self::HISTORIAL_RESULT_PENDIENTE;
            }
        }

        return $progress;
    }

    private function applyAccessoryInstallationPartialProgress(
        array $progress,
        Collection $reglas,
        array $tempData,
        object $ticket
    ): array {
        if ((int) ($ticket->tipoOperacion_idtipoOperacion ?? 0)
            !== TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID) {
            return $progress;
        }

        $operationKey = 'operation_' . TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID;
        $assignments = data_get($tempData, $operationKey . '.view_8.assignments', []);
        if (!is_array($assignments)) {
            return $progress;
        }

        $normalizePlates = static fn (array $plates): array => array_values(array_unique(array_filter(
            array_map(
                static fn ($plate): string => is_scalar($plate)
                    ? mb_strtoupper(trim((string) $plate))
                    : '',
                $plates
            )
        )));
        $readyPendingAssignments = collect($assignments)
            ->filter(fn ($assignment): bool => is_array($assignment)
                && !empty($assignment['ready'])
                && empty($assignment['processed'])
                && trim((string) ($assignment['vehicle_plate'] ?? '')) !== '')
            ->values();

        foreach ([9, 11] as $vistaId) {
            $rule = $reglas->firstWhere('vista_idvista', $vistaId);
            if (!$rule) {
                continue;
            }

            $eligibleAssignments = $readyPendingAssignments;
            if ($vistaId === 11) {
                $sourcePlates = $normalizePlates((array) data_get(
                    $tempData,
                    $operationKey . '.view_10.selected_vehicle_plates',
                    []
                ));
                $sourcePlateLookup = array_fill_keys($sourcePlates, true);
                $eligibleAssignments = $eligibleAssignments->filter(fn ($assignment): bool =>
                    isset($sourcePlateLookup[
                        mb_strtoupper(trim((string) $assignment['vehicle_plate']))
                    ])
                );
            }

            $eligiblePlates = $normalizePlates($eligibleAssignments
                ->pluck('vehicle_plate')
                ->all());
            if ($eligiblePlates === []) {
                continue;
            }

            $selectedPlates = $normalizePlates((array) data_get(
                $tempData,
                $operationKey . '.view_' . $vistaId . '.selected_vehicle_plates',
                []
            ));
            $selectedCount = count(array_intersect($eligiblePlates, $selectedPlates));
            if ($selectedCount > 0 && $selectedCount < count($eligiblePlates)) {
                $progress[(int) $rule->idflujoregla] = 'parcial';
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
            ->map(function ($rows): string {
                $latest = $rows->last();
                return (string) $latest->resultado === 'pendiente'
                    && str_starts_with(trim((string) ($latest->detalle ?? '')), 'Avance parcial:')
                    ? 'parcial'
                    : (string) $latest->resultado;
            })
            ->all();

        if ($ticket !== null) {
            $progress = $this->applyRowCompletionProgress(
                $progress,
                $reglas,
                $this->rowCompletionSnapshots($ticket, $ticketId, $reglas),
                $this->pendingPartialEquipmentMissingCount($ticket)
            );
            $progress = $this->applyAccessoryInstallationPartialProgress(
                $progress,
                $reglas,
                $this->decodeTicketTempData($ticket),
                $ticket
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

    private function resolveTemporaryTicketContactReference(
        string $contactId,
        array $tempData,
        array $allowedContactTypes
    ): ?string {
        if (!preg_match('/^tmp_[0-9a-f-]{36}$/i', $contactId)) {
            return null;
        }

        $persistedContacts = is_array($tempData['contactos_temporales_persistidos'] ?? null)
            ? $tempData['contactos_temporales_persistidos']
            : [];
        if (isset($persistedContacts[$contactId]) && ctype_digit((string) $persistedContacts[$contactId])) {
            return (string) $persistedContacts[$contactId];
        }

        foreach ((array) ($tempData['contactos_temporales'] ?? []) as $contact) {
            if (!is_array($contact) || (string) ($contact['tempId'] ?? '') !== $contactId) {
                continue;
            }

            $typeId = (int) ($contact['tipoContacto_idtipoContacto'] ?? 0);
            if (in_array('*', $allowedContactTypes, true) || in_array($typeId, $allowedContactTypes, true)) {
                return $contactId;
            }

            return null;
        }

        return null;
    }

    private function persistTemporaryTicketContacts(
        int $ticketId,
        object $ticket,
        array $tempData,
        string $currentUser
    ): array {
        $draftContacts = collect($tempData['contactos_temporales'] ?? [])
            ->filter(fn ($contact) => is_array($contact) && !empty($contact['tempId']))
            ->unique(fn (array $contact) => (string) $contact['tempId'])
            ->values()
            ->all();
        $persistedContacts = is_array($tempData['contactos_temporales_persistidos'] ?? null)
            ? $tempData['contactos_temporales_persistidos']
            : [];
        $pendingContacts = array_values(array_filter(
            $draftContacts,
            fn (array $contact): bool => !isset($persistedContacts[(string) $contact['tempId']])
        ));

        if ($pendingContacts !== []) {
            $clientId = $this->resolveTicketClienteId($ticket);
            if (!$clientId) {
                throw new \RuntimeException('No se encontró el cliente para guardar los contactos temporales.');
            }

            $selectedContactId = is_scalar($tempData['contacto_general_id'] ?? null)
                ? (string) $tempData['contacto_general_id']
                : null;
            $newMappings = $this->clienteService->insertContactosTemporales(
                $clientId,
                json_encode($pendingContacts, JSON_UNESCAPED_UNICODE),
                $selectedContactId,
                $this->clienteService->getAllowedContactTypes($currentUser)
            );
            $persistedContacts = array_merge($persistedContacts, $newMappings);
            if ($selectedContactId !== null) {
                $tempData['contacto_general_id'] = $selectedContactId;
            }
        }

        if ($persistedContacts === []) {
            return $tempData;
        }

        $tempData = $this->replaceTemporaryTicketContactReferences($tempData, $persistedContacts);
        $tempData['contactos_temporales_persistidos'] = $persistedContacts;
        $tempData['contactos_temporales'] = [];

        $generalContactId = trim((string) ($tempData['contacto_general_id'] ?? ''));
        DB::table('ticket')
            ->where('idticket', $ticketId)
            ->update([
                'contacto_idcontacto' => ctype_digit($generalContactId)
                    ? (int) $generalContactId
                    : null,
                'temp_data' => json_encode($tempData, JSON_UNESCAPED_UNICODE),
            ]);

        return $tempData;
    }

    private function replaceTemporaryTicketContactReferences(array $data, array $mappings): array
    {
        foreach ($data as $key => $value) {
            if (in_array($key, ['contactos_temporales', 'contactos_temporales_persistidos'], true)) {
                continue;
            }
            if (is_array($value)) {
                $data[$key] = $this->replaceTemporaryTicketContactReferences($value, $mappings);
                continue;
            }
            if (is_scalar($value) && isset($mappings[(string) $value])) {
                $data[$key] = (string) $mappings[(string) $value];
            }
        }

        return $data;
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

    private function resolveNextNotificationRule(
        int $ticketId,
        object $currentRule,
        Collection $reglas
    ): ?object {
        $nextRule = $this->resolveNextRule($currentRule, $reglas);
        if (!$nextRule) {
            return null;
        }

        $progress = $this->getRuleProgress($ticketId, $reglas);
        if (TicketFlowProgress::isComplete($nextRule, $progress)) {
            return null;
        }

        $nextVistaId = (int) $nextRule->vista_idvista;
        if ($nextVistaId >= 9 && $nextVistaId <= 13) {
            $ticket = DB::table('ticket')->where('idticket', $ticketId)->first();
            if ($ticket
                && (int) $ticket->tipoOperacion_idtipoOperacion === TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID) {
                return $this->isViewEligibleForTicket($nextRule, $reglas, $progress, $ticket, $ticketId)
                    ? $nextRule
                    : null;
            }
        }

        if (!TicketFlowProgress::isEligible($nextRule, $reglas, $progress)) {
            if (!in_array((int) $nextRule->vista_idvista, [6, 7], true)) {
                return null;
            }

            $ticket = DB::table('ticket')->where('idticket', $ticketId)->first();
            if (!$ticket
                || !$this->isViewEligibleForTicket($nextRule, $reglas, $progress, $ticket, $ticketId)) {
                return null;
            }
        }

        return $nextRule;
    }

    /**
     * @return array<int,string>
     */
    private function notifyTicketViewUsers(int $ticketId, int $vistaId, string $vistaName): array
    {
        $notification = $this->ticketViewNotificationService->notifyUsersForView(
            $ticketId,
            $vistaId,
            $vistaName
        );

        foreach ($notification['users'] as $username) {
            $this->publishResourceEvent('notification', $username, 'created', [
                'message' => $notification['payload']['mensaje'],
                'ticketId' => $ticketId,
                'vistaId' => $vistaId,
                'url' => $notification['payload']['url'],
            ]);
        }

        return $notification['users'];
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
        if ($nextVistaId >= 9 && $nextVistaId <= 13) {
            $ticket = DB::table('ticket')->where('idticket', $ticketId)->first();
            if ($ticket
                && (int) $ticket->tipoOperacion_idtipoOperacion === TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID) {
                return $this->isViewEligibleForTicket($nextRule, $reglas, $progress, $ticket, $ticketId)
                    ? $nextRule
                    : null;
            }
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
        $vistaId = (int) $rule->vista_idvista;
        if ((int) ($ticket->tipoOperacion_idtipoOperacion ?? 0)
            === TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID
            && in_array($vistaId, [9, 11], true)) {
            return true;
        }

        if ((int) ($ticket->tipoOperacion_idtipoOperacion ?? 0)
            === TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID
            && $vistaId >= 9
            && $vistaId <= 13) {
            $tempData = $this->decodeTicketTempData($ticket);
            $assignments = data_get(
                $tempData,
                'operation_' . TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID . '.view_8.assignments',
                []
            );
            $readyAssignments = collect(is_array($assignments) ? $assignments : [])
                ->contains(fn ($assignment): bool => is_array($assignment)
                    && !empty($assignment['ready'])
                    && empty($assignment['processed'])
                    && !empty($assignment['selected_items']));

            return TicketFlowProgress::isAccessoryInstallationEligible(
                $rule,
                $reglas,
                $progress,
                $readyAssignments
            );
        }

        $vistaId = (int) $rule->vista_idvista;
        if ($vistaId === 6) {
            $vista5Rule = $reglas->firstWhere('vista_idvista', 5);
            $vista4Rule = $reglas->firstWhere('vista_idvista', 4);
            $vista5Progress = $vista5Rule
                ? ($progress[(int) $vista5Rule->idflujoregla] ?? null)
                : null;
            $vista4Progress = $vista4Rule
                ? ($progress[(int) $vista4Rule->idflujoregla] ?? null)
                : null;
            $vista5Started = in_array($vista5Progress, ['completado', 'finalizado', 'parcial'], true);
            $vista4Started = in_array($vista4Progress, ['completado', 'finalizado', 'parcial'], true);
            if (!$vista5Started
                || !$vista4Started
                || ($vista5Progress === 'parcial' && $vista4Progress === 'parcial')) {
                return false;
            }
        }

        if (TicketFlowProgress::isEligible($rule, $reglas, $progress)) {
            return true;
        }

        $tempData = $this->decodeTicketTempData($ticket);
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

    /**
     * Apply vehicle choices only for Vista 6 rows the operator is confirming.
     *
     * @param array<string, mixed> $tempData
     * @param array<string, mixed> $viewData
     * @return array<string, mixed>
     */
    private function applyConfirmedVista6VehicleChanges(
        Request $request,
        int $ticketId,
        object $ticket,
        array $tempData,
        array &$viewData
    ): array {
        $changes = $request->input('vista6_vehicle_changes', []);
        if (!is_array($changes) || $changes === []) {
            return $tempData;
        }

        $assignmentsByUnit = [];
        foreach ($viewData['programmedAssignments'] ?? [] as $assignment) {
            $unitKey = (string) ($assignment['unit_key'] ?? '');
            if ($unitKey !== '') {
                $assignmentsByUnit[$unitKey] = $assignment;
            }
        }
        $selectedRows = array_map('strval', (array) $request->input('row_completion.6', []));
        $statuses = $request->input('assignment_status', []);
        if (!is_array($statuses)) {
            $statuses = [];
        }
        $operationId = (int) data_get($viewData, 'programmedOperation.id', 0);
        $allowedClientIds = $this->allowedVehicleClientIdsForTicket($ticket);
        $vehicles = is_array($tempData['vehiculos'] ?? null) ? array_values($tempData['vehiculos']) : [];

        foreach ($changes as $unitKey => $change) {
            $unitKey = (string) $unitKey;
            if (!is_array($change)
                || !preg_match('/^\d+:\d+$/', $unitKey)
                || !isset($assignmentsByUnit[$unitKey])) {
                throw ValidationException::withMessages([
                    'vehicle' => 'La selección de vehículo no corresponde a una unidad válida.',
                ]);
            }

            $assignment = $assignmentsByUnit[$unitKey];
            $completionKey = (string) ($assignment['completion_key'] ?? '');
            $previousPlate = mb_strtoupper(trim((string) ($change['previous_plate'] ?? '')), 'UTF-8');
            $plate = mb_strtoupper(trim((string) ($change['plate'] ?? '')), 'UTF-8');
            $type = (string) ($change['type'] ?? '');
            if ($completionKey === ''
                || !in_array($completionKey, $selectedRows, true)
                || (string) ($statuses[$completionKey] ?? '') !== '2'
                || $previousPlate === ''
                || $plate === ''
                || mb_strlen($plate, 'UTF-8') > 20
                || mb_strtoupper(trim((string) ($assignment['plate'] ?? '')), 'UTF-8') !== $previousPlate
                || $plate === $previousPlate && $type !== 'temporary') {
                throw ValidationException::withMessages([
                    'vehicle' => 'Confirma la fila como Finalizada antes de guardar el cambio de vehículo.',
                ]);
            }

            [$equipmentId, $unitIndex] = explode(':', $unitKey, 2);
            if (mb_strtoupper(trim((string) ($tempData['placas'][$equipmentId][$unitIndex] ?? '')), 'UTF-8')
                !== $previousPlate) {
                throw ValidationException::withMessages([
                    'vehicle' => 'La unidad cambió desde que abriste Vista 6. Actualiza la página e inténtalo nuevamente.',
                ]);
            }

            $detailIds = array_values(array_unique(array_filter(array_map(
                'intval',
                (array) ($assignment['detail_ids'] ?? [])
            ), fn (int $id): bool => $id > 0)));
            $unitServiceIds = [];
            foreach ((array) ($tempData['planes'][$equipmentId][$unitIndex] ?? []) as $assignedService) {
                [$serviceId] = array_pad(explode('_', (string) $assignedService, 2), 2, '');
                if ($serviceId !== '' && ctype_digit($serviceId)) {
                    $unitServiceIds[] = (int) $serviceId;
                }
            }
            if ($operationId <= 0 || $detailIds === [] || $unitServiceIds === []) {
                throw ValidationException::withMessages([
                    'vehicle' => 'No se pudo identificar la programación de esta unidad.',
                ]);
            }

            $details = DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->whereIn('iddetalleOperacion', $detailIds)
                ->whereRaw('UPPER(TRIM(vehiculo_placa)) = ?', [$previousPlate])
                ->get(['iddetalleOperacion', 'detalleCotizacion_iddetalleCotizacion']);
            if ($details->count() !== count($detailIds)
                || $details->contains(fn ($detail): bool => !in_array(
                    (int) $detail->detalleCotizacion_iddetalleCotizacion,
                    $unitServiceIds,
                    true
                ))) {
                throw ValidationException::withMessages([
                    'vehicle' => 'La asignación cambió desde que abriste Vista 6. Actualiza la página e inténtalo nuevamente.',
                ]);
            }

            if ($type === 'existing') {
                $vehicle = DB::table('vehiculo')
                    ->whereRaw('UPPER(TRIM(placa)) = ?', [$plate])
                    ->whereIn('cliente_idcliente', $allowedClientIds)
                    ->first();
                if (!$vehicle) {
                    throw ValidationException::withMessages([
                        'vehicle' => 'Solo puedes seleccionar un vehículo existente de esta cotización o de su grupo.',
                    ]);
                }
                $vehicleData = (array) $vehicle;
            } elseif ($type === 'temporary') {
                $validated = Validator::make($change, [
                    'cliente_idcliente' => ['required', 'string', 'max:20', 'exists:cliente,idcliente'],
                    'tipoUnidad_idtable1' => ['required', 'exists:tipovehiculo,idtipoVehiculo'],
                    'anio' => ['nullable', 'integer', 'min:1900', 'max:2100'],
                    'marca' => ['nullable', 'string', 'max:100'],
                    'modelo' => ['nullable', 'string', 'max:100'],
                    'color' => ['nullable', 'string', 'max:100'],
                    'tracto' => ['nullable', 'in:Si,No'],
                ])->validate();
                if (!in_array((string) $validated['cliente_idcliente'], $allowedClientIds, true)) {
                    throw ValidationException::withMessages([
                        'vehicle' => 'Selecciona el cliente de esta cotización o uno de su grupo.',
                    ]);
                }
                if (!collect($vehicles)->contains(fn ($vehicle): bool => is_array($vehicle)
                    && mb_strtoupper(trim((string) ($vehicle['placa'] ?? '')), 'UTF-8') === $previousPlate)) {
                    throw ValidationException::withMessages([
                        'vehicle' => 'Solo puedes editar una placa temporal de esta gestión.',
                    ]);
                }
                if ($plate !== $previousPlate
                    && (DB::table('vehiculo')->whereRaw('UPPER(TRIM(placa)) = ?', [$plate])->exists()
                        || isset(TicketTempDataReservations::reservedPlates($ticketId)[$plate])
                        || collect($vehicles)->contains(fn ($vehicle): bool => is_array($vehicle)
                            && mb_strtoupper(trim((string) ($vehicle['placa'] ?? '')), 'UTF-8') === $plate))) {
                    throw ValidationException::withMessages([
                        'vehicle' => 'La placa ya está registrada o reservada en otra gestión.',
                    ]);
                }
                $vehicleData = [
                    'placa' => $plate,
                    'cliente_idcliente' => (string) $validated['cliente_idcliente'],
                    'tipoUnidad_idtable1' => $validated['tipoUnidad_idtable1'],
                    'anio' => $validated['anio'] ?? null,
                    'marca' => $validated['marca'] ?? null,
                    'modelo' => $validated['modelo'] ?? null,
                    'color' => $validated['color'] ?? null,
                    'tracto' => $validated['tracto'] ?? null,
                ];
            } else {
                throw ValidationException::withMessages([
                    'vehicle' => 'El tipo de cambio de vehículo no es válido.',
                ]);
            }

            DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->whereIn('iddetalleOperacion', $detailIds)
                ->update(['vehiculo_placa' => $plate]);
            $tempData['placas'][$equipmentId][$unitIndex] = $plate;

            $oldPlateStillUsed = collect((array) ($tempData['placas'] ?? []))
                ->flatten()
                ->contains(fn ($unitPlate): bool => is_scalar($unitPlate)
                    && mb_strtoupper(trim((string) $unitPlate), 'UTF-8') === $previousPlate)
                || DB::table('detalleOperacion')
                    ->where('operacion_idoperacion', $operationId)
                    ->whereRaw('UPPER(TRIM(vehiculo_placa)) = ?', [$previousPlate])
                    ->exists();
            if ($type === 'temporary') {
                $vehicleIndex = null;
                foreach ($vehicles as $index => $temporaryVehicle) {
                    if (is_array($temporaryVehicle)
                        && mb_strtoupper(trim((string) ($temporaryVehicle['placa'] ?? '')), 'UTF-8') === $previousPlate) {
                        $vehicleIndex = $index;
                        break;
                    }
                }
                if ($vehicleIndex === null) {
                    throw ValidationException::withMessages([
                        'vehicle' => 'No se encontró el vehículo temporal que intentas editar.',
                    ]);
                }
                if ($oldPlateStillUsed && $plate !== $previousPlate) {
                    $vehicles[] = $vehicleData;
                } else {
                    $vehicles[$vehicleIndex] = array_replace($vehicles[$vehicleIndex], $vehicleData);
                }
            } elseif (!$oldPlateStillUsed) {
                $vehicles = array_values(array_filter(
                    $vehicles,
                    fn ($vehicle): bool => !is_array($vehicle)
                        || mb_strtoupper(trim((string) ($vehicle['placa'] ?? '')), 'UTF-8') !== $previousPlate
                ));
            }
            $tempData['vehiculos'] = array_values($vehicles);

            foreach ($viewData['programmedAssignments'] as &$viewAssignment) {
                if ((string) ($viewAssignment['unit_key'] ?? '') === $unitKey) {
                    $viewAssignment['plate'] = $plate;
                    $viewAssignment['vehicle_brand'] = (string) ($vehicleData['marca'] ?? '');
                    $viewAssignment['vehicle_model'] = (string) ($vehicleData['modelo'] ?? '');
                }
            }
            unset($viewAssignment);
            foreach ($viewData['equipamiento'] ?? [] as $equipment) {
                if ((string) ($equipment->iddetalleCotizacion ?? '') === $equipmentId
                    && isset($equipment->placas_seleccionadas[$unitIndex])) {
                    $equipment->placas_seleccionadas[$unitIndex] = $plate;
                }
            }
        }

        $viewData['tempData'] = $tempData;
        DB::table('ticket')
            ->where('idticket', $ticketId)
            ->update(['temp_data' => json_encode($tempData, JSON_UNESCAPED_UNICODE)]);

        return $tempData;
    }

    public function updateTemporaryVehicle(Request $request, int $ticketId): JsonResponse
    {
        $authData = $request->session()->get('erp_auth', []);
        $context = $this->ticketsService->resolveAuthContext($authData);
        if (!$context['isAdmin']
            && (!$context['canAttendTickets'] || !in_array(6, $context['allowedVistaIds'], true))) {
            abort(403, 'No tienes permiso para modificar la Vista 6.');
        }

        $ticket = DB::table('ticket')->where('idticket', $ticketId)->first();
        if (!$ticket) {
            return response()->json(['success' => false, 'message' => 'Ticket no encontrado.'], 404);
        }
        if (in_array(mb_strtolower(trim((string) ($ticket->estado ?? ''))), ['resuelto', 'cancelado', 'anulado'], true)) {
            return response()->json(['success' => false, 'message' => 'Esta gestión ya está finalizada.'], 409);
        }

        $lock = ResourceLock::status('ticket.vista', $this->viewLockId($ticketId, 6));
        if (!$lock || ($lock['usuario'] ?? '') !== $context['currentUser']) {
            return response()->json([
                'success' => false,
                'message' => 'Debes tener abierta la Vista 6 para editar el vehículo temporal.',
            ], 409);
        }

        $validated = $request->validate([
            'placa_anterior' => ['required', 'string', 'max:20'],
            'placa' => ['required', 'string', 'max:20'],
            'cliente_idcliente' => ['required', 'string', 'max:20', 'exists:cliente,idcliente'],
            'tipoUnidad_idtable1' => ['required', 'exists:tipovehiculo,idtipoVehiculo'],
            'anio' => ['nullable', 'integer', 'min:1900', 'max:2100'],
            'marca' => ['nullable', 'string', 'max:100'],
            'modelo' => ['nullable', 'string', 'max:100'],
            'color' => ['nullable', 'string', 'max:100'],
            'tracto' => ['nullable', 'in:Si,No'],
        ]);
        $previousPlate = mb_strtoupper(trim($validated['placa_anterior']), 'UTF-8');
        $plate = mb_strtoupper(trim($validated['placa']), 'UTF-8');
        if ($plate === '') {
            return response()->json(['success' => false, 'message' => 'La placa es obligatoria.'], 422);
        }
        if (!in_array(
            (string) $validated['cliente_idcliente'],
            $this->allowedVehicleClientIdsForTicket($ticket),
            true
        )) {
            return response()->json([
                'success' => false,
                'message' => 'Selecciona el cliente de esta cotización o uno de su grupo.',
            ], 422);
        }
        if ($plate !== $previousPlate
            && isset(TicketTempDataReservations::reservedPlates($ticketId)[$plate])) {
            return response()->json([
                'success' => false,
                'message' => 'Esta placa ya está reservada en otra Gestión en proceso.',
            ], 422);
        }

        $vehicle = [
            'placa' => $plate,
            'cliente_idcliente' => (string) $validated['cliente_idcliente'],
            'tipoUnidad_idtable1' => $validated['tipoUnidad_idtable1'],
            'anio' => $validated['anio'] ?? null,
            'marca' => $validated['marca'] ?? null,
            'modelo' => $validated['modelo'] ?? null,
            'color' => $validated['color'] ?? null,
            'tracto' => $validated['tracto'] ?? null,
        ];

        $savedVehicle = DB::transaction(function () use ($ticketId, $previousPlate, $plate, $vehicle): ?array {
            $lockedTicket = DB::table('ticket')
                ->where('idticket', $ticketId)
                ->lockForUpdate()
                ->first(['estado', 'temp_data']);
            if (!$lockedTicket) {
                return null;
            }
            if (in_array(mb_strtolower(trim((string) ($lockedTicket->estado ?? ''))), ['resuelto', 'cancelado', 'anulado'], true)) {
                throw ValidationException::withMessages([
                    'ticket' => 'Esta gestión ya está finalizada.',
                ]);
            }

            if ($plate !== $previousPlate
                && DB::table('vehiculo')->whereRaw('UPPER(TRIM(placa)) = ?', [$plate])->exists()) {
                throw ValidationException::withMessages([
                    'placa' => 'Esta placa ya está registrada en el sistema.',
                ]);
            }

            $decodedTempData = json_decode((string) ($lockedTicket->temp_data ?? ''), true);
            $tempData = is_array($decodedTempData) ? $decodedTempData : [];
            $vehicles = is_array($tempData['vehiculos'] ?? null) ? $tempData['vehiculos'] : [];
            $vehicleIndex = null;
            foreach ($vehicles as $index => $temporaryVehicle) {
                if (is_array($temporaryVehicle)
                    && mb_strtoupper(trim((string) ($temporaryVehicle['placa'] ?? '')), 'UTF-8') === $previousPlate) {
                    $vehicleIndex = $index;
                    $vehicle = array_replace($temporaryVehicle, $vehicle);
                    break;
                }
            }
            if ($vehicleIndex === null) {
                return null;
            }

            foreach ($vehicles as $index => $temporaryVehicle) {
                if ($index !== $vehicleIndex
                    && is_array($temporaryVehicle)
                    && mb_strtoupper(trim((string) ($temporaryVehicle['placa'] ?? '')), 'UTF-8') === $plate) {
                    throw ValidationException::withMessages([
                        'placa' => 'Esta placa ya está registrada en la gestión.',
                    ]);
                }
            }

            foreach ((array) ($tempData['placas'] ?? []) as $equipmentId => $plates) {
                if (!is_array($plates)) {
                    continue;
                }
                foreach ($plates as $unitIndex => $unitPlate) {
                    if (!is_scalar($unitPlate)
                        || mb_strtoupper(trim((string) $unitPlate), 'UTF-8') !== $previousPlate) {
                        continue;
                    }

                    $tempData['placas'][$equipmentId][$unitIndex] = $plate;
                }
            }

            $vehicles[$vehicleIndex] = $vehicle;
            $tempData['vehiculos'] = array_values($vehicles);
            foreach (['row_completion', 'row_completion_pending'] as $field) {
                $rows = $tempData[$field][6] ?? null;
                if (!is_array($rows)) {
                    continue;
                }
                $tempData[$field][6] = array_values(array_unique(array_map(
                    fn ($row): string => is_scalar($row)
                        && mb_strtoupper(trim((string) $row), 'UTF-8') === $previousPlate
                        ? $plate
                        : (is_scalar($row) ? (string) $row : ''),
                    $rows
                )));
            }

            if ($previousPlate !== $plate) {
                $operationId = DB::table('operacion')
                    ->where('ticket_idticket', $ticketId)
                    ->value('idoperacion');
                if ($operationId) {
                    DB::table('detalleOperacion')
                        ->where('operacion_idoperacion', $operationId)
                        ->whereRaw('UPPER(TRIM(vehiculo_placa)) = ?', [$previousPlate])
                        ->update(['vehiculo_placa' => $plate]);
                }
            }

            DB::table('ticket')
                ->where('idticket', $ticketId)
                ->update(['temp_data' => json_encode($tempData, JSON_UNESCAPED_UNICODE)]);

            return $vehicle;
        });

        if ($savedVehicle === null) {
            return response()->json([
                'success' => false,
                'message' => 'No se encontró el vehículo temporal que intentas editar.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'previous_plate' => $previousPlate,
            'vehiculo' => $savedVehicle,
        ]);
    }

    public function assignExistingVehicle(Request $request, int $ticketId): JsonResponse
    {
        $authData = $request->session()->get('erp_auth', []);
        $context = $this->ticketsService->resolveAuthContext($authData);
        if (!$context['isAdmin']
            && (!$context['canAttendTickets'] || !in_array(6, $context['allowedVistaIds'], true))) {
            abort(403, 'No tienes permiso para modificar la Vista 6.');
        }

        $ticket = DB::table('ticket')->where('idticket', $ticketId)->first();
        if (!$ticket) {
            return response()->json(['success' => false, 'message' => 'Ticket no encontrado.'], 404);
        }
        if (in_array(mb_strtolower(trim((string) ($ticket->estado ?? ''))), ['resuelto', 'cancelado', 'anulado'], true)) {
            return response()->json(['success' => false, 'message' => 'Esta gestión ya está finalizada.'], 409);
        }

        $lock = ResourceLock::status('ticket.vista', $this->viewLockId($ticketId, 6));
        if (!$lock || ($lock['usuario'] ?? '') !== $context['currentUser']) {
            return response()->json([
                'success' => false,
                'message' => 'Debes tener abierta la Vista 6 para cambiar el vehículo asignado.',
            ], 409);
        }

        $validated = $request->validate([
            'placa_anterior' => ['required', 'string', 'max:20'],
            'placa' => ['required', 'string', 'max:20'],
            'unidad' => ['required', 'string', 'max:80'],
            'detalle_ids' => ['required', 'array', 'min:1'],
            'detalle_ids.*' => ['required', 'integer', 'distinct'],
        ]);
        $previousPlate = mb_strtoupper(trim($validated['placa_anterior']), 'UTF-8');
        $plate = mb_strtoupper(trim($validated['placa']), 'UTF-8');
        if ($plate === '' || $plate === $previousPlate) {
            return response()->json(['success' => false, 'message' => 'Selecciona una placa distinta.'], 422);
        }

        $allowedClientIds = $this->allowedVehicleClientIdsForTicket($ticket);
        $existingVehicle = DB::table('vehiculo')
            ->whereRaw('UPPER(TRIM(placa)) = ?', [$plate])
            ->whereIn('cliente_idcliente', $allowedClientIds)
            ->first();
        if (!$existingVehicle) {
            return response()->json([
                'success' => false,
                'message' => 'Solo puedes seleccionar un vehículo existente de esta cotización o de su grupo.',
            ], 422);
        }

        $result = DB::transaction(function () use ($ticketId, $previousPlate, $plate, $validated): ?array {
            $lockedTicket = DB::table('ticket')
                ->where('idticket', $ticketId)
                ->lockForUpdate()
                ->first(['estado', 'temp_data']);
            if (!$lockedTicket) {
                return null;
            }
            if (in_array(mb_strtolower(trim((string) ($lockedTicket->estado ?? ''))), ['resuelto', 'cancelado', 'anulado'], true)) {
                throw ValidationException::withMessages([
                    'ticket' => 'Esta gestión ya está finalizada.',
                ]);
            }

            $operationId = DB::table('operacion')
                ->where('ticket_idticket', $ticketId)
                ->value('idoperacion');
            if (!$operationId) {
                throw ValidationException::withMessages([
                    'placa' => 'No hay una programación activa para cambiar el vehículo.',
                ]);
            }

            $detailIds = array_map('intval', $validated['detalle_ids']);
            $details = DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->whereIn('iddetalleOperacion', $detailIds)
                ->whereRaw('UPPER(TRIM(vehiculo_placa)) = ?', [$previousPlate])
                ->get(['iddetalleOperacion', 'detalleCotizacion_iddetalleCotizacion']);
            if ($details->count() !== count($detailIds)) {
                throw ValidationException::withMessages([
                    'placa' => 'La asignación cambió. Actualiza la vista e inténtalo nuevamente.',
                ]);
            }

            $decodedTempData = json_decode((string) ($lockedTicket->temp_data ?? ''), true);
            $tempData = is_array($decodedTempData) ? $decodedTempData : [];
            $unitParts = explode(':', $validated['unidad'], 2);
            if (count($unitParts) === 2 && ctype_digit($unitParts[0]) && ctype_digit($unitParts[1])) {
                [$equipmentId, $unitIndex] = $unitParts;
                $unitPlate = mb_strtoupper(trim((string) ($tempData['placas'][$equipmentId][$unitIndex] ?? '')), 'UTF-8');
                if ($unitPlate !== $previousPlate) {
                    throw ValidationException::withMessages([
                        'placa' => 'La unidad ya no tiene la placa temporal seleccionada.',
                    ]);
                }
                $unitServiceIds = [];
                foreach ((array) ($tempData['planes'][$equipmentId][$unitIndex] ?? []) as $assignedService) {
                    [$serviceId] = array_pad(explode('_', (string) $assignedService, 2), 2, '');
                    if ($serviceId !== '') {
                        $unitServiceIds[] = (string) $serviceId;
                    }
                }
                if ($unitServiceIds === []
                    || $details->contains(fn ($detail): bool => !in_array(
                        (string) $detail->detalleCotizacion_iddetalleCotizacion,
                        $unitServiceIds,
                        true
                    ))) {
                    throw ValidationException::withMessages([
                        'placa' => 'La asignación no corresponde a la unidad seleccionada.',
                    ]);
                }
                $tempData['placas'][$equipmentId][$unitIndex] = $plate;
            } else {
                $isTemporaryPlate = collect($tempData['vehiculos'] ?? [])
                    ->contains(fn ($vehicle): bool => is_array($vehicle)
                        && mb_strtoupper(trim((string) ($vehicle['placa'] ?? '')), 'UTF-8') === $previousPlate);
                if ($isTemporaryPlate) {
                    throw ValidationException::withMessages([
                        'placa' => 'No se pudo identificar la unidad que usa esta placa temporal.',
                    ]);
                }
            }

            DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->whereIn('iddetalleOperacion', $detailIds)
                ->update(['vehiculo_placa' => $plate]);

            $oldPlateStillUsed = DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->whereRaw('UPPER(TRIM(vehiculo_placa)) = ?', [$previousPlate])
                ->exists();
            if (!$oldPlateStillUsed) {
                foreach (['row_completion', 'row_completion_pending'] as $field) {
                    $rows = $tempData[$field][6] ?? null;
                    if (!is_array($rows)) {
                        continue;
                    }
                    $tempData[$field][6] = array_values(array_unique(array_map(
                        fn ($row): string => is_scalar($row)
                            && mb_strtoupper(trim((string) $row), 'UTF-8') === $previousPlate
                            ? $plate
                            : (is_scalar($row) ? (string) $row : ''),
                        $rows
                    )));
                }
            }

            $tempPlateStillUsed = false;
            foreach ((array) ($tempData['placas'] ?? []) as $unitPlates) {
                foreach (is_array($unitPlates) ? $unitPlates : [] as $unitPlate) {
                    if (is_scalar($unitPlate)
                        && mb_strtoupper(trim((string) $unitPlate), 'UTF-8') === $previousPlate) {
                        $tempPlateStillUsed = true;
                        break 2;
                    }
                }
            }
            if (!$oldPlateStillUsed && !$tempPlateStillUsed) {
                $tempData['vehiculos'] = array_values(array_filter(
                    (array) ($tempData['vehiculos'] ?? []),
                    fn ($vehicle): bool => !is_array($vehicle)
                        || mb_strtoupper(trim((string) ($vehicle['placa'] ?? '')), 'UTF-8') !== $previousPlate
                ));
            }

            DB::table('ticket')
                ->where('idticket', $ticketId)
                ->update(['temp_data' => json_encode($tempData, JSON_UNESCAPED_UNICODE)]);

            return [
                'old_plate_still_used' => $oldPlateStillUsed,
                'vehiculo' => (array) DB::table('vehiculo')
                    ->whereRaw('UPPER(TRIM(placa)) = ?', [$plate])
                    ->first(),
            ];
        });

        if ($result === null) {
            return response()->json(['success' => false, 'message' => 'Ticket no encontrado.'], 404);
        }

        return response()->json([
            'success' => true,
            'previous_plate' => $previousPlate,
            'old_plate_still_used' => $result['old_plate_still_used'],
            'vehiculo' => $result['vehiculo'],
        ]);
    }

    private function allowedVehicleClientIdsForTicket(object $ticket): array
    {
        $reference = (string) ($ticket->pedidoReferencia ?? '');
        $isBatchReference = DB::table('cotizacion')->where('batch_id', $reference)->exists();
        $ticketClientIds = DB::table('cotizacion')
            ->when(
                $isBatchReference,
                fn ($query) => $query->where('batch_id', $reference),
                fn ($query) => $query->where('nroCotizacion', $reference)
            )
            ->pluck('cliente_idcliente')
            ->filter()
            ->unique()
            ->values()
            ->all();
        $groupIds = empty($ticketClientIds)
            ? []
            : DB::table('detallegrupocliente')
                ->whereIn('cliente_idcliente', $ticketClientIds)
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

        return array_map(
            'strval',
            array_unique(array_merge($ticketClientIds, $groupClientIds))
        );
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
        if (isset(TicketTempDataReservations::reservedPlates($ticketId)[$placa])) {
            return response()->json([
                'success' => false,
                'message' => 'Esta placa ya está reservada en otra Gestión en proceso.',
            ], 422);
        }

        $allowedClientIds = $this->allowedVehicleClientIdsForTicket($ticket);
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
