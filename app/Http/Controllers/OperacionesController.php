<?php

namespace App\Http\Controllers;

use App\Services\OperacionesProgramacionService;
use Illuminate\Support\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class OperacionesController extends Controller
{
    private const TABLE = 'operacion';

    private const PRIMARY_KEY = 'idoperacion';

    public function index(Request $request, OperacionesProgramacionService $programacionService): View
    {
        DB::table(self::TABLE)
            ->whereIn('estado', ['0', '1', '2', '3'])
            ->whereNotNull('ticket_idticket')
            ->orderBy('ticket_idticket')
            ->pluck('ticket_idticket')
            ->unique()
            ->each(fn ($ticketId) => $programacionService->refreshPendingAssignmentStatus((int) $ticketId));

        $scheduleQuery = DB::table('detalleOperacion')
            ->select('operacion_idoperacion')
            ->selectRaw('MIN(COALESCE(fechaHoraInicio, fechaHoraInicioProgramada)) as detailFechaHoraInicio')
            ->selectRaw('MAX(COALESCE(fechaHoraFin, fechaHoraFinProgramada)) as detailFechaHoraFin')
            ->groupBy('operacion_idoperacion');

        $query = DB::table(self::TABLE)
            ->leftJoin('ticket', 'ticket.idticket', '=', 'operacion.ticket_idticket')
            ->leftJoin('tipooperacion', 'tipooperacion.idtipoOperacion', '=', 'ticket.tipoOperacion_idtipoOperacion')
            ->leftJoinSub($scheduleQuery, 'operation_schedule', function ($join): void {
                $join->on('operation_schedule.operacion_idoperacion', '=', 'operacion.idoperacion');
            })
            ->select(
                'operacion.*',
                'ticket.idticket as operationTicketId',
                'ticket.pedidoReferencia as ticketPedidoReferencia',
                'ticket.temp_data as ticketTempData',
                'ticket.contacto_idcontacto as ticketContactId',
                'tipooperacion.detalle as operationType',
                'operation_schedule.detailFechaHoraInicio',
                'operation_schedule.detailFechaHoraFin'
            );
        $query->whereRaw("LOWER(TRIM(COALESCE(ticket.estado, ''))) <> ?", ['anulado']);

        $statusFilter = trim((string) $request->input('estado', ''));
        if (in_array($statusFilter, ['0', '1', '2', '3'], true)) {
            $query->where('operacion.estado', $statusFilter);
        }

        $operationTypeFilter = trim((string) $request->input('operacion', ''));
        if (ctype_digit($operationTypeFilter)) {
            $query->where('ticket.tipoOperacion_idtipoOperacion', $operationTypeFilter);
        }

        $coordinatorFilter = trim((string) $request->input('coordinador', ''));
        if ($coordinatorFilter !== '') {
            $query->where('operacion.coordinador', 'like', '%'.$coordinatorFilter.'%');
        }

        $search = trim((string) $request->input('q', ''));
        if ($search !== '') {
            $term = '%'.$search.'%';
            $query->where(function ($builder) use ($term): void {
                $builder->where('operacion.ticket_idticket', 'like', $term)
                    ->orWhere('operacion.pedidoReferencia', 'like', $term)
                    ->orWhere('ticket.pedidoReferencia', 'like', $term)
                    ->orWhereExists(function ($quoteQuery) use ($term): void {
                        $quoteQuery->selectRaw('1')
                            ->from('cotizacion as search_quote')
                            ->leftJoin('cliente as search_client', 'search_quote.cliente_idcliente', '=', 'search_client.idcliente')
                            ->where(function ($referenceQuery): void {
                                $referenceQuery
                                    ->whereColumn('search_quote.nroCotizacion', 'ticket.pedidoReferencia')
                                    ->orWhereColumn('search_quote.batch_id', 'ticket.pedidoReferencia');
                            })
                            ->where(function ($detailsQuery) use ($term): void {
                                $detailsQuery->where('search_quote.nroCotizacion', 'like', $term)
                                    ->orWhere('search_quote.batch_id', 'like', $term)
                                    ->orWhere('search_client.razonSocial', 'like', $term)
                                    ->orWhere('search_client.nombreComercial', 'like', $term);
                            });
                    });
            });
        }

        $statsQuery = clone $query;
        $operationTypes = DB::table('tipooperacion')
            ->join('ticket', 'ticket.tipoOperacion_idtipoOperacion', '=', 'tipooperacion.idtipoOperacion')
            ->join('operacion', 'operacion.ticket_idticket', '=', 'ticket.idticket')
            ->whereNotNull('tipooperacion.detalle')
            ->where('tipooperacion.detalle', '<>', '')
            ->orderBy('tipooperacion.detalle')
            ->distinct()
            ->get([
                'tipooperacion.idtipoOperacion as value',
                'tipooperacion.detalle as label',
            ])
            ->map(fn ($operationType): array => [
                'value' => (string) $operationType->value,
                'label' => $operationType->label,
            ])
            ->all();
        $items = $query
            ->orderByDesc('operacion.idoperacion')
            ->paginate($this->resolvePerPage($request))
            ->withQueryString();
        $ticketReferences = $items->getCollection()
            ->pluck('ticketPedidoReferencia')
            ->filter(fn ($reference) => trim((string) $reference) !== '')
            ->map(fn ($reference) => (string) $reference)
            ->unique()
            ->values();
        $quotes = $ticketReferences->isEmpty()
            ? collect()
            : DB::table('cotizacion as quote')
                ->leftJoin('cliente as client', 'quote.cliente_idcliente', '=', 'client.idcliente')
                ->where(function ($referencesQuery) use ($ticketReferences): void {
                    $referencesQuery->whereIn('quote.nroCotizacion', $ticketReferences)
                        ->orWhereIn('quote.batch_id', $ticketReferences);
                })
                ->get([
                    'quote.nroCotizacion',
                    'quote.batch_id',
                    'client.razonSocial',
                    'client.nombreComercial',
                ]);

        $authData = $request->session()->get('erp_auth', []);
        $operationPermissions = collect($authData['permissions']['programaciones.operaciones'] ?? [])
            ->map(fn ($action): ?string => \App\Support\ErpPermission::normalizeAction((string) $action))
            ->filter();
        $canAttendOperations = collect($authData['roles'] ?? [])
            ->contains(fn ($role): bool => mb_strtolower(trim((string) $role)) === 'admin')
            || $operationPermissions->contains('atender');

        $items->getCollection()->transform(function ($row) use (
            $quotes,
            $canAttendOperations,
            $programacionService
        ): object {
            $reference = trim((string) ($row->ticketPedidoReferencia ?? ''));
            $ticket = (object) [
                'idticket' => (int) $row->operationTicketId,
                'pedidoReferencia' => $reference,
                'temp_data' => $row->ticketTempData,
                'contacto_idcontacto' => $row->ticketContactId,
            ];
            $progress = $programacionService->serviceProgress($ticket, (int) $row->idoperacion);
            $row->serviceProgress = sprintf(
                '<span data-operation-progress="%d">%d de %d</span>',
                (int) $row->idoperacion,
                $progress['scheduled'],
                $progress['total']
            );
            $matchingQuotes = $quotes->filter(fn ($quote) => (string) $quote->nroCotizacion === $reference || (string) $quote->batch_id === $reference
            );
            $quoteNumbers = $matchingQuotes->pluck('nroCotizacion')->filter()->unique()->implode(', ');
            $clientNames = $matchingQuotes
                ->map(fn ($quote) => trim((string) ($quote->razonSocial ?: $quote->nombreComercial)))
                ->filter()
                ->unique()
                ->implode(', ');
            $referenceDetails = [];

            if ($clientNames !== '') {
                $referenceDetails[] = $clientNames;
            }
            if ($quoteNumbers !== '') {
                $referenceDetails[] = 'Cotización: '.$quoteNumbers;
            }

            $row->coordinador = trim((string) ($row->coordinador ?? '')) ?: '-';
            $row->fechaHoraInicio = sprintf(
                '<span data-operation-schedule-start="%d">%s</span>',
                (int) $row->idoperacion,
                e(trim((string) ($row->detailFechaHoraInicio ?? '')) ?: '-')
            );
            $row->fechaHoraFin = sprintf(
                '<span data-operation-schedule-end="%d">%s</span>',
                (int) $row->idoperacion,
                e(trim((string) ($row->detailFechaHoraFin ?? '')) ?: '-')
            );
            $row->referenciaPedidoLabel = $referenceDetails !== []
                ? implode(' · ', $referenceDetails)
                : ($reference !== '' ? 'Pedido: '.$reference : '-');
            $operationStatus = trim((string) ($row->estado ?? '0')) ?: '0';
            $row->estadoLabel = match ($operationStatus) {
                '0', '' => 'Sin programar',
                '1' => 'Programado',
                '2' => 'Finalizado',
                '3' => 'Excluido',
                default => (string) $row->estado,
            };
            $row->gestionLabel = '#'.$row->ticket_idticket;
            $statusColors = match (mb_strtolower($row->estadoLabel)) {
                'sin programar' => ['bg' => '#fef3c7', 'text' => '#b45309'],
                'programado' => ['bg' => '#dcfce7', 'text' => '#166534'],
                'finalizado' => ['bg' => '#e0e7ff', 'text' => '#3730a3'],
                'excluido' => ['bg' => '#e5e7eb', 'text' => '#374151'],
                default => ['bg' => '#f9fafb', 'text' => '#6b7280'],
            };
            $row->estadoBadge = sprintf(
                '<span data-operation-status="%s" class="inline-flex items-center rounded-md px-2.5 py-1 text-xs font-medium" style="background-color:%s;color:%s">%s</span>',
                $operationStatus,
                $statusColors['bg'],
                $statusColors['text'],
                e($row->estadoLabel)
            );
            $row->selectionDisabled = in_array($operationStatus, ['2', '3'], true);
            $operationId = (int) $row->idoperacion;
            $ticketId = (int) $row->ticket_idticket;
            $row->gestionLabel = sprintf(
                '<button type="button" class="programaciones-operation-link" data-operation-view="%d" title="Ver proceso de la gestión #%d">#%d</button>',
                $operationId,
                $ticketId,
                $ticketId
            );
            $attendButton = sprintf(
                '<button type="button" class="programaciones-operation-action" data-operation-attend="%d">Atender</button>',
                $operationId
            );
            $actionHtml = in_array($operationStatus, ['2', '3'], true)
                ? sprintf(
                    '<button type="button" class="programaciones-operation-action" data-operation-view="%d">Ver</button>',
                    $operationId
                )
                : ($canAttendOperations ? $attendButton : '');
            $row->attendAction = sprintf(
                '<span data-operation-actions="%d">%s</span>',
                $operationId,
                $actionHtml
            );

            return $row;
        });

        $canEditServiceStatus = collect($authData['roles'] ?? [])
            ->contains(fn ($role): bool => mb_strtolower(trim((string) $role)) === 'admin')
            || $operationPermissions->contains('editar');
        $canDeleteServiceSchedule = $canEditServiceStatus;

        return view('programaciones.operaciones', [
            'title' => 'Programación: Operaciones',
            'singularTitle' => 'Gestión',
            'items' => $items,
            'canEditServiceStatus' => $canEditServiceStatus,
            'canDeleteServiceSchedule' => $canDeleteServiceSchedule,
            'canAttendOperations' => $canAttendOperations,
            'columns' => [
                ['key' => 'gestionLabel', 'label' => 'Gestión', 'type' => 'custom'],
                ['key' => 'operationType', 'label' => 'Operación', 'type' => 'text'],
                ['key' => 'referenciaPedidoLabel', 'label' => 'Referencia de pedido', 'type' => 'text', 'wrap' => true],
                ['key' => 'coordinador', 'label' => 'Coordinador', 'type' => 'text'],
                ['key' => 'fechaHoraInicio', 'label' => 'Fecha Inicio', 'type' => 'custom'],
                ['key' => 'fechaHoraFin', 'label' => 'Fecha Fin', 'type' => 'custom'],
                ['key' => 'serviceProgress', 'label' => 'Avance', 'type' => 'custom'],
                ['key' => 'estadoBadge', 'label' => 'Estado', 'type' => 'custom'],
                ['key' => 'attendAction', 'label' => 'Acciones', 'type' => 'custom'],
            ],
            'stats' => [
                ['label' => 'Total de operaciones', 'value' => $statsQuery->count('operacion.idoperacion')],
            ],
            'filters' => [
                [
                    'name' => 'estado',
                    'label' => 'Estado',
                    'type' => 'select',
                    'placeholder' => 'Todos',
                    'options' => [
                        ['value' => '0', 'label' => 'Sin programar'],
                        ['value' => '1', 'label' => 'Programado'],
                        ['value' => '2', 'label' => 'Finalizado'],
                        ['value' => '3', 'label' => 'Excluido'],
                    ],
                ],
                [
                    'name' => 'operacion',
                    'label' => 'Operación',
                    'type' => 'select',
                    'placeholder' => 'Todas',
                    'options' => $operationTypes,
                ],
                [
                    'name' => 'coordinador',
                    'label' => 'Coordinador',
                    'type' => 'text',
                    'placeholder' => 'Buscar coordinador',
                ],
            ],
            'headerActionButton' => $canAttendOperations ? [
                'id' => 'programaciones-attend-selected',
                'label' => 'Atender programaciones',
                'icon' => 'clipboard-check',
                'title' => 'Atender juntas las gestiones seleccionadas',
            ] : null,
            'showActionsColumn' => false,
            'tableWrapperClass' => 'programaciones-operaciones-table',
            'identifierKey' => self::PRIMARY_KEY,
        ]);
    }

    public function attendanceData(int $operationId, OperacionesProgramacionService $programacionService): JsonResponse
    {
        return response()->json($programacionService->attendanceData($operationId));
    }

    public function technicianAvailability(Request $request, OperacionesProgramacionService $programacionService): JsonResponse
    {
        $validated = $request->validate([
            'fechaHoraInicio' => ['required', 'date_format:Y-m-d\TH:i'],
            'fechaHoraFin' => ['required', 'date_format:Y-m-d\TH:i'],
            'mode' => ['nullable', 'in:attend,reprogram'],
            'operation_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $startAt = Carbon::parse($validated['fechaHoraInicio']);
        $endAt = Carbon::parse($validated['fechaHoraFin']);
        if ($endAt->lessThanOrEqualTo($startAt)) {
            throw ValidationException::withMessages([
                'fechaHoraFin' => 'La fecha y hora de fin debe ser posterior al inicio.',
            ]);
        }

        $exceptOperationId = ($validated['mode'] ?? null) === 'reprogram'
            ? (int) ($validated['operation_id'] ?? 0) ?: null
            : null;

        return response()->json([
            'unavailable' => $programacionService->unavailableTechnicians(
                $startAt,
                $endAt,
                $exceptOperationId
            ),
        ]);
    }

    public function searchLocation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['required', 'string', 'min:3', 'max:200'],
        ]);

        $query = trim($validated['q']);
        $response = $this->requestGeocoder('search', [
            'format' => 'jsonv2',
            'addressdetails' => '1',
            'limit' => '5',
            'countrycodes' => 'pe',
            'q' => $query,
        ]);

        if ($response->getStatusCode() !== 200) {
            return $response;
        }

        $places = $response->getData(true);
        if (! is_array($places) || $places !== []) {
            return $response;
        }

        return $this->searchLocationFallback($query);
    }

    public function reverseLocation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lon' => ['required', 'numeric', 'between:-180,180'],
        ]);

        return $this->requestGeocoder('reverse', [
            'format' => 'jsonv2',
            'zoom' => '18',
            'addressdetails' => '1',
            'lat' => (string) $validated['lat'],
            'lon' => (string) $validated['lon'],
        ]);
    }

    public function attend(Request $request, OperacionesProgramacionService $programacionService): JsonResponse
    {
        $validated = $request->validate([
            'mode' => ['nullable', 'in:reprogram'],
            'operation_id' => ['required', 'integer'],
            'services' => ['required', 'array', 'min:1'],
            'services.*.service_id' => ['required', 'integer'],
            'services.*.vehicle_plate' => ['required', 'string', 'max:20'],
            'services.*.assignment_key' => ['nullable', 'string', 'max:64'],
            'services.*.technicians' => ['required', 'array', 'min:1'],
            'services.*.technicians.*' => ['required', 'string', 'max:20'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'location_name' => ['required', 'string', 'max:200'],
            'fechaHoraInicio' => ['required', 'date_format:Y-m-d\TH:i'],
            'fechaHoraFin' => ['required', 'date_format:Y-m-d\TH:i'],
            'observacion' => ['required', 'string', 'max:200'],
        ], [
            'services.required' => 'Selecciona al menos un servicio y una placa para registrar.',
            'services.*.vehicle_plate.required' => 'Cada servicio debe estar asociado a una placa.',
            'services.*.technicians.required' => 'Selecciona al menos un técnico para cada servicio.',
            'latitude.required' => 'Selecciona una ubicación en el mapa.',
            'longitude.required' => 'Selecciona una ubicación en el mapa.',
            'location_name.required' => 'La dirección o nombre del lugar es obligatorio.',
            'fechaHoraInicio.required' => 'La fecha y hora de inicio son obligatorias.',
            'fechaHoraFin.required' => 'La fecha y hora de fin son obligatorias.',
            'observacion.required' => 'La observación es obligatoria.',
        ]);

        $username = trim((string) $request->session()->get('erp_auth.usuario', ''));
        if ($username === '') {
            throw ValidationException::withMessages([
                'coordinador' => 'No se pudo identificar al usuario que registra la programación.',
            ]);
        }

        $result = ($validated['mode'] ?? null) === 'reprogram'
            ? $programacionService->reprogramServices((int) $validated['operation_id'], $validated, $username)
            : $programacionService->registerServices((int) $validated['operation_id'], $validated, $username);

        return response()->json($result);
    }

    public function updateServiceStatus(
        Request $request,
        int $operationId,
        OperacionesProgramacionService $programacionService
    ): JsonResponse {
        $validated = $request->validate([
            'service_id' => ['required', 'integer', 'min:1'],
            'assignment_key' => ['nullable', 'string', 'max:64'],
            'plate' => ['required', 'string', 'max:20'],
            'status' => ['required', 'in:0,1,2'],
        ]);

        return response()->json($programacionService->updateServiceAssignmentStatus(
            $operationId,
            (int) $validated['service_id'],
            trim($validated['plate']),
            (string) $validated['status'],
            true,
            isset($validated['assignment_key']) ? (string) $validated['assignment_key'] : null
        ));
    }

    public function deleteService(
        Request $request,
        int $operationId,
        OperacionesProgramacionService $programacionService
    ): JsonResponse {
        $validated = $request->validate([
            'service_id' => ['required', 'integer', 'min:1'],
            'assignment_key' => ['nullable', 'string', 'max:64'],
            'plate' => ['required', 'string', 'max:20'],
        ]);

        return response()->json($programacionService->deleteServiceAssignment(
            $operationId,
            (int) $validated['service_id'],
            trim((string) $validated['plate']),
            isset($validated['assignment_key']) ? (string) $validated['assignment_key'] : null
        ));
    }

    public function reopenFinalized(
        int $operationId,
        OperacionesProgramacionService $programacionService
    ): JsonResponse {
        return response()->json($programacionService->reopenFinalizedOperation($operationId));
    }

    private function requestGeocoder(string $endpoint, array $query): JsonResponse
    {
        $response = RateLimiter::attempt(
            'programaciones-nominatim',
            1,
            function () use ($endpoint, $query) {
                return Http::acceptJson()
                    ->withHeaders([
                        'User-Agent' => trim(config('app.name').' Programaciones '.config('app.url')),
                        'Accept-Language' => 'es',
                    ])
                    ->connectTimeout(3)
                    ->timeout(8)
                    ->get('https://nominatim.openstreetmap.org/'.$endpoint, $query);
            },
            1
        );

        if ($response === false) {
            return response()->json([
                'message' => 'Espera un momento antes de buscar otra dirección.',
            ], 429);
        }

        if (! $response->successful()) {
            return response()->json([
                'message' => 'El servicio de búsqueda de direcciones no está disponible. Inténtalo nuevamente.',
            ], 502);
        }

        return response()->json($response->json());
    }

    private function searchLocationFallback(string $query): JsonResponse
    {
        $response = Http::acceptJson()
            ->connectTimeout(3)
            ->timeout(8)
            ->get('https://tools.segurtrack.com/STKsearch/getDir.php', [
                'busqueda' => $query,
            ]);

        if (! $response->successful()) {
            return response()->json([
                'message' => 'El servicio alternativo de búsqueda de ubicaciones no está disponible. Inténtalo nuevamente.',
            ], 502);
        }

        $location = $response->json();
        if (! \is_array($location)) {
            return response()->json([
                'message' => 'El servicio alternativo de búsqueda devolvió una respuesta inválida.',
            ], 502);
        }

        if (($location['success'] ?? null) === false) {
            return response()->json([]);
        }
        if (($location['success'] ?? null) !== true) {
            return response()->json([
                'message' => 'El servicio alternativo de búsqueda devolvió una respuesta inválida.',
            ], 502);
        }

        $latitude = $location['latitud'] ?? null;
        $longitude = $location['longitud'] ?? null;
        if (! is_numeric($latitude)
            || ! is_numeric($longitude)
            || (float) $latitude < -90
            || (float) $latitude > 90
            || (float) $longitude < -180
            || (float) $longitude > 180) {
            return response()->json([
                'message' => 'El servicio alternativo devolvió coordenadas inválidas.',
            ], 502);
        }

        return response()->json([[
            'lat' => (string) $latitude,
            'lon' => (string) $longitude,
            'display_name' => $query,
            'source' => 'segurtrack',
            'needs_reverse' => true,
        ]]);
    }
}
