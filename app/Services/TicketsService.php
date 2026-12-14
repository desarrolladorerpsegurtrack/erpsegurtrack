<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class TicketsService
{
    // =========================================================================
    // AUTH CONTEXT
    // =========================================================================

    /**
     * Extrae del array de sesión 'erp_auth' los valores de usuario,
     * vistas permitidas e indicadores de rol/permiso.
     *
     * @param  array<string,mixed> $authData  Valor de session('erp_auth', [])
     * @return array{currentUser:string,allowedVistaIds:int[],isAdmin:bool,canSeeFlow:bool,canAttendTickets:bool,canRegressTickets:bool}
     */
    public function resolveAuthContext(array $authData): array
    {
        $userRoles = collect($authData['roles'] ?? [])
            ->map(fn($role) => mb_strtolower(trim((string) $role)))
            ->filter()
            ->values();

        $isAdmin = $userRoles->contains('admin');

        $currentPermissions = collect($authData['permissions']['tickets'] ?? [])
            ->map(fn($value) => \App\Support\ErpPermission::normalizeAction((string) $value))
            ->filter()
            ->unique()
            ->values();

        $allowedVistaIds = collect($authData['allowed_vistas'] ?? [])
            ->map(fn($id) => is_numeric($id) ? (int) $id : null)
            ->filter(fn($id) => $id !== null && $id > 0)
            ->unique()
            ->values()
            ->all();

        return [
            'currentUser'      => (string) ($authData['usuario'] ?? 'anonimo'),
            'allowedVistaIds'  => $allowedVistaIds,
            'isAdmin'          => $isAdmin,
            'canSeeFlow'       => $isAdmin || $currentPermissions->contains('ver_flujo'),
            'canAttendTickets' => $isAdmin || $currentPermissions->contains('ver'),
            'canRegressTickets' => $isAdmin || $currentPermissions->contains('regresar'),
        ];
    }

    public function resolveUserDisplayNameFromUsername(?string $username): string
    {
        $username = trim((string) ($username ?? ''));
        if ($username === '') {
            return '';
        }

        $userRow = DB::table('usuario')
            ->where('usuario', $username)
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

        return substr($username, 0, 50);
    }

    public function resolveClienteData(object $cotizacion): array
    {
        $nombreCliente = trim((string) ($cotizacion->razonSocial ?? ''));
        if ($nombreCliente === '') {
            $nombreCliente = trim((string) ($cotizacion->nombreComercial ?? ''));
        }
        if ($nombreCliente === '') {
            $nombreCliente = trim((string) ($cotizacion->cliente_idcliente ?? ''));
        }
        if ($nombreCliente === '') {
            $nombreCliente = 'Cliente sin nombre';
        }

        $docCliente = trim((string) ($cotizacion->cliente_idcliente ?? ''));
        if ($docCliente === '') {
            $docCliente = trim((string) ($cotizacion->idcliente ?? ''));
        }

        return [
            'nombre_cliente' => $nombreCliente,
            'doc_cliente' => $docCliente,
        ];
    }

    private function mergeTempSessionData(array $dbTempData, array $sessionTempData): array
    {
        $merged = $dbTempData;

        foreach ($sessionTempData as $key => $value) {
            if (is_array($value) && isset($merged[$key]) && is_array($merged[$key])) {
                $merged[$key] = $this->mergeTempSessionArrays($merged[$key], $value);
                continue;
            }

            if (is_array($value) && empty($value) && isset($merged[$key])) {
                continue;
            }

            if ($value === '' && isset($merged[$key])) {
                continue;
            }

            $merged[$key] = $value;
        }

        return $merged;
    }

    private function mergeTempSessionArrays(array $dbArray, array $sessionArray): array
    {
        $merged = $dbArray;

        foreach ($sessionArray as $index => $value) {
            if (is_array($value) && isset($merged[$index]) && is_array($merged[$index])) {
                $merged[$index] = $this->mergeTempSessionArrays($merged[$index], $value);
                continue;
            }

            if ($value === '' && isset($merged[$index])) {
                continue;
            }

            if (is_array($value) && empty($value) && isset($merged[$index])) {
                continue;
            }

            $merged[$index] = $value;
        }

        return $merged;
    }

    // =========================================================================
    // SHOW — EXTRA DATA (cotizaciones, equipamiento, IMEIs, vehículos, servicios)
    // =========================================================================

    public function canAdvanceView(int $vistaId, array $viewData, array $submitted = []): bool
    {
        return match ($vistaId) {
            1, 2 => $this->hasActiveEquipmentUnits($viewData),
            3, 4 => $this->completeEquipmentUnitKeys($viewData, $submitted) !== [],
            5 => (!filter_var(
                data_get($viewData, 'tempData.cliente_nuevo', false),
                FILTER_VALIDATE_BOOLEAN
            ) || collect($viewData['credentialServices'] ?? [])->isNotEmpty())
                && $this->completeEquipmentUnitKeys($viewData, $submitted) !== [],
            7 => $this->hasCompleteEquipmentAssignments($viewData, ['imeis', 'placas', 'numeros'], $submitted)
                && $this->hasCompleteComponentAssignments($viewData, $submitted),
            6 => collect($viewData['programmedAssignments'] ?? [])->isNotEmpty(),
            default => false,
        };
    }

    /**
     * @return array<int, string> Equipment detail ID and unit index, e.g. "123:0".
     */
    public function completeEquipmentUnitKeys(array $viewData, array $submitted = []): array
    {
        $equipment = collect($viewData['equipamiento'] ?? []);
        $completeKeys = [];
        $activeUnitKeys = isset($viewData['activeEquipmentUnitKeys'])
            ? array_fill_keys(array_map('strval', $viewData['activeEquipmentUnitKeys']), true)
            : null;

        foreach ($equipment as $item) {
            $detailId = (string) $item->iddetalleCotizacion;
            for ($unitIndex = 0; $unitIndex < (int) $item->cantidad; $unitIndex++) {
                $unitKey = $detailId . ':' . $unitIndex;
                if ($activeUnitKeys !== null && !isset($activeUnitKeys[$unitKey])) {
                    continue;
                }
                $isComplete = true;
                foreach (['imeis', 'placas', 'numeros'] as $field) {
                    $posted = $submitted[$field][$detailId][$unitIndex] ?? null;
                    $storedAssignments = $viewData['tempData'][$field] ?? [];
                    $storedValues = is_array($storedAssignments)
                        ? ($storedAssignments[$detailId] ?? [])
                        : [];
                    $storedValue = is_array($storedValues)
                        ? ($storedValues[$unitIndex] ?? '')
                        : '';
                    $stored = match ($field) {
                        'imeis' => $item->imeis_seleccionados[$unitIndex] ?? '',
                        'placas' => $item->placas_seleccionadas[$unitIndex] ?? '',
                        'numeros' => $item->numeros_seleccionados[$unitIndex] ?? '',
                    };
                    if ($stored === '' && $storedValue !== '') {
                        $stored = $storedValue;
                    }
                    $value = $posted ?? $stored;
                    if (is_array($value)) {
                        $value = collect($value)->first(fn ($entry) => trim((string) $entry) !== '');
                    }
                    if (!is_scalar($value) || trim((string) $value) === '') {
                        $isComplete = false;
                        break;
                    }
                }

                if (!$isComplete) {
                    continue;
                }

                foreach (array_merge(
                    $viewData['componentAssignments']['products'] ?? [],
                    $viewData['componentAssignments']['sensors'] ?? [],
                    $viewData['componentAssignments']['accessories'] ?? []
                ) as $component) {
                    if ((string) ($component['equipmentDetailId'] ?? '') !== $detailId
                        || (int) ($component['equipmentIndex'] ?? -1) !== $unitIndex) {
                        continue;
                    }

                    $componentImei = $submitted['component_imeis'][$component['detailId']][$component['unitIndex']]
                        ?? $component['selectedImei']
                        ?? '';
                    if (trim((string) $componentImei) === '') {
                        $isComplete = false;
                        break;
                    }
                }

                if ($isComplete) {
                    $completeKeys[] = $detailId . ':' . $unitIndex;
                }
            }
        }

        return $completeKeys;
    }

    /**
     * @param array<int, string> $unitKeys
     * @return array<string, mixed>
     */
    public function tempDataForEquipmentUnits(array $tempData, array $unitKeys): array
    {
        $selectedByDetail = [];
        foreach ($unitKeys as $unitKey) {
            [$detailId, $unitIndex] = array_pad(explode(':', (string) $unitKey, 2), 2, '');
            if ($detailId !== '' && ctype_digit($unitIndex)) {
                $selectedByDetail[$detailId][(int) $unitIndex] = true;
            }
        }

        foreach (['imeis', 'placas', 'numeros', 'operadores', 'planes'] as $field) {
            $filtered = [];
            foreach ($selectedByDetail as $detailId => $indexes) {
                foreach (array_keys($indexes) as $unitIndex) {
                    if (array_key_exists($unitIndex, $tempData[$field][$detailId] ?? [])) {
                        $filtered[$detailId][$unitIndex] = $tempData[$field][$detailId][$unitIndex];
                    }
                }
            }
            $tempData[$field] = $filtered;
        }

        $allowedComponentKeys = [];
        foreach ($selectedByDetail as $detailId => $indexes) {
            foreach (array_keys($indexes) as $unitIndex) {
                foreach ((array) ($tempData['planes'][$detailId][$unitIndex] ?? []) as $assignment) {
                    [$serviceId, $serviceUnit] = array_pad(explode('_', (string) $assignment, 2), 2, '');
                    if ($serviceId !== '' && $serviceUnit !== '') {
                        $allowedComponentKeys[$serviceId][(int) $serviceUnit] = true;
                    }
                }
            }
        }

        $filteredComponents = [];
        foreach ($allowedComponentKeys as $detailId => $indexes) {
            foreach (array_keys($indexes) as $unitIndex) {
                if (array_key_exists($unitIndex, $tempData['component_imeis'][$detailId] ?? [])) {
                    $filteredComponents[$detailId][$unitIndex] = $tempData['component_imeis'][$detailId][$unitIndex];
                }
            }
        }
        $tempData['component_imeis'] = $filteredComponents;

        return $tempData;
    }

    /**
     * @param array<int, string> $requiredFields
     */
    private function hasCompleteEquipmentAssignments(array $viewData, array $requiredFields, array $submitted): bool
    {
        $equipment = collect($viewData['equipamiento'] ?? []);
        if ($equipment->isEmpty()) {
            return false;
        }
        $activeUnitKeys = isset($viewData['activeEquipmentUnitKeys'])
            ? array_fill_keys(array_map('strval', $viewData['activeEquipmentUnitKeys']), true)
            : null;
        $hasActiveUnit = false;

        foreach ($equipment as $item) {
            $detailId = (string) $item->iddetalleCotizacion;
            $quantity = (int) $item->cantidad;
            if ($quantity < 1) {
                return false;
            }

            for ($unitIndex = 0; $unitIndex < $quantity; $unitIndex++) {
                $unitKey = $detailId . ':' . $unitIndex;
                if ($activeUnitKeys !== null && !isset($activeUnitKeys[$unitKey])) {
                    continue;
                }
                $hasActiveUnit = true;
                foreach ($requiredFields as $field) {
                    $submittedField = $submitted[$field] ?? null;
                    $submittedValues = is_array($submittedField)
                        ? ($submittedField[$detailId] ?? null)
                        : null;
                    $storedValues = match ($field) {
                        'imeis' => $item->imeis_seleccionados ?? [],
                        'placas' => $item->placas_seleccionadas ?? [],
                        'numeros' => $item->numeros_seleccionados ?? [],
                        'operadores' => $item->operadores_seleccionados ?? [],
                        default => [],
                    };
                    $values = is_array($submittedValues)
                        ? $submittedValues
                        : (is_array($storedValues) ? $storedValues : []);
                    $value = $values[$unitIndex] ?? '';
                    if (!is_scalar($value) || trim((string) $value) === '') {
                        return false;
                    }
                }
            }
        }

        return $hasActiveUnit;
    }

    private function hasActiveEquipmentUnits(array $viewData): bool
    {
        if (array_key_exists('activeEquipmentUnitKeys', $viewData)) {
            return $viewData['activeEquipmentUnitKeys'] !== [];
        }

        return collect($viewData['equipamiento'] ?? [])->isNotEmpty();
    }

    public function hasMultiOperatorAssignment(array $viewData, array $submittedOperators = []): bool
    {
        $catalog = collect($viewData['operadores'] ?? [])
            ->keyBy(fn ($operator) => (string) ($operator->idoperador ?? ''));

        foreach ($viewData['equipamiento'] ?? [] as $item) {
            $detailId = (string) ($item->iddetalleCotizacion ?? '');
            $storedOperators = $item->operadores_seleccionados ?? [];
            $storedOperators = is_array($storedOperators) ? $storedOperators : [];
            $postedOperators = $submittedOperators[$detailId] ?? null;
            $selectedOperators = is_array($postedOperators) ? $postedOperators : $storedOperators;
            for ($unitIndex = 0; $unitIndex < (int) ($item->cantidad ?? 0); $unitIndex++) {
                if (isset($viewData['activeEquipmentUnitKeys'])
                    && !in_array($detailId . ':' . $unitIndex, $viewData['activeEquipmentUnitKeys'], true)) {
                    continue;
                }
                $operator = $catalog->get((string) ($selectedOperators[$unitIndex] ?? ''));
                if (mb_strtoupper(trim((string) ($operator->nombre ?? '')), 'UTF-8') === 'MULTIOPERADOR') {
                    return true;
                }
            }
        }

        return false;
    }

    private function hasCompleteComponentAssignments(array $viewData, array $submitted): bool
    {
        $activeUnitKeys = isset($viewData['activeEquipmentUnitKeys'])
            ? array_fill_keys(array_map('strval', $viewData['activeEquipmentUnitKeys']), true)
            : null;
        foreach (array_merge(
            $viewData['componentAssignments']['products'] ?? [],
            $viewData['componentAssignments']['sensors'] ?? [],
            $viewData['componentAssignments']['accessories'] ?? []
        ) as $component) {
            $equipmentUnitKey = (string) ($component['equipmentDetailId'] ?? '')
                . ':' . (int) ($component['equipmentIndex'] ?? -1);
            if ($activeUnitKeys !== null && !isset($activeUnitKeys[$equipmentUnitKey])) {
                continue;
            }
            $detailId = (string) $component['detailId'];
            $unitIndex = (string) $component['unitIndex'];
            $submittedComponents = $submitted['component_imeis'] ?? null;
            $submittedValues = is_array($submittedComponents)
                ? ($submittedComponents[$detailId] ?? null)
                : null;
            $selectedImei = is_array($submittedValues)
                ? ($submittedValues[$unitIndex] ?? '')
                : ($component['selectedImei'] ?? '');
            if (!is_scalar($selectedImei)) {
                return false;
            }
            if (trim($selectedImei) === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Construye el array $extraData que se pasa a la vista del ticket.
     * Solo aplica cuando el ticket tiene pedidoReferencia y la vista es 1–7.
     *
     * @param  object $ticket    Fila del ticket desde la BD
     * @param  int    $vistaId   ID de la vista actual
     * @param  int    $ticketId  ID del ticket
     * @return array<string,mixed>
     */
    public function buildShowExtraData(object $ticket, int $vistaId, int $ticketId): array
    {
        $extraData = [];

        if (!in_array($vistaId, [1, 2, 3, 4, 5, 6, 7], true) || empty($ticket->pedidoReferencia)) {
            return $extraData;
        }

        $ref = $ticket->pedidoReferencia;

        // --- Cotizaciones con joins de forma de pago, moneda y vigencia ---
        $cotizacionesQuery = DB::table('cotizacion as c')
            ->leftJoin('cliente as cli', 'c.cliente_idcliente', '=', 'cli.idcliente')
            ->leftJoin('detallegrupocliente as dgc', 'c.cliente_idcliente', '=', 'dgc.cliente_idcliente')
            ->leftJoin('grupocliente as gc', 'dgc.grupoCliente_idgrupoCliente', '=', 'gc.idgrupoCliente')
            ->leftJoin('formapago as fp', 'c.formaPago_idformaPago', '=', 'fp.idformaPago')
            ->leftJoin('moneda as m', 'c.moneda_idmoneda', '=', 'm.idmoneda')
            ->leftJoin('vigenciaoferta as v', 'c.vigenciaOferta_idvigenciaOferta', '=', 'v.idvigenciaOferta')
            ->select(
                'c.*',
                'cli.razonSocial',
                'cli.nombreComercial',
                DB::raw("COALESCE(NULLIF(TRIM(cli.razonSocial), ''), NULLIF(TRIM(c.cliente_idcliente), ''), 'Cliente sin nombre') as cliente_label"),
                DB::raw("(select dc.direccion from direccioncliente as dc where dc.cliente_idcliente = c.cliente_idcliente order by dc.`default` desc, dc.iddireccionCliente desc limit 1) as cliente_direccion"),
                DB::raw("(select ct.numero from contacto as ct where ct.cliente_idcliente = c.cliente_idcliente order by ct.`default` desc, ct.idcontacto desc limit 1) as cliente_telefono"),
                DB::raw("(select ct.correo from contacto as ct where ct.cliente_idcliente = c.cliente_idcliente order by ct.`default` desc, ct.idcontacto desc limit 1) as cliente_correo"),
                DB::raw("(select gc2.nombreGrupo from detallegrupocliente as dgc2 join grupocliente as gc2 on gc2.idgrupoCliente = dgc2.grupoCliente_idgrupoCliente where dgc2.cliente_idcliente = c.cliente_idcliente order by gc2.nombreGrupo limit 1) as grupo_cliente_label"),
                'fp.detalle as formapago_label',
                'm.detalle as moneda_label',
                'v.detalle as vigencia_label'
            );

        $isBatchReference = DB::table('cotizacion')->where('batch_id', $ref)->exists();
        $cotizaciones = $isBatchReference
            ? $cotizacionesQuery->where('c.batch_id', $ref)->get()
            : $cotizacionesQuery->where('c.nroCotizacion', $ref)->get();

        $nros       = $cotizaciones->pluck('nroCotizacion')->toArray();
        $clienteIds = $cotizaciones->pluck('cliente_idcliente')->filter()->unique()->toArray();

        // --- Productos que usan red móvil ---
        $equipamiento = DB::table('detallecotizacion as d')
            ->join('almacen as a', 'd.almacen_idalmacen', '=', 'a.idalmacen')
            ->join('tipoelemento as te', 'a.tipoElemento_idtipoElemento', '=', 'te.idtipoElemento')
            ->whereIn('d.cotizacion_nroCotizacion', $nros)
            ->whereIn(DB::raw("LOWER(TRIM(COALESCE(a.usaRedMovil, '')))"), ['s', 'si', 'sí', '1', 'y', 'yes'])
            ->whereRaw("LOWER(TRIM(te.nombre)) NOT LIKE ?", ['%plan%'])
            ->whereRaw("LOWER(TRIM(te.nombre)) NOT LIKE ?", ['%servicio%'])
            ->select('d.*', 'a.detalle as producto', 'a.cantidadDisponible', 'te.nombre as tipo_nombre')
            ->orderBy('d.iddetalleCotizacion')
            ->get();

        $servicios = DB::table('detallecotizacion as d')
            ->join('almacen as a', 'd.almacen_idalmacen', '=', 'a.idalmacen')
            ->join('tipoelemento as te', 'a.tipoElemento_idtipoElemento', '=', 'te.idtipoElemento')
            ->leftJoin('plataforma as p', 'p.idplataforma', '=', 'te.plataforma_idplataforma')
            ->leftJoin('operador as o', 'o.idoperador', '=', 'a.operador_idoperador')
            ->whereIn('d.cotizacion_nroCotizacion', $nros)
            ->where(function ($query) {
                $query->whereNotIn(
                    DB::raw("LOWER(TRIM(COALESCE(a.usaRedMovil, '')))"),
                    ['s', 'si', 'sí', '1', 'y', 'yes']
                )
                    ->orWhereRaw("LOWER(TRIM(te.nombre)) LIKE ?", ['%plan%'])
                    ->orWhereRaw("LOWER(TRIM(te.nombre)) LIKE ?", ['%servicio%']);
            })
            ->select(
                'd.*',
                'a.detalle as producto',
                'a.periodo as periodo',
                'a.operador_idoperador',
                'a.usaRedMovil',
                'te.nombre as tipo_nombre',
                'p.nombrePlataforma as plataforma',
                'o.nombre as operador_nombre'
            )
            ->orderBy('d.iddetalleCotizacion')
            ->get();

        // --- Datos temporales: usar la BD como fuente de verdad (no sesión) ---
        $decodedTempData = [];
        if (!empty($ticket->temp_data)) {
            $decodedTempData = json_decode($ticket->temp_data, true);
            if (!is_array($decodedTempData)) {
                $decodedTempData = [];
            }
        }

        $tempData = is_array($decodedTempData) ? $decodedTempData : [];
        $reservedResources = $this->getReservedTempResources($ticketId);
        $operadores = DB::table('operador')
            ->select('idoperador', 'nombre')
            ->orderBy('nombre')
            ->get();

        $planesPorEquipo = $this->buildAutomaticPlanAssignments($equipamiento, $servicios);
        $hasStoredPlanAssignments = array_key_exists('planes', $tempData);
        $selectedAssignments = $hasStoredPlanAssignments && is_array($tempData['planes'])
            ? $tempData['planes']
            : $planesPorEquipo;
        foreach ($equipamiento as $item) {
            for ($index = 0; $index < (int) $item->cantidad; $index++) {
                $storedPlans = $selectedAssignments[$item->iddetalleCotizacion][$index] ?? [];
                $item->planes_seleccionados[$index] = is_array($storedPlans) ? $storedPlans : [];
            }
        }

        $componentAssignments = $this->buildComponentAssignments($equipamiento, $servicios, $selectedAssignments);
        $credentialServices = $this->buildCredentialServices($servicios, $selectedAssignments);
        $componentItems = array_merge(
            $componentAssignments['products'],
            $componentAssignments['sensors'],
            $componentAssignments['accessories']
        );

        $deviceIds = collect($equipamiento)
            ->pluck('almacen_idalmacen')
            ->merge(collect($componentItems)->pluck('almacen_idalmacen'))
            ->filter(fn($id) => is_numeric($id) && (int) $id > 0)
            ->map(fn($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
        $imeisByDevice = collect([]);
        if (!empty($deviceIds)) {
            $imeisByDevice = DB::table('elementoalmacen')
                ->whereIn('dispositivo_iddispositivo', $deviceIds)
                ->whereIn('estado', [1, 2, 4])
                ->whereNotExists(function ($query) {
                    $query->select(DB::raw(1))
                        ->from('dispositivocliente as dc')
                        ->whereColumn('dc.iddispositivoCliente', 'elementoalmacen.imei')
                        ->where('dc.estado', '1');
                })
                ->whereNotExists(function ($query) {
                    $query->select(DB::raw(1))
                        ->from('detalle_serviciodispositivo as dsd')
                        ->join('serviciocliente as sc', 'sc.idservicioCliente', '=', 'dsd.servicioCliente_idservicioCliente')
                        ->whereColumn('dsd.dispositivoCliente_iddispositivoCliente', 'elementoalmacen.imei')
                        ->where('dsd.estado', 1)
                        ->where('sc.estado', 'activo');
                })
                ->orderBy('imei')
                ->get(['dispositivo_iddispositivo', 'imei'])
                ->groupBy('dispositivo_iddispositivo')
                ->map(fn($rows) => $rows->pluck('imei')
                    ->reject(fn($imei) => isset($reservedResources['imeis'][mb_strtoupper(trim((string) $imei))]))
                    ->values()
                    ->all());
        }

        foreach ($componentItems as $index => $component) {
            $componentItems[$index]['availableImeis'] = $imeisByDevice->get((int) $component['almacen_idalmacen'], []);
            $componentItems[$index]['selectedImei'] = $tempData['component_imeis'][$component['detailId']][$component['unitIndex']] ?? '';
        }
        $componentAssignments = [
            'products' => array_values(array_filter($componentItems, fn($item) => $item['category'] === 'product')),
            'sensors' => array_values(array_filter($componentItems, fn($item) => $item['category'] === 'sensor')),
            'accessories' => array_values(array_filter($componentItems, fn($item) => $item['category'] === 'accessory')),
        ];

        // Decorar equipamiento con IMEIs disponibles y selecciones temporales
        $equipamiento = collect($equipamiento)
            ->map(function ($item) use ($imeisByDevice, $tempData, $selectedAssignments) {
                $item->availableImeis      = $imeisByDevice->get((int) $item->almacen_idalmacen, []);
                $item->imeis_seleccionados = $tempData['imeis'][$item->iddetalleCotizacion] ?? [];
                $item->placas_seleccionadas = $tempData['placas'][$item->iddetalleCotizacion] ?? [];
                $item->planes_seleccionados = $selectedAssignments[$item->iddetalleCotizacion] ?? [];
                $item->numeros_seleccionados = $tempData['numeros'][$item->iddetalleCotizacion] ?? [];
                $item->operadores_seleccionados = $tempData['operadores'][$item->iddetalleCotizacion] ?? [];
                return $item;
            })
            ->all();

        // --- Traer los comentarios de las cotizaciones ---
        // Seleccionamos sólo el número de cotización y su comentario,
        // luego eliminamos vacíos y duplicados por cotización, y limitamos a 3.
        $cotizacionesComentarios = DB::table('detallecotizacion as d')
            ->join('cotizacion as c', 'd.cotizacion_nroCotizacion', '=', 'c.nroCotizacion')
            ->whereIn('d.cotizacion_nroCotizacion', $nros)
            ->whereNotNull('c.comentario')
            ->where('c.comentario', '!=', '')
            ->select('c.nroCotizacion', 'c.comentario')
            ->distinct()
            ->get()
            ->filter(function ($r) {
                return trim((string) ($r->comentario ?? '')) !== '';
            })
            ->unique('nroCotizacion')
            ->values()
            ->take(3);

        $extraData['cotizaciones']      = $cotizaciones;
        $extraData['equipamiento']      = $equipamiento;
        $extraData['cotizacionesComentarios'] = $cotizacionesComentarios;
        $storedComments = $tempData['comentarios'] ?? [];
        if (!is_array($storedComments)) {
            $storedComments = [];
        }
        if (!isset($storedComments[1]) && trim((string) ($tempData['comentario'] ?? '')) !== '') {
            $storedComments[1] = $tempData['comentario'];
        }
        ksort($storedComments);
        $extraData['comentariosTicket'] = collect($storedComments)
            ->filter(fn ($comment) => is_string($comment) && trim($comment) !== '')
            ->map(fn ($comment, $number) => [
                'numero' => (int) $number,
                'comentario' => trim($comment),
            ])
            ->values()
            ->all();
        $extraData['comentarioTemporal'] = $storedComments[1] ?? $tempData['comentario'] ?? null;
        $extraData['tempData']          = $tempData;
        $extraData['clienteNuevo']      = filter_var(
            $tempData['cliente_nuevo'] ?? false,
            FILTER_VALIDATE_BOOLEAN
        );
        $extraData['credentialServices'] = $credentialServices;
        if (in_array($vistaId, [4, 6], true)) {
            $programmedTempData = $tempData;
            $programmedTempData['planes'] = $selectedAssignments;
            $extraData = array_merge(
                $extraData,
                $this->programmedAssignmentsForTicket($ticketId, $programmedTempData)
            );
        }

        // --- Datos requeridos por las vistas de asignación ---
        if (in_array($vistaId, [1, 2, 3, 4, 5, 6, 7], true)) {
            $groupIds = [];
            if (!empty($clienteIds)) {
                $groupIds = DB::table('detallegrupocliente')
                    ->whereIn('cliente_idcliente', $clienteIds)
                    ->pluck('grupoCliente_idgrupoCliente')
                    ->filter(fn($id) => !empty($id))
                    ->unique()
                    ->values()
                    ->all();
            }

            $groupClientIds = empty($groupIds)
                ? []
                : DB::table('detallegrupocliente')
                    ->whereIn('grupoCliente_idgrupoCliente', $groupIds)
                    ->pluck('cliente_idcliente')
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();
            $vehicleClientIds = array_values(array_unique(array_merge($clienteIds, $groupClientIds)));
            $vehiculos = empty($vehicleClientIds)
                ? collect([])
                : DB::table('vehiculo')
                    ->whereIn('cliente_idcliente', $vehicleClientIds)
                    ->get();
            $vehiculosExistentes = $vehiculos->values();

            if (!empty($tempData['vehiculos']) && is_array($tempData['vehiculos'])) {
                $existingPlacas = collect($vehiculos)
                    ->pluck('placa')
                    ->map(fn($placa) => mb_strtoupper(trim((string) $placa)))
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

                foreach ($tempData['vehiculos'] as $vehiculoTemp) {
                    $placaTemp = trim((string) ($vehiculoTemp['placa'] ?? ''));
                    $placaNormalizada = mb_strtoupper($placaTemp);
                    if ($placaTemp === '' || in_array($placaNormalizada, $existingPlacas, true)) {
                        continue;
                    }

                    if (DB::table('vehiculo')->whereRaw('UPPER(TRIM(placa)) = ?', [$placaNormalizada])->exists()) {
                        continue;
                    }

                    $vehiculos->push((object) [
                        'placa' => $placaTemp,
                        'cliente_idcliente' => $vehiculoTemp['cliente_idcliente'] ?? null,
                        'tipoUnidad_idtable1' => $vehiculoTemp['tipoUnidad_idtable1'] ?? null,
                        'anio' => $vehiculoTemp['anio'] ?? null,
                        'marca' => $vehiculoTemp['marca'] ?? null,
                        'modelo' => $vehiculoTemp['modelo'] ?? null,
                        'color' => $vehiculoTemp['color'] ?? null,
                        'tracto' => $vehiculoTemp['tracto'] ?? null,
                    ]);
                    $existingPlacas[] = $placaNormalizada;
                }
            }

            $clientes = collect([]);
            if (!empty($clienteIds)) {
                if (!empty($groupIds)) {
                    $clientes = DB::table('cliente as c')
                        ->join('detallegrupocliente as dgc', 'c.idcliente', '=', 'dgc.cliente_idcliente')
                        ->whereIn('dgc.grupoCliente_idgrupoCliente', $groupIds)
                        ->select([
                            'c.idcliente',
                            DB::raw("COALESCE(NULLIF(TRIM(c.nombreComercial), ''), NULLIF(TRIM(c.razonSocial), ''), c.idcliente) as cliente_label"),
                        ])
                        ->distinct()
                        ->orderBy('cliente_label')
                        ->get();
                }

                if ($clientes->isEmpty()) {
                    $clientes = DB::table('cliente')
                        ->whereIn('idcliente', $clienteIds)
                        ->select([
                            'idcliente',
                            DB::raw("COALESCE(NULLIF(TRIM(nombreComercial), ''), NULLIF(TRIM(razonSocial), ''), idcliente) as cliente_label"),
                        ])
                        ->orderBy('cliente_label')
                        ->get();
                }
            }

            $tipoVehiculos = DB::table('tipovehiculo')
                ->orderBy('nombre')
                ->get();

            $numerosTelefonicos = DB::table('numerotelefonico as nt')
                ->join('detallesimcard as ds', 'nt.numeroTelefonico', '=', 'ds.numeroTelefonico_numeroTelefonico')
                ->join('simcard as s', 's.idsimCard', '=', 'ds.simCard_idsimCard')
                ->join('operador as o', 'o.idoperador', '=', 's.operador_idoperador')
                ->where('ds.estado', 0)
                ->where('nt.estado', '2')
                ->whereNotExists(function ($query) {
                    $query->select(DB::raw(1))
                          ->from('detnumerosdispositivo as dnd')
                          ->join('dispositivocliente as dc', 'dnd.dispositivoCliente_iddispositivoCliente', '=', 'dc.iddispositivoCliente')
                          ->whereColumn('dnd.numeroTelefonico_numeroTelefonico', 'nt.numeroTelefonico')
                          ->where('dc.estado', 1);
                })
                ->whereNotExists(function ($query) {
                    $query->select(DB::raw(1))
                        ->from('detnumerosdispositivo as dnd')
                        ->join('detalle_serviciodispositivo as dsd', 'dsd.dispositivoCliente_iddispositivoCliente', '=', 'dnd.dispositivoCliente_iddispositivoCliente')
                        ->join('serviciocliente as sc', 'sc.idservicioCliente', '=', 'dsd.servicioCliente_idservicioCliente')
                        ->whereColumn('dnd.numeroTelefonico_numeroTelefonico', 'nt.numeroTelefonico')
                        ->where('dsd.estado', 1)
                        ->where('sc.estado', 'activo');
                })
                ->select('nt.numeroTelefonico', 's.operador_idoperador', 'o.nombre as operador_nombre')
                ->distinct()
                ->get()
                ->reject(fn($row) => isset($reservedResources['numbers'][mb_strtoupper(trim((string) $row->numeroTelefonico))]))
                ->values();

            foreach ($equipamiento as $item) {
                $operatorSelections = is_array($tempData['operadores'][$item->iddetalleCotizacion] ?? null)
                    ? $tempData['operadores'][$item->iddetalleCotizacion]
                    : [];
                $item->operadores_seleccionados = $operatorSelections;
                $item->numeros_disponibles_por_operador = $numerosTelefonicos
                    ->groupBy(fn ($number) => (string) $number->operador_idoperador)
                    ->map(fn ($numbers) => $numbers->pluck('numeroTelefonico')->values()->all())
                    ->all();
                $item->numeros_disponibles_por_unidad = [];
                for ($unitIndex = 0; $unitIndex < (int) $item->cantidad; $unitIndex++) {
                    $operatorId = (string) ($operatorSelections[$unitIndex] ?? '');
                    $item->numeros_disponibles_por_unidad[$unitIndex] = $numerosTelefonicos
                        ->filter(fn ($number) => (string) $number->operador_idoperador === $operatorId)
                        ->values()
                        ->all();
                }
            }

            $extraData['vehiculos']      = $vehiculos;
            $extraData['clientes']       = $clientes;
            $extraData['tipoVehiculos']  = $tipoVehiculos;
            $extraData['clienteId']      = !empty($clienteIds) ? $clienteIds[0] : null;
            $extraData['servicios']      = $servicios;
            $extraData['numerosTelefonicos'] = $numerosTelefonicos;
            $extraData['operadores'] = $operadores;
            $extraData['vehiculosExistentes'] = $vehiculosExistentes;
            $extraData['vehiculosTemporales'] = $tempData['vehiculos'] ?? [];

            $extraData['componentAssignments'] = $componentAssignments;
        }

        $extraData['persistedUnits'] = array_keys((array) ($tempData['persisted_units'] ?? []));
        $completeUnitKeys = $this->completeEquipmentUnitKeys($extraData);
        $extraData['completeEquipmentUnitKeys'] = $completeUnitKeys;
        if ($completeUnitKeys !== []) {
            $completePlans = [];
            foreach ($completeUnitKeys as $unitKey) {
                [$equipmentId, $unitIndex] = array_pad(explode(':', $unitKey, 2), 2, '');
                foreach ((array) ($selectedAssignments[$equipmentId][$unitIndex] ?? []) as $assignment) {
                    [$serviceId] = array_pad(explode('_', (string) $assignment, 2), 2, '');
                    if ($serviceId !== '') {
                        $completePlans[$serviceId] = true;
                    }
                }
            }
            $extraData['credentialServices'] = collect($credentialServices)
                ->filter(fn (array $credentialService): bool => isset($completePlans[(string) $credentialService['detailId']]))
                ->values()
                ->all();
        } else {
            $extraData['credentialServices'] = [];
        }

        return $extraData;
    }

    public function quotationPaymentDetails(array $quoteIds): Collection
    {
        $quoteIds = collect($quoteIds)
            ->map(fn($quoteId): string => trim((string) $quoteId))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (
            $quoteIds === []
            || !Schema::hasTable('cuentasporcobrar')
            || !Schema::hasTable('detallecxc')
            || !Schema::hasTable('bancos')
        ) {
            return collect();
        }

        $cxcRowsQuery = DB::table('cuentasporcobrar')
            ->where(function ($query) use ($quoteIds): void {
                $query->whereIn('descripcion', array_map(
                    static fn(string $quoteId): string => 'COTIZACION:' . $quoteId,
                    $quoteIds
                ));
                foreach ($quoteIds as $quoteId) {
                    $query->orWhere('descripcion', 'like', '%' . $quoteId);
                }
            })
            ->orderByDesc('idcuentasPorCobrar');
        $cxcSelect = ['idcuentasPorCobrar', 'descripcion'];
        if (Schema::hasColumn('cuentasporcobrar', 'docReferencia')) {
            $cxcSelect[] = 'docReferencia';
        }
        if (Schema::hasColumn('cuentasporcobrar', 'fechaCancelacion')) {
            $cxcSelect[] = 'fechaCancelacion';
        }
        $cxcRows = $cxcRowsQuery->get($cxcSelect);

        $quoteIdsByLength = $quoteIds;
        usort($quoteIdsByLength, static fn(string $left, string $right): int => strlen($right) <=> strlen($left));
        $exactCxcByQuoteId = [];
        $fallbackCxcByQuoteId = [];
        foreach ($cxcRows as $cxc) {
            $description = (string) $cxc->descripcion;
            $isExactMarker = str_starts_with($description, 'COTIZACION:');
            $matchedQuoteId = $isExactMarker
                ? substr($description, strlen('COTIZACION:'))
                : null;
            if ($isExactMarker && !in_array($matchedQuoteId, $quoteIds, true)) {
                continue;
            }
            if (!$isExactMarker) {
                foreach ($quoteIdsByLength as $quoteId) {
                    if (str_ends_with(mb_strtolower($description, 'UTF-8'), mb_strtolower($quoteId, 'UTF-8'))) {
                        $matchedQuoteId = $quoteId;
                        break;
                    }
                }
                if ($matchedQuoteId === null) {
                    continue;
                }
            }

            if ($isExactMarker && !isset($exactCxcByQuoteId[$matchedQuoteId])) {
                $exactCxcByQuoteId[$matchedQuoteId] = $cxc;
            } elseif (!$isExactMarker && !isset($fallbackCxcByQuoteId[$matchedQuoteId])) {
                $fallbackCxcByQuoteId[$matchedQuoteId] = $cxc;
            }
        }
        $cxcByQuoteId = $exactCxcByQuoteId + $fallbackCxcByQuoteId;
        $quoteByCxcId = collect($cxcByQuoteId)->mapWithKeys(static function ($cxc, string $quoteId): array {
            return [(int) $cxc->idcuentasPorCobrar => $quoteId];
        });
        $cxcIds = $quoteByCxcId->keys()->all();
        $quoteMetadata = collect();
        if (Schema::hasTable('cotizacion')) {
            $quoteSelect = ['nroCotizacion'];
            if (Schema::hasColumn('cotizacion', 'archivoPago')) {
                $quoteSelect[] = 'archivoPago';
            }
            if (Schema::hasColumn('cotizacion', 'docReferencia')) {
                $quoteSelect[] = 'docReferencia as quote_doc_reference';
            }
            if (Schema::hasColumn('cotizacion', 'fechaPago')) {
                $quoteSelect[] = 'fechaPago as quote_paid_date';
            } elseif (Schema::hasColumn('cotizacion', 'fecha_pago')) {
                $quoteSelect[] = 'fecha_pago as quote_paid_date';
            }
            $quoteMetadata = DB::table('cotizacion')
                ->whereIn('nroCotizacion', $quoteIds)
                ->get($quoteSelect)
                ->keyBy('nroCotizacion');
        }
        $hasEvidenceTable = Schema::hasTable('evidenciapago');
        $paymentQuery = DB::table('detallecxc as dc')
            ->join('cuentasporcobrar as c', 'c.idcuentasPorCobrar', '=', 'dc.cuentasPorCobrar_idcuentasPorCobrar')
            ->join('bancos as b', 'b.idbancos', '=', 'dc.bancos_idbancos')
            ->leftJoin('formapago as fp', 'fp.idformaPago', '=', 'dc.formaPago_idformaPago')
            ->leftJoin('entidadbancaria as eb', 'eb.identidadBancaria', '=', 'b.entidadBancaria_identidadBancaria')
            ->leftJoin('moneda as m', 'm.idmoneda', '=', 'dc.moneda_idmoneda')
            ->whereIn('dc.cuentasPorCobrar_idcuentasPorCobrar', $cxcIds)
            ->where('dc.estado', '1')
            ->where(function ($query): void {
                $query->where('b.tipoMov', 'I')
                    ->orWhere(function ($withholdingQuery): void {
                        $withholdingQuery
                            ->whereIn('b.tipoMov', ['T', 'S'])
                            ->where(function ($descriptionQuery): void {
                                $descriptionQuery
                                    ->where('dc.descripcion', 'like', 'Detracción aplicada%')
                                    ->orWhere('dc.descripcion', 'like', 'Autodetracción aplicada%')
                                    ->orWhere('dc.descripcion', 'like', 'Autoretención aplicada%')
                                    ->orWhere('dc.descripcion', 'like', 'Retención aplicada%');
                            });
                    });
            });

        if ($hasEvidenceTable) {
            $latestEvidence = DB::table('evidenciapago')
                ->selectRaw('bancos_idbancos, MAX(idevidenciaPago) as idevidenciaPago')
                ->groupBy('bancos_idbancos');
            $paymentQuery
                ->leftJoinSub($latestEvidence, 'latest_evidence', function ($join): void {
                    $join->on('latest_evidence.bancos_idbancos', '=', 'dc.bancos_idbancos');
                })
                ->leftJoin('evidenciapago as ep', 'ep.idevidenciaPago', '=', 'latest_evidence.idevidenciaPago');
        }

        $select = [
            'dc.cuentasPorCobrar_idcuentasPorCobrar as cxc_id',
            'c.descripcion as cxc_marker',
            'dc.iddetalleCXC',
            'dc.fechaPago',
            'dc.descripcion as detail_description',
            'fp.detalle as payment_method',
            'dc.formaPago_idformaPago as payment_method_id',
            'b.idbancos',
            'b.entidadBancaria_identidadBancaria as bank_entity_id',
            'b.informacion as bank_information',
            'b.tipoMov as movement_type',
            'b.monto as amount',
            'eb.razonSocial as bank_name',
            'm.simbolo as currency_symbol',
        ];
        $paymentQuery->addSelect($select);
        if ($hasEvidenceTable) {
            $paymentQuery->addSelect('ep.archivo as receipt_path');
        } else {
            $paymentQuery->addSelect(DB::raw('NULL as receipt_path'));
        }

        $paymentReceiptAssigned = [];
        $payments = collect();
        foreach ($paymentQuery
            ->orderByDesc('dc.fechaPago')
            ->orderByDesc('dc.iddetalleCXC')
            ->get() as $payment) {
            $quoteId = $quoteByCxcId->get((int) $payment->cxc_id);
            if (!in_array($quoteId, $quoteIds, true)) {
                continue;
            }

            $quote = $quoteMetadata->get($quoteId);
            $cxc = $cxcByQuoteId[$quoteId] ?? null;
            $isMainPayment = (string) $payment->movement_type === 'I';
            $receiptPath = trim((string) ($payment->receipt_path ?? ''));
            if ($isMainPayment && empty($paymentReceiptAssigned[$quoteId])) {
                $paymentReceiptAssigned[$quoteId] = true;
                $receiptPath = trim((string) ($quote->archivoPago ?? '')) ?: $receiptPath;
            }
            $paidAt = $payment->fechaPago;
            if ($isMainPayment && !$paidAt) {
                $paidAt = $quote->quote_paid_date ?? $cxc->fechaCancelacion ?? null;
            }

            $payments->push((object) [
                'quote_number' => $quoteId,
                'movement_label' => $this->quotationPaymentMovementLabel($payment),
                'paid_at' => $paidAt,
                'amount' => $payment->amount,
                'currency_symbol' => trim((string) ($payment->currency_symbol ?? '')),
                'payment_method' => trim((string) ($payment->payment_method ?? '')),
                'payment_method_id' => $payment->payment_method_id,
                'bank_name' => trim((string) ($payment->bank_name ?? '')),
                'bank_entity_id' => $payment->bank_entity_id,
                'reference_document' => trim((string) ($cxc->docReferencia ?? $quote->quote_doc_reference ?? '')),
                'description' => $this->quotationPaymentDescription($payment),
                'receipt_url' => $receiptPath !== '' ? Storage::disk('public')->url($receiptPath) : null,
            ]);
        }

        foreach ($quoteIds as $quoteId) {
            $hasMainPayment = $payments->contains(
                fn(object $payment): bool => $payment->quote_number === $quoteId
                    && $payment->movement_label === 'Pago principal'
            );
            if ($hasMainPayment) {
                continue;
            }

            $quote = $quoteMetadata->get($quoteId);
            $cxc = $cxcByQuoteId[$quoteId] ?? null;
            $paidAt = $quote->quote_paid_date ?? $cxc->fechaCancelacion ?? null;
            $receiptPath = trim((string) ($quote->archivoPago ?? ''));
            if (!$paidAt && $receiptPath === '') {
                continue;
            }

            $payments->push((object) [
                'quote_number' => $quoteId,
                'movement_label' => 'Pago de cotización',
                'paid_at' => $paidAt,
                'amount' => null,
                'currency_symbol' => '',
                'payment_method' => '',
                'bank_name' => '',
                'reference_document' => trim((string) ($cxc->docReferencia ?? $quote->quote_doc_reference ?? '')),
                'description' => '',
                'receipt_url' => $receiptPath !== '' ? Storage::disk('public')->url($receiptPath) : null,
            ]);
        }

        return $payments->sortBy('paid_at')->values();
    }

    private function quotationPaymentMovementLabel(object $payment): string
    {
        if ((string) $payment->movement_type === 'I') {
            return 'Pago principal';
        }

        $description = mb_strtolower(
            (string) ($payment->detail_description ?? '') . ' ' . (string) ($payment->bank_information ?? ''),
            'UTF-8'
        );
        $description = strtr($description, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']);

        if (str_contains($description, 'autoretencion')) {
            return 'Autoretención';
        }
        if (str_contains($description, 'autodetraccion')) {
            return 'Autodetracción';
        }
        if (str_contains($description, 'retencion')) {
            return 'Retención';
        }

        return 'Detracción';
    }

    private function quotationPaymentDescription(object $payment): string
    {
        $detailDescription = trim((string) ($payment->detail_description ?? ''));
        if (str_starts_with($detailDescription, 'Obs: ')) {
            return trim(substr($detailDescription, strlen('Obs: ')));
        }

        $bankInformation = trim((string) ($payment->bank_information ?? ''));
        if ((string) $payment->movement_type !== 'I') {
            if (!str_contains($bankInformation, '|')) {
                return '';
            }

            $informationParts = array_map('trim', explode('|', $bankInformation));
            $lastPart = trim((string) end($informationParts));

            return str_starts_with(mb_strtolower($lastPart, 'UTF-8'), 'se pagó ')
                ? ''
                : $lastPart;
        }

        $description = $detailDescription !== '' ? $detailDescription : $bankInformation;
        if (preg_match('/^Pago de cotización\s+\S+$/iu', $description) === 1) {
            return '';
        }
        if (preg_match('/^Pago\s+\S+\s+\((.*)\)$/u', $description, $matches) === 1) {
            return trim((string) $matches[1]);
        }
        if (preg_match('/^Pago de CXC #\d+$/u', $description) === 1) {
            return '';
        }
        if (
            $detailDescription !== ''
            && str_starts_with($detailDescription, 'Pago ')
            && preg_match('/\((.*)$/u', $bankInformation, $matches) === 1
        ) {
            $description = trim((string) $matches[1]);
            return str_ends_with($description, ')')
                ? substr($description, 0, -1)
                : $description;
        }

        return $description;
    }

    /**
     * @return array{programmedOperation: array<string, mixed>|null, programmedAssignments: array<int, array<string, mixed>>}
     */
    public function programmedAssignmentsForTicket(int $ticketId, array $tempData = []): array
    {
        $phoneNumbersByServiceAndPlate = [];
        foreach (($tempData['planes'] ?? []) as $equipmentId => $units) {
            if (! is_array($units)) {
                continue;
            }

            foreach ($units as $unitIndex => $assignedServices) {
                $plate = trim((string) ($tempData['placas'][$equipmentId][$unitIndex] ?? ''));
                $phoneNumber = trim((string) ($tempData['numeros'][$equipmentId][$unitIndex] ?? ''));
                if ($plate === '' || $phoneNumber === '') {
                    continue;
                }

                foreach (is_array($assignedServices) ? $assignedServices : [$assignedServices] as $assignedService) {
                    [$serviceId] = array_pad(explode('_', (string) $assignedService, 2), 2, '');
                    if ($serviceId === '') {
                        continue;
                    }

                    $key = $serviceId.'|'.mb_strtoupper($plate);
                    $phoneNumbersByServiceAndPlate[$key] ??= $phoneNumber;
                }
            }
        }

        $operation = DB::table('operacion')
            ->where('ticket_idticket', $ticketId)
            ->first(['idoperacion', 'estado']);

        if (! $operation || ! in_array((string) $operation->estado, ['0', '1', '2'], true)) {
            return [
                'programmedOperation' => null,
                'programmedAssignments' => [],
            ];
        }

        $rows = DB::table('detalleOperacion as detail')
            ->leftJoin('detallecotizacion as quoteDetail', 'quoteDetail.iddetalleCotizacion', '=', 'detail.detalleCotizacion_iddetalleCotizacion')
            ->leftJoin('almacen as service', 'service.idalmacen', '=', 'quoteDetail.almacen_idalmacen')
            ->leftJoin('personal as technician', 'technician.dniPersonal', '=', 'detail.tecnico')
            ->leftJoin('vehiculo', 'vehiculo.placa', '=', 'detail.vehiculo_placa')
            ->where('detail.operacion_idoperacion', $operation->idoperacion)
            ->whereNotNull('detail.detalleCotizacion_iddetalleCotizacion')
            ->whereNotNull('detail.vehiculo_placa')
            ->orderBy('detail.fechaHoraInicioProgramada')
            ->get([
                'detail.iddetalleOperacion as detailId',
                'detail.detalleCotizacion_iddetalleCotizacion as serviceId',
                'detail.vehiculo_placa as plate',
                'detail.locacion as location',
                'detail.coordenadas as coordinates',
                'detail.fechaHoraInicioProgramada as start',
                'detail.fechaHoraFinProgramada as end',
                'detail.fechaHoraInicio as actual_start',
                'detail.fechaHoraFin as actual_end',
                'detail.estado',
                'detail.observacion as observation',
                'service.detalle as serviceName',
                'vehiculo.marca as vehicleBrand',
                'vehiculo.modelo as vehicleModel',
                'technician.dniPersonal as technicianId',
                'technician.nombre as technicianName',
                'technician.apellido as technicianSurname',
            ]);

        if ($rows->isEmpty()) {
            return [
                'programmedOperation' => [
                    'id' => (int) $operation->idoperacion,
                    'status' => (string) $operation->estado,
                    'status_label' => match ((string) $operation->estado) {
                        '2' => 'Finalizado',
                        '1' => 'Programado',
                        default => 'En proceso',
                    },
                ],
                'programmedAssignments' => [],
            ];
        }

        $devicesByDetail = DB::table('complementoOperacion')
            ->whereIn('detalleOperacion_iddetalleOperacion', $rows->pluck('detailId')->unique())
            ->get([
                'detalleOperacion_iddetalleOperacion as detailId',
                'marca',
                'modelo',
                'identificador',
            ])
            ->groupBy('detailId');
        $deviceTypesByIdentifier = collect();
        $deviceIdentifiers = $devicesByDetail->flatten(1)
            ->pluck('identificador')
            ->map(fn ($identifier): string => trim((string) $identifier))
            ->filter()
            ->unique()
            ->values();

        if (
            $deviceIdentifiers->isNotEmpty()
            && Schema::hasTable('elementoalmacen')
            && Schema::hasTable('almacen')
            && Schema::hasTable('tipoelemento')
        ) {
            $deviceTypesByIdentifier = DB::table('elementoalmacen as stockDevice')
                ->join('almacen as deviceProduct', 'deviceProduct.idalmacen', '=', 'stockDevice.dispositivo_iddispositivo')
                ->join('tipoelemento as deviceType', 'deviceType.idtipoElemento', '=', 'deviceProduct.tipoElemento_idtipoElemento')
                ->whereIn('stockDevice.imei', $deviceIdentifiers)
                ->get([
                    'stockDevice.imei as identifier',
                    'deviceType.nombre as type',
                    'deviceProduct.detalle as product',
                ])
                ->mapWithKeys(fn (object $device): array => [
                    mb_strtoupper(trim((string) $device->identifier)) => [
                        'type' => (string) ($device->type ?? ''),
                        'product' => (string) ($device->product ?? ''),
                    ],
                ]);
        }

        $assignments = $rows
            ->groupBy(fn (object $row): string => (int) $row->serviceId.'|'.mb_strtoupper(trim((string) $row->plate)))
            ->map(function (Collection $details) use (
                $devicesByDetail,
                $deviceTypesByIdentifier,
                $phoneNumbersByServiceAndPlate
            ): array {
                $first = $details->first();
                $actualStart = $details->min('actual_start');
                $actualEnd = $details->max('actual_end');
                $hasActualSchedule = trim((string) ($actualStart ?? '')) !== ''
                    && trim((string) ($actualEnd ?? '')) !== '';
                $start = $hasActualSchedule ? $actualStart : $details->min('start');
                $end = $hasActualSchedule ? $actualEnd : $details->max('end');
                $allFinalized = $details->every(fn (object $detail): bool => (string) $detail->estado === '2');
                $allScheduled = $details->every(fn (object $detail): bool => (string) $detail->estado === '0');
                $isFuture = $start !== null
                    && Carbon::parse($start)->toDateString() > Carbon::today()->toDateString();
                $devices = $details->flatMap(fn (object $detail) => $devicesByDetail->get($detail->detailId, collect()))
                    ->unique(fn (object $device): string => implode('|', [
                        mb_strtoupper(trim((string) ($device->marca ?? ''))),
                        mb_strtoupper(trim((string) ($device->modelo ?? ''))),
                        mb_strtoupper(trim((string) ($device->identificador ?? ''))),
                    ]))
                    ->map(fn (object $device): array => [
                        'brand' => (string) ($device->marca ?? ''),
                        'model' => (string) ($device->modelo ?? ''),
                        'identifier' => (string) ($device->identificador ?? ''),
                        'type' => (string) ($deviceTypesByIdentifier->get(
                            mb_strtoupper(trim((string) ($device->identificador ?? '')))
                        )['type'] ?? ''),
                        'product' => (string) ($deviceTypesByIdentifier->get(
                            mb_strtoupper(trim((string) ($device->identificador ?? '')))
                        )['product'] ?? ''),
                    ])
                    ->values()
                    ->all();

                return [
                    'completion_key' => (string) $first->serviceId.'|'.mb_strtoupper(trim((string) $first->plate)),
                    'detail_id' => (int) $first->detailId,
                    'service_id' => (int) $first->serviceId,
                    'service_name' => trim((string) ($first->serviceName ?? '')) ?: 'Servicio del ticket',
                    'plate' => (string) $first->plate,
                    'phone_number' => $phoneNumbersByServiceAndPlate[
                        (int) $first->serviceId.'|'.mb_strtoupper(trim((string) $first->plate))
                    ] ?? '',
                    'vehicle_brand' => (string) ($first->vehicleBrand ?? ''),
                    'vehicle_model' => (string) ($first->vehicleModel ?? ''),
                    'start' => $start,
                    'end' => $end,
                    'location' => (string) ($first->location ?? ''),
                    'coordinates' => (string) ($first->coordinates ?? ''),
                    'observation' => (string) ($details->first(fn (object $detail): bool => trim((string) ($detail->observation ?? '')) !== '')->observation ?? ''),
                    'status' => $allFinalized
                        ? 'Finalizado'
                        : ($allScheduled && $isFuture ? 'Programado' : 'En proceso'),
                    'technicians' => $details->map(fn (object $detail): array => [
                        'id' => (string) ($detail->technicianId ?? ''),
                        'name' => trim((string) ($detail->technicianName ?? '').' '.(string) ($detail->technicianSurname ?? '')),
                    ])->filter(fn (array $technician): bool => $technician['name'] !== '')
                        ->unique('id')
                        ->values()
                        ->all(),
                    'devices' => $devices,
                ];
            })
            ->values()
            ->all();
        return [
            'programmedOperation' => [
                'id' => (int) $operation->idoperacion,
                'status' => (string) $operation->estado,
                'status_label' => match ((string) $operation->estado) {
                    '2' => 'Finalizado',
                    '1' => 'Programado',
                    default => 'En proceso',
                },
            ],
            'programmedAssignments' => $assignments,
        ];
    }

    /**
     * @return array{imeis: array<string, true>, numbers: array<string, true>}
     */
    private function getReservedTempResources(int $currentTicketId): array
    {
        $reserved = [
            'imeis' => [],
            'numbers' => [],
        ];

        $tickets = DB::table('ticket')
            ->where('idticket', '<>', $currentTicketId)
            ->whereNotNull('temp_data')
            ->whereNotIn(DB::raw("LOWER(COALESCE(estado, ''))"), ['resuelto', 'cancelado', 'anulado'])
            ->get(['temp_data']);

        foreach ($tickets as $ticket) {
            $tempData = json_decode((string) ($ticket->temp_data ?? ''), true);
            if (!is_array($tempData)) {
                continue;
            }

            foreach (['imeis' => ['imeis', 'component_imeis'], 'numbers' => ['numeros']] as $resourceType => $fields) {
                foreach ($fields as $field) {
                    $values = $tempData[$field] ?? [];
                    if (!is_array($values)) {
                        continue;
                    }

                    foreach (collect($values)->flatten() as $value) {
                        if (!is_scalar($value)) {
                            continue;
                        }

                        $normalized = mb_strtoupper(trim((string) $value));
                        if ($normalized !== '') {
                            $reserved[$resourceType][$normalized] = true;
                        }
                    }
                }
            }
        }

        return $reserved;
    }

    // =========================================================================
    // ADVANCE — PERSISTENCIA DEL FINISH (pedido, detalle, órdenes, servicios)
    // =========================================================================

    /**
     * Persiste toda la información temporal en BD cuando la acción es 'finish'.
     * Crea el Pedido, DetallePedido, OrdenPedidoAlmacen, ServicioCliente y
     * sus relaciones con dispositivos, y actualiza las cotizaciones referenciadas.
     *
     * @param  object   $ticket        Fila del ticket desde la BD
     * @param  int      $ticketId      ID del ticket
     * @param  array<string,mixed> $tempData  Datos temporales de sesión
     * @param  string   $currentUser   Usuario actual
     * @param  callable $publishEvent  Closure para emitir eventos realtime:
     *                                 fn(string $resource, string $id, string $event, array $payload)
     */
    public function persistFinish(
        object $ticket,
        int $ticketId,
        array $tempData,
        string $currentUser,
        callable $publishEvent,
        ?array $equipmentUnitKeys = null,
        ?string $existingOrderId = null,
        bool $updateQuoteStatuses = true
    ): ?string {
        if (empty($ticket->pedidoReferencia)) {
            return null;
        }

        $tipoOp = DB::table('tipooperacion')
            ->where('idtipoOperacion', $ticket->tipoOperacion_idtipoOperacion)
            ->first();

        if (! $tipoOp) {
            return null;
        }

        $ref = (string) $ticket->pedidoReferencia;
        $isBatchReference = DB::table('cotizacion')->where('batch_id', $ref)->exists();
        $isQuoteReference = $isBatchReference
            || DB::table('cotizacion')->where('nroCotizacion', $ref)->exists();
        $operationCode = trim((string) ($tipoOp->nomenclatura ?? ''));
        $operationDetail = mb_strtolower((string) ($tipoOp->detalle ?? ''));
        $isLegacyQuoteOperation = $operationCode === 'CT'
            || mb_strpos($operationDetail, 'cotizaci') !== false;
        $isNewOrderQuoteOperation = (
            $operationCode === 'NI'
            || mb_strpos($operationDetail, 'nuevo ingreso') !== false
        ) && $isQuoteReference;

        if (! $isLegacyQuoteOperation && ! $isNewOrderQuoteOperation) {
            return null;
        }

        // --- 1. Obtener cotizaciones y equipamiento ---
        $cotizacionesQuery = DB::table('cotizacion as c')
            ->leftJoin('cliente as cli', 'c.cliente_idcliente', '=', 'cli.idcliente')
            ->select('c.*', 'cli.razonSocial', 'cli.nombreComercial', 'cli.idcliente');

        $cotizaciones = $isBatchReference
            ? $cotizacionesQuery->where('c.batch_id', $ref)->get()
            : $cotizacionesQuery->where('c.nroCotizacion', $ref)->get();

        $cotizaciones = $cotizaciones->map(function ($cotizacion) {
            $clienteData = $this->resolveClienteData($cotizacion);
            $cotizacion->nombre_cliente = $clienteData['nombre_cliente'];
            $cotizacion->doc_cliente = $clienteData['doc_cliente'];

            return $cotizacion;
        });

        $nros       = $cotizaciones->pluck('nroCotizacion')->toArray();
        $primeraCot = $cotizaciones->first();

        $equipamiento = DB::table('detallecotizacion as d')
            ->join('almacen as a', 'd.almacen_idalmacen', '=', 'a.idalmacen')
            ->join('tipoelemento as te', 'a.tipoElemento_idtipoElemento', '=', 'te.idtipoElemento')
            ->whereIn('d.cotizacion_nroCotizacion', $nros)
            ->whereIn(DB::raw("LOWER(TRIM(COALESCE(a.usaRedMovil, '')))"), ['s', 'si', 'sí', '1', 'y', 'yes'])
            ->whereRaw("LOWER(TRIM(te.nombre)) NOT LIKE ?", ['%plan%'])
            ->whereRaw("LOWER(TRIM(te.nombre)) NOT LIKE ?", ['%servicio%'])
            ->select('d.*', 'a.detalle as producto', 'a.cantidadDisponible', 'te.nombre as tipo_nombre')
            ->get();

        $servicios = DB::table('detallecotizacion as d')
            ->join('almacen as a', 'd.almacen_idalmacen', '=', 'a.idalmacen')
            ->join('tipoelemento as te', 'a.tipoElemento_idtipoElemento', '=', 'te.idtipoElemento')
            ->leftJoin('cotizacion as c', 'd.cotizacion_nroCotizacion', '=', 'c.nroCotizacion')
            ->whereIn('d.cotizacion_nroCotizacion', $nros)
            ->where(function ($query) {
                $query->whereNotIn(
                    DB::raw("LOWER(TRIM(COALESCE(a.usaRedMovil, '')))"),
                    ['s', 'si', 'sí', '1', 'y', 'yes']
                )
                    ->orWhereRaw("LOWER(TRIM(te.nombre)) LIKE ?", ['%plan%'])
                    ->orWhereRaw("LOWER(TRIM(te.nombre)) LIKE ?", ['%servicio%']);
            })
            ->select(
                'd.*',
                'a.detalle as producto',
                'a.periodo as periodo',
                'a.usaRedMovil',
                'te.nombre as tipo_nombre',
                'd.precioUnitario',
                'c.moneda_idmoneda as cotizacion_moneda_id'
            )
            ->get();

        // --- 2. Obtener tipoPedido CT ---
        $tipoPedido   = DB::table('tipopedido')
            ->where('nomenclatura', 'CT')
            ->orWhere('detalle', 'like', '%Cotizaci%')
            ->first();
        $tipoPedidoId = $tipoPedido ? (int) $tipoPedido->idtipoPedido : 1;

        // --- 3. Obtener id del personal emisor y el nombre visible del usuario ---
        $emisorUsuario = $tempData['personalEmisor'] ?? $currentUser;
        $emisorUsuarioRow = DB::table('usuario')
            ->where('usuario', $emisorUsuario)
            ->first();
        $emisorPersonal = null;
        if ($emisorUsuarioRow && !empty($emisorUsuarioRow->personal_dniPersonal)) {
            $emisorPersonal = DB::table('personal')
                ->where('dniPersonal', $emisorUsuarioRow->personal_dniPersonal)
                ->first();
        }
        $emisorId = $emisorPersonal ? (int) ($emisorPersonal->idpersonal ?? null) : null;
        $emisorLabel = trim((string) (($emisorPersonal->nombre ?? '') . ' ' . ($emisorPersonal->apellido ?? '')));
        if ($emisorLabel === '') {
            $emisorLabel = $emisorUsuario;
        }

        // --- 4. Crear el Pedido ---
        $idPedido = trim((string) ($existingOrderId ?? $tempData['persisted_pedido_id'] ?? ''));
        $documentoReferencia = is_array($nros) ? implode(',', array_slice($nros, 0, 15)) : ($nros[0] ?? null);
        if ($documentoReferencia !== null && mb_strlen($documentoReferencia) > 15) {
            $documentoReferencia = null;
        }

        if ($idPedido === '' || !DB::table('pedido')->where('idpedido', $idPedido)->exists()) {
            $idPedido = strtoupper(substr(uniqid('PED-'), 0, 15));
            DB::table('pedido')->insert([
                'idpedido'               => $idPedido,
                'tipoPedido_idtipoPedido' => $tipoPedidoId,
                'fechaHora'              => now()->format('Y-m-d H:i:s'),
                'emisor'                 => $emisorUsuarioRow ? preg_replace('/\D/', '', (string) ($emisorUsuarioRow->personal_dniPersonal ?? '')) : null,
                'documentoReferencia'    => $documentoReferencia,
                'cliente'                => $primeraCot ? ($primeraCot->nombre_cliente ?? $primeraCot->cliente_idcliente) : null,
                'identificadorCliente'   => $primeraCot ? $primeraCot->cliente_idcliente : null,
                'avanceEntrega'          => 0,
                'estado'                 => '0',
                'comentario'             => mb_substr($tempData['comentario'] ?? '', 0, 100),
            ]);
        }

        // --- 5. Crear DetallePedido y OrdenPedidoAlmacen por cada equipo ---
        $ticketReceptorUsuario = $currentUser;
        $ticketReceptorLabel = $this->resolveUserDisplayNameFromUsername($ticketReceptorUsuario);

        $personalReceptorUsuario = $tempData['personalReceptor'] ?? null;
        $personalReceptorLabel = $personalReceptorUsuario ? $this->resolveUserDisplayNameFromUsername($personalReceptorUsuario) : null;
        $fechaHoraRecepcion = $tempData['fechaHoraRecepcion'] ?? null;

        $planAssignments = isset($tempData['planes']) && is_array($tempData['planes'])
            ? $tempData['planes']
            : $this->buildAutomaticPlanAssignments($equipamiento, $servicios);
        $credentialServiceIds = [];
        foreach ($equipamiento as $item) {
            if ($equipmentUnitKeys !== null) {
                $selectedIndexes = collect($equipmentUnitKeys)
                    ->map(function (string $unitKey) use ($item): ?int {
                        [$detailId, $unitIndex] = array_pad(explode(':', $unitKey, 2), 2, '');
                        return $detailId === (string) $item->iddetalleCotizacion && ctype_digit($unitIndex)
                            ? (int) $unitIndex
                            : null;
                    })
                    ->filter(fn (?int $unitIndex): bool => $unitIndex !== null)
                    ->values()
                    ->all();
                if ($selectedIndexes === []) {
                    continue;
                }
                $item->cantidad = count($selectedIndexes);
            }

            $imeisItem  = $tempData['imeis'][$item->iddetalleCotizacion] ?? [];
            $placasItem = $tempData['placas'][$item->iddetalleCotizacion] ?? [];
            $numerosItem = $tempData['numeros'][$item->iddetalleCotizacion] ?? [];

            // Si es un SENSOR y no tiene IMEIs asignados manualmente, autocompletar con los disponibles en almacén
            if (empty($imeisItem) && stripos($item->tipo_nombre ?? '', 'SENSOR') !== false) {
                $sensorImeis = DB::table('elementoalmacen')
                    ->where('dispositivo_iddispositivo', $item->almacen_idalmacen)
                    ->where('estado', 1)
                    ->limit((int) $item->cantidad)
                    ->pluck('imei')
                    ->toArray();
                
                // Si no hay suficientes en almacén, rellenar con un identificador genérico para que de todas formas guarde la orden
                $imeisItem = count($sensorImeis) > 0 ? $sensorImeis : array_fill(0, (int) $item->cantidad, 'SENSOR-SF-' . substr(uniqid(), -6));
            }

            $validImeisCount = 0;
            foreach ($imeisItem as $imei) {
                if (!empty($imei)) {
                    $validImeisCount++;
                }
            }

            $detallePedidoId = DB::table('detallepedido')->insertGetId([
                'pedido_idpedido'   => $idPedido,
                'almacen_idalmacen' => (int) $item->almacen_idalmacen,
                'cantidad'          => (float) $item->cantidad,
                'avanceIndividual'  => $validImeisCount,
                'estadoIndividual'  => '0',
            ]);

            foreach ($imeisItem as $idx => $imei) {
                if (empty($imei)) {
                    continue;
                }

                DB::table('ordenpedidoalmacen')->insert([
                    'personalEmisor'                => $emisorLabel,
                    'personalReceptor'              => $personalReceptorLabel,
                    'detallePedido_iddetallePedido' => (int) $detallePedidoId,
                    'elementoAlmacen_imei'          => $imei,
                    'fechaHoraEntrega'              => now()->format('Y-m-d H:i:s'),
                    'fechaHoraRecepcion'            => $fechaHoraRecepcion,
                    'estado'                        => '0',
                ]);

                // Descontar la cantidad de stock en almacén, tanto para equipo como para sensor.
                DB::table('almacen')
                    ->where('idalmacen', $item->almacen_idalmacen)
                    ->decrement('cantidadDisponible', 1);

                $placa  = $placasItem[$idx] ?? null;
                $numeroTelef = $numerosItem[$idx] ?? null;
                $imeiState = (int) DB::table('elementoalmacen')
                    ->where('imei', $imei)
                    ->value('estado');
                $assignedImeiState = $placa
                    ? ([1 => 6, 2 => 3, 4 => 5][$imeiState] ?? $imeiState)
                    : 0;
                DB::table('elementoalmacen')
                    ->where('imei', $imei)
                    ->update(['estado' => $assignedImeiState]);
                
                // --- 6. Asegurar que el vehículo existe antes de crear el Dispositivo Cliente ---
                if ($placa) {
                    $vehiculoExists = DB::table('vehiculo')
                        ->where('placa', $placa)
                        ->exists();

                    if (!$vehiculoExists) {
                        $vehiculoTemp = collect($tempData['vehiculos'] ?? [])->firstWhere('placa', $placa);
                        if ($vehiculoTemp) {
                            DB::table('vehiculo')->insert([
                                'placa' => $placa,
                                'cliente_idcliente' => $vehiculoTemp['cliente_idcliente'] ?? null,
                                'tipoUnidad_idtable1' => $vehiculoTemp['tipoUnidad_idtable1'] ?? null,
                                'anio' => $vehiculoTemp['anio'] ?? null,
                                'color' => $vehiculoTemp['color'] ?? null,
                                'marca' => $vehiculoTemp['marca'] ?? null,
                                'modelo' => $vehiculoTemp['modelo'] ?? null,
                                'tracto' => $vehiculoTemp['tracto'] ?? null,
                            ]);
                        }
                    }

                    $vehiculoTemp = collect($tempData['vehiculos'] ?? [])->firstWhere('placa', $placa);
                    $modeloDispositivo = null;
                    $marcaDispositivo = null;

                    if (!empty($item->almacen_idalmacen)) {
                        $almacenItem = DB::table('almacen')->where('idalmacen', $item->almacen_idalmacen)->first();
                        if ($almacenItem && !empty($almacenItem->modelo_idmodelo)) {
                            $modeloRow = DB::table('modelo as mo')
                                ->leftJoin('marca as ma', 'mo.marca_idmarca', '=', 'ma.idmarca')
                                ->where('mo.idmodelo', $almacenItem->modelo_idmodelo)
                                ->select('mo.nombreModelo', 'ma.nombreMarca as marcaNombre')
                                ->first();

                            if ($modeloRow) {
                                $modeloDispositivo = trim((string) ($modeloRow->nombreModelo ?? '')) ?: null;
                                $marcaDispositivo = trim((string) ($modeloRow->marcaNombre ?? '')) ?: null;

                                if ($marcaDispositivo !== null) {
                                    $marcaDispositivo = mb_substr($marcaDispositivo, 0, 50);
                                }
                                if ($modeloDispositivo !== null) {
                                    $modeloDispositivo = mb_substr($modeloDispositivo, 0, 100);
                                }
                            }
                        }
                    }

                    DB::table('dispositivocliente')->updateOrInsert(
                        ['iddispositivoCliente' => $imei],
                        [
                            'vehiculo_placa' => $placa,
                            'marcaDispositivo' => $marcaDispositivo,
                            'modeloDispositivo' => $modeloDispositivo,
                            'fechaInstalacion' => now()->format('Y-m-d H:i:s'),
                            'estado' => '1'
                        ]
                    );
                    
                    if ($numeroTelef) {
                        DB::table('detnumerosdispositivo')->insert([
                            'dispositivoCliente_iddispositivoCliente' => $imei,
                            'numeroTelefonico_numeroTelefonico' => $numeroTelef,
                            'fechaAsignacion' => now()->format('Y-m-d H:i:s')
                        ]);

                        DB::table('numerotelefonico')
                            ->where('numeroTelefonico', $numeroTelef)
                            ->where('estado', '!=', '0')
                            ->update(['estado' => '3']);

                        $activeSimPair = DB::table('detallesimcard')
                            ->where('numeroTelefonico_numeroTelefonico', $numeroTelef)
                            ->where('estado', '0')
                            ->first();
                        if ($activeSimPair) {
                            DB::table('simcard')
                                ->where('idsimCard', $activeSimPair->simCard_idsimCard)
                                ->where('estado', '!=', '0')
                                ->update(['estado' => '3']);
                        }
                    }
                }

                // --- 7. Crear ServicioCliente solo para servicios con periodo ---
                $planesArray = $planAssignments[$item->iddetalleCotizacion][$idx] ?? [];

                if ($placa && $primeraCot && !empty($planesArray)) {
                    if (!is_array($planesArray)) {
                        $planesArray = [$planesArray];
                    }

                    foreach ($planesArray as $pIdVal) {
                        $pId = explode('_', (string) $pIdVal)[0];
                        $planItem = $pId !== ''
                            ? $servicios->firstWhere('iddetalleCotizacion', $pId)
                            : null;
                        $periodMonths = \App\Support\ServicePeriod::months($planItem->periodo ?? null);
                        if (!$planItem || $periodMonths === null) {
                            continue;
                        }

                        $serviceStart = now();
                        $serviceData = [
                            'cliente_idcliente' => $primeraCot->cliente_idcliente,
                            'vehiculo_placa'    => $placa,
                            'almacen_idalmacen' => (int) ($planItem->almacen_idalmacen ?? $item->almacen_idalmacen),
                            'fechaInicio'       => $serviceStart->format('Y-m-d H:i:s'),
                            'fecheVencimiento'  => \App\Support\ServicePeriod::addToDate(
                                $serviceStart->toDateString(),
                                $periodMonths
                            )->format('Y-m-d'),
                            'monto'             => (float) ($planItem->precioUnitario ?? 0),
                            'moneda_idmoneda'   => $planItem->cotizacion_moneda_id
                                ?? $primeraCot->moneda_idmoneda
                                ?? 1,
                            'estado'            => 'activo',
                            'docReferencia'     => null,
                        ];
                        $serviceId = DB::table('serviciocliente')->insertGetId($serviceData);
                        $credentialServiceIds[(string) $pId] ??= (int) $serviceId;
                        $this->createServiceDeviceDetail($serviceId, (string) $placa, (string) $imei);

                        DB::table('historial_servicio')->insert([
                            'usuario_usuario' => $currentUser,
                            'serv_usuario' => $currentUser,
                            'servicioCliente_idservicioCliente' => $serviceId,
                            'fecha_accion' => $serviceStart->format('Y-m-d H:i:s'),
                            'motivo' => 'Creacion',
                            'descripcion' => trim((string) data_get($tempData, 'comentarios.3', '')),
                            'doc_referencia' => null,
                            'dispositivo' => $imei,
                            'numerotelefono' => $numeroTelef ?: null,
                        ]);

                        $cxcService = app(CxcService::class);
                        $serviceCxcId = $cxcService->crearCobroDesdeServicio(array_merge($serviceData, [
                            'idservicioCliente' => $serviceId,
                        ]));
                        $quotationId = trim((string) ($planItem->cotizacion_nroCotizacion ?? ''));
                        if ($quotationId !== '') {
                            $cxcService->aplicarPagoCotizacionAlServicio(
                                $serviceCxcId,
                                (int) $serviceId,
                                $quotationId,
                                $currentUser
                            );
                        }
                    }
                }
            }
        }

        $temporaryCredentials = $tempData['credenciales'] ?? [];
        if (is_array($temporaryCredentials) && $temporaryCredentials !== []) {
            // The client screen defaults to the latest ID, so reverse insertion selects the first plan.
            foreach (array_reverse($temporaryCredentials, true) as $detailId => $credential) {
                $detailId = (string) $detailId;
                if (!isset($credentialServiceIds[$detailId])) {
                    continue;
                }
                if (!is_array($credential)
                    || trim((string) ($credential['usuario'] ?? '')) === ''
                    || trim((string) ($credential['clave'] ?? '')) === ''
                    || empty($credential['fechaCreacion'])) {
                    throw new \RuntimeException('Faltan datos obligatorios para guardar una credencial del cliente.');
                }

                $credentialAlreadySaved = DB::table('credenciales')
                    ->where('servicioCliente_idservicioCliente', $credentialServiceIds[$detailId])
                    ->exists();
                if ($credentialAlreadySaved) {
                    continue;
                }

                DB::table('credenciales')->insert([
                    'cliente_idcliente' => $primeraCot->cliente_idcliente,
                    'usuario_usuario' => $credential['usuarioUsuario'] ?? $currentUser,
                    'usuario' => $credential['usuario'],
                    'clave' => $credential['clave'],
                    'fechaCreacion' => $credential['fechaCreacion'],
                    'estadoRecepcion' => '0',
                    'servicioCliente_idservicioCliente' => $credentialServiceIds[$detailId],
                ]);
            }
        }

        $componentAssignments = $this->buildComponentAssignments(
            $equipamiento,
            $servicios,
            $planAssignments
        );
        $this->persistComponentDevices($componentAssignments, $tempData);

        // --- 7. Actualizar estado de ticket y receptor ---
        if (!empty($ticket->idticket)) {
            DB::table('ticket')
                ->where('idticket', $ticket->idticket)
                ->update(['usuarioReceptor' => $ticketReceptorLabel]);
        }

        if ($updateQuoteStatuses) {
            $this->finalizeTicketQuoteStatuses($ref, $publishEvent);
        }

        return $idPedido;
    }

    public function finalizeTicketQuoteStatuses(string $reference, callable $publishEvent): void
    {
        $ref = trim($reference);
        if ($ref === '') {
            return;
        }

        // --- Update quote state only once the ticket itself is finalized. ---
        $isBatchReference = DB::table('cotizacion')->where('batch_id', $ref)->exists();
        if ($isBatchReference) {
            $cotizacionesToUpdate = DB::table('cotizacion')->where('batch_id', $ref)->get(['nroCotizacion', 'estado']);
            
            foreach ($cotizacionesToUpdate as $cotizacion) {
                $estadoAnterior = $cotizacion->estado;
                $nuevoEstado = ($estadoAnterior === \App\Services\CotizacionService::STATE_APROBADO_SP) 
                    ? \App\Services\CotizacionService::STATE_EJECUTADO_SP 
                    : \App\Services\CotizacionService::STATE_FINALIZADO;

                DB::table('cotizacion')->where('nroCotizacion', $cotizacion->nroCotizacion)->update(['estado' => $nuevoEstado]);
                ($publishEvent)('ventas.cotizaciones', (string) $cotizacion->nroCotizacion, 'updated', ['estado' => $nuevoEstado]);
            }
        } else {
            $cotizacion = DB::table('cotizacion')->where('nroCotizacion', $ref)->first(['estado']);
            if ($cotizacion) {
                $estadoAnterior = $cotizacion->estado;
                $nuevoEstado = ($estadoAnterior === \App\Services\CotizacionService::STATE_APROBADO_SP) 
                    ? \App\Services\CotizacionService::STATE_EJECUTADO_SP 
                    : \App\Services\CotizacionService::STATE_FINALIZADO;

                DB::table('cotizacion')->where('nroCotizacion', $ref)->update(['estado' => $nuevoEstado]);
                ($publishEvent)('ventas.cotizaciones', (string) $ref, 'updated', ['estado' => $nuevoEstado]);
            }
        }
    }

    private function buildAutomaticPlanAssignments(iterable $equipamiento, iterable $servicios): array
    {
        $equipoSlots = [];
        foreach ($equipamiento as $item) {
            for ($index = 0; $index < (int) $item->cantidad; $index++) {
                $equipoSlots[] = [(string) $item->iddetalleCotizacion, $index];
            }
        }

        $assignments = [];
        if ($equipoSlots === []) {
            return $assignments;
        }

        $planUnitIndex = 0;
        foreach ($servicios as $servicio) {
            for ($index = 1; $index <= (int) $servicio->cantidad; $index++) {
                [$detailId, $equipmentIndex] = $equipoSlots[$planUnitIndex % count($equipoSlots)];
                $assignments[$detailId][$equipmentIndex][] = $servicio->iddetalleCotizacion . '_' . $index;
                $planUnitIndex++;
            }
        }

        return $assignments;
    }

    /**
     * Returns one credential row for each distinct assigned plan product.
     *
     * @return array<int, array{detailId:string,label:string}>
     */
    private function buildCredentialServices(iterable $servicios, array $assignments): array
    {
        $servicesById = collect($servicios)->keyBy(fn ($service) => (string) $service->iddetalleCotizacion);
        $credentialServices = [];
        $seenLabels = [];

        foreach ($assignments as $equipmentAssignments) {
            foreach (is_array($equipmentAssignments) ? $equipmentAssignments : [] as $selectedItems) {
                foreach (is_array($selectedItems) ? $selectedItems : [] as $selectedId) {
                    [$detailId] = array_pad(explode('_', (string) $selectedId, 2), 2, '');
                    $service = $servicesById->get($detailId);
                    if (!$service
                        || !str_contains(mb_strtolower((string) ($service->tipo_nombre ?? ''), 'UTF-8'), 'plan')) {
                        continue;
                    }

                    $period = \App\Support\ServicePeriod::label($service->periodo ?? null);
                    $label = (string) $service->producto . ($period !== '' ? ' - ' . $period : '');
                    $labelKey = mb_strtolower(trim($label), 'UTF-8');
                    if ($labelKey === '' || isset($seenLabels[$labelKey])) {
                        continue;
                    }

                    $seenLabels[$labelKey] = true;
                    $credentialServices[] = [
                        'detailId' => (string) $detailId,
                        'label' => $label,
                        'platform' => trim((string) ($service->plataforma ?? '')) ?: 'No especificada',
                    ];
                }
            }
        }

        return $credentialServices;
    }

    private function buildComponentAssignments(iterable $equipamiento, iterable $servicios, array $assignments): array
    {
        $componentsByCategory = ['products' => [], 'sensors' => [], 'accessories' => []];
        $serviceItems = collect($servicios)->keyBy(fn($service) => (string) $service->iddetalleCotizacion);
        $seen = [];
        $positions = [];

        foreach ($equipamiento as $equipment) {
            $equipmentId = (string) $equipment->iddetalleCotizacion;
            foreach ($assignments[$equipmentId] ?? [] as $equipmentIndex => $assignedItems) {
                foreach (is_array($assignedItems) ? $assignedItems : [] as $assignedId) {
                    [$serviceId, $unitIndex] = array_pad(explode('_', (string) $assignedId, 2), 2, '');
                    $service = $serviceItems->get($serviceId);
                    if (!$service || !is_numeric($unitIndex)) {
                        continue;
                    }

                    $category = \App\Support\TicketAssignmentCategory::forService(
                        $service->tipo_nombre ?? null,
                        $service->usaRedMovil ?? null
                    );
                    if (!\in_array($category, ['producto', 'sensor', 'accesorio'], true)) {
                        continue;
                    }

                    $componentKey = $serviceId . '_' . (int) $unitIndex;
                    if (isset($seen[$componentKey])) {
                        continue;
                    }
                    $seen[$componentKey] = true;

                    $bucket = $category === 'producto'
                        ? 'products'
                        : ($category === 'sensor' ? 'sensors' : 'accessories');
                    $equipmentSlot = $equipmentId . '_' . (int) $equipmentIndex;
                    $positions[$equipmentSlot][$category] = ($positions[$equipmentSlot][$category] ?? 0) + 1;
                    $componentsByCategory[$bucket][] = [
                        'key' => $componentKey,
                        'detailId' => $serviceId,
                        'unitIndex' => (int) $unitIndex,
                        'equipmentDetailId' => $equipmentId,
                        'equipmentIndex' => (int) $equipmentIndex,
                        'position' => $positions[$equipmentSlot][$category],
                        'producto' => (string) $service->producto,
                        'tipo_nombre' => (string) $service->tipo_nombre,
                        'almacen_idalmacen' => (int) $service->almacen_idalmacen,
                        'category' => $category === 'producto'
                            ? 'product'
                            : ($category === 'sensor' ? 'sensor' : 'accessory'),
                    ];
                }
            }
        }

        return $componentsByCategory;
    }

    private function persistComponentDevices(array $componentAssignments, array $tempData): void
    {
        foreach (array_merge(
            $componentAssignments['products'],
            $componentAssignments['sensors'],
            $componentAssignments['accessories']
        ) as $component) {
            $detailId = (string) $component['detailId'];
            $unitIndex = (string) $component['unitIndex'];
            $equipmentDetailId = (string) $component['equipmentDetailId'];
            $equipmentIndex = (string) $component['equipmentIndex'];
            $imei = trim((string) ($tempData['component_imeis'][$detailId][$unitIndex] ?? ''));
            $plate = trim((string) ($tempData['placas'][$equipmentDetailId][$equipmentIndex] ?? ''));
            $warehouseId = (int) $component['almacen_idalmacen'];

            if ($imei === '' || $plate === '') {
                continue;
            }

            if (!DB::table('vehiculo')->where('placa', $plate)->exists()) {
                throw new \RuntimeException(
                    "No se encontró el vehículo {$plate} para vincular el dispositivo {$imei}."
                );
            }

            $deviceModel = DB::table('almacen as a')
                ->leftJoin('modelo as mo', 'mo.idmodelo', '=', 'a.modelo_idmodelo')
                ->leftJoin('marca as ma', 'ma.idmarca', '=', 'mo.marca_idmarca')
                ->where('a.idalmacen', $warehouseId)
                ->select('mo.nombreModelo', 'ma.nombreMarca')
                ->first();

            $brand = trim((string) ($deviceModel->nombreMarca ?? ''));
            $model = trim((string) ($deviceModel->nombreModelo ?? ''));

            DB::table('dispositivocliente')->updateOrInsert(
                ['iddispositivoCliente' => $imei],
                [
                    'vehiculo_placa' => $plate,
                    'marcaDispositivo' => $brand !== '' ? mb_substr($brand, 0, 50) : null,
                    'modeloDispositivo' => $model !== '' ? mb_substr($model, 0, 100) : null,
                    'fechaInstalacion' => now()->format('Y-m-d H:i:s'),
                    'estado' => '1',
                ]
            );
        }
    }

    private function createServiceDeviceDetail(int $serviceId, string $placa, string $imei): void
    {
        DB::table('detalle_serviciodispositivo')->insert([
            'servicioCliente_idservicioCliente' => $serviceId,
            'vehiculo_placa' => $placa,
            'dispositivoCliente_iddispositivoCliente' => $imei,
            'fecha' => now()->format('Y-m-d H:i:s'),
            'observacion' => null,
            'estado' => 1,
        ]);
    }

    // =========================================================================
    // ADVANCE — PERSISTIR DATOS TEMPORALES EN BD POR VISTA
    // =========================================================================

    public function ensureOperationForCompletedVista1(int $ticketId): ?int
    {
        return DB::transaction(function () use ($ticketId): ?int {
            $ticket = DB::table('ticket')
                ->where('idticket', $ticketId)
                ->lockForUpdate()
                ->first(['idticket', 'pedidoReferencia', 'temp_data']);

            if (!$ticket) {
                throw new \RuntimeException('No se encontró la gestión para crear su operación.');
            }

            $vista1HasProgress = DB::table('historialflujo')
                ->where('ticket_idticket', $ticketId)
                ->where('vista_idvista', 1)
                ->where(function ($query): void {
                    $query->whereIn('resultado', ['completado', 'finalizado'])
                        ->orWhere(function ($partialQuery): void {
                            $partialQuery
                                ->where('resultado', 'pendiente')
                                ->where('detalle', 'like', 'Avance parcial:%');
                        });
                })
                ->exists();

            if (!$vista1HasProgress) {
                return null;
            }

            $operationDetail = $this->operationDetailSummary($ticket);
            $existingOperation = DB::table('operacion')
                ->where('ticket_idticket', $ticketId)
                ->first(['idoperacion', 'detalle']);

            if ($existingOperation) {
                if ($operationDetail !== null && $operationDetail !== (string) ($existingOperation->detalle ?? '')) {
                    DB::table('operacion')
                        ->where('idoperacion', $existingOperation->idoperacion)
                        ->update(['detalle' => $operationDetail]);
                }

                return (int) $existingOperation->idoperacion;
            }

            $pedidoReferencia = trim((string) ($ticket->pedidoReferencia ?? ''));
            if ($pedidoReferencia === '' || mb_strlen($pedidoReferencia) > 15) {
                $pedidoReferencia = null;
            }

            return (int) DB::table('operacion')->insertGetId([
                'ticket_idticket' => $ticketId,
                'pedidoReferencia' => $pedidoReferencia,
                'coordinador' => null,
                'fechaHoraInicio' => null,
                'fechaHoraFin' => null,
                'estado' => '0',
                'detalle' => $operationDetail,
            ]);
        });
    }

    private function operationDetailSummary(object $ticket): ?string
    {
        $reference = trim((string) ($ticket->pedidoReferencia ?? ''));
        $clientName = '';

        if ($reference !== '') {
            $clientName = (string) (DB::table('cotizacion as quote')
                ->leftJoin('cliente as client', 'client.idcliente', '=', 'quote.cliente_idcliente')
                ->where(function ($query) use ($reference): void {
                    $query->where('quote.nroCotizacion', $reference)
                        ->orWhere('quote.batch_id', $reference);
                })
                ->orderBy('quote.nroCotizacion')
                ->get([
                    'client.razonSocial',
                    'client.nombreComercial',
                    'quote.cliente_idcliente',
                ])
                ->map(fn (object $quote): string => trim((string) (
                    $quote->razonSocial
                    ?: $quote->nombreComercial
                    ?: $quote->cliente_idcliente
                    ?: ''
                )))
                ->first(fn (string $name): bool => $name !== '') ?? '');
        }

        $tempData = json_decode((string) ($ticket->temp_data ?? ''), true);
        $plates = collect(is_array($tempData) ? ($tempData['placas'] ?? []) : [])
            ->flatMap(fn ($units) => is_array($units) ? $units : [])
            ->filter(fn ($plate): bool => is_scalar($plate))
            ->map(fn ($plate): string => trim((string) $plate))
            ->filter()
            ->unique(fn (string $plate): string => mb_strtoupper($plate));

        $summary = $clientName;
        foreach ($plates as $plate) {
            $candidate = $summary === '' ? $plate : $summary.', '.$plate;
            if (mb_strlen($candidate) > 200) {
                break;
            }

            $summary = $candidate;
        }

        return $summary !== '' ? $summary : null;
    }

    /**
     * Lee los inputs del request y persiste en la BD los datos relevantes
     * según la vista que se está avanzando.
     *
     * @param  \Illuminate\Http\Request $request
     * @param  int                      $vistaId
     * @param  string                   $sessionKey  Clave de sesión (ticket_temp_{id})
    * @param  int                      $ticketId
    * @param  string                   $currentUser
    * @return array<string,mixed>  El $tempData actualizado
    */
    public function persistTempSession(
        \Illuminate\Http\Request $request,
        int $vistaId,
        string $sessionKey,
        int $ticketId,
        string $currentUser,
        array $editablePartialFields = []
    ): array {
        return DB::transaction(function () use (
            $request,
            $vistaId,
            $ticketId,
            $currentUser,
            $editablePartialFields
        ): array {
            $ticket = DB::table('ticket')
                ->where('idticket', $ticketId)
                ->lockForUpdate()
                ->first(['temp_data']);
            if (!$ticket) {
                throw new \RuntimeException('No se encontró el ticket para guardar los datos temporales.');
            }

            $decodedTempData = json_decode((string) ($ticket->temp_data ?? ''), true);
            $tempData = is_array($decodedTempData) ? $decodedTempData : [];

            $persistedUnitKeys = array_fill_keys(array_keys((array) ($tempData['persisted_units'] ?? [])), true);
            $preserveExisting = in_array($request->input('action'), ['partial_save', 'save_progress'], true);
            $previousOperators = is_array($tempData['operadores'] ?? null)
                ? $tempData['operadores']
                : [];

            foreach (['imeis', 'component_imeis', 'placas', 'numeros', 'operadores', 'planes'] as $field) {
                if ($vistaId === 2 && $field === 'placas') {
                    continue;
                }
                if (!$request->has($field) && !($field === 'planes' && $request->has('planes_present'))) {
                    continue;
                }

                $incoming = $request->input($field, []);
                if (!is_array($incoming)) {
                    continue;
                }
                $existing = is_array($tempData[$field] ?? null) ? $tempData[$field] : [];
                $tempData[$field] = $this->mergeTicketAssignmentValues(
                    $existing,
                    $incoming,
                    $field,
                    $tempData,
                    $persistedUnitKeys,
                    $preserveExisting,
                    $preserveExisting && in_array($field, $editablePartialFields, true)
                );
            }

            if ($vistaId === 1 && $request->has('vehiculo_programacion')) {
                $incomingProgramming = $request->input('vehiculo_programacion', []);
                $vehicleProgramming = is_array($tempData['vehiculo_programacion'] ?? null)
                    ? $tempData['vehiculo_programacion']
                    : [];
                $allowProgrammingOverwrite = $request->input('action') !== 'partial_save'
                    || in_array('placas', $editablePartialFields, true);
                if (is_array($incomingProgramming)) {
                    foreach ($incomingProgramming as $equipmentId => $units) {
                        if (!is_array($units)) {
                            continue;
                        }
                        foreach ($units as $unitIndex => $unitData) {
                            if (!is_array($unitData)) {
                                continue;
                            }
                            $unitKey = (string) $equipmentId.':'.(string) $unitIndex;
                            if (isset($persistedUnitKeys[$unitKey])) {
                                continue;
                            }

                            $normalized = [];
                            foreach (['fecha_inicio', 'fecha_fin', 'ubicacion', 'latitud', 'longitud', 'contacto_idcontacto'] as $field) {
                                $value = $unitData[$field] ?? '';
                                $incomingValue = is_scalar($value) ? trim((string) $value) : '';
                                $existingValue = trim((string) (
                                    $vehicleProgramming[(string) $equipmentId][(string) $unitIndex][$field] ?? ''
                                ));
                                $normalized[$field] = !$allowProgrammingOverwrite
                                    && $existingValue !== ''
                                    && $incomingValue !== $existingValue
                                        ? $existingValue
                                        : $incomingValue;
                            }
                            $hasOverrides = collect($normalized)
                                ->contains(fn (string $value): bool => $value !== '');
                            if ($hasOverrides) {
                                $vehicleProgramming[(string) $equipmentId][(string) $unitIndex] = $normalized;
                            } else {
                                unset($vehicleProgramming[(string) $equipmentId][(string) $unitIndex]);
                                if (empty($vehicleProgramming[(string) $equipmentId])) {
                                    unset($vehicleProgramming[(string) $equipmentId]);
                                }
                            }
                        }
                    }
                }
                $tempData['vehiculo_programacion'] = $vehicleProgramming;
            }

            if ($request->has('comentario')
                && $request->input('action') !== 'back_to_2'
                && ($request->input('action') !== 'save_progress'
                    || trim((string) $request->input('comentario')) !== '')
                && ($request->input('action') !== 'partial_save'
                    || trim((string) $request->input('comentario')) !== '')) {
                if ($vistaId === 1) {
                    $tempData['comentario_vista1'] = trim((string) $request->input('comentario'));
                }

                if ($vistaId === 3) {
                    $tempData['comentario_vista3'] = trim((string) $request->input('comentario'));
                }

                if ($vistaId === 4) {
                    $tempData['comentario_vista4'] = trim((string) $request->input('comentario'));
                }

                $commentNumber = match ($vistaId) {
                    2 => 1,
                    5 => 2,
                    6 => 3,
                    default => null,
                };
                if ($commentNumber !== null) {
                    $comment = trim((string) $request->input('comentario'));
                    $tempData['comentarios'] = is_array($tempData['comentarios'] ?? null)
                        ? $tempData['comentarios']
                        : [];
                    $tempData['comentarios'][$commentNumber] = $comment;
                    if ($commentNumber === 1) {
                        $tempData['comentario'] = $comment;
                    }
                }
            }

            if ($request->has('comentario_devolucion') && !in_array($request->input('action'), ['partial_save', 'save_progress'], true)) {
                $tempData['comentario_devolucion'] = trim((string) $request->input('comentario_devolucion'));
            }

            if (in_array($vistaId, [1, 2], true) && $request->has('operadores')) {
                $selectedOperators = $request->input('operadores', []);
                $selectedOperators = is_array($selectedOperators) ? $selectedOperators : [];

                if ($vistaId === 1) {
                    foreach ($selectedOperators as $detailId => $operatorAssignments) {
                        if (!is_array($operatorAssignments)) {
                            continue;
                        }

                        foreach ($operatorAssignments as $unitIndex => $operatorId) {
                            $previousOperatorId = $previousOperators[$detailId][$unitIndex] ?? '';
                            $unitKey = (string) $detailId . ':' . (string) $unitIndex;
                            $isReturnedUnit = ($tempData['returned_equipment_units'][$unitKey]['status'] ?? '') === 'returned';
                            if ((!$preserveExisting || $isReturnedUnit
                                    || in_array('operadores', $editablePartialFields, true))
                                && !isset($persistedUnitKeys[$unitKey])
                                && (string) $previousOperatorId !== (string) $operatorId) {
                                unset($tempData['numeros'][$detailId][$unitIndex]);
                                if (empty($tempData['numeros'][$detailId])) {
                                    unset($tempData['numeros'][$detailId]);
                                }
                                if (empty($tempData['numeros'])) {
                                    $tempData['numeros'] = [];
                                }
                            }
                        }
                    }
                }
            }

            if ($vistaId === 5
                && $request->has('credenciales')
                && $request->input('action') !== 'save_progress') {
                $isPartialSave = $request->input('action') === 'partial_save';
                $allowCredentialOverwrite = $isPartialSave
                    && in_array('credenciales', $editablePartialFields, true);
                $savedAt = now()->format('Y-m-d H:i:s');
                $existingCredentials = is_array($tempData['credenciales'] ?? null)
                    ? $tempData['credenciales']
                    : [];
                $credentials = $isPartialSave ? $existingCredentials : [];
                foreach ($request->input('credenciales', []) as $detailId => $credential) {
                    if (!is_array($credential)) {
                        continue;
                    }

                    $detailId = (string) $detailId;
                    if (!$isPartialSave) {
                        $credentials[$detailId] = [
                            'usuario' => trim((string) ($credential['usuario'] ?? '')),
                            'clave' => (string) ($credential['clave'] ?? ''),
                            'fechaCreacion' => $savedAt,
                            'usuarioUsuario' => $currentUser,
                        ];
                        continue;
                    }

                    $previous = is_array($existingCredentials[$detailId] ?? null)
                        ? $existingCredentials[$detailId]
                        : [];
                    $incomingUser = trim((string) ($credential['usuario'] ?? ''));
                    $incomingPassword = (string) ($credential['clave'] ?? '');
                    $previousUser = trim((string) ($previous['usuario'] ?? ''));
                    $previousPassword = (string) ($previous['clave'] ?? '');
                    $userChanged = $incomingUser !== ''
                        && ($previousUser === '' || ($allowCredentialOverwrite && $incomingUser !== $previousUser));
                    $passwordChanged = $incomingPassword !== ''
                        && ($previousPassword === '' || ($allowCredentialOverwrite && $incomingPassword !== $previousPassword));

                    if ($userChanged || $passwordChanged) {
                        $credentials[$detailId] = [
                            'usuario' => $userChanged ? $incomingUser : $previousUser,
                            'clave' => $passwordChanged ? $incomingPassword : $previousPassword,
                            'fechaCreacion' => $savedAt,
                            'usuarioUsuario' => $currentUser,
                        ];
                    }
                }
                $tempData['credenciales'] = $credentials;
            }

            if ($request->has('personalReceptor') && !in_array($request->input('action'), ['partial_save', 'save_progress'], true)) {
                $tempData['personalReceptor'] = $request->input('personalReceptor');
            }

            if ($request->has('personalEmisor') && !in_array($request->input('action'), ['partial_save', 'save_progress'], true)) {
                $tempData['personalEmisor'] = $request->input('personalEmisor');
            }

            if ($request->has('row_completion_present')
                && in_array($request->input('action'), ['save_progress', 'complete', 'confirm', 'next', 'save', 'finish', 'edit_save', 'partial_save'], true)) {
                $tempData['row_completion'] = is_array($tempData['row_completion'] ?? null)
                    ? $tempData['row_completion']
                    : [];
                $tempData['row_completion_saved'] = is_array($tempData['row_completion_saved'] ?? null)
                    ? $tempData['row_completion_saved']
                    : [];
                $tempData['row_completion_users'] = is_array($tempData['row_completion_users'] ?? null)
                    ? $tempData['row_completion_users']
                    : [];
                $selectedRows = $request->input("row_completion.{$vistaId}", []);
                $tempData['row_completion'][$vistaId] = is_array($selectedRows)
                    ? array_values(array_unique(array_map('strval', $selectedRows)))
                    : [];
                $tempData['row_completion_saved'][$vistaId] = true;
                $tempData['row_completion_users'][$vistaId] = $currentUser;

                if ($vistaId === 2) {
                    $tempData['returned_equipment_units'] = is_array($tempData['returned_equipment_units'] ?? null)
                        ? $tempData['returned_equipment_units']
                        : [];
                    foreach ($tempData['row_completion'][$vistaId] as $unitKey) {
                        $unitKey = (string) $unitKey;
                        if (($tempData['returned_equipment_units'][$unitKey]['status'] ?? '') === 'returned') {
                            $tempData['returned_equipment_units'][$unitKey]['status'] = 'reingresado';
                            $tempData['returned_equipment_units'][$unitKey]['reentered_at'] = now()->format('Y-m-d H:i:s');
                        }
                    }
                }
            }

            if ($vistaId === 1) {
                if (!in_array($request->input('action'), ['partial_save', 'save_progress'], true)) {
                    $tempData['cliente_nuevo'] = $request->boolean('cliente_nuevo');
                    if (!$tempData['cliente_nuevo']) {
                        $tempData['credenciales'] = [];
                    }
                    $tempData['personalEmisor'] = $currentUser;
                }
                if ($request->has('referencia_cliente')) {
                    $reference = $request->input('referencia_cliente', []);
                    $existingReference = is_array($tempData['referencia_cliente'] ?? null)
                        ? $tempData['referencia_cliente']
                        : [];
                    $preserveExistingReference = in_array($request->input('action'), ['partial_save', 'save_progress'], true);
                    $tempData['referencia_cliente'] = [];
                    foreach (['fecha_inicio', 'fecha_fin', 'ubicacion', 'latitud', 'longitud'] as $referenceKey) {
                        $value = trim((string) ($reference[$referenceKey] ?? ''));
                        $tempData['referencia_cliente'][$referenceKey] = $preserveExistingReference && $value === ''
                            ? (string) ($existingReference[$referenceKey] ?? '')
                            : $value;
                    }
                }
            }

            if ($vistaId === 2 && !in_array($request->input('action'), ['partial_save', 'save_progress'], true)) {
                $tempData['personalReceptor'] = $currentUser;
                if (!isset($tempData['fechaHoraRecepcion'])) {
                    $tempData['fechaHoraRecepcion'] = now()->format('Y-m-d H:i:s');
                }
            }

            DB::table('ticket')
                ->where('idticket', $ticketId)
                ->update(['temp_data' => json_encode($tempData, JSON_UNESCAPED_UNICODE)]);

            return $tempData;
        });
    }

    /**
     * @param  iterable<object>  $previousRules
     * @return array<int,array{name:string,comment:string}>
     */
    public function previousViewComments(array $tempData, iterable $previousRules): array
    {
        $commentKeysByView = [
            1 => ['comentario_vista1'],
            2 => ['comentario_vista2', 'comentarios.1', 'comentario'],
            3 => ['comentario_vista3'],
            4 => ['comentario_vista4'],
            5 => ['comentario_vista5', 'comentarios.2'],
            6 => ['comentario_vista6', 'comentarios.3'],
            7 => ['comentario_vista7', 'comentarios.4'],
        ];
        $previousComments = [];

        foreach ($previousRules as $rule) {
            $viewId = (int) ($rule->vista_idvista ?? 0);
            $viewName = trim((string) ($rule->vista_nombre ?? ''));
            if ($viewName === '') {
                continue;
            }

            foreach ($commentKeysByView[$viewId] ?? [] as $commentKey) {
                $comment = trim((string) data_get($tempData, $commentKey, ''));
                if ($comment === '') {
                    continue;
                }

                $previousComments[] = [
                    'name' => $viewName,
                    'comment' => $comment,
                ];
                break;
            }
        }

        return $previousComments;
    }

    private function mergeTicketAssignmentValues(
        array $existing,
        array $incoming,
        string $field,
        array $tempData,
        array $persistedUnitKeys,
        bool $preserveExisting,
        bool $allowOverwriteExisting
    ): array {
        $lockedComponents = [];
        if ($field === 'component_imeis') {
            foreach ((array) ($tempData['planes'] ?? []) as $equipmentId => $units) {
                foreach ((array) $units as $unitIndex => $assignments) {
                    if (!isset($persistedUnitKeys[(string) $equipmentId . ':' . (string) $unitIndex])) {
                        continue;
                    }
                    foreach (is_array($assignments) ? $assignments : [$assignments] as $assignment) {
                        [$serviceId, $serviceIndex] = array_pad(explode('_', (string) $assignment, 2), 2, '');
                        if ($serviceId !== '' && $serviceIndex !== '') {
                            $lockedComponents[$serviceId . ':' . $serviceIndex] = true;
                        }
                    }
                }
            }
        }

        if ($field === 'planes' && !$preserveExisting) {
            foreach ($existing as $detailId => $units) {
                foreach ((array) $units as $unitIndex => $_) {
                    if (!isset($persistedUnitKeys[(string) $detailId . ':' . (string) $unitIndex])) {
                        unset($existing[$detailId][$unitIndex]);
                    }
                }

                if (empty($existing[$detailId])) {
                    unset($existing[$detailId]);
                }
            }
        }

        foreach ($incoming as $detailId => $values) {
            if (!is_array($values)) {
                continue;
            }
            foreach ($values as $unitIndex => $value) {
                $unitKey = (string) $detailId . ':' . (string) $unitIndex;
                $isLocked = $field === 'component_imeis'
                    ? isset($lockedComponents[$unitKey])
                    : isset($persistedUnitKeys[$unitKey]);
                if ($isLocked) {
                    continue;
                }

                $previous = $existing[$detailId][$unitIndex] ?? null;
                $isReturnedUnit = ($tempData['returned_equipment_units'][$unitKey]['status'] ?? '') === 'returned';
                if ($preserveExisting
                    && !$allowOverwriteExisting
                    && !$isReturnedUnit
                    && $previous !== null
                    && $previous !== ''
                    && $previous !== []) {
                    continue;
                }
                if ($allowOverwriteExisting
                    && is_scalar($value)
                    && trim((string) $value) === ''
                    && is_scalar($previous)
                    && trim((string) $previous) !== '') {
                    continue;
                }
                $existing[$detailId][$unitIndex] = $value;
            }
        }

        return $existing;
    }

    /**
     * @param  object     $row    Fila decorada del listado
     * @return array{receptor:string,fase_texto:?string,etapa_pendiente:string,etapa_realizada:string,etapa_realizada_usuario:?string}
     */
    public function resolveTicketListDisplayInfo(object $row): array
    {
        $lockUser         = trim((string) ($row->lock_usuario ?? ''));
        $historialUser    = trim((string) ($row->historial_usuario ?? ''));
        $historialResultado = trim((string) ($row->historial_resultado ?? ''));
        $originalReceptor = trim((string) ($row->usuarioReceptor ?? ''));
        $ticketId         = (int) ($row->idticket ?? 0);
        $tipoOperacionId  = (int) ($row->tipo_operacion_id ?? 0);

        $lockUserDisplayName = $lockUser !== '' ? $this->resolveUserDisplayNameFromUsername($lockUser) : '';
        $historialUserDisplayName = $historialUser !== '' ? $this->resolveUserDisplayNameFromUsername($historialUser) : '';

        $receptor = $lockUser !== ''
            ? $lockUserDisplayName
            : ($historialUser !== '' && $historialResultado !== 'creado' ? $historialUserDisplayName : ($originalReceptor !== '' ? $originalReceptor : '-'));

        $faseTexto = null;
        $etapaPendiente = '-';
        $etapaRealizada = '-';
        $etapaRealizadaUsuario = null;
        $historialRow = null;

        if ($ticketId > 0) {
            $historialRow = $this->getLatestHistorialForTicket($ticketId);
            if (!$historialRow && $tipoOperacionId > 0) {
                $historialRow = $this->ensureInitialHistorialForTicket(
                    $ticketId,
                    $tipoOperacionId,
                    (string) ($row->historial_usuario ?? $row->usuarioEmisor ?? $row->lock_usuario ?? '')
                );
            }
        }

        if ($tipoOperacionId > 0) {
            $flujo = DB::table('flujo')
                ->where('tipoOperacion_idtipoOperacion', $tipoOperacionId)
                ->orderBy('idflujo')
                ->first();

            if ($flujo) {
                $reglas = DB::table('flujoregla')
                    ->leftJoin('vista', 'flujoregla.vista_idvista', '=', 'vista.idvista')
                    ->where('flujoregla.flujo_idflujo', (int) $flujo->idflujo)
                    ->where('flujoregla.estado', '1')
                    ->orderBy('flujoregla.orden')
                    ->orderBy('flujoregla.idflujoregla')
                    ->select('flujoregla.*', 'vista.nombre as vista_nombre')
                    ->get();

                if ($reglas->isNotEmpty()) {
                    $latestRuleProgress = DB::table('historialflujo as current_progress')
                        ->joinSub(
                            DB::table('historialflujo')
                                ->select('flujoregla_idflujoregla', DB::raw('MAX(idhistorialflujo) as latest_id'))
                                ->where('ticket_idticket', $ticketId)
                                ->groupBy('flujoregla_idflujoregla'),
                            'latest_progress',
                            'current_progress.idhistorialflujo',
                            '=',
                            'latest_progress.latest_id'
                        )
                        ->where('current_progress.ticket_idticket', $ticketId)
                        ->whereIn('current_progress.flujoregla_idflujoregla', $reglas->pluck('idflujoregla'))
                        ->get([
                            'current_progress.flujoregla_idflujoregla',
                            'current_progress.resultado',
                            'current_progress.detalle',
                            'current_progress.idhistorialflujo',
                            'current_progress.usuario_usuario',
                        ])
                        ->keyBy('flujoregla_idflujoregla');

                    $completedRules = $reglas->filter(function ($rule) use ($latestRuleProgress): bool {
                        $result = $latestRuleProgress->get($rule->idflujoregla)->resultado ?? null;
                        return in_array($result, ['completado', 'finalizado'], true);
                    });
                    $lastActivityRule = $reglas->filter(function ($rule) use ($latestRuleProgress): bool {
                        $ruleProgress = $latestRuleProgress->get($rule->idflujoregla);
                        $result = (string) ($ruleProgress->resultado ?? '');
                        $isCompleted = in_array($result, ['completado', 'finalizado'], true);
                        $isPartial = $result === 'pendiente'
                            && str_starts_with(trim((string) ($ruleProgress->detalle ?? '')), 'Avance parcial:');

                        return $isCompleted || $isPartial;
                    })->sortBy(
                        fn ($rule) => $latestRuleProgress->get($rule->idflujoregla)->idhistorialflujo ?? 0
                    )->last();
                    $progressedRules = $reglas->filter(function ($rule) use ($latestRuleProgress): bool {
                        $ruleProgress = $latestRuleProgress->get($rule->idflujoregla);
                        $result = (string) ($ruleProgress->resultado ?? '');
                        return in_array($result, ['completado', 'finalizado'], true)
                            || ($result === 'pendiente'
                                && str_starts_with(trim((string) ($ruleProgress->detalle ?? '')), 'Avance parcial:'));
                    });
                    $nextPendingRule = $reglas->first(function ($rule) use ($latestRuleProgress): bool {
                        $result = $latestRuleProgress->get($rule->idflujoregla)->resultado ?? null;
                        return !in_array($result, ['completado', 'finalizado'], true);
                    });
                    $latestHistoryRule = $historialRow
                        ? $reglas->firstWhere('idflujoregla', (int) $historialRow->flujoregla_idflujoregla)
                        : null;
                    $latestHistoryDetail = trim((string) ($historialRow->detalle ?? ''));
                    $latestHistoryIsProgress = in_array(
                        (string) ($historialRow->resultado ?? ''),
                        ['completado', 'finalizado'],
                        true
                    ) || ((string) ($historialRow->resultado ?? '') === 'pendiente'
                        && str_starts_with($latestHistoryDetail, 'Avance parcial:'));
                    $lastActivityIndex = false;
                    if ($lastActivityRule
                        && $latestHistoryRule
                        && (int) $latestHistoryRule->idflujoregla === (int) $lastActivityRule->idflujoregla
                        && $latestHistoryIsProgress) {
                        $lastActivityIndex = $reglas->search(
                            fn ($rule) => (int) $rule->idflujoregla === (int) $lastActivityRule->idflujoregla
                        );
                        $nextPendingRule = $lastActivityIndex === false
                            ? $nextPendingRule
                            : $reglas->values()->get($lastActivityIndex + 1);
                    }

                    $progressedCount = $progressedRules->count();
                    if ($lastActivityRule
                        && $latestHistoryRule
                        && (int) $latestHistoryRule->idflujoregla === (int) $lastActivityRule->idflujoregla
                        && $latestHistoryIsProgress) {
                        $progressedCount = $lastActivityIndex + 1;
                    }
                    $faseTexto = 'Avance: ' . $progressedCount . ' de ' . $reglas->count();
                    $etapaRealizada = $lastActivityRule
                        ? (trim((string) ($lastActivityRule->vista_nombre ?? '')) ?: 'Vista ' . $lastActivityRule->vista_idvista)
                        : '-';
                    $lastActivityProgress = $lastActivityRule
                        ? $latestRuleProgress->get($lastActivityRule->idflujoregla)
                        : null;
                    $lastActivityUsername = trim((string) ($lastActivityProgress->usuario_usuario ?? ''));
                    $etapaRealizadaUsuario = $lastActivityUsername !== ''
                        ? $this->resolveUserDisplayNameFromUsername($lastActivityUsername)
                        : null;
                    $etapaPendiente = $nextPendingRule
                        ? (trim((string) ($nextPendingRule->vista_nombre ?? '')) ?: 'Vista ' . $nextPendingRule->vista_idvista)
                        : '-';
                }
            }
        }

        return [
            'receptor'     => $receptor,
            'fase_texto'   => $faseTexto,
            'etapa_pendiente' => $etapaPendiente,
            'etapa_realizada' => $etapaRealizada,
            'etapa_realizada_usuario' => $etapaRealizadaUsuario,
        ];
    }

    public function ensureInitialHistorialForTicket(int $ticketId, int $tipoOperacionId, ?string $usuario = null): ?object
    {
        if ($ticketId <= 0 || $tipoOperacionId <= 0) {
            return null;
        }

        $existingHistorial = $this->getLatestHistorialForTicket($ticketId);
        if ($existingHistorial) {
            return $existingHistorial;
        }

        $flujo = DB::table('flujo')
            ->where('tipoOperacion_idtipoOperacion', $tipoOperacionId)
            ->orderBy('idflujo')
            ->first();

        if (!$flujo) {
            return null;
        }

        $reglas = DB::table('flujoregla')
            ->where('flujo_idflujo', (int) $flujo->idflujo)
            ->where('estado', '1')
            ->orderBy('orden')
            ->orderBy('idflujoregla')
            ->get();

        $firstRule = $reglas->first();
        if (!$firstRule) {
            return null;
        }

        $usuario = trim((string) $usuario);
        if ($usuario === '') {
            $usuario = $this->resolveCurrentAuthUsuario() ?? $this->resolveDefaultUsuario();
        } else {
            $usuario = $this->resolveUsuarioFromFullnameOrDni($usuario);
        }

        DB::table('historialflujo')->insert([
            'flujoregla_idflujoregla' => (int) $firstRule->idflujoregla,
            'ticket_idticket' => $ticketId,
            'usuario_usuario' => $usuario,
            'vista_idvista' => (int) $firstRule->vista_idvista,
            'detalle' => 'Gestión creada',
            'resultado' => 'creado',
            'fechaejecucion' => now()->format('Y-m-d H:i:s'),
        ]);

        return $this->getLatestHistorialForTicket($ticketId);
    }

    private function resolveUsuarioFromFullnameOrDni(string $input): string
    {
        $input = trim($input);
        if ($input === '') {
            return $this->resolveCurrentAuthUsuario() ?? $this->resolveDefaultUsuario();
        }

        $usuarioRow = DB::table('usuario')
            ->where('usuario', $input)
            ->first();

        if ($usuarioRow) {
            return (string) $usuarioRow->usuario;
        }

        $usuarioRow = DB::table('usuario')
            ->where('personal_dniPersonal', $input)
            ->first();

        if ($usuarioRow) {
            return (string) $usuarioRow->usuario;
        }

        $parts = explode(' ', $input);
        if (count($parts) >= 2) {
            $usuarioRow = DB::table('usuario as u')
                ->join('personal as p', 'u.personal_dniPersonal', '=', 'p.dniPersonal')
                ->where(DB::raw("CONCAT(TRIM(p.nombre), ' ', TRIM(p.apellido))"), 'like', '%' . $input . '%')
                ->select('u.usuario')
                ->first();

            if ($usuarioRow) {
                return (string) $usuarioRow->usuario;
            }
        }

        return $this->resolveCurrentAuthUsuario() ?? $this->resolveDefaultUsuario();
    }

    private function resolveCurrentAuthUsuario(): ?string
    {
        $currentUser = trim((string) session('erp_auth.usuario', ''));
        return $currentUser !== '' ? $currentUser : null;
    }

    private function resolveDefaultUsuario(): string
    {
        return (string) DB::table('usuario')->orderBy('usuario')->value('usuario');
    }

    private function getLatestHistorialForTicket(int $ticketId): ?object
    {
        return DB::table('historialflujo')
            ->where('ticket_idticket', $ticketId)
            ->orderByDesc('idhistorialflujo')
            ->first();
    }

    /**
     * Resuelve la regla actual a partir de una colección de reglas y el último historial.
     * Usado internamente por resolveTicketListDisplayInfo.
     */
    private function resolveCurrentRuleFromCollection(?object $historial, Collection $reglas): ?object
    {
        if ($historial && !empty($historial->flujoregla_idflujoregla)) {
            $rule = $reglas->firstWhere('idflujoregla', (int) $historial->flujoregla_idflujoregla);
            if ($rule) {
                return $rule;
            }
        }

        return $reglas->first();
    }

    /**
     * Normaliza un valor de estado a su forma canónica.
     * Copia del helper del controlador para no acoplarse a él.
     */
    private function normalizeEstadoValue(?string $estado): string
    {
        $estado = mb_strtolower(trim((string) $estado));

        return match ($estado) {
            'pendiente', 'nuevo', 'asignado' => 'Pendiente',
            'activo'                         => 'Activo',
            'en proceso', 'en progreso'      => 'En proceso',
            'resuelto', 'cancelado'          => 'Resuelto',
            'anulado'                        => 'Anulado',
            default                          => 'Pendiente',
        };
    }
}
