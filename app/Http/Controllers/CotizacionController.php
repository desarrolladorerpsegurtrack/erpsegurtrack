<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Export\ExportableList;
use App\Http\Controllers\Permission\HandlesResourceLock;
use App\Services\CorrelativoService;
use App\Services\CotizacionService;
use App\Services\CxcService;
use App\Services\TicketsService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CotizacionController extends Controller
{
    use ExportableList;
    use HandlesResourceLock;

    protected const SAFE_TEXT_REGEX = '/^[^;<>`]+$/u';

    private const LOCK_RESOURCE = 'ventas.cotizaciones';

    private CotizacionService $cotizacionService;

    private TicketsService $ticketsService;

    private CxcService $cxcService;

    public function __construct(CotizacionService $cotizacionService, TicketsService $ticketsService, CxcService $cxcService)
    {
        $this->cotizacionService = $cotizacionService;
        $this->ticketsService = $ticketsService;
        $this->cxcService = $cxcService;
    }

    public function index(Request $request): View
    {
        $baseQuery = $this->baseQuery($request);
        $statsQuery = clone $baseQuery;

        $items = $baseQuery
            ->orderByDesc('c.nroCotizacion')
            ->paginate($this->resolvePerPage($request))
            ->withQueryString();

        $batchIdsOnPage = $items->getCollection()
            ->pluck('batch_id')
            ->map(fn ($batchId): string => trim((string) ($batchId ?? '')))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $annulQuoteNumbersByBatch = $batchIdsOnPage === []
            ? collect()
            : DB::table('cotizacion')
                ->whereIn('batch_id', $batchIdsOnPage)
                ->orderBy('nroCotizacion')
                ->get(['batch_id', 'nroCotizacion'])
                ->groupBy('batch_id')
                ->map(fn ($quotes): array => $quotes
                    ->pluck('nroCotizacion')
                    ->map(fn ($quoteId): string => (string) $quoteId)
                    ->all());

        $approvedQuoteIds = $items->getCollection()
            ->filter(fn ($row): bool => (string) ($row->estado ?? '') === CotizacionService::STATE_APROBADO)
            ->pluck('nroCotizacion')
            ->map(fn ($quoteId): string => (string) $quoteId)
            ->all();
        $approvalDatesByQuote = $approvedQuoteIds === []
            ? collect()
            : DB::table('cuentasporcobrar')
                ->whereIn('descripcion', array_map(
                    static fn (string $quoteId): string => 'COTIZACION:'.$quoteId,
                    $approvedQuoteIds
                ))
                ->orderByDesc('idcuentasPorCobrar')
                ->get(['descripcion', 'fechaRegistro'])
                ->keyBy(fn ($cxc): string => substr((string) $cxc->descripcion, strlen('COTIZACION:')))
                ->map(fn ($cxc): ?string => $cxc->fechaRegistro);

        $vista1ManagementUrls = $this->buildVista1ManagementUrls($items->getCollection(), $request);

        $items->through(function ($row) use ($approvalDatesByQuote, $vista1ManagementUrls, $annulQuoteNumbersByBatch) {
            $row->moneda_simbolo = $this->currencySymbol($row->moneda_detalle ?? null);
            $row->total_label = $this->formatMoney(round((float) ($row->total ?? 0), 2), $row->moneda_simbolo);
            $row->subtotal_label = $this->formatMoney($row->subtotal ?? null, $row->moneda_simbolo);
            $row->fecha_emision_label = $row->fechaHoraEmision ? date('d/m/Y H:i', strtotime($row->fechaHoraEmision)) : '-';
            // Cliente legible: respetar `cliente_label` devuelto por la consulta si existe
            $row->cliente_label = isset($row->cliente_label) && trim((string) ($row->cliente_label ?? '')) !== ''
                ? $row->cliente_label
                : ($row->razonSocial ?? $row->nombreComercial ?? '-');
            $formaPago = trim((string) ($row->formaPago_detalle ?? ''));
            $tiempo = (int) ($row->formaPago_tiempo ?? 0);
            if (mb_strtolower($formaPago, 'UTF-8') === 'credito' && $tiempo > 0) {
                $row->formaPago_label = 'Credito ('.$tiempo.' DÍAS)';
            } elseif ($formaPago !== '') {
                $row->formaPago_label = $formaPago;
            } else {
                $row->formaPago_label = '-';
            }

            $nombreVendedor = trim((string) ($row->personal_nombre ?? ''));
            $apellidoVendedor = trim((string) ($row->personal_apellido ?? ''));
            if ($nombreVendedor !== '' || $apellidoVendedor !== '') {
                $row->personal_label = trim($nombreVendedor.' '.$apellidoVendedor);
            } elseif (trim((string) ($row->personal_dniPersonal ?? '')) !== '') {
                $row->personal_label = trim((string) $row->personal_dniPersonal);
            } else {
                $row->personal_label = '-';
            }

            $estado = (string) ($row->estado ?? '');
            if ($estado === '') {
                $row->estado_label = '-';
            } else {
                $row->estado_label = $this->formatCotizacionEstadoHtmlLabel($row->estado);
            }
            if (in_array($estado, [
                CotizacionService::STATE_APROBADO_SP,
                CotizacionService::STATE_APROBADO,
            ], true)) {
                $reference = trim((string) ($row->batch_id ?? ''));
                if ($reference === '') {
                    $reference = (string) $row->nroCotizacion;
                }
                $managementUrl = $vista1ManagementUrls[$reference] ?? null;
                if ($managementUrl !== null) {
                    $row->estado_label = '<a href="'.e($managementUrl).'" class="cursor-pointer hover:underline" title="Abrir gestión de Vista 1">'.$row->estado_label.'</a>';
                }
            }

            $row->is_vigencia_expired = $this->isCotizacionExpired($row);
            $notEditableStates = [
                CotizacionService::STATE_APROBADO_SP,
                CotizacionService::STATE_APROBADO,
                CotizacionService::STATE_EJECUTADO_SP,
                CotizacionService::STATE_FINALIZADO,
                CotizacionService::STATE_ANULADO,
            ];
            $row->canEdit = ($estado === CotizacionService::STATE_GENERADO) && ! $row->is_vigencia_expired;
            $row->canApprove = ($estado === CotizacionService::STATE_GENERADO) && ! $row->is_vigencia_expired && $row->canEdit;
            $row->approveRoute = $row->canApprove ? route('modules.ventas.cotizaciones.approve', ['id' => $row->nroCotizacion]) : null;
            $row->canDelete = ! in_array($estado, [CotizacionService::STATE_FINALIZADO, CotizacionService::STATE_EJECUTADO_SP, CotizacionService::STATE_ANULADO], true);
            $approvalDate = $approvalDatesByQuote->get((string) $row->nroCotizacion);
            $row->canAnular = in_array($estado, [
                CotizacionService::STATE_GENERADO,
                CotizacionService::STATE_APROBADO_SP,
            ], true) || (
                $estado === CotizacionService::STATE_APROBADO
                && $approvalDate
                && ! Carbon::now()->startOfDay()->gt(Carbon::parse($approvalDate)->startOfDay()->addDays(7))
            );
            $batchId = trim((string) ($row->batch_id ?? ''));
            $row->annulQuoteNumbers = $batchId !== ''
                ? ($annulQuoteNumbersByBatch->get($batchId) ?? [(string) $row->nroCotizacion])
                : [(string) $row->nroCotizacion];
            $row->annulGroupLabel = $batchId !== '' ? $this->formatCotizacionGroupLabel($batchId) : '';
            $row->anularRoute = $row->canAnular ? route('modules.ventas.cotizaciones.anular', ['id' => $row->nroCotizacion]) : null;
            $row->download_link = '<a href="'.route('modules.ventas.cotizaciones.pdf', ['id' => $row->nroCotizacion]).'" data-download-cotizacion="'.e($row->nroCotizacion).'" class="cursor-pointer flex items-center p-2 transition duration-300 ease-in-out rounded-md hover:bg-slate-200/60 dark:bg-darkmode-600 dark:hover:bg-darkmode-400 dropdown-item text-slate-600 w-full text-left" title="Descargar PDF"><i data-lucide="download" class="mr-1 h-4 w-4 stroke-[1.3]"></i>Descargar</a>';
            $batchId = $row->batch_id ?? null;
            $previewUrl = route('modules.ventas.cotizaciones.preview-single', [
                'id' => $row->nroCotizacion,
                'include_image' => '0',
            ]);
            $row->nroCotizacion_preview = '<button type="button" class="font-medium text-slate-700 hover:text-primary hover:underline whitespace-nowrap" data-cotizacion-pdf-preview="'.e($previewUrl).'" data-cotizacion-number="'.e($row->nroCotizacion).'" title="Ver PDF">'.e($row->nroCotizacion).'</button>';
            $row->copyRoute = route('modules.ventas.cotizaciones.create', ['copy_from' => $row->nroCotizacion]);
            $groupText = $this->formatCotizacionGroupLabel($batchId);
            if ($batchId) {
                $groupPreviewUrl = route('modules.ventas.cotizaciones.pdf-grupo', [
                    'batch_id' => $batchId,
                    'include_image' => '1',
                    'preview' => '1',
                ]);
                $row->group_label = '<button type="button" class="font-medium text-slate-700 hover:text-primary hover:underline whitespace-nowrap" data-cotizacion-pdf-preview="'.e($groupPreviewUrl).'" data-cotizacion-number="'.e($groupText).'" title="Ver PDF Grupal">'.e($groupText).'</button>';
            } else {
                $row->group_label = e($groupText);
            }

            return $row;
        });

        $stats = [
            'total' => (clone $statsQuery)->count('c.nroCotizacion'),
            'vendedores' => (clone $statsQuery)->distinct('c.personal_dniPersonal')->count('c.personal_dniPersonal'),
        ];

        return view('ventas.cotizaciones.cotizacion', [
            'title' => 'Cotizaciones',
            'singularTitle' => 'Cotización',
            'items' => $items,
            'createRoute' => route('modules.ventas.cotizaciones.create'),
            'editRoute' => 'modules.ventas.cotizaciones.edit',
            'showRoute' => 'modules.ventas.cotizaciones.edit',
            'destroyRoute' => 'modules.ventas.cotizaciones.destroy',
            'bulkDestroyRoute' => route('modules.ventas.cotizaciones.bulk-destroy'),
            'identifierKey' => 'nroCotizacion',
            'lockResource' => self::LOCK_RESOURCE,
            'showActionsColumn' => true,
            'columns' => [
                ['key' => 'nroCotizacion_preview', 'label' => 'N° Cotiz ', 'type' => 'custom'],
                ['key' => 'cliente_label', 'label' => 'Cliente', 'type' => 'text', 'wrap' => true],
                ['key' => 'vigencia_detalle', 'label' => 'Vigencia Oferta', 'type' => 'text'],
                ['key' => 'formaPago_label', 'label' => 'Formato de pago', 'type' => 'text'],
                ['key' => 'personal_label', 'label' => 'Vendedor', 'type' => 'text'],
                ['key' => 'subtotal_label', 'label' => 'Subtotal', 'type' => 'text'],
                ['key' => 'total_label', 'label' => 'Total', 'type' => 'text'],
                ['key' => 'fecha_emision_label', 'label' => 'Fecha Emisión', 'type' => 'text'],
                ['key' => 'group_label', 'label' => 'Grupo', 'type' => 'custom'],
                ['key' => 'estado_label', 'label' => 'Estado', 'type' => 'custom'],
            ],
            'stats' => [
                ['label' => 'Total de Cotizaciones', 'value' => $stats['total']],
                ['label' => 'Total de Vendedores', 'value' => $stats['vendedores'] ?? 0],
            ],
            'filters' => [
                [
                    'name' => 'vigencia_search',
                    'label' => 'Vigencia de oferta',
                    'type' => 'text',
                    'placeholder' => 'Buscar por vigencia',
                ],
                [
                    'name' => 'forma_pago_search',
                    'label' => 'Formato de pago',
                    'type' => 'text',
                    'placeholder' => 'Buscar por forma de pago',
                ],
                [
                    'name' => 'vendedor_search',
                    'label' => 'Vendedor (nombre o DNI)',
                    'type' => 'text',
                    'placeholder' => 'Buscar por nombre o DNI',
                ],
                [
                    'name' => 'subtotal_search',
                    'label' => 'Subtotal',
                    'type' => 'text',
                    'placeholder' => 'Buscar por subtotal',
                ],
                [
                    'name' => 'fecha_search',
                    'label' => 'Fecha Emisión',
                    'type' => 'date',
                    'placeholder' => 'Buscar por fecha',
                ],
                [
                    'name' => 'total_search',
                    'label' => 'Total',
                    'type' => 'text',
                    'placeholder' => 'Buscar por total',
                ],
                [
                    'name' => 'estado_search',
                    'label' => 'Estado',
                    'type' => 'select',
                    'options' => [
                        ['value' => '0', 'label' => 'Generado'],
                        ['value' => '1', 'label' => 'Aprobado(SP)'],
                        ['value' => '2', 'label' => 'Aprobado'],
                        ['value' => '3', 'label' => 'Ejecutado(SP)'],
                        ['value' => '4', 'label' => 'Finalizado'],
                        ['value' => '5', 'label' => 'Anulado'],
                    ],
                ],
            ],
            'exportRoutes' => [
                'pdf' => route('modules.ventas.cotizaciones.export', ['format' => 'pdf']),
                'xlsx' => route('modules.ventas.cotizaciones.export', ['format' => 'xlsx']),
            ],
            'tableWrapperClass' => 'cotizacion-table',
        ]);
    }

    private function buildVista1ManagementUrls(iterable $rows, Request $request): array
    {
        $authContext = $this->ticketsService->resolveAuthContext($request->session()->get('erp_auth', []));
        if (! $authContext['isAdmin']
            && (! $authContext['canAttendTickets'] || ! in_array(1, $authContext['allowedVistaIds'], true))) {
            return [];
        }

        $references = collect($rows)
            ->filter(fn ($row): bool => in_array((string) ($row->estado ?? ''), [
                CotizacionService::STATE_APROBADO_SP,
                CotizacionService::STATE_APROBADO,
            ], true))
            ->map(static function ($row): string {
                $batchId = trim((string) ($row->batch_id ?? ''));

                return $batchId !== '' ? $batchId : trim((string) ($row->nroCotizacion ?? ''));
            })
            ->filter()
            ->unique()
            ->values();

        if ($references->isEmpty()) {
            return [];
        }

        $ticketsByReference = DB::table('ticket')
            ->whereIn('pedidoReferencia', $references)
            ->orderByDesc('idticket')
            ->get(['idticket', 'pedidoReferencia', 'tipoOperacion_idtipoOperacion', 'estado'])
            ->groupBy('pedidoReferencia');
        $openTicketsByReference = [];
        foreach ($ticketsByReference as $reference => $tickets) {
            $ticket = $tickets->first();
            if (! is_object($ticket)) {
                continue;
            }

            $ticketId = (int) data_get($ticket, 'idticket', 0);
            $ticketState = mb_strtolower(trim((string) data_get($ticket, 'estado', '')), 'UTF-8');
            if ($ticketId <= 0 || in_array($ticketState, ['resuelto', 'cancelado'], true)) {
                continue;
            }

            $openTicketsByReference[(string) $reference] = $ticket;
        }
        if ($openTicketsByReference === []) {
            return [];
        }

        $operationIds = collect($openTicketsByReference)
            ->map(fn ($ticket): int => (int) $ticket->tipoOperacion_idtipoOperacion)
            ->filter(fn (int $operationId): bool => $operationId > 0)
            ->unique()
            ->values();
        $flowsByOperation = DB::table('flujo')
            ->whereIn('tipoOperacion_idtipoOperacion', $operationIds)
            ->orderBy('idflujo')
            ->get(['idflujo', 'tipoOperacion_idtipoOperacion'])
            ->unique('tipoOperacion_idtipoOperacion')
            ->keyBy('tipoOperacion_idtipoOperacion');
        $flowIds = $flowsByOperation->pluck('idflujo')->map(fn ($flowId): int => (int) $flowId)->all();
        if ($flowIds === []) {
            return [];
        }

        $vista1RulesByFlow = DB::table('flujoregla')
            ->whereIn('flujo_idflujo', $flowIds)
            ->where('vista_idvista', 1)
            ->where('estado', '1')
            ->orderBy('orden')
            ->orderBy('idflujoregla')
            ->get(['idflujoregla', 'flujo_idflujo'])
            ->unique('flujo_idflujo')
            ->keyBy('flujo_idflujo');

        $vista1RuleIdsByTicket = [];
        foreach ($openTicketsByReference as $reference => $ticket) {
            $flow = $flowsByOperation->get((int) $ticket->tipoOperacion_idtipoOperacion);
            $rule = $flow ? $vista1RulesByFlow->get((int) $flow->idflujo) : null;
            if ($rule) {
                $vista1RuleIdsByTicket[(int) $ticket->idticket] = (int) $rule->idflujoregla;
            }
        }
        if ($vista1RuleIdsByTicket === []) {
            return [];
        }

        $latestResultsByTicket = [];
        DB::table('historialflujo')
            ->whereIn('ticket_idticket', array_keys($vista1RuleIdsByTicket))
            ->whereIn('flujoregla_idflujoregla', array_values($vista1RuleIdsByTicket))
            ->orderBy('idhistorialflujo')
            ->get(['ticket_idticket', 'flujoregla_idflujoregla', 'resultado'])
            ->each(function ($history) use (&$latestResultsByTicket): void {
                $ticketId = (int) $history->ticket_idticket;
                $ruleId = (int) $history->flujoregla_idflujoregla;
                $latestResultsByTicket[$ticketId][$ruleId] = (string) $history->resultado;
            });

        $managementUrls = [];
        foreach ($openTicketsByReference as $reference => $ticket) {
            $ticketId = (int) $ticket->idticket;
            $vista1RuleId = $vista1RuleIdsByTicket[$ticketId] ?? null;
            if ($vista1RuleId === null
                || in_array($latestResultsByTicket[$ticketId][$vista1RuleId] ?? null, ['completado', 'finalizado'], true)) {
                continue;
            }

            $managementUrls[(string) $reference] = route('modules.tickets.show.vista', [
                'ticketId' => $ticketId,
                'vistaId' => 1,
            ]);
        }

        return $managementUrls;
    }

    public function export(Request $request, string $format)
    {
        $format = strtolower($format);
        if (! in_array($format, ['pdf', 'xlsx'], true)) {
            abort(404);
        }

        $selectedIds = $request->input('selectedIds', []);

        $rows = $this->baseQuery($request)->orderByDesc('c.fechaHoraEmision')->get();

        $rows->transform(function ($row) {
            $row->moneda_simbolo = $this->currencySymbol($row->moneda_detalle ?? null);
            $row->total_label = $this->formatMoney($row->total ?? null, $row->moneda_simbolo);
            $row->fecha_emision_label = $row->fechaHoraEmision ? date('d/m/Y H:i', strtotime($row->fechaHoraEmision)) : '-';
            $row->cliente_label = isset($row->cliente_label) && trim((string) ($row->cliente_label ?? '')) !== ''
                ? $row->cliente_label
                : ($row->razonSocial ?? $row->nombreComercial ?? '-');
            if (! isset($row->estado) || $row->estado === null || $row->estado === '') {
                $row->estado_label = '-';
            } else {
                $row->estado_label = $this->formatCotizacionEstadoName($row->estado);
            }
            $row->group_label = $this->formatCotizacionGroupLabel($row->batch_id ?? null);

            return $row;
        });

        $columns = [
            ['key' => 'nroCotizacion', 'label' => 'Nro. Cotización'],
            ['key' => 'cliente_label', 'label' => 'Cliente'],
            ['key' => 'vigencia_detalle', 'label' => 'Vigencia de oferta'],
            // ['key' => 'entidadCotizadora', 'label' => 'Entidad Cotizadora'],
            ['key' => 'group_label', 'label' => 'Grupo / Batch ID'],
            ['key' => 'estado_label', 'label' => 'Estado'],
            ['key' => 'fecha_emision_label', 'label' => 'Fecha Emisión'],
            ['key' => 'total_label', 'label' => 'Total'],
        ];

        $filename = 'cotizaciones_export_'.now()->format('Ymd_His').'.'.$format;

        if (! empty($selectedIds) && is_array($selectedIds)) {
            $rows = $this->baseQuery($request)->whereIn('c.nroCotizacion', array_values($selectedIds))->orderBy('c.fechaHoraEmision')->get();

            $rows->transform(function ($row) {
                $row->moneda_simbolo = $this->currencySymbol($row->moneda_detalle ?? null);
                $row->total_label = $this->formatMoney($row->total ?? null, $row->moneda_simbolo);
                $row->fecha_emision_label = $row->fechaHoraEmision ? date('d/m/Y H:i', strtotime($row->fechaHoraEmision)) : '-';
                $row->cliente_label = isset($row->cliente_label) && trim((string) ($row->cliente_label ?? '')) !== ''
                    ? $row->cliente_label
                    : ($row->razonSocial ?? $row->nombreComercial ?? '-');
                if (! isset($row->estado) || $row->estado === null || $row->estado === '') {
                    $row->estado_label = '-';
                } else {
                    $row->estado_label = $this->formatCotizacionEstadoName($row->estado);
                }
                $row->group_label = $this->formatCotizacionGroupLabel($row->batch_id ?? null);

                return $row;
            });

            if ($format === 'xlsx') {
                return $this->exportXlsxResponse($rows, $columns, $filename);
            }

            return $this->exportPdfResponse($rows, $columns, 'Listado de Cotizaciones', $filename);
        }

        if ($format === 'xlsx') {
            return $this->exportXlsxResponse($rows, $columns, $filename);
        }

        return $this->exportPdfResponse($rows, $columns, 'Listado de Cotizaciones', $filename);
    }

    public function create(Request $request): View
    {
        $data = $this->cotizacionService->prepareCreateViewData($request);

        return view('ventas.cotizaciones.cotizacion-form', [
            'title' => 'Nueva Cotización',
            'moduleTitle' => 'Cotizaciones',
            'mode' => 'create',
            'formAction' => route('modules.ventas.cotizaciones.store'),
            'backRoute' => route('modules.ventas.cotizaciones.index'),
            'record' => $data['record'],
            'fields' => $data['fields'],
            'readOnly' => false,
            'copyAsGroup' => $data['copyAsGroup'] ?? false,
            'copyGroupFields' => $data['copyGroupFields'] ?? [],
        ] + ['almacenes' => $data['almacenes'], 'paquetes' => $data['paquetes'], 'detalles' => $data['detalles']]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validateCotizacion($request, 'create');
        $downloadAfterSave = $request->boolean('download_after_save', false);
        $includeImage = $request->input('include_image', '1') === '1' ? '1' : '0';
        $groupConfirm = $request->boolean('group_confirm', false);

        if ($request->has('cotizaciones')) {
            $cotizaciones = $request->input('cotizaciones');
            $downloadUrls = [];
            $createdIds = [];
            $batchId = null;

            DB::transaction(function () use ($validated, $cotizaciones, $request, &$downloadUrls, &$createdIds, &$batchId, $includeImage, $groupConfirm): void {
                $nextIndividualBatchId = null;
                if ($groupConfirm && is_array($cotizaciones) && count($cotizaciones) >= 2) {
                    $batchId = $this->generateBatchId('GRP');
                }

                foreach ($cotizaciones as $tipo => $datosCotizacion) {
                    $payload = $this->preparePayload($validated);
                    // Determinar entidadCotizadora: preferir valor enviado, sino derivar desde tipodocumento, sino usar 'Cotización'
                    if ($request->has('entidadCotizadora') && trim((string) $request->input('entidadCotizadora', '')) !== '') {
                        $payload['entidadCotizadora'] = trim((string) $request->input('entidadCotizadora'));
                    } else {
                        $tipoForEntity = $payload['tipoDocumento_idtipoDocumento'] ?? null;
                        if (! empty($tipoForEntity)) {
                            $detalle = DB::table('tipodocumento')->where('idtipoDocumento', $tipoForEntity)->value('detalle');
                            $payload['entidadCotizadora'] = $detalle ? trim((string) $detalle) : 'Cotización';
                        } else {
                            $payload['entidadCotizadora'] = 'Cotización';
                        }
                    }
                    $payload['estado'] = CotizacionService::STATE_GENERADO;

                    // Merge group-specific general values if present
                    $payload['vigenciaOferta_idvigenciaOferta'] = $datosCotizacion['vigenciaOferta_idvigenciaOferta'] ?? $validated['vigenciaOferta_idvigenciaOferta'] ?? null;
                    $payload['formaPago_idformaPago'] = $datosCotizacion['formaPago_idformaPago'] ?? $validated['formaPago_idformaPago'] ?? null;
                    $payload['moneda_idmoneda'] = $datosCotizacion['moneda_idmoneda'] ?? $validated['moneda_idmoneda'] ?? null;
                    $payload['comentario'] = $datosCotizacion['comentario'] ?? $validated['comentario'] ?? null;

                    // El subtotal se calcula desde las líneas para no depender del campo visual oculto.
                    $detalles = $datosCotizacion['detalle'] ?? [];
                    $computedSubtotal = 0.0;
                    foreach ($detalles as $detalle) {
                        $precio = (float) ($detalle['precioUnitario'] ?? 0);
                        $cantidad = (float) ($detalle['cantidad'] ?? 0);
                        $descuentoLinea = (float) ($detalle['descuento'] ?? 0);
                        $computedSubtotal += round($cantidad * $precio * (1 - ($descuentoLinea / 100)), 2);
                    }

                    // Sobrescribir totales por cotización
                    $payload['subtotal'] = round($computedSubtotal, 2);
                    $payload['descuento'] = $datosCotizacion['descuento'] ?? 0;
                    $payload['igv'] = $datosCotizacion['igv'] ?? 0;
                    $payload['total'] = $datosCotizacion['total'] ?? 0;

                    $tipoId = (int) ($payload['tipoDocumento_idtipoDocumento'] ?? 0);
                    if ($tipoId > 0) {
                        $alloc = CorrelativoService::allocateNext($tipoId, 'cotizacion', 'nroCotizacion');
                        $payload['nroCotizacion'] = $alloc['formatted'];
                    }

                    if (empty($payload['fechaHoraEmision'])) {
                        $payload['fechaHoraEmision'] = now()->format('Y-m-d H:i:s');
                    }

                    if ($batchId !== null) {
                        $payload['batch_id'] = $batchId;
                    } else {
                        if ($nextIndividualBatchId === null) {
                            $nextIndividualBatchId = $this->generateBatchId('IND');
                        } else {
                            $nextIndividualBatchId = $this->incrementBatchId($nextIndividualBatchId);
                        }
                        $payload['batch_id'] = $nextIndividualBatchId;
                    }

                    DB::table('cotizacion')->insert($payload);
                    $createdIds[] = $payload['nroCotizacion'];
                    $downloadUrls[] = route('modules.ventas.cotizaciones.pdf', [
                        'id' => $payload['nroCotizacion'],
                        'include_image' => $includeImage,
                    ]);

                    $rows = [];
                    foreach ($detalles as $d) {
                        $precio = isset($d['precioUnitario']) ? (float) $d['precioUnitario'] : 0.0;
                        $cantidad = isset($d['cantidad']) ? (float) $d['cantidad'] : 0.0;
                        $descuento = isset($d['descuento']) ? (float) $d['descuento'] : 0.0;
                        $total = round($cantidad * $precio * (1 - ($descuento / 100)), 2);

                        $rows[] = [
                            'cotizacion_nroCotizacion' => $payload['nroCotizacion'],
                            'almacen_idalmacen' => isset($d['almacen_idalmacen']) ? (int) $d['almacen_idalmacen'] : null,
                            'precioUnitario' => $precio,
                            'cantidad' => $cantidad,
                            'descuento' => $descuento,
                            'total' => $total,
                        ];
                    }

                    if (! empty($rows)) {
                        DB::table('detallecotizacion')->insert($rows);
                    }

                    $this->publishResourceEvent(self::LOCK_RESOURCE, (string) $payload['nroCotizacion'], 'created');
                }
            });

            if ($downloadAfterSave && ! empty($createdIds)) {
                if ($groupConfirm && is_array($cotizaciones) && count($cotizaciones) >= 2 && ! empty($batchId)) {
                    $downloadUrls = [route('modules.ventas.cotizaciones.pdf-grupo', [
                        'batch_id' => $batchId,
                        'include_image' => $includeImage,
                    ])];
                }

                return redirect()
                    ->route('modules.ventas.cotizaciones.index')
                    ->with('success', 'Cotizaciones generadas correctamente.')
                    ->with('download_pdf_urls', $downloadUrls)
                    ->with('download_pdf_url', $downloadUrls[0] ?? null);
            }

            return redirect()
                ->route('modules.ventas.cotizaciones.index')
                ->with('success', 'Cotizaciones generadas correctamente.');
        }

        // LOGICA ANTERIOR PARA UNA SOLA COTIZACION
        $payload = $this->preparePayload($validated);
        if ($request->has('entidadCotizadora') && trim((string) $request->input('entidadCotizadora', '')) !== '') {
            $payload['entidadCotizadora'] = trim((string) $request->input('entidadCotizadora'));
        } else {
            $tipoForEntity = $payload['tipoDocumento_idtipoDocumento'] ?? null;
            if (! empty($tipoForEntity)) {
                $detalle = DB::table('tipodocumento')->where('idtipoDocumento', $tipoForEntity)->value('detalle');
                $payload['entidadCotizadora'] = $detalle ? trim((string) $detalle) : 'Cotización';
            } else {
                $payload['entidadCotizadora'] = 'Cotización';
            }
        }

        $payload['estado'] = CotizacionService::STATE_GENERADO;
        $payload['batch_id'] = $this->generateBatchId('IND');

        $computedSubtotal = 0.0;
        foreach ($request->input('detalle', []) as $detalle) {
            $precio = (float) ($detalle['precioUnitario'] ?? 0);
            $cantidad = (float) ($detalle['cantidad'] ?? 0);
            $descuentoLinea = (float) ($detalle['descuento'] ?? 0);
            $computedSubtotal += round($cantidad * $precio * (1 - ($descuentoLinea / 100)), 2);
        }
        $payload['subtotal'] = round($computedSubtotal, 2);

        $tipoId = (int) ($payload['tipoDocumento_idtipoDocumento'] ?? 0);
        if ($tipoId > 0) {
            $alloc = CorrelativoService::allocateNext($tipoId, 'cotizacion', 'nroCotizacion');
            $payload['nroCotizacion'] = $alloc['formatted'];
        }

        if (empty($payload['fechaHoraEmision'])) {
            $payload['fechaHoraEmision'] = now()->format('Y-m-d H:i:s');
        }

        DB::transaction(function () use ($payload, $request): void {
            DB::table('cotizacion')->insert($payload);

            $detalles = $request->input('detalle', []);
            $rows = [];
            foreach ($detalles as $d) {
                $precio = isset($d['precioUnitario']) ? (float) $d['precioUnitario'] : 0.0;
                $cantidad = isset($d['cantidad']) ? (float) $d['cantidad'] : 0.0;
                $descuento = isset($d['descuento']) ? (float) $d['descuento'] : 0.0;
                $total = round($cantidad * $precio * (1 - ($descuento / 100)), 2);

                $rows[] = [
                    'cotizacion_nroCotizacion' => $payload['nroCotizacion'],
                    'almacen_idalmacen' => isset($d['almacen_idalmacen']) ? (int) $d['almacen_idalmacen'] : null,
                    'precioUnitario' => $precio,
                    'cantidad' => $cantidad,
                    'descuento' => $descuento,
                    'total' => $total,
                ];
            }

            if (! empty($rows)) {
                DB::table('detallecotizacion')->insert($rows);
            }

            $this->publishResourceEvent(self::LOCK_RESOURCE, (string) $payload['nroCotizacion'], 'created');
        });

        $downloadUrl = route('modules.ventas.cotizaciones.pdf', [
            'id' => $payload['nroCotizacion'],
            'include_image' => $includeImage,
        ]);

        if ($downloadAfterSave) {
            return redirect()
                ->route('modules.ventas.cotizaciones.index')
                ->with('success', 'Registro de cotización creado correctamente.')
                ->with('download_pdf_urls', [$downloadUrl])
                ->with('download_pdf_url', $downloadUrl);
        }

        return redirect()
            ->route('modules.ventas.cotizaciones.index')
            ->with('success', 'Registro de cotización creado correctamente.');
    }

    public function previewSinglePdf(Request $request, string $id)
    {
        $includeImage = $request->input('include_image', '1') === '1';
        $quote = DB::table('cotizacion as c')
            ->leftJoin('cliente as cli', 'c.cliente_idcliente', '=', 'cli.idcliente')
            ->leftJoin('tipodocumento as td', 'c.tipoDocumento_idtipoDocumento', '=', 'td.idtipoDocumento')
            ->leftJoin('vigenciaoferta as v', 'c.vigenciaOferta_idvigenciaOferta', '=', 'v.idvigenciaOferta')
            ->leftJoin('formapago as fp', 'c.formaPago_idformaPago', '=', 'fp.idformaPago')
            ->leftJoin('moneda as m', 'c.moneda_idmoneda', '=', 'm.idmoneda')
            ->leftJoin('personal as p', 'c.personal_dniPersonal', '=', 'p.dniPersonal')
            ->select([
                'c.*',
                'td.detalle as tipoDocumento_nombre',
                DB::raw("COALESCE(cli.razonSocial, cli.nombreComercial, c.cliente_idcliente, 'Cliente sin nombre') as cliente_label"),
                DB::raw('(select ct.nombreApellido from contacto as ct where ct.cliente_idcliente = c.cliente_idcliente order by ct.default desc, ct.idcontacto desc limit 1) as nombreApellido'),
                'v.detalle as vigencia_detalle',
                'fp.detalle as formaPago_detalle',
                'fp.tiempo as formaPago_tiempo',
                'm.detalle as moneda_detalle',
                'p.nombre as personal_nombre',
                'p.apellido as personal_apellido',
            ])
            ->where('c.nroCotizacion', $id)
            ->first();

        if (! $quote) {
            abort(404);
        }

        $formaPagoDetalle = trim((string) ($quote->formaPago_detalle ?? ''));
        $formaPagoTiempo = (int) ($quote->formaPago_tiempo ?? 0);
        if ($formaPagoTiempo > 0 && ! str_contains(mb_strtolower($formaPagoDetalle), 'contado')) {
            $formaPagoDetalle .= ' ('.$formaPagoTiempo.' días)';
        }
        $quote->formaPago_detalle = $formaPagoDetalle;
        $quote->moneda_simbolo = $this->currencySymbol($quote->moneda_detalle ?? null);

        $items = DB::table('detallecotizacion as d')
            ->leftJoin('almacen as a', 'd.almacen_idalmacen', '=', 'a.idalmacen')
            ->leftJoin('tipoelemento as te', 'a.tipoElemento_idtipoElemento', '=', 'te.idtipoElemento')
            ->where('d.cotizacion_nroCotizacion', $id)
            ->select([
                'a.detalle as producto',
                'a.imagen as producto_imagen',
                'a.periodo as periodo',
                'te.nombre as tipo_nombre',
                'd.precioUnitario',
                'd.cantidad',
                'd.descuento',
                'd.total',
            ])
            ->orderBy('d.iddetalleCotizacion')
            ->get()
            ->map(function ($item) use ($quote) {
                $item->tipo_nombre = trim((string) ($item->tipo_nombre ?? ''));
                $item->precio_label = $this->formatMoney($item->precioUnitario, $quote->moneda_simbolo);
                $item->igv_label = $this->formatMoney($this->calculateIgvFromIncludedTotal($item->total ?? 0), $quote->moneda_simbolo);
                $item->total_label = $this->formatMoney($item->total, $quote->moneda_simbolo);
                $item->descuento_label = is_numeric($item->descuento) ? number_format($item->descuento, 2, '.', ',').'%' : '-';

                return $item;
            });

        $descuentoPercent = (float) ($quote->descuento ?? 0);
        $totalGeneral = (float) ($quote->total ?? 0);
        $igvAmount = $this->calculateIgvFromIncludedTotal($totalGeneral);
        $importe = round($totalGeneral - $igvAmount, 2);
        $descuentoAmount = round((float) ($quote->subtotal ?? 0) * $descuentoPercent / 100, 2);
        $subtotalAfterDiscount = round((float) ($quote->subtotal ?? 0) - $descuentoAmount, 2);

        $sectionTitle = 'EQUIPAMIENTO';
        foreach ($items as $item) {
            $tipo = strtoupper($item->tipo_nombre ?? '');
            if (str_contains($tipo, 'SERVIC')) {
                $sectionTitle = 'SERVICIOS TÉCNICOS';
                break;
            }
            if (str_contains($tipo, 'PLAN')) {
                $sectionTitle = 'PLANES';
                break;
            }
        }

        $viewName = $includeImage ? 'ventas.cotizaciones.pdf-img' : 'ventas.cotizaciones.pdf';
        $pdf = Pdf::loadView($viewName, [
            'quote' => $quote,
            'items' => $items,
            'section_title' => $sectionTitle,
            'importe_label' => $this->formatMoney($importe, $quote->moneda_simbolo),
            'descuento_amount_label' => $this->formatMoney($descuentoAmount, $quote->moneda_simbolo),
            'subtotal_after_discount_label' => $this->formatMoney($subtotalAfterDiscount, $quote->moneda_simbolo),
            'igv_amount_label' => $this->formatMoney($igvAmount, $quote->moneda_simbolo),
            'total_general_label' => $this->formatMoney($totalGeneral, $quote->moneda_simbolo),
            'descuento_percent' => $descuentoPercent,
            'include_image' => $includeImage,
        ]);

        $pdf->render();
        $canvas = $pdf->getDomPDF()->getCanvas();
        $pageText = 'Página {PAGE_NUM} de {PAGE_COUNT}';
        $font = 'helvetica';
        $fontSize = 10;
        $marginRight = -95;
        $marginBottom = 28;
        $textWidth = $canvas->get_text_width($pageText, $font, $fontSize);
        $x = max(30, $canvas->get_width() - $textWidth - $marginRight);
        $y = $canvas->get_height() - $marginBottom;
        $canvas->page_text($x, $y, $pageText, $font, $fontSize, [0, 0, 0]);

        $filename = $this->buildQuotePdfFileName($quote, $id);

        return $pdf->stream($filename);
    }

    public function downloadPdf(Request $request, string $id)
    {
        $includeImage = $request->input('include_image', '1') === '1';
        $quote = DB::table('cotizacion as c')
            ->leftJoin('cliente as cli', 'c.cliente_idcliente', '=', 'cli.idcliente')
            ->leftJoin('tipodocumento as td', 'c.tipoDocumento_idtipoDocumento', '=', 'td.idtipoDocumento')
            ->leftJoin('vigenciaoferta as v', 'c.vigenciaOferta_idvigenciaOferta', '=', 'v.idvigenciaOferta')
            ->leftJoin('formapago as fp', 'c.formaPago_idformaPago', '=', 'fp.idformaPago')
            ->leftJoin('moneda as m', 'c.moneda_idmoneda', '=', 'm.idmoneda')
            ->leftJoin('personal as p', 'c.personal_dniPersonal', '=', 'p.dniPersonal')
            ->select([
                'c.*',
                'td.detalle as tipoDocumento_nombre',
                DB::raw("COALESCE(cli.razonSocial, cli.nombreComercial, c.cliente_idcliente, 'Cliente sin nombre') as cliente_label"),
                DB::raw('(select ct.nombreApellido from contacto as ct where ct.cliente_idcliente = c.cliente_idcliente order by ct.default desc, ct.idcontacto desc limit 1) as nombreApellido'),
                'v.detalle as vigencia_detalle',
                'fp.detalle as formaPago_detalle',
                'fp.tiempo as formaPago_tiempo',
                'm.detalle as moneda_detalle',
                'p.nombre as personal_nombre',
                'p.apellido as personal_apellido',
            ])
            ->where('c.nroCotizacion', $id)
            ->first();

        if (! $quote) {
            abort(404);
        }

        $formaPagoDetalle = trim((string) ($quote->formaPago_detalle ?? ''));
        $formaPagoTiempo = (int) ($quote->formaPago_tiempo ?? 0);
        if ($formaPagoTiempo > 0 && ! str_contains(mb_strtolower($formaPagoDetalle), 'contado')) {
            $formaPagoDetalle .= ' ('.$formaPagoTiempo.' días)';
        }
        $quote->formaPago_detalle = $formaPagoDetalle;
        $quote->moneda_simbolo = $this->currencySymbol($quote->moneda_detalle ?? null);

        $items = DB::table('detallecotizacion as d')
            ->leftJoin('almacen as a', 'd.almacen_idalmacen', '=', 'a.idalmacen')
            ->leftJoin('tipoelemento as te', 'a.tipoElemento_idtipoElemento', '=', 'te.idtipoElemento')
            ->where('d.cotizacion_nroCotizacion', $id)
            ->select([
                'a.detalle as producto',
                'a.imagen as producto_imagen',
                'a.periodo as periodo',
                'te.nombre as tipo_nombre',
                'd.precioUnitario',
                'd.cantidad',
                'd.descuento',
                'd.total',
            ])
            ->orderBy('d.iddetalleCotizacion')
            ->get()
            ->map(function ($item) use ($quote) {
                $item->tipo_nombre = trim((string) ($item->tipo_nombre ?? ''));
                $item->precio_label = $this->formatMoney($item->precioUnitario, $quote->moneda_simbolo);
                $item->igv_label = $this->formatMoney($this->calculateIgvFromIncludedTotal($item->total ?? 0), $quote->moneda_simbolo);
                $item->total_label = $this->formatMoney($item->total, $quote->moneda_simbolo);
                $item->descuento_label = is_numeric($item->descuento) ? number_format($item->descuento, 2, '.', ',').'%' : '-';

                return $item;
            });

        $descuentoPercent = (float) ($quote->descuento ?? 0);
        $totalGeneral = (float) ($quote->total ?? 0);
        $igvAmount = $this->calculateIgvFromIncludedTotal($totalGeneral);
        $importe = round($totalGeneral - $igvAmount, 2);
        $descuentoAmount = round((float) ($quote->subtotal ?? 0) * $descuentoPercent / 100, 2);
        $subtotalAfterDiscount = round((float) ($quote->subtotal ?? 0) - $descuentoAmount, 2);

        $sectionTitle = 'EQUIPAMIENTO';
        foreach ($items as $item) {
            $tipo = strtoupper($item->tipo_nombre ?? '');
            if (str_contains($tipo, 'SERVIC')) {
                $sectionTitle = 'SERVICIOS TÉCNICOS';
                break;
            }
            if (str_contains($tipo, 'PLAN')) {
                $sectionTitle = 'PLANES';
                break;
            }
        }

        $viewName = $includeImage ? 'ventas.cotizaciones.pdf-img' : 'ventas.cotizaciones.pdf';
        $pdf = Pdf::loadView($viewName, [
            'quote' => $quote,
            'items' => $items,
            'section_title' => $sectionTitle,
            'importe_label' => $this->formatMoney($importe, $quote->moneda_simbolo),
            'descuento_amount_label' => $this->formatMoney($descuentoAmount, $quote->moneda_simbolo),
            'subtotal_after_discount_label' => $this->formatMoney($subtotalAfterDiscount, $quote->moneda_simbolo),
            'igv_amount_label' => $this->formatMoney($igvAmount, $quote->moneda_simbolo),
            'total_general_label' => $this->formatMoney($totalGeneral, $quote->moneda_simbolo),
            'descuento_percent' => $descuentoPercent,
            'include_image' => $includeImage,
        ]);

        $pdf->render();
        $canvas = $pdf->getDomPDF()->getCanvas();
        $pageText = 'Página {PAGE_NUM} de {PAGE_COUNT}';
        $font = 'helvetica';
        $fontSize = 10;
        $marginRight = -95;
        $marginBottom = 28;
        $textWidth = $canvas->get_text_width($pageText, $font, $fontSize);
        $x = max(30, $canvas->get_width() - $textWidth - $marginRight);
        $y = $canvas->get_height() - $marginBottom;
        $canvas->page_text($x, $y, $pageText, $font, $fontSize, [0, 0, 0]);

        $filename = $this->buildQuotePdfFileName($quote, $id);

        return $request->boolean('preview')
            ? $pdf->stream($filename)
            : $pdf->download($filename);
    }

    public function downloadGroupPdf(Request $request, string $batch_id)
    {
        $includeImage = $request->input('include_image', '1') === '1';

        $quotes = DB::table('cotizacion as c')
            ->leftJoin('cliente as cli', 'c.cliente_idcliente', '=', 'cli.idcliente')
            ->leftJoin('tipodocumento as td', 'c.tipoDocumento_idtipoDocumento', '=', 'td.idtipoDocumento')
            ->leftJoin('vigenciaoferta as v', 'c.vigenciaOferta_idvigenciaOferta', '=', 'v.idvigenciaOferta')
            ->leftJoin('formapago as fp', 'c.formaPago_idformaPago', '=', 'fp.idformaPago')
            ->leftJoin('moneda as m', 'c.moneda_idmoneda', '=', 'm.idmoneda')
            ->leftJoin('personal as p', 'c.personal_dniPersonal', '=', 'p.dniPersonal')
            ->select([
                'c.*',
                'td.detalle as tipoDocumento_nombre',
                DB::raw("COALESCE(cli.razonSocial, cli.nombreComercial, c.cliente_idcliente, 'Cliente sin nombre') as cliente_label"),
                DB::raw('(select ct.nombreApellido from contacto as ct where ct.cliente_idcliente = c.cliente_idcliente order by ct.default desc, ct.idcontacto desc limit 1) as nombreApellido'),
                'v.detalle as vigencia_detalle',
                'fp.detalle as formaPago_detalle',
                'fp.tiempo as formaPago_tiempo',
                'm.detalle as moneda_detalle',
                'p.nombre as personal_nombre',
                'p.apellido as personal_apellido',
            ])
            ->where('c.batch_id', $batch_id)
            ->orderBy('c.fechaHoraEmision', 'asc')
            ->get();

        if ($quotes->isEmpty()) {
            abort(404, 'No se encontraron cotizaciones para este grupo.');
        }

        $quotesData = [];

        foreach ($quotes as $quote) {
            $formaPagoDetalle = trim((string) ($quote->formaPago_detalle ?? ''));
            $formaPagoTiempo = (int) ($quote->formaPago_tiempo ?? 0);
            if ($formaPagoTiempo > 0 && ! str_contains(mb_strtolower($formaPagoDetalle), 'contado')) {
                $formaPagoDetalle .= ' ('.$formaPagoTiempo.' días)';
            }
            $quote->formaPago_detalle = $formaPagoDetalle;

            $quote->moneda_simbolo = $this->currencySymbol($quote->moneda_detalle ?? null);

            $items = DB::table('detallecotizacion as d')
                ->leftJoin('almacen as a', 'd.almacen_idalmacen', '=', 'a.idalmacen')
                ->leftJoin('tipoelemento as te', 'a.tipoElemento_idtipoElemento', '=', 'te.idtipoElemento')
                ->where('d.cotizacion_nroCotizacion', $quote->nroCotizacion)
                ->select([
                    'a.detalle as producto',
                    'a.imagen as producto_imagen',
                    'a.periodo as periodo',
                    'te.nombre as tipo_nombre',
                    'd.precioUnitario',
                    'd.cantidad',
                    'd.descuento',
                    'd.total',
                ])
                ->orderBy('d.iddetalleCotizacion')
                ->get()
                ->map(function ($item) use ($quote) {
                    $item->tipo_nombre = trim((string) ($item->tipo_nombre ?? ''));
                    $item->precio_label = $this->formatMoney($item->precioUnitario, $quote->moneda_simbolo);
                    $itemSubtotal = (float) ($item->total ?? 0);
                    $itemIgv = $this->calculateIgvFromIncludedTotal($itemSubtotal);
                    $item->igv_label = $this->formatMoney($itemIgv, $quote->moneda_simbolo);
                    $item->total_label = $this->formatMoney($itemSubtotal, $quote->moneda_simbolo);
                    $item->descuento_label = is_numeric($item->descuento) ? number_format($item->descuento, 2, '.', ',').'%' : '-';

                    return $item;
                });

            $descuentoPercent = (float) ($quote->descuento ?? 0);
            $totalGeneral = $items->sum(fn ($item) => (float) ($item->total ?? 0));
            $igvAmount = $this->calculateIgvFromIncludedTotal($totalGeneral);
            $importe = round($totalGeneral - $igvAmount, 2);
            $descuentoAmount = round((float) ($quote->subtotal ?? 0) * $descuentoPercent / 100, 2);
            $subtotalAfterDiscount = round((float) ($quote->subtotal ?? 0) - $descuentoAmount, 2);

            $sectionTitle = 'EQUIPAMIENTO';
            foreach ($items as $item) {
                $tipo = strtoupper($item->tipo_nombre ?? '');
                if (str_contains($tipo, 'SERVIC')) {
                    $sectionTitle = 'SERVICIOS TÉCNICOS';
                    break;
                }
                if (str_contains($tipo, 'PLAN')) {
                    $sectionTitle = 'PLANES';
                    break;
                }
            }

            $quotesData[] = [
                'quote' => $quote,
                'items' => $items,
                'section_title' => $sectionTitle,
                'importe_label' => $this->formatMoney($importe, $quote->moneda_simbolo),
                'descuento_amount_label' => $this->formatMoney($descuentoAmount, $quote->moneda_simbolo),
                'subtotal_after_discount_label' => $this->formatMoney($subtotalAfterDiscount, $quote->moneda_simbolo),
                'igv_amount_label' => $this->formatMoney($igvAmount, $quote->moneda_simbolo),
                'total_general_label' => $this->formatMoney($totalGeneral, $quote->moneda_simbolo),
                'descuento_percent' => $descuentoPercent,
            ];
        }

        $quotesData = $this->sortQuoteGroupsForPdf($quotesData);

        $pdf = Pdf::loadView('ventas.cotizaciones.pdf-grupo', [
            'quotesData' => $quotesData,
            'include_image' => $includeImage,
            'batchId' => $batch_id,
        ]);

        $pdf->render();
        $canvas = $pdf->getDomPDF()->getCanvas();
        $pageText = 'Página {PAGE_NUM} de {PAGE_COUNT}';
        $font = 'helvetica';
        $fontSize = 10;
        $marginRight = -95;
        $marginBottom = 28;
        $textWidth = $canvas->get_text_width($pageText, $font, $fontSize);
        $x = max(30, $canvas->get_width() - $textWidth - $marginRight);
        $y = $canvas->get_height() - $marginBottom;
        $canvas->page_text($x, $y, $pageText, $font, $fontSize, [0, 0, 0]);

        $filename = $this->buildQuotePdfFileName($quotes->first(), $batch_id);

        return $request->boolean('preview')
            ? $pdf->stream($filename)
            : $pdf->download($filename);
    }

    public function previewPdf(Request $request)
    {
        $clienteId = $request->input('cliente_idcliente');
        $direccion = $request->input('direccion');
        $telefono = $request->input('telefono');
        $correo = $request->input('correo');
        $vigenciaId = $request->input('vigenciaOferta_idvigenciaOferta');
        $vigenciaGlobalId = $vigenciaId;
        $contactoSeleccionado = $request->input('contactoSeleccionado');
        $tipoDocCliente = $request->input('tipoDocumentoIDCliente');
        $personalDni = $request->input('personal_dniPersonal');
        $fechaHoraEmision = $request->input('fechaHoraEmision') ?: now()->format('Y-m-d H:i:s');
        $includeImage = $request->input('include_image', '1') === '1';

        $cliente = DB::table('cliente')->where('idcliente', $clienteId)->first();
        $clienteLabel = $cliente ? ($cliente->razonSocial ?: ($cliente->nombreComercial ?: $clienteId)) : 'Cliente sin nombre';

        $contactoQuery = DB::table('contacto')
            ->where('cliente_idcliente', $clienteId);
        if (is_numeric($contactoSeleccionado)) {
            $contactoQuery->where('idcontacto', (int) $contactoSeleccionado);
        } else {
            $contactoQuery
                ->orderByDesc('default')
                ->orderByDesc('idcontacto');
        }
        $nombreContacto = $contactoQuery->value('nombreApellido');

        $personal = DB::table('personal')->where('dniPersonal', $personalDni)->first();
        $personalNombre = $personal ? $personal->nombre : '';
        $personalApellido = $personal ? $personal->apellido : '';

        $parsedDate = null;
        if ($fechaHoraEmision) {
            try {
                if (str_contains($fechaHoraEmision, '/')) {
                    $parsedDate = Carbon::createFromFormat('d/m/Y H:i', $fechaHoraEmision)->format('Y-m-d H:i:s');
                } else {
                    $parsedDate = Carbon::parse($fechaHoraEmision)->format('Y-m-d H:i:s');
                }
            } catch (\Exception $e) {
                $parsedDate = now()->format('Y-m-d H:i:s');
            }
        } else {
            $parsedDate = now()->format('Y-m-d H:i:s');
        }

        $quotesData = [];
        $cotizaciones = $request->input('cotizaciones');

        if (empty($cotizaciones)) {
            $vigenciaId = $request->input('vigenciaOferta_idvigenciaOferta');
            $formaPagoId = $request->input('formaPago_idformaPago');
            $monedaId = $request->input('moneda_idmoneda');
            $comentario = $request->input('comentario');
            $subtotal = (float) $request->input('subtotal', 0);
            $descuento = (float) $request->input('descuento', 0);
            $igv = (float) $request->input('igv', 0);
            $total = (float) $request->input('total', 0);
            $detalle = $request->input('detalle', []);

            $cotizaciones = [
                'EQUIPAMIENTO' => [
                    'tipo_nombre' => 'EQUIPAMIENTO',
                    'vigenciaOferta_idvigenciaOferta' => $vigenciaId,
                    'formaPago_idformaPago' => $formaPagoId,
                    'moneda_idmoneda' => $monedaId,
                    'comentario' => $comentario,
                    'subtotal' => $subtotal,
                    'descuento' => $descuento,
                    'igv' => $igv,
                    'total' => $total,
                    'detalle' => $detalle,
                ],
            ];
        }

        $vigenciaIds = [];
        if ($vigenciaGlobalId !== null && $vigenciaGlobalId !== '') {
            $vigenciaIds[] = $vigenciaGlobalId;
        }
        $formaPagoIds = [];
        $monedaIds = [];
        $almacenIds = [];

        foreach ($cotizaciones as $tipo => $datos) {
            if (isset($datos['vigenciaOferta_idvigenciaOferta'])) {
                $vigenciaIds[] = $datos['vigenciaOferta_idvigenciaOferta'];
            }
            if (isset($datos['formaPago_idformaPago'])) {
                $formaPagoIds[] = $datos['formaPago_idformaPago'];
            }
            if (isset($datos['moneda_idmoneda'])) {
                $monedaIds[] = $datos['moneda_idmoneda'];
            }

            $detalles = $datos['detalle'] ?? [];
            foreach ($detalles as $d) {
                if (isset($d['almacen_idalmacen'])) {
                    $almacenIds[] = $d['almacen_idalmacen'];
                }
            }
        }

        $vigencias = DB::table('vigenciaoferta')->whereIn('idvigenciaOferta', array_unique($vigenciaIds))->get()->keyBy('idvigenciaOferta');
        $formasPago = DB::table('formapago')->whereIn('idformaPago', array_unique($formaPagoIds))->get()->keyBy('idformaPago');
        $monedas = DB::table('moneda')->whereIn('idmoneda', array_unique($monedaIds))->get()->keyBy('idmoneda');
        $productos = DB::table('almacen as a')
            ->leftJoin('tipoelemento as te', 'a.tipoElemento_idtipoElemento', '=', 'te.idtipoElemento')
            ->whereIn('a.idalmacen', array_unique($almacenIds))
            ->select(['a.idalmacen', 'a.detalle', 'a.imagen', 'a.periodo', 'te.nombre as tipo_nombre'])
            ->get()
            ->keyBy('idalmacen');

        $tempNroIndex = 1;

        foreach ($cotizaciones as $tipo => $datos) {
            $tipoNombre = $datos['tipo_nombre'] ?? $tipo;
            // La previsualización usa los valores por grupo; conservar el valor global como respaldo.
            $vigenciaId = $datos['vigenciaOferta_idvigenciaOferta'] ?? $vigenciaGlobalId;
            $formaPagoId = $datos['formaPago_idformaPago'] ?? null;
            $monedaId = $datos['moneda_idmoneda'] ?? null;

            $vig = $vigencias->get($vigenciaId);
            $fp = $formasPago->get($formaPagoId);
            $m = $monedas->get($monedaId);

            $monedaDetalle = $m ? $m->detalle : 'Dolar';
            $monedaSimbolo = $this->currencySymbol($monedaDetalle);

            $detalles = $datos['detalle'] ?? [];
            $computedSubtotal = 0.0;
            foreach ($detalles as $detalle) {
                $precio = (float) ($detalle['precioUnitario'] ?? 0);
                $cantidad = (float) ($detalle['cantidad'] ?? 0);
                $descuentoLinea = (float) ($detalle['descuento'] ?? 0);
                $computedSubtotal += round($cantidad * $precio * (1 - ($descuentoLinea / 100)), 2);
            }

            $formaPagoDetalle = $fp ? trim((string) $fp->detalle) : '';
            $formaPagoTiempo = $fp ? (int) $fp->tiempo : 0;
            if ($formaPagoTiempo > 0 && ! str_contains(mb_strtolower($formaPagoDetalle), 'contado')) {
                $formaPagoDetalle .= ' ('.$formaPagoTiempo.' días)';
            }

            $quote = new \stdClass;
            $quote->nroCotizacion = 'TEMP-'.str_pad($tempNroIndex++, 3, '0', STR_PAD_LEFT);
            $quote->fechaHoraEmision = $parsedDate;
            $quote->cliente_idcliente = $clienteId;
            $quote->cliente_label = $clienteLabel;
            $quote->direccion = $direccion;
            $quote->telefono = $telefono;
            $quote->correo = $correo;
            $quote->nombreApellido = $nombreContacto;
            $quote->tipoDocumentoIDCliente = $tipoDocCliente;
            $quote->personal_nombre = $personalNombre;
            $quote->personal_apellido = $personalApellido;
            $quote->vigencia_detalle = $vig ? $vig->detalle : '';
            $quote->formaPago_detalle = $formaPagoDetalle;
            $quote->moneda_detalle = $monedaDetalle;
            $quote->moneda_simbolo = $monedaSimbolo;
            $quote->subtotal = round($computedSubtotal, 2);
            $quote->descuento = (float) ($datos['descuento'] ?? 0);
            $quote->igv = (float) ($datos['igv'] ?? 0);
            $quote->total = (float) ($datos['total'] ?? 0);
            $quote->comentario = $datos['comentario'] ?? '';
            $quote->batch_id = 'PREVIEW';

            $items = collect();

            foreach ($detalles as $d) {
                $idalmacen = $d['almacen_idalmacen'] ?? null;
                $prod = $productos->get($idalmacen);

                $precio = (float) ($d['precioUnitario'] ?? 0);
                $cantidad = (float) ($d['cantidad'] ?? 0);
                $desc = (float) ($d['descuento'] ?? 0);
                $totalItem = (float) ($d['total'] ?? round($cantidad * $precio * (1 - ($desc / 100)), 2));

                $itemIgv = $this->calculateIgvFromIncludedTotal($totalItem);

                $item = new \stdClass;
                $item->producto = $prod ? $prod->detalle : 'Producto desconocido';
                $item->producto_imagen = $prod ? $prod->imagen : null;
                $item->periodo = $prod ? $prod->periodo : null;
                $item->tipo_nombre = $prod ? $prod->tipo_nombre : '';
                $item->precioUnitario = $precio;
                $item->cantidad = $cantidad;
                $item->descuento = $desc;
                $item->total = $totalItem;

                $item->precio_label = $this->formatMoney($precio, $monedaSimbolo);
                $item->igv_label = $this->formatMoney($itemIgv, $monedaSimbolo);
                $item->total_label = $this->formatMoney($totalItem, $monedaSimbolo);
                $item->descuento_label = $desc > 0 ? number_format($desc, 2, '.', ',').'%' : '-';

                $items->push($item);
            }

            $sectionTitle = 'EQUIPAMIENTO';
            foreach ($items as $item) {
                $tipoElement = strtoupper($item->tipo_nombre ?? '');
                if (str_contains($tipoElement, 'SERVIC')) {
                    $sectionTitle = 'SERVICIOS TÉCNICOS';
                    break;
                }
                if (str_contains($tipoElement, 'PLAN')) {
                    $sectionTitle = 'PLANES';
                    break;
                }
            }

            $quotesData[] = [
                'quote' => $quote,
                'items' => $items,
                'section_title' => $sectionTitle,
                'importe_label' => $this->formatMoney(round((float) ($quote->total ?? 0) - $this->calculateIgvFromIncludedTotal($quote->total ?? 0), 2), $monedaSimbolo),
                'descuento_amount_label' => $this->formatMoney(round($quote->subtotal * $quote->descuento / 100, 2), $monedaSimbolo),
                'subtotal_after_discount_label' => $this->formatMoney(round($quote->subtotal * (1 - $quote->descuento / 100), 2), $monedaSimbolo),
                'igv_amount_label' => $this->formatMoney($this->calculateIgvFromIncludedTotal($quote->total ?? 0), $monedaSimbolo),
                'total_general_label' => $this->formatMoney($items->sum(fn ($item) => (float) ($item->total ?? 0)), $monedaSimbolo),
                'descuento_percent' => $quote->descuento,
            ];
        }

        $quotesData = $this->sortQuoteGroupsForPdf($quotesData);

        $pdf = Pdf::loadView('ventas.cotizaciones.pdf-grupo', [
            'quotesData' => $quotesData,
            'include_image' => $includeImage,
            'batchId' => 'PREVIEW',
        ]);

        $pdf->render();
        $canvas = $pdf->getDomPDF()->getCanvas();
        $pageText = 'Página {PAGE_NUM} de {PAGE_COUNT}';
        $font = 'helvetica';
        $fontSize = 10;
        $marginRight = -95;
        $marginBottom = 28;
        $textWidth = $canvas->get_text_width($pageText, $font, $fontSize);
        $x = max(30, $canvas->get_width() - $textWidth - $marginRight);
        $y = $canvas->get_height() - $marginBottom;
        $canvas->page_text($x, $y, $pageText, $font, $fontSize, [0, 0, 0]);

        $watermark = 'PREVIASUALIZACIÓN';
        $watermarkFontSize = 40;
        $watermarkWidth = $canvas->get_text_width($watermark, $font, $watermarkFontSize);
        $watermarkX = ($canvas->get_width() - $watermarkWidth) / 2;
        $watermarkY = ($canvas->get_height() / 2) + ($watermarkFontSize / 2);
        $canvas->page_text($watermarkX, $watermarkY, $watermark, $font, $watermarkFontSize, [0.90, 0.90, 0.90], 0, 0, 20);

        return $pdf->stream('preview.pdf');
    }

    public function edit(string $id): View|RedirectResponse
    {
        $previous = DB::table('cotizacion as c')
            ->leftJoin('vigenciaoferta as v', 'c.vigenciaOferta_idvigenciaOferta', '=', 'v.idvigenciaOferta')
            ->select('c.*', 'v.dias as vigencia_dias')
            ->where('c.nroCotizacion', $id)
            ->first();

        if (! $previous) {
            return redirect()
                ->route('modules.ventas.cotizaciones.index')
                ->with('error', 'No se encontró el registro solicitado.');
        }

        $editableState = CotizacionService::STATE_GENERADO;
        if ((string) ($previous->estado ?? '') !== $editableState || $this->isCotizacionExpired($previous)) {
            return redirect()
                ->route('modules.ventas.cotizaciones.index')
                ->with('error', 'Solo se puede editar una cotización en estado Generado o con vigencia vigente.');
        }

        $data = $this->cotizacionService->prepareEditViewData(request(), $id);

        return view('ventas.cotizaciones.cotizacion-form', [
            'title' => 'Editar Cotización',
            'moduleTitle' => 'Cotizaciones',
            'mode' => 'edit',
            'formAction' => route('modules.ventas.cotizaciones.update', $id),
            'backRoute' => route('modules.ventas.cotizaciones.index'),
            'record' => $data['record'],
            'fields' => $data['fields'],
            'readOnly' => true,
        ] + $this->prepareLockViewData(self::LOCK_RESOURCE, (string) $id) + ['almacenes' => $data['almacenes'], 'detalles' => $data['detalles'], 'paquetes' => $data['paquetes']]);
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $exists = DB::table('cotizacion')->where('nroCotizacion', $id)->exists();

        if (! $exists) {
            return redirect()
                ->route('modules.ventas.cotizaciones.index')
                ->with('error', 'No se encontró el registro solicitado.');
        }

        if ($redirect = $this->assertLockAvailable($request, self::LOCK_RESOURCE, (string) $id, 'registro de cotización', 'modules.ventas.cotizaciones.index')) {
            return $redirect;
        }

        $validated = $this->validateCotizacion($request, 'update', $id);

        $previous = DB::table('cotizacion as c')
            ->leftJoin('vigenciaoferta as v', 'c.vigenciaOferta_idvigenciaOferta', '=', 'v.idvigenciaOferta')
            ->select('c.*', 'v.dias as vigencia_dias')
            ->where('c.nroCotizacion', $id)
            ->first();

        if (! $previous) {
            return redirect()
                ->route('modules.ventas.cotizaciones.index')
                ->with('error', 'No se encontró el registro solicitado.');
        }

        $editableState = CotizacionService::STATE_GENERADO;
        if ((string) ($previous->estado ?? '') !== $editableState || $this->isCotizacionExpired($previous)) {
            return redirect()
                ->route('modules.ventas.cotizaciones.index')
                ->with('error', 'Solo se puede actualizar una cotización en estado Generado o con vigencia vigente.');
        }

        if ($request->has('cotizaciones')) {
            return $this->updateGroupedCotizaciones($request, $validated, $previous, $id);
        }

        $payload = $this->preparePayload($validated);

        // Preservar campos que pudieran no enviarse por estar disabled en el form
        $preserveIfMissing = ['formaPago_idformaPago', 'moneda_idmoneda', 'comentario'];
        foreach ($preserveIfMissing as $fieldKey) {
            if (! $request->has($fieldKey) && isset($previous->$fieldKey)) {
                $payload[$fieldKey] = $previous->$fieldKey;
            }
        }

        // Conservar estado en ediciones que no cambian el flujo de aprobación.
        $payload['estado'] = $previous->estado;

        // Validar y resolver correlativo si se solicitó cambiar el nro de cotización
        $requestedNro = $payload['nroCotizacion'] ?? null;
        $tipoId = (int) ($payload['tipoDocumento_idtipoDocumento'] ?? $previous->tipoDocumento_idtipoDocumento ?? 0);
        if (! empty($requestedNro) && $requestedNro !== $id && $tipoId > 0) {
            $requestedCorrelativo = $this->extractCorrelativoFromFormattedNro($requestedNro, $tipoId);
            $result = CorrelativoService::resolveCorrelativo($tipoId, $requestedCorrelativo, 'cotizacion', 'nroCotizacion');
            if (! $result['accepted']) {
                return redirect()->back()->withInput()->with('error', 'Correlativo de cotización inválido: '.($result['reason'] ?? 'rechazado'));
            }

            if (isset($result['final'])) {
                $td = DB::table('tipodocumento')->where('idtipoDocumento', $tipoId)->first();
                if ($td && (int) ($td->correlativo ?? 0) !== $result['final']) {
                    DB::table('tipodocumento')->where('idtipoDocumento', $tipoId)->update(['correlativo' => $result['final']]);
                }
            }
        }

        // Eliminamos el ID del payload para evitar actualizar la PK si no es necesario.
        unset($payload['nroCotizacion']);

        // Procesar líneas de detalle si se enviaron
        $detalles = $request->input('detalle', []);
        $detalleRows = [];
        $rawSubtotal = 0.0;
        if (! empty($detalles) && is_array($detalles)) {
            foreach ($detalles as $d) {
                $precio = isset($d['precioUnitario']) ? (float) $d['precioUnitario'] : 0.0;
                $cantidad = isset($d['cantidad']) ? (float) $d['cantidad'] : 0.0;
                $descuento = isset($d['descuento']) ? (float) $d['descuento'] : 0.0;
                $rowTotal = round($cantidad * $precio * (1 - ($descuento / 100)), 2);
                $rawSubtotal += $rowTotal;

                $detalleRows[] = [
                    'cotizacion_nroCotizacion' => $id,
                    'almacen_idalmacen' => isset($d['almacen_idalmacen']) ? (int) $d['almacen_idalmacen'] : null,
                    'precioUnitario' => $precio,
                    'cantidad' => $cantidad,
                    'descuento' => $descuento,
                    'total' => $rowTotal,
                ];
            }
        }

        DB::transaction(function () use ($payload, $id, $detalleRows): void {
            DB::table('cotizacion')->where('nroCotizacion', $id)->update($payload);

            // Actualizar líneas de detalle: eliminar las existentes y reinsertar las enviadas
            try {
                DB::table('detallecotizacion')->where('cotizacion_nroCotizacion', $id)->delete();
            } catch (\Throwable $e) {
                throw $e;
            }

            if (! empty($detalleRows)) {
                DB::table('detallecotizacion')->insert($detalleRows);
            }
        });

        $this->publishResourceEvent(self::LOCK_RESOURCE, (string) $id, 'updated', ['estado' => $payload['estado'] ?? null]);

        return redirect()
            ->route('modules.ventas.cotizaciones.index')
            ->with('success', 'Registro de cotización actualizado correctamente.');
    }

    private function updateGroupedCotizaciones(Request $request, array $validated, object $previous, string $id): RedirectResponse
    {
        $cotizaciones = $request->input('cotizaciones', []);
        if (! is_array($cotizaciones) || count($cotizaciones) === 0) {
            return redirect()->back()->withInput()->with('error', 'Debe existir al menos un bloque de cotización.');
        }

        $sourceBatchId = trim((string) ($previous->batch_id ?? ''));
        $existingQuotes = str_starts_with($sourceBatchId, 'GRP-')
            ? DB::table('cotizacion')->where('batch_id', $sourceBatchId)->orderBy('nroCotizacion')->get()
            : collect([$previous]);
        $existingById = $existingQuotes->keyBy('nroCotizacion');
        $isGroup = $existingQuotes->count() >= 2;
        $targetBatchId = count($cotizaciones) >= 2
            ? ($isGroup ? $sourceBatchId : $this->generateBatchId('GRP'))
            : ($isGroup ? $this->generateBatchId('IND') : ($previous->batch_id ?: $this->generateBatchId('IND')));

        $updatedIds = [];
        $usedExistingIds = [];

        DB::transaction(function () use ($cotizaciones, $validated, $previous, $existingById, $targetBatchId, &$updatedIds, &$usedExistingIds): void {
            foreach ($cotizaciones as $group) {
                if (! is_array($group)) {
                    continue;
                }

                $sourceId = trim((string) ($group['source_nroCotizacion'] ?? ''));
                $sourceQuote = $sourceId !== '' ? $existingById->get($sourceId) : null;
                if (! $sourceQuote && count($usedExistingIds) === 0) {
                    $sourceQuote = $previous;
                }

                $payload = $this->preparePayload($validated);
                foreach (['vigenciaOferta_idvigenciaOferta', 'formaPago_idformaPago', 'moneda_idmoneda', 'comentario'] as $field) {
                    $payload[$field] = $group[$field] ?? ($sourceQuote->{$field} ?? $payload[$field] ?? null);
                }

                $detalles = is_array($group['detalle'] ?? null) ? $group['detalle'] : [];
                $computedSubtotal = 0.0;
                foreach ($detalles as $detalle) {
                    $precio = (float) ($detalle['precioUnitario'] ?? 0);
                    $cantidad = (float) ($detalle['cantidad'] ?? 0);
                    $descuento = (float) ($detalle['descuento'] ?? 0);
                    $computedSubtotal += round($cantidad * $precio * (1 - ($descuento / 100)), 2);
                }

                $payload['subtotal'] = round($computedSubtotal, 2);
                $payload['descuento'] = $group['descuento'] ?? 0;
                $payload['igv'] = $group['igv'] ?? 0;
                $payload['total'] = $group['total'] ?? 0;
                $payload['estado'] = $sourceQuote->estado ?? $previous->estado;
                $payload['batch_id'] = $targetBatchId;
                $payload['entidadCotizadora'] = $sourceQuote->entidadCotizadora
                    ?? $previous->entidadCotizadora
                    ?? 'Cotización';
                $payload['fechaHoraEmision'] = $sourceQuote->fechaHoraEmision
                    ?? $payload['fechaHoraEmision']
                    ?? now()->format('Y-m-d H:i:s');

                if ($sourceQuote) {
                    $quoteId = (string) $sourceQuote->nroCotizacion;
                    $usedExistingIds[] = $quoteId;
                    unset($payload['nroCotizacion']);
                    DB::table('cotizacion')->where('nroCotizacion', $quoteId)->update($payload);
                } else {
                    $tipoId = (int) ($payload['tipoDocumento_idtipoDocumento'] ?? $previous->tipoDocumento_idtipoDocumento ?? 0);
                    if ($tipoId > 0) {
                        $alloc = CorrelativoService::allocateNext($tipoId, 'cotizacion', 'nroCotizacion');
                        $payload['nroCotizacion'] = $alloc['formatted'];
                    }
                    DB::table('cotizacion')->insert($payload);
                    $quoteId = (string) $payload['nroCotizacion'];
                }

                DB::table('detallecotizacion')->where('cotizacion_nroCotizacion', $quoteId)->delete();
                $rows = [];
                foreach ($detalles as $detalle) {
                    $precio = (float) ($detalle['precioUnitario'] ?? 0);
                    $cantidad = (float) ($detalle['cantidad'] ?? 0);
                    $descuento = (float) ($detalle['descuento'] ?? 0);
                    $rows[] = [
                        'cotizacion_nroCotizacion' => $quoteId,
                        'almacen_idalmacen' => (int) ($detalle['almacen_idalmacen'] ?? 0),
                        'precioUnitario' => $precio,
                        'cantidad' => $cantidad,
                        'descuento' => $descuento,
                        'total' => round($cantidad * $precio * (1 - ($descuento / 100)), 2),
                    ];
                }
                if ($rows !== []) {
                    DB::table('detallecotizacion')->insert($rows);
                }

                $updatedIds[] = $quoteId;
            }

            $idsToDelete = $existingById->keys()->diff($usedExistingIds);
            foreach ($idsToDelete as $quoteId) {
                DB::table('detallecotizacion')->where('cotizacion_nroCotizacion', $quoteId)->delete();
                DB::table('cotizacion')->where('nroCotizacion', $quoteId)->delete();
            }
        });

        foreach ($updatedIds as $updatedId) {
            $this->publishResourceEvent(self::LOCK_RESOURCE, (string) $updatedId, 'updated', [
                'estado' => CotizacionService::STATE_GENERADO,
                'batch_id' => $targetBatchId,
            ]);
        }

        return redirect()
            ->route('modules.ventas.cotizaciones.index')
            ->with('success', 'Cotización actualizada correctamente.');
    }

    public function anular(Request $request, string $id): RedirectResponse
    {
        $batchId = trim((string) DB::table('cotizacion')->where('nroCotizacion', $id)->value('batch_id'));
        $quoteIds = $batchId === ''
            ? [$id]
            : DB::table('cotizacion')
                ->where('batch_id', $batchId)
                ->orderBy('nroCotizacion')
                ->pluck('nroCotizacion')
                ->map(fn ($quoteId): string => (string) $quoteId)
                ->all();

        foreach ($quoteIds as $quoteId) {
            if ($redirect = $this->assertLockAvailable($request, self::LOCK_RESOURCE, $quoteId, 'registro de cotización', 'modules.ventas.cotizaciones.index')) {
                return $redirect;
            }
        }

        $result = $this->cotizacionService->anularCotizaciones([$id], true);
        if (! $result['success']) {
            return redirect()
                ->route('modules.ventas.cotizaciones.index')
                ->with('error', $result['message']);
        }

        foreach ($result['quote_ids'] as $quoteId) {
            $this->publishResourceEvent(self::LOCK_RESOURCE, $quoteId, 'updated', [
                'estado' => CotizacionService::STATE_ANULADO,
            ]);
        }
        foreach ($result['ticket_ids'] as $ticketId) {
            $this->publishResourceEvent('ticket', (string) $ticketId, 'updated', [
                'estado' => 'Anulado',
                'motivo' => 'cotizacion_anulada',
            ]);
        }

        return redirect()
            ->route('modules.ventas.cotizaciones.index')
            ->with('success', count($result['quote_ids']) === 1
                ? 'Cotización anulada correctamente.'
                : count($result['quote_ids']).' cotizaciones de anuladas correctamente.');
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        if ($redirect = $this->assertLockAvailable($request, self::LOCK_RESOURCE, (string) $id, 'registro de cotización', 'modules.ventas.cotizaciones.index')) {
            return $redirect;
        }

        $record = DB::table('cotizacion')->where('nroCotizacion', $id)->first();
        $protectedStates = [CotizacionService::STATE_FINALIZADO, CotizacionService::STATE_EJECUTADO_SP, CotizacionService::STATE_ANULADO];
        if ($record && in_array((string) ($record->estado ?? ''), $protectedStates, true)) {
            return redirect()
                ->route('modules.ventas.cotizaciones.index')
                ->with('error', 'No se puede eliminar una cotización en estado Finalizado, Ejecutado(SP) o Anulado.');
        }

        try {
            DB::table('cotizacion')->where('nroCotizacion', $id)->delete();
            $this->publishResourceEvent(self::LOCK_RESOURCE, (string) $id, 'deleted');
            $this->releaseLockIfOwned($request, self::LOCK_RESOURCE, (string) $id);

            return redirect()
                ->route('modules.ventas.cotizaciones.index')
                ->with('success', 'Registro eliminado correctamente.');
        } catch (QueryException) {
            return redirect()
                ->route('modules.ventas.cotizaciones.index')
                ->with('error', 'No se puede eliminar el registro porque tiene relaciones asociadas.');
        }
    }

    /**
     * Devuelve la información para autocompletar contacto/dirección
     * del cliente solicitado. Responde JSON con { direccion, correo, telefono }.
     */
    public function clienteInfo(Request $request, string $cliente): JsonResponse
    {
        $cliente = trim((string) $cliente);
        if ($cliente === '') {
            return response()->json(['ok' => false, 'message' => 'Cliente inválido.'], 400);
        }

        $exists = DB::table('cliente')->where('idcliente', $cliente)->exists();
        if (! $exists) {
            return response()->json(['ok' => false, 'message' => 'No se encontró el cliente.'], 404);
        }

        // Dirección por defecto (si existe)
        $direccion = DB::table('direccioncliente')
            ->where('cliente_idcliente', $cliente)
            ->orderByDesc('default')
            ->orderByDesc('iddireccionCliente')
            ->value('direccion');

        // Contacto por defecto (correo y número)
        $contacto = DB::table('contacto')
            ->where('cliente_idcliente', $cliente)
            ->orderByDesc('default')
            ->orderByDesc('idcontacto')
            ->select('correo', 'numero')
            ->first();

        return response()->json([
            'ok' => true,
            'data' => [
                'clienteId' => $cliente,
                'direccion' => $direccion ?? null,
                'correo' => $contacto->correo ?? null,
                'telefono' => $contacto->numero ?? null,
            ],
        ]);
    }

    private function baseQuery(Request $request)
    {
        return $this->cotizacionService->baseQuery($request);
    }

    private function buildFields(): array
    {
        return $this->cotizacionService->buildFields();
    }

    private function validateCotizacion(Request $request, string $mode, ?string $id = null): array
    {
        return $this->cotizacionService->validateCotizacion($request, $mode, $id);
    }

    private function preparePayload(array $validated): array
    {
        return $this->cotizacionService->preparePayload($validated);
    }

    private function nullableString(mixed $value): ?string
    {
        return $this->cotizacionService->nullableString($value);
    }

    private function nullableNumber(mixed $value): ?string
    {
        return $this->cotizacionService->nullableNumber($value);
    }

    private function extractCorrelativoFromFormattedNro(string $formatted, int $tipoId): int
    {
        return $this->cotizacionService->extractCorrelativoFromFormattedNro($formatted, $tipoId);
    }

    private function createTicketForApprovedCotizacion(
        string $nroCotizacion,
        string $currentUser,
        ?int $tipoOperacionId = null
    ): ?int
    {
        if ($tipoOperacionId === null || $tipoOperacionId <= 0) {
            $tipoOperacionId = DB::table('tipooperacion')
                ->where('nomenclatura', 'NI')
                ->orWhere('detalle', 'like', '%Nuevo Ingreso%')
                ->value('idtipoOperacion');
        }

        if (! $tipoOperacionId) {
            return null;
        }

        $exists = DB::table('ticket')
            ->where('pedidoReferencia', $nroCotizacion)
            ->where('tipoOperacion_idtipoOperacion', $tipoOperacionId)
            ->exists();

        if ($exists) {
            return null;
        }

        $usuarioEmisor = $this->ticketsService->resolveUserDisplayNameFromUsername($currentUser);

        $ticketId = DB::table('ticket')->insertGetId([
            'tipoOperacion_idtipoOperacion' => $tipoOperacionId,
            'pedidoReferencia' => $nroCotizacion,
            'usuarioEmisor' => $usuarioEmisor,
            'usuarioReceptor' => null,
            'fechaHoraRegistro' => now()->format('Y-m-d H:i:s'),
            'fechaHoraCierre' => null,
            'detalle' => 'Nueva cotización '.$nroCotizacion,
            'ImagenEvidencia' => null,
            'respuesta' => null,
            'estado' => 'Pendiente',
        ]);

        $this->ticketsService->ensureInitialHistorialForTicket((int) $ticketId, (int) $tipoOperacionId, $currentUser);

        return (int) $ticketId;
    }

    public function approve(Request $request, string $id): RedirectResponse
    {
        $request->validate([
            'archivoReferencia' => ['nullable', 'array', 'max:10'],
            'archivoReferencia.*' => ['file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
        ]);
        $referenceFiles = $request->file('archivoReferencia', []);
        $referenceFilesTotalBytes = array_sum(array_map(
            static fn ($file): int => $file->getSize(),
            $referenceFiles
        ));
        if ($referenceFilesTotalBytes > 15 * 1024 * 1024) {
            throw ValidationException::withMessages([
                'archivoReferencia' => 'El tamaño total de los archivos no debe superar los 15 MB.',
            ]);
        }

        if ($redirect = $this->assertLockAvailable($request, self::LOCK_RESOURCE, (string) $id, 'registro de cotización', 'modules.ventas.cotizaciones.index')) {
            return $redirect;
        }

        $record = DB::table('cotizacion')->where('nroCotizacion', $id)->first();
        if (! $record) {
            return redirect()
                ->route('modules.ventas.cotizaciones.index')
                ->with('error', 'No se encontró la cotización solicitada.');
        }

        $currentState = (string) ($record->estado ?? '');
        if ($currentState !== CotizacionService::STATE_GENERADO) {
            return redirect()
                ->route('modules.ventas.cotizaciones.index')
                ->with('error', 'Solo se puede aprobar una cotización en estado Generado.');
        }

        if ($this->isCotizacionExpired($record)) {
            return redirect()
                ->route('modules.ventas.cotizaciones.index')
                ->with('error', 'No se puede aprobar una cotización con vigencia vencida.');
        }

        $origin = trim((string) $request->input('origen', ''));
        $originLower = mb_strtolower($origin, 'UTF-8');

        // Aprobación desde la vista de Cotizaciones debe guardar Aprobado(SP) por defecto.
        // Solo se usa Aprobado cuando el origen es explícito desde otro módulo.
        $newEstado = CotizacionService::STATE_APROBADO_SP;
        if ($originLower !== '' && ! str_contains($originLower, 'cotiz') && ! str_contains($originLower, 'coti')) {
            $newEstado = CotizacionService::STATE_APROBADO;
        }

        $currentUser = (string) session('erp_auth.usuario', '');
        $ticketId = null;
        $isGroup = $this->isCotizacionGroup($record);
        $referenciaToUse = trim((string) ($record->batch_id ?? '')) ?: $id;
        $storedReferencePaths = [];

        try {
            foreach ($request->file('archivoReferencia', []) as $referenceFile) {
                $storedReferencePaths[] = $this->cotizacionService->storeQuotationReferenceDocument(
                    $referenceFile,
                    $id,
                    $record->batch_id ?? null
                );
            }

            DB::transaction(function () use ($id, $isGroup, $record, $newEstado, $currentUser, &$ticketId, $referenciaToUse) {
                $lockedQuotesQuery = DB::table('cotizacion')
                    ->where($isGroup ? 'batch_id' : 'nroCotizacion', $isGroup ? $record->batch_id : $id)
                    ->orderBy('nroCotizacion')
                    ->lockForUpdate();
                $lockedQuotes = $lockedQuotesQuery->get(['nroCotizacion', 'estado']);

                if ($lockedQuotes->isEmpty() || $lockedQuotes->contains(
                    fn ($quote): bool => (string) ($quote->estado ?? '') !== CotizacionService::STATE_GENERADO
                )) {
                    abort(422, 'Solo se puede aprobar una cotización en estado Generado.');
                }

                if ($isGroup) {
                    DB::table('cotizacion')
                        ->where('batch_id', $record->batch_id)
                        ->update(['estado' => $newEstado]);
                } else {
                    DB::table('cotizacion')
                        ->where('nroCotizacion', $id)
                        ->update(['estado' => $newEstado]);
                }

                if ($newEstado === CotizacionService::STATE_APROBADO_SP) {
                    $approvedQuoteIds = DB::table('cotizacion')
                        ->where($isGroup ? 'batch_id' : 'nroCotizacion', $isGroup ? $record->batch_id : $id)
                        ->orderBy('nroCotizacion')
                        ->pluck('nroCotizacion');
                    $this->cxcService->ensureQuotationReceivables(
                        $approvedQuoteIds->map(static fn($quoteId): string => (string) $quoteId)->all()
                    );
                    DB::table('cuentasporcobrar')
                        ->whereIn('descripcion', $approvedQuoteIds->map(
                            static fn ($quoteId): string => 'COTIZACION:'.$quoteId
                        ))
                        ->update(['fechaRegistro' => now()->format('Y-m-d H:i:s')]);
                }

                $selectedOperationId = isset($record->tipoOperacion_idtipoOperacion)
                    ? (int) $record->tipoOperacion_idtipoOperacion
                    : null;
                $ticketId = $this->createTicketForApprovedCotizacion(
                    $referenciaToUse,
                    $currentUser,
                    $selectedOperationId
                );
            });
        } catch (\Throwable $exception) {
            foreach ($storedReferencePaths as $storedReferencePath) {
                if (! Storage::disk('public')->delete($storedReferencePath)) {
                    Log::warning('No se pudo limpiar un documento de referencia después de fallar la aprobación.', [
                        'path' => $storedReferencePath,
                    ]);
                }
            }

            throw $exception;
        }

        if ($isGroup) {
            $updatedCotizaciones = DB::table('cotizacion')->where('batch_id', $record->batch_id)->pluck('nroCotizacion');
            foreach ($updatedCotizaciones as $cId) {
                $this->publishResourceEvent(self::LOCK_RESOURCE, (string) $cId, 'updated', [
                    'estado' => $newEstado,
                    'origen' => $origin,
                ]);
            }
        } else {
            $this->publishResourceEvent(self::LOCK_RESOURCE, (string) $id, 'updated', [
                'estado' => $newEstado,
                'origen' => $origin,
            ]);
        }

        if ($ticketId !== null) {
            $this->publishResourceEvent('ticket', (string) $ticketId, 'created');
        }

        return redirect()
            ->route('modules.ventas.cotizaciones.index')
            ->with('success', 'Cotización aprobada correctamente.');
    }

    private function isCotizacionGroup(?object $record): bool
    {
        if (! $record) {
            return false;
        }

        $batchId = trim((string) ($record->batch_id ?? ''));
        if ($batchId === '') {
            return false;
        }

        return DB::table('cotizacion')
            ->where('batch_id', $batchId)
            ->where('nroCotizacion', '!=', $record->nroCotizacion)
            ->exists();
    }

    private function sortQuoteGroupsForPdf(array $quotesData): array
    {
        $sectionOrder = [
            'EQUIPAMIENTO' => 1,
            'SERVICIOS TÉCNICOS' => 2,
            'PLANES' => 3,
        ];

        return collect($quotesData)
            ->sortBy(function (array $quoteData) use ($sectionOrder): array {
                $sectionTitle = strtoupper(trim((string) ($quoteData['section_title'] ?? '')));
                $quoteNumber = (string) ($quoteData['quote']->nroCotizacion ?? '');

                return [
                    $sectionOrder[$sectionTitle] ?? PHP_INT_MAX,
                    $quoteNumber,
                ];
            })
            ->values()
            ->all();
    }

    private function generateBatchId(string $type): string
    {
        $prefix = $type === 'GRP' ? 'GRP-' : 'IND-';
        $existingIds = DB::table('cotizacion')
            ->where('batch_id', 'like', $prefix.'%')
            ->pluck('batch_id');

        $maxIndex = 0;
        foreach ($existingIds as $id) {
            $id = trim((string) $id);
            if (! str_starts_with($id, $prefix)) {
                continue;
            }
            $number = (int) substr($id, strlen($prefix));
            $maxIndex = max($maxIndex, $number);
        }

        return $prefix.($maxIndex + 1);
    }

    private function incrementBatchId(string $batchId): string
    {
        if (preg_match('/^(IND|GRP)-(\d+)$/', $batchId, $matches)) {
            return $matches[1].'-'.((int) $matches[2] + 1);
        }

        return $batchId.'-1';
    }

    private function formatCotizacionGroupLabel(mixed $batchId): string
    {
        $value = trim((string) ($batchId ?? ''));

        if ($value === '') {
            return 'Sin batch';
        }

        return $value;
    }

    private function buildQuotePdfFileName(?object $quote, string $identifier): string
    {
        $clientLabel = trim((string) ($quote->cliente_label ?? ''));
        $identifierValue = trim((string) $identifier);

        $safeClient = preg_replace('/[^\pL\pN._-]+/u', '_', $clientLabel);
        $safeClient = trim($safeClient, '._-');
        $safeIdentifier = preg_replace('/[^\pL\pN._-]+/u', '_', $identifierValue);
        $safeIdentifier = trim($safeIdentifier, '._-');

        if ($safeClient === '') {
            $safeClient = 'cliente';
        }

        if ($safeIdentifier === '') {
            $safeIdentifier = 'sin-identificador';
        }

        return $safeClient.'_'.$safeIdentifier.'.pdf';
    }

    private function formatCotizacionEstadoName(?string $estado): string
    {
        return $this->cotizacionService->formatCotizacionEstadoName($estado);
    }

    private function formatCotizacionEstadoHtmlLabel(?string $estado): string
    {
        return $this->cotizacionService->formatCotizacionEstadoHtmlLabel($estado);
    }

    private function isCotizacionExpired(object $row): bool
    {
        return $this->cotizacionService->isCotizacionExpired($row);
    }

    private function formatMoney(mixed $value, string $currencySymbol = 'S/'): string
    {
        return $this->cotizacionService->formatMoney($value, $currencySymbol);
    }

    private function calculateIgvFromIncludedTotal(mixed $total): float
    {
        $includedTotal = (float) $total;

        return round($includedTotal - ($includedTotal / 1.18), 2);
    }

    private function currencySymbol(?string $moneda): string
    {
        return $this->cotizacionService->currencySymbol($moneda);
    }
}
