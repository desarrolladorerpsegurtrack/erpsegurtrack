<?php

namespace App\Services;

use App\Support\ErpPermission;
use App\Support\ServicePeriod;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class CotizacionService
{
    protected const SAFE_TEXT_REGEX = '/^[^;<>`]+$/u';

    public const STATE_GENERADO = '0';

    public const STATE_APROBADO_SP = '1';

    public const STATE_APROBADO = '2';

    public const STATE_EJECUTADO_SP = '3';

    public const STATE_FINALIZADO = '4';

    public const STATE_ANULADO = '5';

    public function storeQuotationReferenceDocument(UploadedFile $file, string $quoteId, ?string $batchId = null): string
    {
        $path = $file->store($this->quotationReferenceDirectory($quoteId, $batchId), 'public');
        if (!$path) {
            throw new \RuntimeException('No se pudo guardar el documento de referencia de la cotización.');
        }

        return $path;
    }

    public function quotationReferenceDocumentPath(string $quoteId, ?string $batchId = null): ?string
    {
        return $this->quotationReferenceDocumentPaths($quoteId, $batchId)[0] ?? null;
    }

    public function quotationReferenceDocumentPaths(string $quoteId, ?string $batchId = null): array
    {
        $files = Storage::disk('public')->files($this->quotationReferenceDirectory($quoteId, $batchId));
        $referencePaths = array_values(array_filter(
            $files,
            static fn (string $path): bool => preg_match('/\.(?:jpe?g|png|pdf)$/i', $path) === 1
        ));
        sort($referencePaths, SORT_STRING);

        return $referencePaths;
    }

    public function deleteQuotationReferenceDocuments(string $quoteId, ?string $batchId = null): void
    {
        $directory = $this->quotationReferenceDirectory($quoteId, $batchId);
        $disk = Storage::disk('public');
        if ($disk->files($directory) !== [] && !$disk->deleteDirectory($directory)) {
            Log::warning('No se pudieron eliminar los documentos temporales de referencia de la cotización.', [
                'directory' => $directory,
            ]);
        }
    }

    public function deleteOtherQuotationReferenceDocuments(string $quoteId, ?string $batchId, string $keepPath): void
    {
        $disk = Storage::disk('public');
        foreach ($disk->files($this->quotationReferenceDirectory($quoteId, $batchId)) as $path) {
            if ($path !== $keepPath && !$disk->delete($path)) {
                Log::warning('No se pudo eliminar un documento de referencia anterior de la cotización.', [
                    'path' => $path,
                ]);
            }
        }
    }

    private function quotationReferenceDirectory(string $quoteId, ?string $batchId): string
    {
        $reference = trim((string) $batchId) !== '' ? trim((string) $batchId) : trim($quoteId);

        return 'comprobante-cot/' . hash('sha256', $reference);
    }

    public function prepareCreateViewData(Request $request): array
    {
        [$currentDni, $canListPersonal, $isAdmin] = $this->resolvePersonalPermissions();

        $tipoDefault = $this->loadDefaultTipoDocumento();
        $fields = $this->buildFields();
        $fields = $this->applyDefaultTipoDocumento($fields, $tipoDefault);
        $fields = $this->applyCreateFechaHoraEmisionField($fields);

        if (! $canListPersonal && ! empty($currentDni)) {
            $fields = $this->applyReadonlyPersonalField($fields, $currentDni);
        }

        $personales = $canListPersonal ? $this->loadPersonales($currentDni, $isAdmin) : collect();
        $clientes = $this->loadClientes();
        $vigencias = $this->loadVigencias(true);
        $formasPago = $this->loadFormasPago();
        $monedas = $this->loadMonedas();
        $tipoOperaciones = $this->loadTipoOperaciones();
        $defaultTipoOperacion = $tipoOperaciones->first(
            fn ($tipoOperacion): bool => mb_strtoupper(trim((string) ($tipoOperacion->nomenclatura ?? ''))) === 'NI'
        );
        $almacenes = $this->loadAlmacenes();

        $fields = $this->applyCreateFieldOptions(
            $fields,
            $request,
            $canListPersonal,
            $currentDni,
            $personales,
            $clientes,
            $vigencias,
            $formasPago,
            $monedas,
            $tipoOperaciones,
            $defaultTipoOperacion ? (string) $defaultTipoOperacion->idtipoOperacion : null,
        );

        [$record, $copyDetalles, $fields, $copyAsGroup, $copyGroupFields] = $this->loadCopyFromData($request, $fields);
        $paquetes = $this->loadPaquetes($this->loadPaquetesDetalles());

        return [
            'record' => $record,
            'fields' => $fields,
            'readOnly' => false,
            'almacenes' => $almacenes,
            'paquetes' => $paquetes,
            'detalles' => $copyDetalles,
            'copyAsGroup' => $copyAsGroup,
            'copyGroupFields' => $copyGroupFields,
        ];
    }

    public function prepareEditViewData(Request $request, string $id): array
    {
        $record = $this->loadEditRecord($id);
        $fields = $this->buildFields();

        [$currentDni, $canListPersonal, $isAdmin] = $this->resolvePersonalPermissions();

        $personales = $canListPersonal ? $this->loadPersonales($currentDni, $isAdmin) : collect();
        $clientes = $this->loadClientes();
        $vigencias = $this->loadVigencias(true);
        $formasPago = $this->loadFormasPago();
        $monedas = $this->loadMonedas();
        $tipoOperaciones = $this->loadTipoOperaciones();
        $almacenes = $this->loadAlmacenes();

        $fields = $this->applyEditFieldOptions(
            $fields,
            $request,
            $record,
            $canListPersonal,
            $currentDni,
            $personales,
            $clientes,
            $vigencias,
            $formasPago,
            $monedas,
            $tipoOperaciones,
        );

        $fields = $this->applyReadonlyEditFields($fields, $record);
        $detalles = $this->loadEditDetalles($id);
        $paquetes = $this->loadPaquetes($this->loadPaquetesDetalles());

        return [
            'record' => $record,
            'fields' => $fields,
            'readOnly' => true,
            'almacenes' => $almacenes,
            'detalles' => $detalles,
            'paquetes' => $paquetes,
        ];
    }

    public function baseQuery(Request $request)
    {
        $query = DB::table('cotizacion as c')
            ->leftJoin('cliente as cli', 'c.cliente_idcliente', '=', 'cli.idcliente')
            ->leftJoin('moneda as m', 'c.moneda_idmoneda', '=', 'm.idmoneda')
            ->leftJoin('vigenciaoferta as v', 'c.vigenciaOferta_idvigenciaOferta', '=', 'v.idvigenciaOferta')
            ->leftJoin('formapago as fp', 'c.formaPago_idformaPago', '=', 'fp.idformaPago')
            ->leftJoin('personal as p', 'c.personal_dniPersonal', '=', 'p.dniPersonal')
            ->select(
                'c.nroCotizacion',
                'c.fechaHoraEmision',
                'c.cliente_idcliente',
                'c.vigenciaOferta_idvigenciaOferta',
                'c.formaPago_idformaPago',
                'c.personal_dniPersonal',
                'c.subtotal',
                'c.descuento',
                'c.igv',
                'c.total',
                'c.batch_id',
                'c.estado',
                'cli.razonSocial',
                'cli.nombreComercial',
                'm.detalle as moneda_detalle',
                'v.detalle as vigencia_detalle',
                'v.dias as vigencia_dias',
                'fp.detalle as formaPago_detalle',
                'fp.tiempo as formaPago_tiempo',
                'p.nombre as personal_nombre',
                'p.apellido as personal_apellido',
            );

        $userRoles = collect(session('erp_auth.roles') ?? [])->map(fn ($r) => mb_strtolower(trim((string) $r)))->filter();
        $isAdmin = $userRoles->contains('admin');
        $authPermissions = collect(session('erp_auth.permissions') ?? []);
        $personalActions = collect($authPermissions->get('ventas.personal', []))->map(fn ($v) => ErpPermission::normalizeAction((string) $v))->filter();
        $canListPersonal = $isAdmin || $personalActions->contains('ver');
        $currentDni = session('erp_auth.personal_dni') ?? null;
        if (! $canListPersonal && ! empty($currentDni)) {
            $query->where('c.personal_dniPersonal', $currentDni);
        }

        $search = trim((string) $request->input('q', ''));
        if ($search !== '') {
            $term = '%'.$search.'%';
            $query->where(function ($builder) use ($term, $search) {
                $builder->where('c.nroCotizacion', 'like', $term)
                    ->orWhere('c.cliente_idcliente', 'like', $term)
                    ->orWhere('cli.razonSocial', 'like', $term)
                    ->orWhere('cli.nombreComercial', 'like', $term)
                    ->orWhere('v.detalle', 'like', $term)
                    ->orWhere('fp.detalle', 'like', $term)
                    ->orWhere(function ($personalQuery) use ($search) {
                        $this->wherePersonalMatches($personalQuery, $search);
                    });
            });
        }

        $vigenciaSearch = trim((string) $request->input('vigencia_search', ''));
        if ($vigenciaSearch !== '') {
            if (preg_match('/^\d+$/', $vigenciaSearch)) {
                $query->where('c.vigenciaOferta_idvigenciaOferta', $vigenciaSearch);
            } else {
                $query->where('v.detalle', 'like', '%'.$vigenciaSearch.'%');
            }
        }

        $formaPagoSearch = trim((string) $request->input('forma_pago_search', ''));
        if ($formaPagoSearch !== '') {
            $term = '%'.$formaPagoSearch.'%';
            $query->where('fp.detalle', 'like', $term);
        }

        $vendedorSearch = trim((string) $request->input('vendedor_search', ''));
        if ($vendedorSearch !== '') {
            $query->where(function ($personalQuery) use ($vendedorSearch) {
                $this->wherePersonalMatches($personalQuery, $vendedorSearch);
            });
        }

        $subtotalSearch = trim((string) $request->input('subtotal_search', ''));
        if ($subtotalSearch !== '') {
            $query->where('c.subtotal', 'like', '%'.$subtotalSearch.'%');
        }

        $fechaSearch = trim((string) $request->input('fecha_search', ''));
        if ($fechaSearch !== '') {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaSearch)) {
                $query->whereDate('c.fechaHoraEmision', $fechaSearch);
            } else {
                $query->where('c.fechaHoraEmision', 'like', '%'.$fechaSearch.'%');
            }
        }

        $totalSearch = trim((string) $request->input('total_search', ''));
        if ($totalSearch !== '') {
            $query->where('c.total', 'like', '%'.$totalSearch.'%');
        }

        $estadoSearch = trim((string) $request->input('estado_search', ''));
        if ($estadoSearch !== '') {
            $query->where('c.estado', $estadoSearch);
        }

        return $query;
    }

    /**
     * @param  array<int, string>  $quoteIds
     * @return array{success: bool, message: string, quote_ids: array<int, string>, ticket_ids: array<int, int>}
     */
    public function anularCotizaciones(array $quoteIds, bool $includeBatchQuotes = false): array
    {
        $quoteIds = collect($quoteIds)
            ->map(fn ($quoteId): string => trim((string) $quoteId))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($quoteIds === []) {
            return [
                'success' => false,
                'message' => 'Selecciona al menos una cotización para anular.',
                'quote_ids' => [],
                'ticket_ids' => [],
            ];
        }

        try {
            return DB::transaction(function () use ($quoteIds, $includeBatchQuotes): array {
                $query = DB::table('cotizacion');
                if ($includeBatchQuotes) {
                    $query->where(function ($quoteQuery) use ($quoteIds): void {
                        $quoteQuery->whereIn('nroCotizacion', $quoteIds)
                            ->orWhereIn('batch_id', function ($batchQuery) use ($quoteIds): void {
                                $batchQuery->select('batch_id')
                                    ->from('cotizacion')
                                    ->whereIn('nroCotizacion', $quoteIds)
                                    ->whereNotNull('batch_id')
                                    ->where('batch_id', '<>', '');
                            });
                    });
                } else {
                    $query->whereIn('nroCotizacion', $quoteIds);
                }

                $quotes = $query
                    ->orderBy('nroCotizacion')
                    ->lockForUpdate()
                    ->get(['nroCotizacion', 'batch_id', 'estado', 'fechaHoraEmision']);
                $foundQuoteIds = $quotes
                    ->pluck('nroCotizacion')
                    ->map(fn ($quoteId): string => (string) $quoteId)
                    ->all();

                if (array_diff($quoteIds, $foundQuoteIds) !== []) {
                    return [
                        'success' => false,
                        'message' => 'Una o más cotizaciones seleccionadas ya no existen.',
                        'quote_ids' => [],
                        'ticket_ids' => [],
                    ];
                }

                $quoteIds = $foundQuoteIds;

                if ($quotes->contains(fn ($quote): bool => ! in_array(
                    (string) ($quote->estado ?? ''),
                    [self::STATE_GENERADO, self::STATE_APROBADO_SP, self::STATE_APROBADO],
                    true
                ))) {
                    return [
                        'success' => false,
                        'message' => 'Solo se pueden anular cotizaciones en estado Generado, Aprobado(SP) o Aprobado.',
                        'quote_ids' => [],
                        'ticket_ids' => [],
                    ];
                }

                $references = $quotes
                    ->map(fn ($quote): string => trim((string) ($quote->batch_id ?? '')) ?: (string) $quote->nroCotizacion)
                    ->unique()
                    ->values();
                $ticketsToClose = collect();

                if ($references->isNotEmpty()) {
                    $ticketsToClose = DB::table('ticket')
                        ->whereIn('pedidoReferencia', $references->all())
                        ->orderBy('idticket')
                        ->lockForUpdate()
                        ->get(['idticket', 'estado']);

                    $hasFinalizedTicket = $ticketsToClose->contains(
                        fn ($ticket): bool => in_array(
                            mb_strtolower(trim((string) ($ticket->estado ?? ''))),
                            ['resuelto', 'cancelado'],
                            true
                        )
                    );

                    if ($hasFinalizedTicket) {
                        return [
                            'success' => false,
                            'message' => 'No se puede anular la cotización porque la gestión asociada ya está finalizada.',
                            'quote_ids' => [],
                            'ticket_ids' => [],
                        ];
                    }
                }

                $cxcRowsByQuote = collect();
                if (Schema::hasTable('cuentasporcobrar')) {
                    $paidQuoteMarkers = $quotes
                        ->pluck('nroCotizacion')
                        ->map(static fn (string $quoteId): string => 'COTIZACION:'.$quoteId)
                        ->all();
                    $cxcRowsByQuote = DB::table('cuentasporcobrar')
                        ->whereIn('descripcion', $paidQuoteMarkers)
                        ->orderBy('idcuentasPorCobrar')
                        ->lockForUpdate()
                        ->get(['idcuentasPorCobrar', 'descripcion', 'estado', 'fechaRegistro'])
                        ->keyBy(fn ($cxc): string => substr((string) $cxc->descripcion, strlen('COTIZACION:')));
                }

                $hasPaidUnapprovedQuote = $quotes->contains(function ($quote) use ($cxcRowsByQuote): bool {
                    if ((string) $quote->estado === self::STATE_APROBADO) {
                        return false;
                    }

                    $cxc = $cxcRowsByQuote->get((string) $quote->nroCotizacion);

                    return $cxc && (string) $cxc->estado !== 'NUEVO';
                });
                if ($hasPaidUnapprovedQuote) {
                    return [
                        'success' => false,
                        'message' => 'No se puede anular una cotización en estado Generado o Aprobado(SP) que ya tiene un pago o una detracción/retención pendiente.',
                        'quote_ids' => [],
                        'ticket_ids' => [],
                    ];
                }

                foreach ($quotes->where('estado', self::STATE_APROBADO) as $quote) {
                    $cxc = $cxcRowsByQuote->get((string) $quote->nroCotizacion);
                    $approvalDate = $cxc->fechaRegistro ?? null;
                    if (! $approvalDate) {
                        return [
                            'success' => false,
                            'message' => 'No se puede anular la cotización porque no se encontró la fecha de aprobación.',
                            'quote_ids' => [],
                            'ticket_ids' => [],
                        ];
                    }

                    try {
                        $annulmentDeadline = Carbon::parse($approvalDate)->startOfDay()->addDays(7);
                    } catch (\Throwable) {
                        throw new \RuntimeException('No se pudo validar la fecha de aprobación de la cotización '.$quote->nroCotizacion.'.');
                    }
                    if (Carbon::now()->startOfDay()->gt($annulmentDeadline)) {
                        return [
                            'success' => false,
                            'message' => 'No se puede anular la cotización porque han pasado más de 7 días desde su aprobación.',
                            'quote_ids' => [],
                            'ticket_ids' => [],
                        ];
                    }

                    if (! $cxc) {
                        continue;
                    }

                    $cxcId = (int) $cxc->idcuentasPorCobrar;
                    $hasPaymentActivity = Schema::hasTable('detallecxc')
                        && DB::table('detallecxc')
                            ->where('cuentasPorCobrar_idcuentasPorCobrar', $cxcId)
                            ->where('estado', '1')
                            ->where(function ($query): void {
                                $query->whereNotNull('fechaPago')
                                    ->orWhereNotNull('bancos_idbancos');
                            })
                            ->exists();
                    $hasCreditNoteActivity = Schema::hasTable('nota_credito_aplicacion')
                        && DB::table('nota_credito_aplicacion')
                            ->where('cuentasPorCobrar_idcuentasPorCobrar', $cxcId)
                            ->where('estado', '1')
                            ->exists();

                    if ($hasPaymentActivity || $hasCreditNoteActivity) {
                        (new CxcService)->revertirPagoCancelado(
                            $cxcId,
                            'Sistema',
                            'Anulación de cotización '.$quote->nroCotizacion
                        );
                    }

                    DB::table('cuentasporcobrar')
                        ->where('idcuentasPorCobrar', $cxcId)
                        ->update([
                            'estado' => 'ANULADO',
                            'montoActual' => 0,
                        ]);
                }

                DB::table('cotizacion')
                    ->whereIn('nroCotizacion', $quoteIds)
                    ->update(['estado' => self::STATE_ANULADO]);

                $ticketIds = $ticketsToClose->pluck('idticket')->map(fn ($id): int => (int) $id)->all();
                if ($ticketIds !== []) {
                    $operationIds = Schema::hasTable('operacion')
                        ? DB::table('operacion')
                            ->whereIn('ticket_idticket', $ticketIds)
                            ->lockForUpdate()
                            ->pluck('idoperacion')
                            ->map(fn ($id): int => (int) $id)
                            ->all()
                        : [];

                    if ($operationIds !== [] && Schema::hasTable('detalleOperacion')) {
                        $detailIds = DB::table('detalleOperacion')
                            ->whereIn('operacion_idoperacion', $operationIds)
                            ->lockForUpdate()
                            ->pluck('iddetalleOperacion')
                            ->map(fn ($id): int => (int) $id)
                            ->all();

                        if ($detailIds !== [] && Schema::hasTable('complementoOperacion')) {
                            DB::table('complementoOperacion')
                                ->whereIn('detalleOperacion_iddetalleOperacion', $detailIds)
                                ->delete();
                        }

                        if ($detailIds !== []) {
                            DB::table('detalleOperacion')
                                ->whereIn('iddetalleOperacion', $detailIds)
                                ->delete();
                        }
                    }

                    DB::table('ticket')
                        ->whereIn('idticket', $ticketIds)
                        ->update([
                            'estado' => 'Anulado',
                            'temp_data' => null,
                            'fechaHoraCierre' => now()->format('Y-m-d H:i:s'),
                        ]);
                }

                return [
                    'success' => true,
                    'message' => '',
                    'quote_ids' => $quoteIds,
                    'ticket_ids' => array_values(array_unique($ticketIds)),
                ];
            });
        } catch (\RuntimeException $exception) {
            return [
                'success' => false,
                'message' => 'No se pudo anular la selección: '.$exception->getMessage(),
                'quote_ids' => [],
                'ticket_ids' => [],
            ];
        }
    }

    private function wherePersonalMatches(Builder $query, string $search): void
    {
        $terms = preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($terms as $term) {
            $likeTerm = '%'.$term.'%';
            $query->where(function ($termQuery) use ($likeTerm) {
                $termQuery->where('p.dniPersonal', 'like', $likeTerm)
                    ->orWhere('p.nombre', 'like', $likeTerm)
                    ->orWhere('p.apellido', 'like', $likeTerm);
            });
        }
    }

    public function buildFields(): array
    {
        $fields = [
            [
                'name' => 'nroCotizacion',
                'type' => 'text',
                'label' => 'Nro. Cotización',
                'required' => false,
                'readonly' => true,
            ],
            [
                'name' => 'fechaHoraEmision',
                'type' => 'text',
                'label' => 'Fecha y Hora Emisión',
                'required' => false,
            ],
            [
                'name' => 'tipoDocumento_idtipoDocumento',
                'type' => 'text',
                'label' => 'Tipo de Documento',
                'required' => false,
            ],
            [
                'name' => 'personal_dniPersonal',
                'type' => 'text',
                'label' => 'Personal Cotizadora',
                'helpText' => 'DNI del personal que emite la cotización.',
            ],
            [
                'name' => 'tipoOperacion_idtipoOperacion',
                'type' => 'select',
                'label' => 'Tipo de Operación',
                'required' => true,
                'tomSelect' => true,
                'placeholder' => 'Selecciona un tipo de operación',
            ],
            [
                'name' => 'cliente_idcliente',
                'type' => 'text',
                'label' => 'Cliente',
                'required' => true,
                'helpText' => 'Identificador del cliente.',
            ],
            [
                'name' => 'cliente_idcliente_visual',
                'type' => 'text',
                'label' => 'RUC / DNI',
                'helpText' => 'ID del cliente seleccionado.',
                'readonly' => true,
            ],
            [
                'name' => 'direccion',
                'type' => 'text',
                'label' => 'Dirección',
                'required' => true,
                'maxlength' => 200,
                'quickAddressModal' => true,
            ],
            [
                'name' => 'telefono',
                'type' => 'text',
                'label' => 'Teléfono',
                'helpText' => 'Número de teléfono',
            ],
            [
                'name' => 'correo',
                'type' => 'text',
                'label' => 'Correo',
                'helpText' => 'Debe incluir @ y terminar en .com.',
            ],
            [
                'name' => 'vigenciaOferta_idvigenciaOferta',
                'type' => 'text',
                'label' => 'Vigencia de Oferta',
                'required' => true,
            ],
            [
                'name' => 'formaPago_idformaPago',
                'type' => 'text',
                'label' => 'Forma de Pago',
                'required' => true,
            ],
            [
                'name' => 'moneda_idmoneda',
                'type' => 'text',
                'label' => 'Moneda',
                'required' => true,
            ],
            [
                'name' => 'descuento',
                'type' => 'number',
                'label' => 'Descuento',
                'step' => '0.01',
            ],
            [
                'name' => 'subtotal',
                'type' => 'number',
                'label' => 'Subtotal',
                'step' => '0.01',
            ],
            [
                'name' => 'igv',
                'type' => 'number',
                'label' => 'IGV',
                'step' => '0.01',
            ],
            [
                'name' => 'total',
                'type' => 'number',
                'label' => 'Total',
                'step' => '0.01',
            ],
            [
                'name' => 'comentario',
                'type' => 'textarea',
                'label' => 'Comentario',
                'colSpan' => 1,
            ],
        ];

        return $fields;
    }

    private function loadDefaultTipoDocumento(): ?object
    {
        return DB::table('tipodocumento')
            ->whereRaw("LOWER(TRIM(COALESCE(detalle, ''))) LIKE '%cotiz%'")
            ->orderBy('idtipoDocumento')
            ->first();
    }

    private function applyDefaultTipoDocumento(array $fields, ?object $tipoDefault): array
    {
        if (! $tipoDefault) {
            return $fields;
        }

        $next = ((int) ($tipoDefault->correlativo ?? 0)) + 1;
        $serie = trim((string) ($tipoDefault->serie ?? 'CT'));
        $previewId = $serie.sprintf('%05d', $next);

        array_unshift($fields, [
            'name' => 'nroCotizacion_preview',
            'type' => 'text',
            'label' => 'Nro. Cotización',
            'readonly' => true,
            'value' => $previewId,
        ]);

        foreach ($fields as $idx => $f) {
            if (($f['name'] ?? '') === 'nroCotizacion') {
                $fields[$idx] = [
                    'name' => 'nroCotizacion',
                    'type' => 'hidden',
                    'value' => null,
                ];

                continue;
            }

            if (($f['name'] ?? '') === 'tipoDocumento_idtipoDocumento') {
                $fields[$idx] = [
                    'name' => 'tipoDocumento_idtipoDocumento',
                    'type' => 'hidden',
                    'value' => (int) $tipoDefault->idtipoDocumento,
                ];
                break;
            }
        }

        return $fields;
    }

    private function applyCreateFechaHoraEmisionField(array $fields): array
    {
        foreach ($fields as $idx => $f) {
            if (($f['name'] ?? '') === 'fechaHoraEmision') {
                $fields[$idx] = [
                    'name' => 'fechaHoraEmision',
                    'type' => 'hidden',
                    'value' => now()->format('Y-m-d H:i:s'),
                ];

                array_splice($fields, $idx + 1, 0, [
                    [
                        'name' => 'fechaHoraEmision_label',
                        'type' => 'text',
                        'label' => 'Fecha y Hora Emisión',
                        'readonly' => true,
                        'value' => now()->format('d/m/Y H:i'),
                    ],
                ]);

                break;
            }
        }

        return $fields;
    }

    private function applyReadonlyPersonalField(array $fields, string $currentDni): array
    {
        $personalRow = DB::table('personal as p')
            ->leftJoin('cargopersonal as cp', 'p.cargoPersonal_idcargoPersonal', '=', 'cp.idcargoPersonal')
            ->select('p.dniPersonal', 'p.nombre', 'p.apellido', 'cp.descripcion as cargo')
            ->where('p.dniPersonal', $currentDni)
            ->first();

        $labelValue = $currentDni;
        if ($personalRow) {
            $labelValue = trim((string) ($personalRow->dniPersonal ?? '')).' - '.($personalRow->nombre ?? '').' '.trim((string) ($personalRow->apellido ?? ''));
        }

        foreach ($fields as $idx => $f) {
            if (($f['name'] ?? '') === 'personal_dniPersonal') {
                $fields[$idx] = [
                    'name' => 'personal_dniPersonal',
                    'type' => 'hidden',
                    'value' => $currentDni,
                ];

                array_splice($fields, $idx + 1, 0, [
                    [
                        'name' => 'personal_dniPersonal_label',
                        'type' => 'text',
                        'label' => 'Personal Cotizadora',
                        'readonly' => true,
                        'value' => $labelValue,
                    ],
                ]);
                break;
            }
        }

        return $fields;
    }

    private function loadPersonales(?string $currentDni, bool $isAdmin): Collection
    {
        $personales = DB::table('personal as p')
            ->leftJoin('cargopersonal as cp', 'p.cargoPersonal_idcargoPersonal', '=', 'cp.idcargoPersonal')
            ->whereRaw("LOWER(COALESCE(cp.descripcion, '')) LIKE '%vent%'")
            ->select('p.dniPersonal', 'p.nombre', 'p.apellido', 'cp.descripcion as cargo')
            ->orderBy('p.apellido')
            ->get()
            ->map(function ($r) {
                $label = trim((string) ($r->dniPersonal ?? '')).' - '.($r->nombre ?? '').' '.trim((string) ($r->apellido ?? ''));

                return (object) [
                    'dniPersonal' => $r->dniPersonal,
                    'label' => $label,
                ];
            });

        if ($isAdmin && ! empty($currentDni)) {
            $exists = $personales->first(fn ($p) => (($p->dniPersonal ?? '') === $currentDni));
            if (! $exists) {
                $personalRow = DB::table('personal as p')
                    ->leftJoin('cargopersonal as cp', 'p.cargoPersonal_idcargoPersonal', '=', 'cp.idcargoPersonal')
                    ->select('p.dniPersonal', 'p.nombre', 'p.apellido', 'cp.descripcion as cargo')
                    ->where('p.dniPersonal', $currentDni)
                    ->first();

                $label = $currentDni.' - admin';
                if ($personalRow) {
                    $label = trim((string) ($personalRow->dniPersonal ?? '')).' - '.($personalRow->nombre ?? '').' '.trim((string) ($personalRow->apellido ?? ''));
                }

                $personales->push((object) ['dniPersonal' => $currentDni, 'label' => $label]);
            }
        }

        return $personales;
    }

    private function loadClientes(): Collection
    {
        return DB::table('cliente')
            ->select('idcliente', 'razonSocial', 'nombreComercial')
            ->orderBy('razonSocial')
            ->get()
            ->map(function ($c) {
                $label = trim((string) ($c->razonSocial ?? '')) ?: trim((string) ($c->nombreComercial ?? '')) ?: trim((string) ($c->idcliente ?? ''));

                return (object) ['idcliente' => $c->idcliente, 'label' => $label, 'document' => $c->idcliente];
            });
    }

    private function loadVigencias(bool $includeDays = false): Collection
    {
        return DB::table('vigenciaoferta')
            ->select('idvigenciaOferta', 'detalle', 'dias')
            ->orderBy('idvigenciaOferta')
            ->get()
            ->map(function ($r) use ($includeDays) {
                $label = trim((string) ($r->detalle ?? ''));
                $dias = (int) ($r->tiempo ?? 0);
                if ($includeDays) {
                    $dias = (int) ($r->dias ?? 0);
                    if ($dias > 0 && ! str_contains(mb_strtolower($label), 'contado')) {
                        $label .= ' ('.$dias.' días)';
                    }
                }

                return (object) ['idvigenciaOferta' => $r->idvigenciaOferta, 'label' => $label];
            });
    }

    private function loadFormasPago(): Collection
    {
        return DB::table('formapago')
            ->select('idformaPago', 'detalle', 'tiempo')
            ->orderBy('detalle')
            ->get()
            ->map(function ($r) {
                $label = trim((string) ($r->detalle ?? ''));
                $tiempo = (int) ($r->tiempo ?? 0);
                if ($tiempo > 0 && ! str_contains(mb_strtolower($label), 'contado')) {
                    $label .= ' ('.$tiempo.' días)';
                }

                return (object) ['idformaPago' => $r->idformaPago, 'label' => $label];
            });
    }

    private function loadMonedas(): Collection
    {
        return DB::table('moneda')
            ->select('idmoneda', 'detalle')
            ->where('idmoneda', '!=', 4)
            ->orderBy('detalle')
            ->get()
            ->map(fn ($r) => (object) ['idmoneda' => $r->idmoneda, 'label' => $r->detalle]);
    }

    private function loadTipoOperaciones(): Collection
    {
        return DB::table('tipooperacion')
            ->select('idtipoOperacion', 'nomenclatura', 'detalle')
            ->orderBy('detalle')
            ->orderBy('idtipoOperacion')
            ->get()
            ->map(function ($tipoOperacion): object {
                $label = trim((string) ($tipoOperacion->detalle ?? ''));

                return (object) [
                    'idtipoOperacion' => $tipoOperacion->idtipoOperacion,
                    'nomenclatura' => $tipoOperacion->nomenclatura,
                    'label' => $label !== '' ? $label : 'Tipo de operación',
                ];
            });
    }

    private function formatPeriodoLabel(mixed $value): string
    {
        return ServicePeriod::label($value);
    }

    private function loadAlmacenes(): Collection
    {
        return DB::table('almacen as a')
            ->leftJoin('empresapropietaria as ep', 'a.empresaPropietaria_RUC', '=', 'ep.RUC')
            ->leftJoin('tipoelemento as te', 'a.tipoElemento_idtipoElemento', '=', 'te.idtipoElemento')
            ->leftJoin('plataforma as p', 'te.plataforma_idplataforma', '=', 'p.idplataforma')
            ->select([
                'a.idalmacen',
                'a.precio',
                'a.precio as precioUnitario',
                'a.detalle',
                'a.periodo',
                'ep.razonSocial',
                'te.nombre as tipo_nombre',
                'te.detalle as tipo_detalle',
                'p.nombrePlataforma',
            ])
            ->orderBy('ep.razonSocial')
            ->orderBy('a.detalle')
            ->get()
            ->map(function ($row) {
                $almacenDetalle = trim((string) ($row->detalle ?? ''));
                $label = trim((($almacenDetalle !== '' ? $almacenDetalle : 'Sin dispositivo')));

                $tipoNombre = mb_strtolower(trim((string) ($row->tipo_nombre ?? '')));
                $isPlanServicio = str_contains($tipoNombre, 'plan') || str_contains($tipoNombre, 'servicio');

                if ($isPlanServicio && ! empty($row->periodo)) {
                    $formattedPeriodo = $this->formatPeriodoLabel($row->periodo);
                    if ($formattedPeriodo !== '') {
                        $label .= ' - '.$formattedPeriodo;
                    }
                }

                return (object) [
                    'idalmacen' => $row->idalmacen,
                    'label' => $label,
                    'tipo_nombre' => $row->tipo_nombre,
                    'precio' => $row->precio,
                    'precioUnitario' => $row->precioUnitario,
                ];
            });
    }

    private function resolvePersonalPermissions(): array
    {
        $currentDni = session('erp_auth.personal_dni') ?? null;
        $authPermissions = collect(session('erp_auth.permissions') ?? []);
        $personalActions = collect($authPermissions->get('ventas.personal', []))
            ->map(fn ($v) => ErpPermission::normalizeAction((string) $v))
            ->filter();
        $userRoles = collect(session('erp_auth.roles') ?? [])->map(fn ($r) => mb_strtolower(trim((string) $r)))->filter();
        $isAdmin = $userRoles->contains('admin');
        $canListPersonal = $isAdmin || $personalActions->contains('ver');

        return [$currentDni, $canListPersonal, $isAdmin];
    }

    private function applyCreateFieldOptions(
        array $fields,
        Request $request,
        bool $canListPersonal,
        ?string $currentDni,
        Collection $personales,
        Collection $clientes,
        Collection $vigencias,
        Collection $formasPago,
        Collection $monedas,
        Collection $tipoOperaciones,
        ?string $defaultTipoOperacionId,
    ): array {
        foreach ($fields as $idx => $f) {
            if (($f['name'] ?? '') === 'personal_dniPersonal' && (($f['type'] ?? '') !== 'hidden')) {
                if ($canListPersonal) {
                    $fields[$idx]['type'] = 'select';
                    $fields[$idx]['tomSelect'] = true;
                    $fields[$idx]['optionsData'] = $personales;
                    $fields[$idx]['optionKey'] = 'dniPersonal';
                    $fields[$idx]['optionLabel'] = 'label';
                    if (! empty($currentDni)) {
                        $fields[$idx]['value'] = $currentDni;
                    }
                }
            }

            if (($f['name'] ?? '') === 'cliente_idcliente') {
                $fields[$idx]['type'] = 'select';
                $fields[$idx]['tomSelect'] = true;
                $fields[$idx]['optionsData'] = $clientes;
                $fields[$idx]['optionKey'] = 'idcliente';
                $fields[$idx]['optionLabel'] = 'label';
                if ($request->filled('cliente_idcliente')) {
                    $fields[$idx]['value'] = $request->input('cliente_idcliente');
                }
            }

            if (($f['name'] ?? '') === 'cliente_idcliente_visual') {
                if ($request->filled('cliente_idcliente')) {
                    $fields[$idx]['value'] = $request->input('cliente_idcliente');
                }
                $fields[$idx]['readonly'] = true;
            }

            if (($f['name'] ?? '') === 'tipoOperacion_idtipoOperacion') {
                $fields[$idx]['type'] = 'select';
                $fields[$idx]['tomSelect'] = true;
                $fields[$idx]['optionsData'] = $tipoOperaciones;
                $fields[$idx]['optionKey'] = 'idtipoOperacion';
                $fields[$idx]['optionLabel'] = 'label';
                $fields[$idx]['required'] = true;
                if ($request->filled('tipoOperacion_idtipoOperacion')) {
                    $fields[$idx]['value'] = $request->input('tipoOperacion_idtipoOperacion');
                } elseif (empty($fields[$idx]['value'])) {
                    $fields[$idx]['value'] = $defaultTipoOperacionId;
                }
            }

            if (($f['name'] ?? '') === 'vigenciaOferta_idvigenciaOferta') {
                $fields[$idx]['type'] = 'select';
                $fields[$idx]['tomSelect'] = true;
                $fields[$idx]['optionsData'] = $vigencias;
                $fields[$idx]['optionKey'] = 'idvigenciaOferta';
                $fields[$idx]['optionLabel'] = 'label';
                $fields[$idx]['required'] = true;
                // Default: "Vigencia de 10 dias" (idvigenciaOferta = 1) si no hay valor previo
                if (empty($fields[$idx]['value'])) {
                    $fields[$idx]['value'] = '4';
                }
            }

            if (($f['name'] ?? '') === 'formaPago_idformaPago') {
                $fields[$idx]['type'] = 'select';
                $fields[$idx]['tomSelect'] = true;
                $fields[$idx]['optionsData'] = $formasPago;
                $fields[$idx]['optionKey'] = 'idformaPago';
                $fields[$idx]['optionLabel'] = 'label';
                $fields[$idx]['required'] = true;
            }

            if (($f['name'] ?? '') === 'moneda_idmoneda') {
                $fields[$idx]['type'] = 'select';
                $fields[$idx]['tomSelect'] = true;
                $fields[$idx]['optionsData'] = $monedas;
                $fields[$idx]['optionKey'] = 'idmoneda';
                $fields[$idx]['optionLabel'] = 'label';
                $fields[$idx]['required'] = true;
            }
        }

        return $fields;
    }

    private function loadCopyFromData(Request $request, array $fields): array
    {
        $record = null;
        $copyDetalles = [];
        $copyAsGroup = false;
        $copyGroupFields = [];
        $copyFrom = $request->input('copy_from');

        if (! $copyFrom) {
            return [$record, $copyDetalles, $fields, $copyAsGroup, $copyGroupFields];
        }

        $record = DB::table('cotizacion as c')
            ->leftJoin('vigenciaoferta as v', 'c.vigenciaOferta_idvigenciaOferta', '=', 'v.idvigenciaOferta')
            ->select('c.*', 'v.dias as vigencia_dias')
            ->where('c.nroCotizacion', $copyFrom)
            ->first();

        if (! $record) {
            return [$record, $copyDetalles, $fields, $copyAsGroup, $copyGroupFields];
        }

        $sourceQuotes = collect([$record]);
        $sourceBatchId = trim((string) ($record->batch_id ?? ''));
        if (str_starts_with($sourceBatchId, 'GRP-')) {
            $sourceQuotes = DB::table('cotizacion')
                ->where('batch_id', $sourceBatchId)
                ->orderBy('nroCotizacion')
                ->get();
            $copyAsGroup = $sourceQuotes->count() >= 2;
        }

        $sourceQuoteNumbers = $sourceQuotes->pluck('nroCotizacion')->filter()->values()->all();
        $sourceQuotesByNumber = $sourceQuotes->keyBy('nroCotizacion');

        $record->nroCotizacion = null;
        $record->fechaHoraEmision = null;
        $record->archivoPago = null;
        $record->estado = '0';

        $copyDetalles = DB::table('detallecotizacion')
            ->whereIn('cotizacion_nroCotizacion', $sourceQuoteNumbers)
            ->orderBy('cotizacion_nroCotizacion')
            ->get()
            ->map(function ($r) use ($sourceQuotesByNumber) {
                $a = DB::table('almacen')->where('idalmacen', $r->almacen_idalmacen)->first();
                $tipo_nombre = 'EQUIPAMIENTO';
                if ($a && $a->tipoElemento_idtipoElemento) {
                    $te = DB::table('tipoelemento')->where('idtipoElemento', $a->tipoElemento_idtipoElemento)->first();
                    if ($te) {
                        $tipo_nombre = $te->nombre;
                    }
                }
                $sourceQuote = $sourceQuotesByNumber->get($r->cotizacion_nroCotizacion);
                $groupFields = $sourceQuote ? [
                    'vigenciaOferta_idvigenciaOferta' => $sourceQuote->vigenciaOferta_idvigenciaOferta,
                    'formaPago_idformaPago' => $sourceQuote->formaPago_idformaPago,
                    'moneda_idmoneda' => $sourceQuote->moneda_idmoneda,
                    'comentario' => $sourceQuote->comentario,
                ] : [];

                return (object) [
                    'almacen_idalmacen' => $r->almacen_idalmacen,
                    'precioUnitario' => $r->precioUnitario,
                    'cantidad' => $r->cantidad,
                    'descuento' => $r->descuento,
                    'total' => $r->total,
                    'tipo_nombre' => $tipo_nombre,
                    'group_fields' => $groupFields,
                ];
            })->toArray();

        foreach ($copyDetalles as $detalle) {
            $groupKey = strtoupper((string) ($detalle->tipo_nombre ?? ''));
            if (str_contains($groupKey, 'SERVIC')) {
                $groupKey = 'SERVICIOS TÉCNICOS';
            } elseif (str_contains($groupKey, 'PLAN')) {
                $groupKey = 'PLANES';
            } else {
                $groupKey = 'EQUIPAMIENTO';
            }
            $safeKey = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '_', $groupKey));
            if (! isset($copyGroupFields[$safeKey])) {
                $copyGroupFields[$safeKey] = $detalle->group_fields ?? [];
            }
        }

        foreach ($fields as $idx => $field) {
            $fieldName = $field['name'] ?? null;
            if (! $fieldName) {
                continue;
            }
            if (array_key_exists('value', $field)
                && $fieldName !== 'tipoOperacion_idtipoOperacion') {
                continue;
            }
            if (property_exists($record, $fieldName)) {
                $fields[$idx]['value'] = $record->{$fieldName};
            }
        }

        return [$record, $copyDetalles, $fields, $copyAsGroup, $copyGroupFields];
    }

    private function loadPaquetesDetalles(): Collection
    {
        return DB::table('detallepaquete as dp')
            ->join('almacen as a', 'dp.almacen_idalmacen', '=', 'a.idalmacen')
            ->leftJoin('empresapropietaria as ep', 'a.empresaPropietaria_RUC', '=', 'ep.RUC')
            ->leftJoin('tipoelemento as te', 'a.tipoElemento_idtipoElemento', '=', 'te.idtipoElemento')
            ->leftJoin('plataforma as p', 'te.plataforma_idplataforma', '=', 'p.idplataforma')
            ->select(
                'dp.paquetes_idpaquetes',
                'dp.almacen_idalmacen',
                'dp.precio as precioPaquete',
                'a.precio as precioAlmacen',
                'a.detalle',
                'ep.razonSocial',
                'te.nombre as tipo_nombre',
                'te.detalle as tipo_detalle',
                'p.nombrePlataforma'
            )
            ->get();
    }

    private function loadPaquetes(Collection $detallesPaquetes): Collection
    {
        $paquetesRaw = DB::table('paquetes')->orderBy('idpaquetes')->get();

        return $paquetesRaw->map(function ($row) use ($detallesPaquetes) {
            $detalles = $detallesPaquetes->where('paquetes_idpaquetes', $row->idpaquetes)->map(function ($d) {
                $tipo = trim((string) ($d->tipo_nombre ?? '')).' - '.trim((string) ($d->tipo_detalle ?? '')).'-'.trim((string) ($d->nombrePlataforma ?? ''));
                $empresa = trim((string) ($d->razonSocial ?? ''));
                $label = trim(($tipo !== '' ? $tipo : 'Sin tipo').' - '.($empresa !== '' ? $empresa : (trim((string) ($d->detalle ?? '')) ?: 'Sin empresa')));
                $precio = (floatval($d->precioPaquete) > 0) ? $d->precioPaquete : $d->precioAlmacen;

                return (object) [
                    'idalmacen' => $d->almacen_idalmacen,
                    'label' => $label,
                    'tipo_nombre' => $d->tipo_nombre,
                    'precio' => $precio,
                ];
            })->values()->all();

            return (object) [
                'id' => $row->idpaquetes,
                'nombre' => $row->nombre,
                'descripcion' => $row->descripcion,
                'detalles' => $detalles,
            ];
        });
    }

    private function loadEditRecord(string $id): ?object
    {
        return DB::table('cotizacion as c')
            ->leftJoin('vigenciaoferta as v', 'c.vigenciaOferta_idvigenciaOferta', '=', 'v.idvigenciaOferta')
            ->select('c.*', 'v.dias as vigencia_dias')
            ->where('c.nroCotizacion', $id)
            ->first();
    }

    private function applyEditFieldOptions(
        array $fields,
        Request $request,
        ?object $record,
        bool $canListPersonal,
        ?string $currentDni,
        Collection $personales,
        Collection $clientes,
        Collection $vigencias,
        Collection $formasPago,
        Collection $monedas,
        Collection $tipoOperaciones,
    ): array {
        $newFields = [];
        foreach ($fields as $f) {
            if (($f['name'] ?? '') === 'personal_dniPersonal') {
                if ($canListPersonal) {
                    $f['type'] = 'select';
                    $f['tomSelect'] = true;
                    $f['optionsData'] = $personales;
                    $f['optionKey'] = 'dniPersonal';
                    $f['optionLabel'] = 'label';
                    if (! empty($currentDni)) {
                        $f['value'] = $currentDni;
                    }
                    $newFields[] = $f;
                } else {
                    $newFields[] = $f;
                }

                continue;
            }

            if (($f['name'] ?? '') === 'tipoOperacion_idtipoOperacion') {
                $f['type'] = 'select';
                $f['tomSelect'] = true;
                $f['optionsData'] = $tipoOperaciones;
                $f['optionKey'] = 'idtipoOperacion';
                $f['optionLabel'] = 'label';
                $f['required'] = true;
                $value = $request->old('tipoOperacion_idtipoOperacion');
                if ($value === null && $record && isset($record->tipoOperacion_idtipoOperacion)) {
                    $value = $record->tipoOperacion_idtipoOperacion;
                }
                if ($value === null || $value === '') {
                    $defaultTipoOperacion = $tipoOperaciones->first(
                        fn ($tipoOperacion): bool => mb_strtoupper(trim((string) ($tipoOperacion->nomenclatura ?? ''))) === 'NI'
                    );
                    $value = $defaultTipoOperacion->idtipoOperacion ?? null;
                }
                if ($value !== null) {
                    $f['value'] = $value;
                }
            }

            if (($f['name'] ?? '') === 'cliente_idcliente') {
                $f['type'] = 'select';
                $f['tomSelect'] = true;
                $f['optionsData'] = $clientes;
                $f['optionKey'] = 'idcliente';
                $f['optionLabel'] = 'label';
            }

            if (($f['name'] ?? '') === 'cliente_idcliente_visual') {
                $f['readonly'] = true;
                if ($record && isset($record->cliente_idcliente)) {
                    $f['value'] = $record->cliente_idcliente;
                }
            }

            if (($f['name'] ?? '') === 'vigenciaOferta_idvigenciaOferta') {
                $f['type'] = 'select';
                $f['tomSelect'] = true;
                $f['optionsData'] = $vigencias;
                $f['optionKey'] = 'idvigenciaOferta';
                $f['optionLabel'] = 'label';
                $f['required'] = true;
            }

            if (($f['name'] ?? '') === 'formaPago_idformaPago') {
                $f['type'] = 'select';
                $f['tomSelect'] = true;
                $f['optionsData'] = $formasPago;
                $f['optionKey'] = 'idformaPago';
                $f['optionLabel'] = 'label';
                $f['required'] = true;
            }

            if (($f['name'] ?? '') === 'moneda_idmoneda') {
                $f['type'] = 'select';
                $f['tomSelect'] = true;
                $f['optionsData'] = $monedas;
                $f['optionKey'] = 'idmoneda';
                $f['optionLabel'] = 'label';
                $f['required'] = true;
            }

            $newFields[] = $f;
        }

        foreach ($newFields as $idx => $field) {
            $fieldName = $field['name'] ?? null;
            if (! $fieldName || array_key_exists('value', $field)) {
                continue;
            }
            if ($record && property_exists($record, $fieldName)) {
                $newFields[$idx]['value'] = $record->{$fieldName};
            }
        }

        return $newFields;
    }

    private function applyReadonlyEditFields(array $fields, ?object $record): array
    {
        if ($record && isset($record->tipoDocumento_idtipoDocumento)) {
            $td = DB::table('tipodocumento')->where('idtipoDocumento', $record->tipoDocumento_idtipoDocumento)->first();
            if ($td && str_contains(mb_strtolower(trim((string) ($td->detalle ?? ''))), 'cotiz')) {
                foreach ($fields as $idx => $f) {
                    if (($f['name'] ?? '') === 'tipoDocumento_idtipoDocumento') {
                        $fields[$idx]['type'] = 'hidden';
                        break;
                    }
                }
            }
        }

        foreach ($fields as $idx => $f) {
            if (($f['name'] ?? '') === 'fechaHoraEmision') {
                $fields[$idx] = [
                    'name' => 'fechaHoraEmision',
                    'type' => 'hidden',
                    'value' => $record->fechaHoraEmision ?? '',
                ];

                array_splice($fields, $idx + 1, 0, [
                    [
                        'name' => 'fechaHoraEmision_label',
                        'type' => 'text',
                        'label' => 'Fecha y Hora Emisión',
                        'readonly' => true,
                        'value' => $record->fechaHoraEmision ? date('d/m/Y H:i', strtotime($record->fechaHoraEmision)) : '-',
                    ],
                ]);

                break;
            }
        }

        return $fields;
    }

    private function loadEditDetalles(string $id): Collection
    {
        $record = DB::table('cotizacion')->where('nroCotizacion', $id)->first();
        $batchId = trim((string) ($record->batch_id ?? ''));
        $sourceQuotes = $batchId !== '' && str_starts_with($batchId, 'GRP-')
            ? DB::table('cotizacion')->where('batch_id', $batchId)->orderBy('nroCotizacion')->get()
            : collect([$record]);
        $sourceQuotesByNumber = $sourceQuotes->keyBy('nroCotizacion');
        $sourceNumbers = $sourceQuotes->pluck('nroCotizacion')->filter()->values()->all();

        return DB::table('detallecotizacion')
            ->whereIn('cotizacion_nroCotizacion', $sourceNumbers)
            ->orderBy('cotizacion_nroCotizacion')
            ->get()
            ->map(function ($r) use ($sourceQuotesByNumber) {
                $sourceQuote = $sourceQuotesByNumber->get($r->cotizacion_nroCotizacion);

                return (object) [
                    'almacen_idalmacen' => $r->almacen_idalmacen,
                    'precioUnitario' => $r->precioUnitario,
                    'cantidad' => $r->cantidad,
                    'descuento' => $r->descuento,
                    'total' => $r->total,
                    'group_fields' => [
                        'vigenciaOferta_idvigenciaOferta' => $sourceQuote->vigenciaOferta_idvigenciaOferta ?? null,
                        'formaPago_idformaPago' => $sourceQuote->formaPago_idformaPago ?? null,
                        'moneda_idmoneda' => $sourceQuote->moneda_idmoneda ?? null,
                        'comentario' => $sourceQuote->comentario ?? null,
                        'descuento' => $sourceQuote->descuento ?? 0,
                        'igv' => $sourceQuote->igv ?? 18,
                        'source_nroCotizacion' => $sourceQuote->nroCotizacion ?? null,
                    ],
                ];
            });
    }

    public function validateCotizacion(Request $request, string $mode, ?string $id = null): array
    {
        $rules = [
            'fechaHoraEmision' => ['nullable', 'date'],
            'cliente_idcliente' => ['required', 'string', 'max:20'],
            'tipoDocumento_idtipoDocumento' => ['nullable', 'integer'],
            'tipoDocumentoIDCliente' => ['nullable', 'string', 'max:3'],
            'personal_dniPersonal' => ['nullable', 'string', 'max:20'],
            'direccion' => ['required', 'string', 'max:200'],
            'telefono' => ['nullable', 'string', 'max:15'],
            'correo' => ['nullable', 'email', 'max:100'],
            'tipoOperacion_idtipoOperacion' => ['nullable', 'integer', 'exists:tipooperacion,idtipoOperacion'],
            'vigenciaOferta_idvigenciaOferta' => ['nullable', 'required_without:cotizaciones', 'integer', 'exists:vigenciaoferta,idvigenciaOferta'],
            'formaPago_idformaPago' => ['nullable', 'required_without:cotizaciones', 'integer', 'exists:formapago,idformaPago'],
            'moneda_idmoneda' => ['nullable', 'required_without:cotizaciones', 'integer', 'exists:moneda,idmoneda'],
            'comentario' => ['nullable', 'string', 'max:100'],
            'nroCotizacion' => ['nullable', 'string', 'max:15', 'regex:'.self::SAFE_TEXT_REGEX],
            'cotizaciones' => ['nullable', 'array'],
            'cotizaciones.*.tipo_nombre' => ['required_with:cotizaciones', 'string'],
            'cotizaciones.*.subtotal' => ['required_with:cotizaciones', 'numeric'],
            'cotizaciones.*.descuento' => ['nullable', 'numeric'],
            'cotizaciones.*.igv' => ['required_with:cotizaciones', 'numeric'],
            'cotizaciones.*.total' => ['required_with:cotizaciones', 'numeric'],
            'cotizaciones.*.detalle' => ['required_with:cotizaciones', 'array'],
            'cotizaciones.*.source_nroCotizacion' => ['nullable', 'string', 'max:15'],
            'cotizaciones.*.vigenciaOferta_idvigenciaOferta' => ['nullable', 'integer', 'exists:vigenciaoferta,idvigenciaOferta'],
            'cotizaciones.*.formaPago_idformaPago' => ['required', 'integer', 'exists:formapago,idformaPago'],
            'cotizaciones.*.moneda_idmoneda' => ['required', 'integer', 'exists:moneda,idmoneda'],
            'cotizaciones.*.comentario' => ['nullable', 'string', 'max:100'],
            'cotizaciones.*.detalle.*.almacen_idalmacen' => ['required_with:cotizaciones', 'integer'],
            'cotizaciones.*.detalle.*.precioUnitario' => ['required_with:cotizaciones', 'numeric'],
            'cotizaciones.*.detalle.*.cantidad' => ['required_with:cotizaciones', 'numeric'],
            'cotizaciones.*.detalle.*.descuento' => ['nullable', 'numeric'],
            'cotizaciones.*.detalle.*.total' => ['nullable', 'numeric'],
        ];

        if ($mode === 'create' || $mode === 'update') {
            $rules['tipoOperacion_idtipoOperacion'] = ['required', 'integer', 'exists:tipooperacion,idtipoOperacion'];
        }

        if ($request->has('cotizaciones')) {
            $rules['subtotal'] = ['nullable', 'numeric'];
            $rules['descuento'] = ['nullable', 'numeric'];
            $rules['igv'] = ['nullable', 'numeric'];
            $rules['total'] = ['nullable', 'numeric'];
            $rules['detalle'] = ['nullable', 'array'];
        } else {
            $rules['subtotal'] = ['nullable', 'numeric'];
            $rules['descuento'] = ['nullable', 'numeric'];
            $rules['igv'] = ['nullable', 'numeric'];
            $rules['total'] = ['nullable', 'numeric'];
            $rules['detalle'] = ['nullable', 'array'];
            $rules['detalle.*.almacen_idalmacen'] = ['required_with:detalle', 'integer'];
            $rules['detalle.*.precioUnitario'] = ['required_with:detalle', 'numeric'];
            $rules['detalle.*.cantidad'] = ['required_with:detalle', 'numeric'];
            $rules['detalle.*.descuento'] = ['nullable', 'numeric'];
            $rules['detalle.*.total'] = ['nullable', 'numeric'];
        }

        $messages = [
            'required' => 'El campo :attribute es obligatorio.',
            'required_with' => 'El campo :attribute es obligatorio para completar la cotización.',
            'required_without' => 'El campo :attribute es obligatorio para continuar con la cotización.',
            'string' => 'El campo :attribute debe ser texto válido.',
            'integer' => 'El campo :attribute debe ser un número entero.',
            'numeric' => 'El campo :attribute debe ser numérico.',
            'email' => 'El campo :attribute debe tener un formato de correo válido.',
            'date' => 'El campo :attribute debe ser una fecha válida.',
            'max' => 'El campo :attribute no debe exceder :max caracteres.',
            'exists' => 'El valor seleccionado para :attribute no es válido.',
            'array' => 'El campo :attribute debe ser una lista válida.',
            'regex' => 'El campo :attribute contiene caracteres inválidos.',
        ];

        $attributes = [
            'fechaHoraEmision' => 'fecha de emisión',
            'cliente_idcliente' => 'cliente',
            'tipoDocumento_idtipoDocumento' => 'tipo de documento',
            'tipoDocumentoIDCliente' => 'tipo de documento del cliente',
            'personal_dniPersonal' => 'personal',
            'direccion' => 'dirección',
            'telefono' => 'teléfono',
            'correo' => 'correo',
            'tipoOperacion_idtipoOperacion' => 'tipo de operación',
            'vigenciaOferta_idvigenciaOferta' => 'vigencia de oferta',
            'formaPago_idformaPago' => 'forma de pago',
            'moneda_idmoneda' => 'moneda',
            'comentario' => 'comentario',
            'nroCotizacion' => 'número de cotización',
            'subtotal' => 'subtotal',
            'descuento' => 'descuento',
            'igv' => 'IGV',
            'total' => 'total',
            'detalle' => 'detalle de productos',
            'cotizaciones' => 'cotizaciones',
            'cotizaciones.*.tipo_nombre' => 'tipo de cotización',
            'cotizaciones.*.subtotal' => 'subtotal',
            'cotizaciones.*.descuento' => 'descuento',
            'cotizaciones.*.igv' => 'IGV',
            'cotizaciones.*.total' => 'total',
            'cotizaciones.*.detalle' => 'detalle de productos',
            'cotizaciones.*.detalle.*.almacen_idalmacen' => 'almacén',
            'cotizaciones.*.detalle.*.precioUnitario' => 'precio unitario',
            'cotizaciones.*.detalle.*.cantidad' => 'cantidad',
            'cotizaciones.*.detalle.*.descuento' => 'descuento',
            'cotizaciones.*.detalle.*.total' => 'total',
            'detalle.*.almacen_idalmacen' => 'almacén',
            'detalle.*.precioUnitario' => 'precio unitario',
            'detalle.*.cantidad' => 'cantidad',
            'detalle.*.descuento' => 'descuento',
            'detalle.*.total' => 'total',
        ];

        return $request->validate($rules, $messages, $attributes);
    }

    public function preparePayload(array $validated): array
    {
        $payload = [
            'fechaHoraEmision' => $this->nullableString($validated['fechaHoraEmision'] ?? null),
            'cliente_idcliente' => $this->nullableString($validated['cliente_idcliente'] ?? null),
            'tipoDocumento_idtipoDocumento' => $this->nullableNumber($validated['tipoDocumento_idtipoDocumento'] ?? null),
            'tipoDocumentoIDCliente' => $this->nullableString($validated['tipoDocumentoIDCliente'] ?? null),
            'personal_dniPersonal' => $this->nullableString($validated['personal_dniPersonal'] ?? null),
            'direccion' => $this->nullableString($validated['direccion'] ?? null),
            'telefono' => $this->nullableString($validated['telefono'] ?? null),
            'correo' => $this->nullableString($validated['correo'] ?? null),
            'tipoOperacion_idtipoOperacion' => $this->nullableNumber($validated['tipoOperacion_idtipoOperacion'] ?? null),
            'vigenciaOferta_idvigenciaOferta' => $this->nullableNumber($validated['vigenciaOferta_idvigenciaOferta'] ?? null),
            'formaPago_idformaPago' => $this->nullableNumber($validated['formaPago_idformaPago'] ?? null),
            'moneda_idmoneda' => $this->nullableNumber($validated['moneda_idmoneda'] ?? null),
            'descuento' => $this->nullableNumber($validated['descuento'] ?? null),
            'subtotal' => $this->nullableNumber($validated['subtotal'] ?? null),
            'igv' => $this->nullableNumber($validated['igv'] ?? null),
            'total' => $this->nullableNumber($validated['total'] ?? null),
            'comentario' => $this->nullableString($validated['comentario'] ?? null),
        ];

        if (array_key_exists('nroCotizacion', $validated)) {
            $payload['nroCotizacion'] = $this->nullableString($validated['nroCotizacion']);
        }

        return $payload;
    }

    public function nullableString(mixed $value): ?string
    {
        $stringValue = trim((string) ($value ?? ''));

        return $stringValue === '' ? null : $stringValue;
    }

    public function nullableNumber(mixed $value): ?string
    {
        $stringValue = trim((string) ($value ?? ''));

        return $stringValue === '' ? null : $stringValue;
    }

    public function extractCorrelativoFromFormattedNro(string $formatted, int $tipoId): int
    {
        $td = DB::table('tipodocumento')->where('idtipoDocumento', $tipoId)->first();
        $serie = trim((string) ($td->serie ?? ''));

        if ($serie !== '' && str_starts_with($formatted, $serie)) {
            $suffix = substr($formatted, strlen($serie));
        } else {
            $suffix = preg_replace('/^.*?(\d+)$/', '$1', $formatted);
        }

        return (int) ($suffix === '' ? '0' : ltrim($suffix, '0'));
    }

    public function formatCotizacionEstadoName(?string $estado): string
    {
        return match ((string) ($estado ?? '')) {
            self::STATE_GENERADO => 'Generado',
            self::STATE_APROBADO_SP => 'Aprobado(SP)',
            self::STATE_APROBADO => 'Aprobado',
            self::STATE_EJECUTADO_SP => 'Ejecutado(SP)',
            self::STATE_FINALIZADO => 'Finalizado',
            self::STATE_ANULADO => 'Anulado',
            default => 'Desconocido',
        };
    }

    public function formatCotizacionEstadoHtmlLabel(?string $estado): string
    {
        $name = $this->formatCotizacionEstadoName($estado);
        $state = (string) ($estado ?? '');
        $style = match ($state) {
            self::STATE_GENERADO => 'color: #1d4ed8;',
            self::STATE_APROBADO_SP => 'color: #d97706;',
            self::STATE_APROBADO => 'color: #d97706;',
            self::STATE_EJECUTADO_SP => 'color: #16a34a;',
            self::STATE_FINALIZADO => 'color: #16a34a;',
            self::STATE_ANULADO => 'color: #dc2626;',
            default => 'color: #374151;',
        };

        return '<span style="'.$style.' font-weight: 700;">'.e($name).'</span>';
    }

    public function isCotizacionExpired(object $row): bool
    {
        $fechaHoraEmision = trim((string) ($row->fechaHoraEmision ?? ''));
        $dias = (int) ($row->vigencia_dias ?? 0);

        if ($fechaHoraEmision === '' || $dias <= 0) {
            return false;
        }

        try {
            $expiration = Carbon::parse($fechaHoraEmision)->addDays($dias)->endOfDay();

            return $expiration->isPast();
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function formatMoney(mixed $value, string $currencySymbol = 'S/'): string
    {
        if ($value === null || $value === '') {
            return '-';
        }

        return trim($currencySymbol).' '.number_format((float) $value, 2, '.', ',');
    }

    public function currencySymbol(?string $moneda): string
    {
        $moneda = trim((string) ($moneda ?? ''));
        if ($moneda === '') {
            return 'S/';
        }

        $lower = mb_strtolower($moneda, 'UTF-8');
        if (str_contains($lower, 'dolar') || str_contains($lower, 'dólar') || str_contains($lower, '$')) {
            return '$';
        }

        if (str_contains($lower, 'euro') || str_contains($lower, '€')) {
            return '€';
        }

        if (str_contains($lower, 'sol')) {
            return 'S/';
        }

        return 'S/';
    }
}
