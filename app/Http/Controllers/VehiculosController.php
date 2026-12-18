<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Export\ExportableList;
use App\Http\Controllers\Permission\HandlesResourceLock;
use App\Services\VehicleComponentService;
use App\Support\ResourceLock;
use App\Support\ServicePeriod;
use App\Support\TicketTempDataReservations;
use App\Support\VehiculoData;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class VehiculosController extends Controller
{
    use ExportableList;
    use HandlesResourceLock;

    protected const SAFE_TEXT_REGEX = '/^[^;<>`]+$/u';

    private const LOCK_RESOURCE = 'vehiculos';

    public function index(Request $request): View
    {
        $query = $this->applyIndexFilters($request, $this->baseQuery());

        $items = $query->orderBy('c.nombreComercial')
            ->paginate($this->resolvePerPage($request, 25))
            ->withQueryString();

        $items = $this->attachVehiculoRelationGroups($items);

        return view('vehiculo.vehiculos', $this->buildIndexViewData($items, $query));
    }

    private function applyIndexFilters(Request $request, $query)
    {
        $placaFilter = trim((string) $request->input('placa', ''));
        if ($placaFilter !== '') {
            $query->where('v.placa', 'like', '%' . $placaFilter . '%');
        }

        $clienteFilter = trim((string) $request->input('cliente', ''));
        if ($clienteFilter !== '') {
            $query->where(function ($builder) use ($clienteFilter) {
                $term = '%' . $clienteFilter . '%';
                $builder
                    ->where('c.nombreComercial', 'like', $term)
                    ->orWhere('c.razonSocial', 'like', $term)
                    ->orWhere('v.cliente_idcliente', 'like', $term);
            });
        }

        $tipoFilter = trim((string) $request->input('tipo', ''));
        if ($tipoFilter !== '') {
            $query->where('tv.nombre', 'like', '%' . $tipoFilter . '%');
        }

        $anioFilter = trim((string) $request->input('anio', ''));
        if ($anioFilter !== '') {
            $query->where('v.anio', 'like', '%' . $anioFilter . '%');
        }

        $marcaFilter = trim((string) $request->input('marca', ''));
        if ($marcaFilter !== '') {
            $query->where('v.marca', 'like', '%' . $marcaFilter . '%');
        }

        $tractoFilter = trim((string) $request->input('tracto', ''));
        if ($tractoFilter !== '') {
            $query->where('v.tracto', 'like', '%' . $tractoFilter . '%');
        }

        $search = trim((string) $request->input('q', ''));
        if ($search !== '') {
            $term = '%' . $search . '%';
            $query->where(function ($builder) use ($term) {
                $builder
                    ->where('v.placa', 'like', $term)
                    ->orWhere('v.cliente_idcliente', 'like', $term)
                    ->orWhere('v.marca', 'like', $term)
                    ->orWhere('v.modelo', 'like', $term)
                    ->orWhere('v.color', 'like', $term)
                    ->orWhere('v.tracto', 'like', $term)
                    ->orWhere('c.nombreComercial', 'like', $term)
                    ->orWhere('c.razonSocial', 'like', $term)
                    ->orWhere('tv.nombre', 'like', $term);
            });
        }

        return $query;
    }

    private function attachVehiculoRelationGroups($items)
    {
        $placas = collect($items->items())->pluck('placa')->filter()->unique()->values()->all();
        if (empty($placas)) {
            return $items;
        }

        $deviceGroups = $this->loadVehiculoDeviceGroups($placas);
        $serviceGroups = $this->loadVehiculoServiceGroups($placas);
        if (empty($deviceGroups) && empty($serviceGroups)) {
            return $items;
        }

        $newCollection = $items->getCollection()->map(function ($row) use ($deviceGroups, $serviceGroups) {
            return $this->attachRelationGroupsToVehiculoRow($row, $deviceGroups, $serviceGroups);
        });

        $items->setCollection($newCollection);

        return $items;
    }

    private function loadVehiculoDeviceGroups(array $placas): array
    {
        $dispositivosRows = DB::table('dispositivocliente')
            ->whereIn('vehiculo_placa', $placas)
            ->select('iddispositivoCliente', 'marcaDispositivo', 'modeloDispositivo', 'fechaInstalacion', 'fechaBaja', 'estado', 'vehiculo_placa')
            ->get();

        $deviceIds = $dispositivosRows->pluck('iddispositivoCliente')->filter()->unique()->values()->all();
        $numbersMap = [];

        if (!empty($deviceIds)) {
            $numbersMap = DB::table('detnumerosdispositivo as n')
                ->whereIn('n.dispositivoCliente_iddispositivoCliente', $deviceIds)
                ->select(['n.dispositivoCliente_iddispositivoCliente', 'n.numeroTelefonico_numeroTelefonico'])
                ->addSelect([
                    'operador' => DB::table('detallesimcard as ds')
                        ->leftJoin('simcard as s', 's.idsimCard', '=', 'ds.simCard_idsimCard')
                        ->leftJoin('operador as o', 'o.idoperador', '=', 's.operador_idoperador')
                        ->select('o.nombre')
                        ->whereColumn('ds.numeroTelefonico_numeroTelefonico', 'n.numeroTelefonico_numeroTelefonico')
                        ->where('ds.estado', '0')
                        ->orderByDesc('ds.iddetalleSimCard')
                        ->limit(1),
                ])
                ->orderByDesc('n.fechaAsignacion')
                ->orderByDesc('n.iddetNumerosDispositivo')
                ->get()
                ->groupBy('dispositivoCliente_iddispositivoCliente')
                ->map(function ($group) {
                    $first = $group->first();
                    return [
                        'numero' => $first->numeroTelefonico_numeroTelefonico ?? '-',
                        'operador' => $first->operador ?? '-',
                    ];
                })->all();
        }

        return $dispositivosRows->map(function ($d) use ($numbersMap) {
            $arr = (array) $d;
            $numberData = $numbersMap[$arr['iddispositivoCliente']] ?? [];
            $arr['numero'] = $numberData['numero'] ?? '-';
            $arr['operador'] = $numberData['operador'] ?? '-';
            return $arr;
        })->groupBy('vehiculo_placa')->map(function ($group) {
            return $group->map(function ($d) {
                return (array) $d;
            })->all();
        })->all();
    }

    private function loadVehiculoServiceGroups(array $placas): array
    {
        return DB::table('serviciocliente as sc')
            ->leftJoin('almacen as a', 'a.idalmacen', '=', 'sc.almacen_idalmacen')
            ->leftJoin('tipoelemento as te', 'te.idtipoElemento', '=', 'a.tipoElemento_idtipoElemento')
            ->leftJoin('plataforma as p', 'p.idplataforma', '=', 'te.plataforma_idplataforma')
            ->leftJoin('moneda as m', 'm.idmoneda', '=', 'sc.moneda_idmoneda')
            ->select([
                'sc.idservicioCliente',
                'sc.vehiculo_placa',
                'sc.fechaInicio',
                'sc.fecheVencimiento',
                'sc.monto',
                'sc.estado',
                'sc.docReferencia',
                DB::raw('COALESCE(a.detalle, "") as almacen_detalle'),
                DB::raw('COALESCE(p.nombrePlataforma, "") as plataforma'),
                'a.periodo as almacen_periodo',
                DB::raw('COALESCE(m.simbolo, "") as moneda_simbolo'),
            ])
            ->whereIn('sc.vehiculo_placa', $placas)
            ->orderByDesc('sc.idservicioCliente')
            ->get()
            ->map(function ($service) {
                $periodo = $this->formatPeriodo($service->almacen_periodo ?? null);
                $detalle = trim((string) ($service->almacen_detalle ?? ''));

                $service->almacen_detalle = $periodo !== ''
                    ? trim($detalle . ' - ' . $periodo)
                    : $detalle;

                $monto = $service->monto;
                $service->monto = ($monto !== null && $monto !== '')
                    ? $this->normalizeCurrencySymbol($service->moneda_simbolo ?? null) . ' ' . number_format((float) $monto, 2, '.', '')
                    : '-';

                return (array) $service;
            })
            ->groupBy('vehiculo_placa')
            ->map(fn ($group) => $group->values()->all())
            ->all();
    }

    private function formatExportStatus(mixed $status): string
    {
        $value = trim((string) ($status ?? ''));
        if ($value === '') {
            return '';
        }

        return \is_numeric($value)
            ? ((string) $value === '1' ? 'Activo' : 'Inactivo')
            : $value;
    }

    private function formatPeriodo(mixed $value): string
    {
        return ServicePeriod::label($value);
    }

    private function normalizeCurrencySymbol(?string $currency): string
    {
        $symbol = trim((string) ($currency ?? ''));
        if ($symbol === '') {
            return 'S/';
        }

        $lower = mb_strtolower($symbol, 'UTF-8');
        if ($lower === 's/' || $lower === 's' || str_contains($lower, 'sol')) {
            return 'S/';
        }

        if (str_contains($lower, 'dolar') || str_contains($lower, 'dólar') || str_contains($lower, '$')) {
            return '$';
        }

        if (str_contains($lower, 'euro') || str_contains($lower, '€')) {
            return '€';
        }

        return $symbol;
    }

    private function attachRelationGroupsToVehiculoRow($row, array $deviceGroups, array $serviceGroups)
    {
        $placa = data_get($row, 'placa');
        $devices = $deviceGroups[$placa] ?? [];
        $services = $serviceGroups[$placa] ?? [];

        $relationGroups = [
            [
                'key' => 'dispositivo_cliente',
                'label' => 'Dispositivos cliente',
                'columns' => [
                    ['key' => 'iddispositivoCliente', 'label' => 'ID Dispositivo', 'type' => 'text'],
                    ['key' => 'numero', 'label' => 'Número', 'type' => 'text'],
                    ['key' => 'operador', 'label' => 'Operador', 'type' => 'text'],
                    ['key' => 'marcaDispositivo', 'label' => 'Marca', 'type' => 'text'],
                    ['key' => 'modeloDispositivo', 'label' => 'Modelo', 'type' => 'text'],
                    ['key' => 'fechaInstalacion', 'label' => 'Fecha de instalación', 'type' => 'date'],
                    ['key' => 'fechaBaja', 'label' => 'Fecha de baja', 'type' => 'date'],
                    ['key' => 'estado', 'label' => 'Estado', 'type' => 'status'],
                ],
                'records' => $devices,
            ],
            [
                'key' => 'servicio_cliente',
                'label' => 'Servicios Cliente',
                'columns' => [
                    ['key' => 'idservicioCliente', 'label' => 'ID', 'type' => 'text'],
                    ['key' => 'vehiculo_placa', 'label' => 'Vehículo', 'type' => 'text'],
                    ['key' => 'almacen_detalle', 'label' => 'Servicio', 'type' => 'text'],
                    ['key' => 'plataforma', 'label' => 'Plataforma', 'type' => 'text'],
                    ['key' => 'fechaInicio', 'label' => 'Fecha Inicio', 'type' => 'date'],
                    ['key' => 'fechaVencimiento', 'label' => 'Fecha Fin', 'type' => 'date'],
                    ['key' => 'estado', 'label' => 'Estado', 'type' => 'status'],
                    ['key' => 'docReferencia', 'label' => 'Documento', 'type' => 'text'],
                ],
                'records' => $services,
            ],
        ];

        $rowArr = (array) $row;
        $rowArr['numero'] = '-';
        $rowArr['operador'] = '-';
        if (!empty($devices) && is_array($devices)) {
            // Priorizar dispositivo activo; si no hay, usar el primero disponible
            $activeDevice = null;
            foreach ($devices as $device) {
                $estado = strtolower((string) ($device['estado'] ?? ''));
                if ($estado === '1' || $estado === 'activo') {
                    $activeDevice = $device;
                    break;
                }
            }
            $selectedDevice = $activeDevice ?? $devices[0];
            if (isset($selectedDevice['numero'])) {
                $rowArr['numero'] = $selectedDevice['numero'] ?? '-';
                $rowArr['operador'] = $selectedDevice['operador'] ?? '-';
            }
        }
        $rowArr['relation_groups'] = $relationGroups;

        return (object) $rowArr;
    }

    private function buildIndexViewData($items, $query): array
    {
        return [
            'title' => 'Módulo Vehículos',
            'singularTitle' => 'Vehículo',
            'tableWrapperClass' => 'vehiculos-table',
            'statsWrapperClass' => 'vehiculos-stats',
            'perPageOptions' => [25, 50, 100],
            'defaultPerPage' => 25,
            'items' => $items,
            'columns' => [
                ['key' => 'placa', 'label' => 'Placa', 'type' => 'text'],
                ['key' => 'cliente_nombre', 'label' => 'Cliente', 'type' => 'text'],
                ['key' => 'numero_contacto', 'label' => 'Telf. Contacto', 'type' => 'text'],
                ['key' => 'tipo_vehiculo', 'label' => 'Tipo', 'type' => 'text'],
                ['key' => 'anio', 'label' => 'Año', 'type' => 'text'],
                ['key' => 'marca', 'label' => 'Marca', 'type' => 'text'],
                ['key' => 'modelo', 'label' => 'Modelo', 'type' => 'text'],
                ['key' => 'tracto', 'label' => 'Tracto', 'type' => 'text'],
            ],
            'stats' => [
                ['label' => 'Total de vehículos', 'value' => (clone $query)->count()],
                ['label' => 'Total de clientes', 'value' => (clone $query)->distinct('v.cliente_idcliente')->count('v.cliente_idcliente')],
                ['label' => 'Total de tipos de vehículo', 'value' => (clone $query)->distinct('v.tipoUnidad_idtable1')->count('v.tipoUnidad_idtable1')],
            ],
            'filters' => [
                [
                    'name' => 'placa',
                    'label' => 'Placa',
                    'type' => 'text',
                    'placeholder' => 'Filtrar por placa',
                ],
                [
                    'name' => 'cliente',
                    'label' => 'Cliente',
                    'type' => 'text',
                    'placeholder' => 'Filtrar por cliente',
                ],
                [
                    'name' => 'tipo',
                    'label' => 'Tipo',
                    'type' => 'text',
                    'placeholder' => 'Filtrar por tipo',
                ],
                [
                    'name' => 'anio',
                    'label' => 'Año',
                    'type' => 'text',
                    'placeholder' => 'Filtrar por año',
                ],
                [
                    'name' => 'marca',
                    'label' => 'Marca',
                    'type' => 'text',
                    'placeholder' => 'Filtrar por marca',
                ],
                [
                    'name' => 'tracto',
                    'label' => 'Tracto',
                    'type' => 'select',
                    'options' => [
                        ['value' => 'Si', 'label' => 'Sí'],
                        ['value' => 'No', 'label' => 'No'],
                    ],
                    'placeholder' => 'Todos',
                ],
            ],
            'createRoute' => route('modules.vehiculos.create'),
            'editRoute' => 'modules.vehiculos.edit',
            'showRoute' => 'modules.vehiculos.edit',
            'destroyRoute' => 'modules.vehiculos.destroy',
            'lockResource' => self::LOCK_RESOURCE,
            'relationPanelView' => 'cliente.relation-panel',
            'exportRoutes' => [
                'pdf' => route('modules.vehiculos.export', ['format' => 'pdf']),
                'xlsx' => route('modules.vehiculos.export', ['format' => 'xlsx']),
            ],
            'identifierKey' => 'placa',
        ];
    }

    public function export(Request $request, string $format)
    {
        $format = strtolower($format);
        if (!in_array($format, ['pdf', 'xlsx'], true)) {
            abort(404);
        }
        // Soportar exportación por selección (selectedIds[] enviado por POST)
        $selectedIds = $request->input('selectedIds', []);

        $columns = [
            ['key' => 'placa', 'label' => 'Placa'],
            ['key' => 'cliente_nombre', 'label' => 'Cliente'],
            ['key' => 'tipo_vehiculo', 'label' => 'Tipo'],
            ['key' => 'anio', 'label' => 'Año'],
            ['key' => 'marca', 'label' => 'Marca'],
            ['key' => 'modelo', 'label' => 'Modelo'],
            ['key' => 'color', 'label' => 'Color'],
            ['key' => 'tracto', 'label' => 'Tracto'],
        ];

        $filename = 'vehiculos_export_' . now()->format('Ymd_His') . '.' . $format;

        if (!empty($selectedIds) && is_array($selectedIds)) {
            $rows = $this->applyIndexFilters($request, $this->baseQuery())
                ->whereIn('v.placa', array_values($selectedIds))
                ->orderBy('v.placa')
                ->get();

            $placas = $rows->pluck('placa')->filter()->unique()->values()->all();
            $deviceGroups = $this->loadVehiculoDeviceGroups($placas);
            $serviceGroups = $this->loadVehiculoServiceGroups($placas);
            $groups = $rows->map(function ($vehicle) use ($deviceGroups, $serviceGroups) {
                $devices = array_map(function (array $device): array {
                    $device['estado'] = $this->formatExportStatus($device['estado'] ?? null);
                    return $device;
                }, $deviceGroups[$vehicle->placa] ?? []);
                $services = array_map(function (array $service): array {
                    $service['estado'] = $this->formatExportStatus($service['estado'] ?? null);
                    return $service;
                }, $serviceGroups[$vehicle->placa] ?? []);

                return [
                    'vehiculo' => $vehicle,
                    'dispositivos' => $devices,
                    'servicios' => $services,
                ];
            })->all();

            if ($format === 'xlsx') {
                return $this->exportSelectedVehiclesXlsxResponse($groups, $filename);
            }

            return $this->exportSelectedVehiclesPdfResponse($groups, $filename);
        }

        $rows = $this->applyIndexFilters($request, $this->baseQuery())
            ->orderBy('v.placa')
            ->get();

        if ($format === 'xlsx') {
            return $this->exportXlsxResponse($rows, $columns, $filename);
        }

        return $this->exportPdfResponse($rows, $columns, 'Listado de Vehículos', $filename);
    }

    public function create(): View
    {
        $fields = [
                [
                    'name' => 'placa',
                    'type' => 'text',
                    'label' => 'Placa',
                    'required' => true,
                    'maxlength' => 20,
                    'helpText' => 'Identificador único del vehículo.',
                    'consultButton' => true,
                    'consultButtonLabel' => 'Consultar',
                    'consultButtonUrl' => route('api.consultar.placa'),
                    'consultTargetFields' => ['anio', 'marca', 'modelo', 'color', 'tipoUnidad_idtable1'],
                ],
                [
                    'name' => 'cliente_idcliente',
                    'type' => 'select',
                    'label' => 'Cliente',
                    'required' => true,
                    'tomSelect' => true,
                    'optionsData' => $this->clienteOptions(),
                    'optionKey' => 'idcliente',
                    'optionLabel' => 'cliente_label',
                    'placeholder' => 'Selecciona cliente',
                ],
                [
                    'name' => 'tipoUnidad_idtable1',
                    'type' => 'select',
                    'label' => 'Tipo de vehículo',
                    'required' => true,
                    'tomSelect' => true,
                    'optionsData' => $this->tipoVehiculoOptions(),
                    'optionKey' => 'idtipoVehiculo',
                    'optionLabel' => 'nombre',
                    'placeholder' => 'Selecciona tipo',
                ],
                [
                    'name' => 'anio',
                    'type' => 'text',
                    'label' => 'Año',
                    'required' => false,
                    'minlength' => 4,
                    'maxlength' => 4,
                    'inputmode' => 'numeric',
                    'pattern' => '^[0-9]{4}$',
                    'helpText' => 'Ingresa 4 números.',
                    'validationMessage' => 'El año debe tener 4 números válidos.',
                ],
                [
                    'name' => 'color',
                    'type' => 'text',
                    'label' => 'Color',
                    'required' => false,
                    'maxlength' => 20,
                    'helpText' => 'Selecciona o escribe un color.',
                    'placeholder' => 'Selecciona o escribe un color',
                    'datalistOptions' => VehiculoData::getColors(),
                ],
                [
                    'name' => 'marca',
                    'type' => 'text',
                    'label' => 'Marca',
                    'required' => true,
                    'maxlength' => 50,
                    'helpText' => 'Selecciona o escribe una marca.',
                    'placeholder' => 'Selecciona o escribe una marca',
                    'datalistOptions' => VehiculoData::getBrands(),
                ],
                [
                    'name' => 'modelo',
                    'type' => 'text',
                    'label' => 'Modelo',
                    'required' => false,
                    'maxlength' => 50,
                    'helpText' => 'Selecciona o escribe un modelo.',
                    'placeholder' => 'Selecciona o escribe un modelo',
                    'datalistOptions' => VehiculoData::getModels(),
                ],
                [
                    'name' => 'tracto',
                    'type' => 'switch',
                    'label' => 'Tracto',
                    'scalar' => true,
                    'required' => false,
                    'offValue' => 'No',
                    'onValue' => 'Si',
                    'switchLabels' => ['off' => 'No', 'on' => 'Si'],
                ],
            ];

        return view('vehiculo.vehiculos-form', [
            'title' => 'Nuevo Vehículo',
            'moduleTitle' => 'Módulo Vehículos',
            'mode' => 'create',
            'formAction' => route('modules.vehiculos.store'),
            'backRoute' => route('modules.vehiculos'),
            'record' => null,
            'readOnly' => false,
            'fields' => $fields,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $reservedPlates = TicketTempDataReservations::reservedPlates();
        $validated = $request->validate([
            'placa' => [
                'required',
                'string',
                'max:20',
                'unique:vehiculo,placa',
                'regex:' . self::SAFE_TEXT_REGEX,
                function ($attribute, $value, $fail) use ($reservedPlates) {
                    $plate = Str::upper(trim((string) $value));
                    if (isset($reservedPlates[$plate])) {
                        $fail('La placa ya está reservada en una Gestión en proceso.');
                    }
                },
            ],
            'cliente_idcliente' => ['required', 'exists:cliente,idcliente'],
            'tipoUnidad_idtable1' => ['required', 'exists:tipovehiculo,idtipoVehiculo'],
            'anio' => ['nullable', 'integer', 'digits:4', 'min:1900', 'max:' . ((int) date('Y') + 1)],
            'color' => ['nullable', 'string', 'max:20', 'regex:' . self::SAFE_TEXT_REGEX],
            'marca' => ['required', 'string', 'max:50', 'regex:' . self::SAFE_TEXT_REGEX],
            'modelo' => ['nullable', 'string', 'max:50', 'regex:' . self::SAFE_TEXT_REGEX],
            'tracto' => ['nullable', 'in:Si,No'],
        ], [
            'placa.unique' => 'La placa ya existe en otro vehículo.',
            'placa.regex' => 'La placa contiene caracteres inválidos.',
        ]);

        $validated['placa'] = Str::upper(trim($validated['placa']));

        if (isset(TicketTempDataReservations::reservedPlates()[$validated['placa']])) {
            return redirect()->back()->withInput()->withErrors([
                'placa' => 'La placa ya está reservada en una Gestión en proceso.',
            ]);
        }

        DB::table('vehiculo')->insert($validated);
        $this->publishResourceEvent(self::LOCK_RESOURCE, $validated['placa'], 'created');

        return redirect()
            ->route('modules.vehiculos')
            ->with('success', 'Vehículo creado correctamente.');
    }

    public function edit(Request $request, string $placa): View|RedirectResponse
    {
        $record = $this->baseQuery()->where('v.placa', $placa)->first();
        if (!$record) {
            return redirect()->route('modules.vehiculos')->with('error', 'No se encontró el vehículo solicitado.');
        }

        $dispositivos = DB::table('dispositivocliente as dc')
            ->where('dc.vehiculo_placa', $placa)
            ->whereExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('elementoalmacen as ea')
                    ->join('almacen as a', 'a.idalmacen', '=', 'ea.dispositivo_iddispositivo')
                    ->whereColumn('ea.imei', 'dc.iddispositivoCliente')
                    ->whereIn(
                        DB::raw("LOWER(TRIM(COALESCE(a.usaRedMovil, '')))"),
                        ['s', 'si', 'sí', '1', 'y', 'yes']
                    );
            })
            ->select(
                'dc.iddispositivoCliente',
                'dc.marcaDispositivo',
                'dc.modeloDispositivo',
                'dc.fechaInstalacion',
                'dc.fechaBaja',
                'dc.estado'
            )
            ->addSelect([
                'numeroTelefonico_numeroTelefonico' => DB::table('detnumerosdispositivo as n')
                    ->selectRaw("NULLIF(TRIM(n.numeroTelefonico_numeroTelefonico), '')")
                    ->whereColumn('n.dispositivoCliente_iddispositivoCliente', 'dc.iddispositivoCliente')
                    ->orderByDesc('n.fechaAsignacion')
                    ->orderByDesc('n.iddetNumerosDispositivo')
                    ->limit(1),
            ])
            ->get();
        $componentesVehiculo = app(VehicleComponentService::class)->forVehicle($placa);
        $clienteCambioBloqueado = $this->getOwnershipChangeBlockReason($placa);
        $authData = $request->session()->get('erp_auth', []);
        $userRoles = collect($authData['roles'] ?? [])
            ->map(fn ($role) => mb_strtolower(trim((string) $role)))
            ->filter();
        $vehiclePermissions = collect($authData['permissions']['vehiculos'] ?? [])
            ->map(fn ($value) => \App\Support\ErpPermission::normalizeAction((string) $value))
            ->filter()
            ->unique();
        $isAdmin = $userRoles->contains('admin');

        return view('vehiculo.vehiculos-form', [
            'title' => 'Editar Vehículo',
            'moduleTitle' => 'Módulo Vehículos',
            'mode' => 'edit',
            'formAction' => route('modules.vehiculos.update', $record->placa),
            'backRoute' => $request->query('return_route') === 'modules.clientes'
                ? route('modules.clientes')
                : route('modules.vehiculos'),
            'return_route' => $request->query('return_route'),
            'record' => $record,
            'readOnly' => true,
            'fields' => [
                [
                    'name' => 'placa',
                    'type' => 'text',
                    'label' => 'Placa',
                    'required' => true,
                    'maxlength' => 20,
                    'helpText' => 'Identificador único del vehículo.',
                    'consultButton' => true,
                    'consultButtonLabel' => 'Consultar',
                    'consultButtonUrl' => route('api.consultar.placa'),
                    'consultTargetFields' => ['anio', 'marca', 'modelo', 'color', 'tipoUnidad_idtable1'],
                ],
                [
                    'name' => 'cliente_idcliente',
                    'type' => 'select',
                    'label' => 'Cliente',
                    'required' => true,
                    'tomSelect' => true,
                    'optionsData' => $this->clienteOptions(),
                    'optionKey' => 'idcliente',
                    'optionLabel' => 'cliente_label',
                    'placeholder' => 'Selecciona cliente',
                    'ownershipChangeBlocked' => $clienteCambioBloqueado !== null,
                    'ownershipChangeBlockedMessage' => $clienteCambioBloqueado,
                ],
                [
                    'name' => 'tipoUnidad_idtable1',
                    'type' => 'select',
                    'label' => 'Tipo de vehículo',
                    'required' => true,
                    'tomSelect' => true,
                    'optionsData' => $this->tipoVehiculoOptions(),
                    'optionKey' => 'idtipoVehiculo',
                    'optionLabel' => 'nombre',
                    'placeholder' => 'Selecciona tipo',
                ],
                [
                    'name' => 'anio',
                    'type' => 'text',
                    'label' => 'Año',
                    'required' => false,
                    'minlength' => 4,
                    'maxlength' => 4,
                    'inputmode' => 'numeric',
                    'pattern' => '^[0-9]{4}$',
                    'helpText' => 'Ingresa 4 números.',
                    'validationMessage' => 'El año debe tener 4 números válidos.',
                ],
                [
                    'name' => 'color',
                    'type' => 'text',
                    'label' => 'Color',
                    'required' => false,
                    'maxlength' => 20,
                    'helpText' => 'Selecciona o escribe un color.',
                    'placeholder' => 'Selecciona o escribe un color',
                    'datalistOptions' => VehiculoData::getColors(),
                ],
                [
                    'name' => 'marca',
                    'type' => 'text',
                    'label' => 'Marca',
                    'required' => true,
                    'maxlength' => 50,
                    'helpText' => 'Selecciona o escribe una marca.',
                    'placeholder' => 'Selecciona o escribe una marca',
                    'datalistOptions' => VehiculoData::getBrands(),
                ],
                [
                    'name' => 'modelo',
                    'type' => 'text',
                    'label' => 'Modelo',
                    'required' => false,
                    'maxlength' => 50,
                    'helpText' => 'Selecciona o escribe un modelo.',
                    'placeholder' => 'Selecciona o escribe un modelo',
                    'datalistOptions' => VehiculoData::getModels(),
                ],
                [
                    'name' => 'tracto',
                    'type' => 'switch',
                    'label' => 'Tracto',
                    'scalar' => true,
                    'required' => false,
                    'offValue' => 'No',
                    'onValue' => 'Si',
                    'switchLabels' => ['off' => 'No', 'on' => 'Si'],
                ],
            ],
            'dispositivos' => $dispositivos,
            'extraSections' => [
                [
                    'view' => 'vehiculo.componentes',
                    'data' => [
                        'componentesVehiculo' => $componentesVehiculo,
                        'componentesTitle' => 'Accesorios y sensores del vehículo',
                        'vehicleComponentsView' => true,
                        'vehiclePlate' => $record->placa,
                        'availableComponentsUrl' => route('modules.vehiculos.componentes.index', $record->placa),
                        'storeComponentUrl' => route('modules.vehiculos.componentes.store', $record->placa),
                        'deactivateComponentUrl' => route('modules.vehiculos.componentes.update', $record->placa),
                        'canAddVehicleComponent' => $isAdmin || $vehiclePermissions->contains('crear'),
                        'canDeactivateVehicleComponent' => $isAdmin || $vehiclePermissions->contains('editar'),
                    ],
                ],
            ],
        ] + $this->prepareLockViewData(self::LOCK_RESOURCE, $record->placa));
    }

    public function availableComponents(string $placa): JsonResponse
    {
        abort_unless(DB::table('vehiculo')->where('placa', $placa)->exists(), 404);

        $components = app(VehicleComponentService::class)->availableForAssignment()
            ->map(fn ($component) => [
                'imei' => $component->imei,
                'label' => $component->categoria . ' - ' . ($component->producto ?: 'Sin nombre') . ' - ' . $component->imei,
            ])
            ->values();

        return response()->json($components);
    }

    public function storeComponent(Request $request, string $placa): JsonResponse
    {
        abort_unless(DB::table('vehiculo')->where('placa', $placa)->exists(), 404);
        if ($response = $this->componentLockConflict($request, $placa)) {
            return $response;
        }

        $validated = $request->validate([
            'imei' => ['required', 'string', 'max:30'],
            'fechaInstalacion' => ['required', 'date_format:Y-m-d'],
        ]);
        $imei = trim($validated['imei']);

        $deviceAction = DB::transaction(function () use ($placa, $imei, $validated) {
            $componentQuery = DB::table('elementoalmacen as ea')
                ->join('almacen as a', 'a.idalmacen', '=', 'ea.dispositivo_iddispositivo')
                ->join('tipoelemento as te', 'te.idtipoElemento', '=', 'a.tipoElemento_idtipoElemento')
                ->leftJoin('modelo as mo', 'mo.idmodelo', '=', 'a.modelo_idmodelo')
                ->leftJoin('marca as ma', 'ma.idmarca', '=', 'mo.marca_idmarca')
                ->where('ea.imei', $imei)
                ->whereIn('ea.estado', [1, 2]);
            app(VehicleComponentService::class)->applyVehicleComponentFilter($componentQuery);
            $component = $componentQuery
                ->select([
                    'ea.estado as estado_almacen',
                    'ma.nombreMarca as marcaDispositivo',
                    'mo.nombreModelo as modeloDispositivo',
                ])
                ->lockForUpdate()
                ->first();

            if (!$component) {
                throw ValidationException::withMessages([
                    'imei' => 'El IMEI ya no está disponible en almacén o no corresponde a un accesorio, sensor o dispositivo sin red móvil.',
                ]);
            }

            $current = DB::table('dispositivocliente')
                ->where('iddispositivoCliente', $imei)
                ->lockForUpdate()
                ->first();

            if ($current && (string) $current->estado !== '0') {
                throw ValidationException::withMessages([
                    'imei' => 'El IMEI ya está asignado a un dispositivo cliente activo.',
                ]);
            }

            $fechaInstalacion = Carbon::createFromFormat('Y-m-d', $validated['fechaInstalacion'])
                ->setTime((int) now()->format('H'), (int) now()->format('i'), (int) now()->format('s'))
                ->format('Y-m-d H:i:s');
            $deviceData = [
                'vehiculo_placa' => $placa,
                'marcaDispositivo' => $component->marcaDispositivo,
                'modeloDispositivo' => $component->modeloDispositivo,
                'fechaInstalacion' => $fechaInstalacion,
                'fechaBaja' => null,
                'estado' => '1',
            ];

            if ($current) {
                DB::table('dispositivocliente')
                    ->where('iddispositivoCliente', $imei)
                    ->update($deviceData);
            } else {
                DB::table('dispositivocliente')->insert([
                    'iddispositivoCliente' => $imei,
                    ...$deviceData,
                ]);
            }

            $assignedState = (int) $component->estado_almacen === 1 ? 6 : 3;
            DB::table('elementoalmacen')->where('imei', $imei)->update(['estado' => $assignedState]);

            return $current ? 'updated' : 'created';
        });

        $this->publishResourceEvent('dispositivo_cliente', $imei, $deviceAction);
        $this->publishResourceEvent('almacen.elemento_almacen', $imei, 'updated');
        $this->publishResourceEvent(self::LOCK_RESOURCE, $placa, 'updated', ['component_imei' => $imei]);

        return response()->json(['message' => 'Dispositivo agregado correctamente.']);
    }

    public function deactivateComponent(Request $request, string $placa): JsonResponse
    {
        abort_unless(DB::table('vehiculo')->where('placa', $placa)->exists(), 404);
        if ($response = $this->componentLockConflict($request, $placa)) {
            return $response;
        }

        $validated = $request->validate([
            'imei' => ['required', 'string', 'max:30'],
        ]);
        $imei = trim($validated['imei']);

        DB::transaction(function () use ($placa, $imei) {
            $componentQuery = DB::table('dispositivocliente as dc')
                ->join('elementoalmacen as ea', 'ea.imei', '=', 'dc.iddispositivoCliente')
                ->join('almacen as a', 'a.idalmacen', '=', 'ea.dispositivo_iddispositivo')
                ->join('tipoelemento as te', 'te.idtipoElemento', '=', 'a.tipoElemento_idtipoElemento')
                ->where('dc.iddispositivoCliente', $imei)
                ->where('dc.vehiculo_placa', $placa)
                ->where('dc.estado', '1');
            app(VehicleComponentService::class)->applyVehicleComponentFilter($componentQuery);
            $component = $componentQuery
                ->select('dc.iddispositivoCliente')
                ->lockForUpdate()
                ->first();

            if (!$component) {
                throw ValidationException::withMessages([
                    'imei' => 'El dispositivo ya no está activo en este vehículo.',
                ]);
            }

            DB::table('dispositivocliente')
                ->where('iddispositivoCliente', $imei)
                ->where('vehiculo_placa', $placa)
                ->where('estado', '1')
                ->update([
                    'estado' => '0',
                    'fechaBaja' => now()->format('Y-m-d H:i:s'),
                ]);

        });

        $this->publishResourceEvent('dispositivo_cliente', $imei, 'updated');
        $this->publishResourceEvent(self::LOCK_RESOURCE, $placa, 'updated', ['component_imei' => $imei]);

        return response()->json(['message' => 'Dispositivo desactivado correctamente.']);
    }

    public function update(Request $request, string $placa): RedirectResponse
    {
        $recordExists = DB::table('vehiculo')->where('placa', $placa)->exists();
        if (!$recordExists) {
            return redirect()->route('modules.vehiculos')->with('error', 'No se encontró el vehículo solicitado.');
        }

        if ($redirect = $this->assertLockAvailable($request, self::LOCK_RESOURCE, $placa, 'vehículo', 'modules.vehiculos')) {
            return $redirect;
        }

        $request->merge([
            'placa' => Str::upper(trim((string) $request->input('placa', ''))),
        ]);

        $validated = $request->validate([
            'placa' => [
                'required',
                'string',
                'max:20',
                'regex:' . self::SAFE_TEXT_REGEX,
                Rule::unique('vehiculo', 'placa')->ignore($placa, 'placa'),
            ],
            'cliente_idcliente' => ['required', 'exists:cliente,idcliente'],
            'tipoUnidad_idtable1' => ['required', 'exists:tipovehiculo,idtipoVehiculo'],
            'anio' => ['nullable', 'integer', 'digits:4', 'min:1900', 'max:' . ((int) date('Y') + 1)],
            'color' => ['nullable', 'string', 'max:20', 'regex:' . self::SAFE_TEXT_REGEX],
            'marca' => ['required', 'string', 'max:50', 'regex:' . self::SAFE_TEXT_REGEX],
            'modelo' => ['nullable', 'string', 'max:50', 'regex:' . self::SAFE_TEXT_REGEX],
            'tracto' => ['nullable', 'in:Si,No'],
        ], [
            'placa.unique' => 'La placa ya existe en otro vehículo.',
            'placa.regex' => 'La placa contiene caracteres inválidos.',
        ]);

        $currentCliente = DB::table('vehiculo')->where('placa', $placa)->value('cliente_idcliente');
        if ((string) $validated['cliente_idcliente'] !== (string) $currentCliente) {
            $blockReason = $this->getOwnershipChangeBlockReason($placa);
            if ($blockReason !== null) {
                throw ValidationException::withMessages([
                    'cliente_idcliente' => $blockReason,
                ]);
            }
        }

        DB::transaction(function () use ($placa, $validated) {
            $currentCliente = DB::table('vehiculo')->where('placa', $placa)->value('cliente_idcliente');
            if ((string) $validated['cliente_idcliente'] !== (string) $currentCliente) {
                $blockReason = $this->getOwnershipChangeBlockReason($placa);
                if ($blockReason !== null) {
                    throw ValidationException::withMessages([
                        'cliente_idcliente' => $blockReason,
                    ]);
                }
            }

            $newPlaca = $validated['placa'];
            $vehicleData = $validated;
            unset($vehicleData['placa']);

            DB::table('vehiculo')->where('placa', $placa)->update([
                'placa' => $newPlaca,
                ...$vehicleData,
            ]);

            if ($newPlaca !== $placa) {
                DB::table('dispositivocliente')
                    ->where('vehiculo_placa', $placa)
                    ->update(['vehiculo_placa' => $newPlaca]);

                DB::table('serviciocliente')
                    ->where('vehiculo_placa', $placa)
                    ->update(['vehiculo_placa' => $newPlaca]);

                DB::table('detalle_serviciodispositivo')
                    ->where('vehiculo_placa', $placa)
                    ->update(['vehiculo_placa' => $newPlaca]);
            }
        });

        $this->publishResourceEvent(self::LOCK_RESOURCE, $placa, 'updated');
        $this->releaseLockIfOwned($request, self::LOCK_RESOURCE, $placa);

        return redirect()->route('modules.vehiculos')->with('success', 'Vehículo actualizado correctamente.');
    }

    public function destroy(Request $request, string $placa): RedirectResponse
    {
        if ($redirect = $this->assertLockAvailable($request, self::LOCK_RESOURCE, $placa, 'vehículo', 'modules.vehiculos')) {
            return $redirect;
        }

        try {
            DB::table('vehiculo')->where('placa', $placa)->delete();
            $this->publishResourceEvent(self::LOCK_RESOURCE, $placa, 'deleted');
            $this->releaseLockIfOwned($request, self::LOCK_RESOURCE, $placa);

            return redirect()->route('modules.vehiculos')->with('success', 'Vehículo eliminado correctamente.');
        } catch (QueryException) {
            return redirect()->route('modules.vehiculos')->with('error', 'No se puede eliminar el vehículo porque tiene dispositivos asociados.');
        }
    }

    public function consultarPlaca(Request $request): JsonResponse
    {
        $placa = trim((string) $request->query('placa', ''));

        if ($placa === '') {
            return response()->json([
                'status' => 'error',
                'message' => 'La placa es obligatoria para consultar.',
            ], 422);
        }

        $token = (string) env('SEGURTRACK_TOKEN', '');
        if ($token === '') {
            return response()->json([
                'status' => 'error',
                'message' => 'El token de consulta de vehículos no está configurado en el servidor.',
            ], 500);
        }

        try {
            $response = Http::timeout(15)->get('https://tools.segurtrack.com/STKsearch/apiSUNARP_JTI.php', [
                'placa' => $placa,
                'token' => $token,
            ]);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json([
                'status' => 'error',
                'message' => 'No se pudo conectar con el servicio de consulta de vehículos.',
            ], 502);
        }

        if (!$response->successful()) {
            return response()->json([
                'status' => 'error',
                'message' => 'No se pudo obtener información de la placa.',
            ], 502);
        }

        $payload = $response->json();
        $apiData = is_array($payload['data'] ?? null)
            ? $payload['data']
            : (is_array($payload) ? $payload : []);
        $tipo = trim((string) ($apiData['tipo'] ?? ''));
        $tipoId = $this->resolveTipoVehiculoId($tipo);

        if (!is_array($apiData) || ($tipo === '' && empty($apiData['marca']) && empty($apiData['modelo']) && empty($apiData['anioFabricacion']) && empty($apiData['color']))) {
            return response()->json([
                'status' => 'error',
                'message' => 'No se encontraron datos para la placa indicada.',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'marca' => $apiData['marca'] ?? '',
                'modelo' => $apiData['modelo'] ?? '',
                'color' => $apiData['color'] ?? '',
                'anio' => $apiData['anioFabricacion'] ?? '',
                'tipoUnidad_idtable1' => $tipoId,
            ],
            'message' => $tipoId === null && $tipo !== ''
                ? 'Se obtuvieron los datos, pero el tipo no coincide con un tipo de vehículo registrado.'
                : null,
        ]);
    }

    private function resolveTipoVehiculoId(string $tipo): ?string
    {
        if ($tipo === '') {
            return null;
        }

        $normalizedTipo = Str::lower(Str::ascii(trim($tipo)));
        $tipo = DB::table('tipovehiculo')
            ->select('idtipoVehiculo', 'nombre')
            ->get()
            ->first(function ($item) use ($normalizedTipo) {
                return Str::lower(Str::ascii(trim((string) $item->nombre))) === $normalizedTipo;
            });

        return $tipo ? (string) $tipo->idtipoVehiculo : null;
    }

    public function lockStatus(string $placa): JsonResponse
    {
        $status = ResourceLock::status(self::LOCK_RESOURCE, $placa);

        return response()->json([
            'locked' => $status !== null,
            'lock' => $status,
        ]);
    }

    public function acquireLock(Request $request, string $placa): JsonResponse
    {
        $usuario = $request->session()->get('erp_auth.usuario', 'anonimo');
        $result = ResourceLock::acquire(self::LOCK_RESOURCE, $placa, $usuario);

        if ($result['success']) {
            $this->publishLockEvent(self::LOCK_RESOURCE, $placa, $usuario, 'locked', $result['lock']['expires_at']);

            return response()->json([
                'success' => true,
                'lock' => $result['lock'],
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'El vehículo ya se encuentra bloqueado por otro usuario.',
            'lock' => $result['lock'],
        ], 409);
    }

    public function releaseLock(Request $request, string $placa): JsonResponse
    {
        $usuario = $request->session()->get('erp_auth.usuario', 'anonimo');
        $result = ResourceLock::release(self::LOCK_RESOURCE, $placa, $usuario);

        if ($result['success']) {
            $this->publishLockEvent(self::LOCK_RESOURCE, $placa, $usuario, 'released', null);

            return response()->json([
                'success' => true,
                'lock' => $result['lock'],
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => 'No se pudo liberar el bloqueo o el bloqueo no pertenece al usuario actual.',
            'lock' => $result['lock'],
        ], 403);
    }

    private function baseQuery()
    {
        return DB::table('vehiculo as v')
            ->leftJoin('cliente as c', 'c.idcliente', '=', 'v.cliente_idcliente')
            ->leftJoin('tipovehiculo as tv', 'tv.idtipoVehiculo', '=', 'v.tipoUnidad_idtable1')
            ->select([
                'v.placa',
                'v.cliente_idcliente',
                'v.tipoUnidad_idtable1',
                'v.anio',
                'v.color',
                'v.marca',
                'v.modelo',
                'v.tracto',
                DB::raw('COALESCE(c.nombreComercial, c.razonSocial, c.idcliente) as cliente_nombre'),
                DB::raw("COALESCE((
                    SELECT c_contacto.numero
                    FROM contacto as c_contacto
                    LEFT JOIN tipocontacto as tc_contacto
                        ON tc_contacto.idtipoContacto = c_contacto.tipoContacto_idtipoContacto
                    WHERE c_contacto.cliente_idcliente = v.cliente_idcliente
                        AND TRIM(COALESCE(c_contacto.numero, '')) <> ''
                        AND (
                            LOWER(TRIM(COALESCE(tc_contacto.detalle, ''))) = 'emergencia'
                            OR c_contacto.`default` = 1
                        )
                    ORDER BY
                        CASE
                            WHEN LOWER(TRIM(COALESCE(tc_contacto.detalle, ''))) = 'emergencia' THEN 0
                            ELSE 1
                        END,
                        c_contacto.`default` DESC,
                        c_contacto.idcontacto DESC
                    LIMIT 1
                ), '') as numero_contacto"),
                DB::raw('COALESCE(tv.nombre, "") as tipo_vehiculo'),
            ]);
    }

    private function clienteOptions()
    {
        return DB::table('cliente')
            ->select([
                'idcliente',
                DB::raw('COALESCE(nombreComercial, razonSocial, idcliente) as cliente_label'),
            ])
            ->orderBy('cliente_label')
            ->get();
    }

    private function getOwnershipChangeBlockReason(string $placa): ?string
    {
        $hasActiveDevice = DB::table('dispositivocliente')
            ->where('vehiculo_placa', $placa)
            ->where('estado', '1')
            ->exists();

        if ($hasActiveDevice) {
            return 'No se puede cambiar el cliente porque el vehículo tiene dispositivos activos.';
        }

        $hasActiveService = DB::table('serviciocliente')
            ->where('vehiculo_placa', $placa)
            ->whereIn('estado', ['activo', '1', 'true'])
            ->exists();

        if ($hasActiveService) {
            return 'No se puede cambiar el cliente porque el vehículo tiene servicios activos.';
        }

        return null;
    }

    private function tipoVehiculoOptions()
    {
        return DB::table('tipovehiculo')
            ->orderBy('nombre')
            ->get();
    }

    private function componentLockConflict(Request $request, string $placa): ?JsonResponse
    {
        $lockInfo = ResourceLock::status(self::LOCK_RESOURCE, $placa);
        $currentUser = $request->session()->get('erp_auth.usuario', 'anonimo');

        if ($lockInfo && $lockInfo['usuario'] !== $currentUser) {
            return response()->json([
                'message' => "El vehículo está siendo editado por {$lockInfo['usuario']} y no puede modificarse hasta que se libere.",
            ], 409);
        }

        return null;
    }
}
