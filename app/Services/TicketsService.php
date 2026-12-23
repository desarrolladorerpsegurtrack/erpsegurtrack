<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use App\Support\TicketVista6Exclusions;

class TicketsService
{
    public const ACCESSORY_INSTALLATION_OPERATION_ID = 13;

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
            8 => $this->canAdvanceAccessoryInstallation($viewData, $submitted),
            9 => ($viewData['operationFlow'] ?? null) === 'accessory_installation'
                ? (array_key_exists('operation_13_imeis', $submitted)
                    ? $this->accessoryInstallationView9Error(
                        $viewData,
                        is_array($submitted['operation_13_imeis'])
                            ? $submitted['operation_13_imeis']
                            : [],
                        is_array($submitted['operation_13_selected_plates'] ?? null)
                            ? array_map('strval', $submitted['operation_13_selected_plates'])
                            : []
                    ) === null
                    : !empty($viewData['accessoryInstallationDispatchRows']))
                : false,
            10, 11 => ($viewData['operationFlow'] ?? null) === 'accessory_installation'
                && !empty($viewData['accessoryInstallationDispatchRows']),
            12 => ($viewData['operationFlow'] ?? null) === 'accessory_installation'
                && !empty($viewData['accessoryInstallationScheduledRows']),
            13 => ($viewData['operationFlow'] ?? null) === 'accessory_installation'
                && !empty($viewData['accessoryInstallationCanFinalize']),
            3, 4 => $this->completeEquipmentUnitKeys($viewData, $submitted) !== [],
            5 => (!filter_var(
                data_get($viewData, 'tempData.cliente_nuevo', false),
                FILTER_VALIDATE_BOOLEAN
            ) || collect($viewData['credentialServices'] ?? [])->isNotEmpty())
                && $this->completeEquipmentUnitKeys($viewData, $submitted) !== [],
            7 => (empty($viewData['activeEquipmentUnitKeys'])
                    && TicketVista6Exclusions::equipmentUnitKeys((array) ($viewData['tempData'] ?? [])) !== [])
                || ($this->hasCompleteEquipmentAssignments($viewData, ['imeis', 'placas', 'numeros'], $submitted)
                    && $this->hasCompleteComponentAssignments($viewData, $submitted)),
            6 => collect($viewData['programmedAssignments'] ?? [])->isNotEmpty(),
            default => false,
        };
    }

    private function canAdvanceAccessoryInstallation(array $viewData, array $submitted): bool
    {
        return $this->accessoryInstallationAdvanceError($viewData, $submitted) === null;
    }

    public function accessoryInstallationAdvanceError(array $viewData, array $submitted): ?string
    {
        $toString = static fn ($value): string => is_scalar($value) ? trim((string) $value) : '';
        $hasSubmittedAssignments = array_key_exists('assignments', $submitted)
            || array_key_exists('vehicle_plate', $submitted)
            || array_key_exists('selected_items', $submitted);
        if ($hasSubmittedAssignments) {
            $assignments = $submitted['assignments'] ?? [[
                'vehicle_plate' => $submitted['vehicle_plate'] ?? '',
                'ready' => $submitted['ready'] ?? false,
                'selected_items' => $submitted['selected_items'] ?? [],
                'vehicle_programming' => $submitted['vehicle_programming'] ?? [],
            ]];
            if (!is_array($assignments) || $assignments === []) {
                return 'Agrega al menos una fila para asignar los elementos.';
            }
            $processedAssignments = collect($viewData['processedAssignmentRows'] ?? [])
                ->filter(fn ($assignment) => is_array($assignment))
                ->map(fn (array $assignment): array => array_merge($assignment, ['processed' => true, 'ready' => false]))
                ->all();
            $assignments = array_merge($processedAssignments, $assignments);

            $availableVehicles = collect($viewData['existingVehicles'] ?? [])
                ->pluck('placa')
                ->map(fn ($plate) => mb_strtoupper($toString($plate)))
                ->filter();
            $availableItemIds = collect(['plans', 'services', 'sensors', 'accessories'])
                ->flatMap(fn ($category) => collect($viewData[$category] ?? [])->pluck('assignment_key'))
                ->map(fn ($id) => (string) $id)
                ->filter()
                ->unique()
                ->values();
            if ($availableItemIds->isEmpty()) {
                return 'La cotización no tiene elementos disponibles para asignar.';
            }

            $assignedItemIds = [];
            $assignedPlates = [];
            $hasUnassignedItems = false;
            $hasRepeatedItems = false;
            $hasInvalidPlate = false;
            $hasDuplicatePlate = false;
            $hasReadyRow = false;
            $hasEmptyRow = false;

            foreach ($assignments as $assignment) {
                if (!is_array($assignment)) {
                    return 'Una de las filas de asignación no es válida.';
                }

                $hasReadyRow = $hasReadyRow
                    || (empty($assignment['processed'])
                        && is_scalar($assignment['ready'] ?? null)
                        && filter_var($assignment['ready'] ?? false, FILTER_VALIDATE_BOOLEAN));

                $plate = mb_strtoupper($toString($assignment['vehicle_plate'] ?? ''));
                if ($plate === '' || !$availableVehicles->contains($plate)) {
                    $hasInvalidPlate = true;
                } elseif (isset($assignedPlates[$plate])) {
                    $hasDuplicatePlate = true;
                } else {
                    $assignedPlates[$plate] = true;
                }

                $rawSelectedValues = is_array($assignment['selected_items'] ?? null)
                    ? $assignment['selected_items']
                    : [];
                if (collect($rawSelectedValues)->contains(fn ($id) => !is_scalar($id))) {
                    return 'La selección de elementos contiene datos no válidos.';
                }
                $rawSelectedItemIds = collect($rawSelectedValues)
                    ->map(fn ($id) => $toString($id))
                    ->filter()
                    ->values();
                if ($rawSelectedItemIds->count() !== $rawSelectedItemIds->unique()->count()) {
                    $hasRepeatedItems = true;
                }
                $selectedItemIds = $rawSelectedItemIds
                    ->unique()
                    ->values();
                if ($selectedItemIds->isEmpty()) {
                    $hasEmptyRow = true;
                }
                foreach ($selectedItemIds as $id) {
                    if (isset($assignedItemIds[$id])) {
                        $hasRepeatedItems = true;
                    }
                    $assignedItemIds[$id] = true;
                }
                if (empty($assignment['processed'])
                    && $selectedItemIds->diff($availableItemIds)->isNotEmpty()) {
                    return 'Hay elementos seleccionados que no pertenecen a esta cotización.';
                }
            }

            if ($hasInvalidPlate) {
                return 'Selecciona una placa válida para cada vehículo.';
            }
            if ($hasDuplicatePlate) {
                return 'Cada fila debe tener una placa distinta.';
            }
            if (!$hasReadyRow) {
                return 'Marca como Listo al menos un vehículo antes de continuar.';
            }
            if ($hasRepeatedItems) {
                return 'Un elemento no puede asignarse a más de un vehículo.';
            }

            $missingItemIds = $availableItemIds
                ->reject(fn ($id) => isset($assignedItemIds[$id]));
            if ($missingItemIds->isNotEmpty()) {
                return 'Faltan elementos de la cotización por asignar a un vehículo.';
            }
            if ($hasEmptyRow) {
                return 'Cada vehículo debe tener al menos un elemento asignado.';
            }

            $reference = is_array($submitted['referencia_cliente'] ?? null)
                ? $submitted['referencia_cliente']
                : [];
            $generalContact = $toString(data_get(
                $reference,
                'contacto_idcontacto',
                ''
            ));
            if ($generalContact === '') {
                $generalContact = $toString($viewData['ticketContactId'] ?? '');
            }

            foreach ($assignments as $assignment) {
                $programming = is_array($assignment['vehicle_programming'] ?? null)
                    ? $assignment['vehicle_programming']
                    : [];
                $start = $toString($reference['fecha_inicio'] ?? '')
                    ?: $toString($programming['fecha_inicio'] ?? '');
                $end = $toString($reference['fecha_fin'] ?? '')
                    ?: $toString($programming['fecha_fin'] ?? '');
                if (!Carbon::hasFormat($start, 'Y-m-d\TH:i')
                    || !Carbon::hasFormat($end, 'Y-m-d\TH:i')
                    || Carbon::parse($end)->lessThanOrEqualTo(Carbon::parse($start))) {
                    return 'Falta completar fechas generales válidas en la referencia del cliente.';
                }

                $location = $toString($reference['ubicacion'] ?? '');
                $latitude = $toString($reference['latitud'] ?? '');
                $longitude = $toString($reference['longitud'] ?? '');
                if ($location === ''
                    || !is_numeric($latitude)
                    || (float) $latitude < -90
                    || (float) $latitude > 90
                    || !is_numeric($longitude)
                    || (float) $longitude < -180
                    || (float) $longitude > 180) {
                    return 'Falta completar ubicación y coordenadas generales en la referencia del cliente.';
                }

                $contactId = $toString($programming['contacto_idcontacto'] ?? '') ?: $generalContact;
                if ($contactId === '' || (!ctype_digit($contactId) && !str_starts_with($contactId, 'tmp_'))) {
                    return 'Selecciona un contacto general o uno para cada vehículo.';
                }
            }

            return null;
        }

        if (!empty($viewData['accessoryInstallationComplete'])) {
            return null;
        }

        return collect($viewData['quoteItems'] ?? [])->isNotEmpty()
            && collect($viewData['existingVehicles'] ?? [])->isNotEmpty()
            ? null
            : 'No hay vehículos o elementos disponibles para esta instalación.';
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

        if (in_array($vistaId, [8, 9, 10, 11, 12, 13], true)
            && (int) $ticket->tipoOperacion_idtipoOperacion === self::ACCESSORY_INSTALLATION_OPERATION_ID) {
            return $this->buildAccessoryInstallationExtraData($ticket, $ticketId, $vistaId);
        }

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
        $credentialServices = $this->buildCredentialServices(
            $servicios,
            $selectedAssignments,
            $cotizaciones
        );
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
            $releasedOperationDetailIds = $this->releasedOperationDetailIds();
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
                ->whereNotExists(function ($query) use ($releasedOperationDetailIds): void {
                    $query->select(DB::raw(1))
                        ->from('complementoOperacion as co')
                        ->join('detalleOperacion as dop', 'dop.iddetalleOperacion', '=', 'co.detalleOperacion_iddetalleOperacion')
                        ->join('operacion as op', 'op.idoperacion', '=', 'dop.operacion_idoperacion')
                        ->join('ticket as reserved_ticket', 'reserved_ticket.idticket', '=', 'op.ticket_idticket')
                        ->whereColumn('co.identificador', 'elementoalmacen.imei')
                        ->whereNotIn(
                            DB::raw("LOWER(COALESCE(reserved_ticket.estado, ''))"),
                            ['cancelado', 'anulado']
                        );
                    if ($releasedOperationDetailIds !== []) {
                        $query->whereNotIn('dop.iddetalleOperacion', $releasedOperationDetailIds);
                    }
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
                $this->programmedAssignmentsForTicket($ticketId, $programmedTempData, $vistaId === 6)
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
        if ($vistaId === 7) {
            $extraData['credentialServices'] = $credentialServices;
        } elseif ($completeUnitKeys !== []) {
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

    private function buildAccessoryInstallationExtraData(object $ticket, int $ticketId, int $vistaId): array
    {
        $reference = trim((string) ($ticket->pedidoReferencia ?? ''));
        if ($reference === '') {
            return [];
        }

        $quoteQuery = DB::table('cotizacion as c')
            ->leftJoin('cliente as cli', 'c.cliente_idcliente', '=', 'cli.idcliente')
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

        $isBatchReference = DB::table('cotizacion')->where('batch_id', $reference)->exists();
        $cotizaciones = $isBatchReference
            ? $quoteQuery->where('c.batch_id', $reference)->get()
            : $quoteQuery->where('c.nroCotizacion', $reference)->get();

        $quoteNumbers = $cotizaciones->pluck('nroCotizacion')->filter()->unique()->values()->all();
        $clienteIds = $cotizaciones->pluck('cliente_idcliente')->filter()->unique()->values()->all();

        $items = empty($quoteNumbers)
            ? collect([])
            : DB::table('detallecotizacion as d')
                ->join('cotizacion as c', 'd.cotizacion_nroCotizacion', '=', 'c.nroCotizacion')
                ->join('almacen as a', 'd.almacen_idalmacen', '=', 'a.idalmacen')
                ->leftJoin('tipoelemento as te', 'a.tipoElemento_idtipoElemento', '=', 'te.idtipoElemento')
                ->leftJoin('plataforma as p', 'p.idplataforma', '=', 'te.plataforma_idplataforma')
                ->whereIn('d.cotizacion_nroCotizacion', $quoteNumbers)
                ->select(
                    'd.*',
                    'a.detalle as producto',
                    'a.usaRedMovil',
                    'a.operador_idoperador',
                    'a.periodo',
                    'te.nombre as tipo_nombre',
                    'p.nombrePlataforma as plataforma'
                )
                ->orderBy('d.iddetalleCotizacion')
                ->get();

        $categorizedItems = [
            'plans' => [],
            'services' => [],
            'sensors' => [],
            'accessories' => [],
        ];
        foreach ($items as $item) {
            $category = \App\Support\TicketAssignmentCategory::forService(
                $item->tipo_nombre ?? null,
                $item->usaRedMovil ?? null
            );
            $key = match ($category) {
                'plan' => 'plans',
                'servicio' => 'services',
                'sensor' => 'sensors',
                default => 'accessories',
            };
            $unitCount = max(1, (int) ceil((float) ($item->cantidad ?? 1)));
            for ($unit = 1; $unit <= $unitCount; $unit++) {
                $unitItem = clone $item;
                $unitItem->assignment_key = (string) $item->iddetalleCotizacion . '_unit_' . $unit;
                $unitItem->unit_number = $unit;
                $categorizedItems[$key][] = $unitItem;
            }
        }

        $groupIds = empty($clienteIds)
            ? []
            : DB::table('detallegrupocliente')
                ->whereIn('cliente_idcliente', $clienteIds)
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
        $vehicleClientIds = array_values(array_unique(array_merge($clienteIds, $groupClientIds)));
        $existingVehicles = empty($vehicleClientIds)
            ? collect([])
            : DB::table('vehiculo')
                ->whereIn('cliente_idcliente', $vehicleClientIds)
                ->orderBy('placa')
                ->get();
        $vehiclePlatforms = $existingVehicles->isEmpty()
            ? collect([])
            : DB::table('serviciocliente as sc')
                ->leftJoin('almacen as a', 'a.idalmacen', '=', 'sc.almacen_idalmacen')
                ->leftJoin('tipoelemento as te', 'te.idtipoElemento', '=', 'a.tipoElemento_idtipoElemento')
                ->leftJoin('plataforma as p', 'p.idplataforma', '=', 'te.plataforma_idplataforma')
                ->whereIn('sc.vehiculo_placa', $existingVehicles->pluck('placa')->all())
                ->whereNotNull('p.nombrePlataforma')
                ->select('sc.vehiculo_placa', 'p.nombrePlataforma')
                ->get()
                ->groupBy('vehiculo_placa')
                ->map(fn ($rows) => $rows->pluck('nombrePlataforma')
                    ->map(fn ($platform) => trim((string) $platform))
                    ->filter()
                    ->unique()
                    ->implode(', '));
        $existingVehicles->each(function ($vehicle) use ($vehiclePlatforms): void {
            $vehicle->plataforma = (string) ($vehiclePlatforms->get($vehicle->placa) ?? '');
        });

        $decodedTempData = [];
        $ticketTempData = DB::table('ticket')
            ->where('idticket', $ticketId)
            ->value('temp_data');
        if (!empty($ticketTempData)) {
            $decoded = json_decode((string) $ticketTempData, true);
            $decodedTempData = is_array($decoded) ? $decoded : [];
        }
        $operationKey = 'operation_' . self::ACCESSORY_INSTALLATION_OPERATION_ID;
        $operationData = is_array($decodedTempData[$operationKey] ?? null)
            ? $decodedTempData[$operationKey]
            : [];
        $viewData = is_array($operationData['view_8'] ?? null)
            ? $operationData['view_8']
            : [];
        $legacyGeneralContactId = trim((string) (
            data_get($viewData, 'location.contacto_idcontacto')
            ?: data_get($decodedTempData, 'contacto_general_id')
            ?: ($ticket->contacto_idcontacto ?? '')
        ));

        $allUnitItems = collect($categorizedItems)->flatten(1)->values();
        $normalizeSelectedItems = static function ($ids) use ($allUnitItems): array {
            return collect(is_array($ids) ? $ids : [])
                ->map(fn ($id) => (string) $id)
                ->filter()
                ->flatMap(function (string $id) use ($allUnitItems): array {
                    if ($allUnitItems->contains(fn ($item) => (string) $item->assignment_key === $id)) {
                        return [$id];
                    }

                    return $allUnitItems
                        ->filter(fn ($item) => (string) $item->iddetalleCotizacion === $id)
                        ->pluck('assignment_key')
                        ->map(fn ($unitKey) => (string) $unitKey)
                        ->all();
                })
                ->unique()
                ->values()
                ->all();
        };
        $hasSavedAssignments = is_array($viewData['assignments'] ?? null)
            && $viewData['assignments'] !== [];
        $defaultSelectedItems = array_key_exists('selected_items', $viewData)
            ? $normalizeSelectedItems($viewData['selected_items'])
            : collect($categorizedItems['plans'])
                ->pluck('assignment_key')
                ->map(fn ($id) => (string) $id)
                ->values()
                ->all();
        $rawAssignments = $hasSavedAssignments
            ? $viewData['assignments']
            : [[
                'vehicle_plate' => $viewData['vehicle_plate'] ?? '',
                'ready' => $viewData['ready'] ?? false,
                'selected_items' => $defaultSelectedItems,
                'vehicle_programming' => $viewData['vehicle_programming'] ?? [],
            ]];
        $assignedItemIds = [];
        $assignmentRows = collect($rawAssignments)
            ->filter(fn ($assignment) => is_array($assignment))
            ->map(function (array $assignment) use (
                $normalizeSelectedItems,
                $legacyGeneralContactId,
                &$assignedItemIds
            ): array {
                $selectedIds = array_values(array_filter(
                    $normalizeSelectedItems($assignment['selected_items'] ?? []),
                    function (string $id) use (&$assignedItemIds): bool {
                        if (isset($assignedItemIds[$id])) {
                            return false;
                        }

                        $assignedItemIds[$id] = true;
                        return true;
                    }
                ));
                $programming = is_array($assignment['vehicle_programming'] ?? null)
                    ? $assignment['vehicle_programming']
                    : [];
                $legacyContactId = trim((string) ($programming['contacto_idcontacto'] ?? ''));
                $hasSpecificContactMarker = array_key_exists('contacto_especifico', $programming);
                $contactIsSpecific = $hasSpecificContactMarker
                    ? (is_scalar($programming['contacto_especifico'])
                        && filter_var($programming['contacto_especifico'], FILTER_VALIDATE_BOOLEAN))
                    : ($legacyContactId !== ''
                        && ($legacyGeneralContactId === ''
                            || $legacyContactId !== $legacyGeneralContactId));

                return [
                    'vehicle_plate' => trim((string) ($assignment['vehicle_plate'] ?? '')),
                    'ready' => is_scalar($assignment['ready'] ?? null)
                        && filter_var($assignment['ready'], FILTER_VALIDATE_BOOLEAN),
                    'processed' => is_scalar($assignment['processed'] ?? null)
                        && filter_var($assignment['processed'], FILTER_VALIDATE_BOOLEAN),
                    'selected_items' => $selectedIds,
                    'vehicle_programming' => [
                        'fecha_inicio' => trim((string) ($programming['fecha_inicio'] ?? '')),
                        'fecha_fin' => trim((string) ($programming['fecha_fin'] ?? '')),
                        'ubicacion' => trim((string) ($programming['ubicacion'] ?? '')),
                        'latitud' => trim((string) ($programming['latitud'] ?? '')),
                        'longitud' => trim((string) ($programming['longitud'] ?? '')),
                        'contacto_idcontacto' => $contactIsSpecific
                            ? trim((string) ($programming['contacto_idcontacto'] ?? ''))
                            : '',
                        'contacto_especifico' => $contactIsSpecific ? '1' : '0',
                    ],
                ];
            })
            ->values()
            ->all();
        if ($assignmentRows === []) {
            $assignmentRows = [[
                'vehicle_plate' => '',
                'ready' => false,
                'processed' => false,
                'selected_items' => [],
                'vehicle_programming' => [],
            ]];
        }
        $allAssignmentRows = $assignmentRows;
        $processedAssignmentRows = collect($allAssignmentRows)
            ->filter(fn ($assignment) => !empty($assignment['processed']))
            ->values()
            ->all();
        $pendingAssignmentRows = collect($allAssignmentRows)
            ->reject(fn ($assignment) => !empty($assignment['processed']))
            ->values()
            ->all();
        $activeBatchRows = collect($pendingAssignmentRows)
            ->filter(fn ($assignment) => !empty($assignment['ready']))
            ->values()
            ->all();
        $unfilteredActiveBatchRows = $activeBatchRows;
        if ($vistaId === 8) {
            $assignmentRows = $pendingAssignmentRows;
        } elseif ($vistaId !== 13) {
            $assignmentRows = $activeBatchRows;
        }
        if ($vistaId >= 10 && $vistaId <= 12) {
            $sourceViewId = $vistaId - 1;
            $selectedStagePlates = array_map(
                fn ($plate) => mb_strtoupper(trim((string) $plate)),
                (array) data_get(
                    $decodedTempData,
                    $operationKey . '.view_' . $sourceViewId . '.selected_vehicle_plates',
                    []
                )
            );
            $selectedStagePlateLookup = array_fill_keys($selectedStagePlates, true);
            $activeBatchRows = collect($activeBatchRows)
                ->filter(fn ($assignment) => isset($selectedStagePlateLookup[
                    mb_strtoupper(trim((string) ($assignment['vehicle_plate'] ?? '')))
                ]))
                ->values()
                ->all();
            $assignmentRows = collect($assignmentRows)
                ->filter(fn ($assignment) => isset($selectedStagePlateLookup[
                    mb_strtoupper(trim((string) ($assignment['vehicle_plate'] ?? '')))
                ]))
                ->values()
                ->all();
        }
        if ($assignmentRows === []) {
            $assignmentRows = [[
                'vehicle_plate' => '',
                'ready' => false,
                'processed' => false,
                'selected_items' => [],
                'vehicle_programming' => [],
            ]];
        }
        $selectedItems = collect($assignmentRows)
            ->flatMap(fn ($assignment) => $assignment['selected_items'])
            ->unique()
            ->values()
            ->all();
        $firstAssignment = $assignmentRows[0];
        $location = is_array($viewData['location'] ?? null) ? $viewData['location'] : [];
        $generalContactId = trim((string) (
            data_get($location, 'contacto_idcontacto')
            ?: data_get($decodedTempData, 'contacto_general_id')
            ?: ($ticket->contacto_idcontacto ?? '')
        ));
        $availableItemIds = collect($categorizedItems)
            ->flatten(1)
            ->pluck('assignment_key')
            ->map(fn ($id) => (string) $id)
            ->filter()
            ->unique()
            ->values();
        $assignedItemIds = collect($allAssignmentRows)
            ->flatMap(fn ($assignment) => $assignment['selected_items'])
            ->unique()
            ->values();
        $assignmentPlates = collect($allAssignmentRows)
            ->map(fn ($assignment) => mb_strtoupper(trim((string) $assignment['vehicle_plate'])))
            ->filter();
        $hasReadyRow = collect($pendingAssignmentRows)->contains(fn ($assignment) =>
            !empty($assignment['ready'])
            && trim((string) ($assignment['vehicle_plate'] ?? '')) !== ''
            && !empty($assignment['selected_items'])
        );
        $platesAreUnique = $assignmentPlates->count() === $assignmentPlates->unique()->count();
        $allItemsAssigned = $availableItemIds->diff($assignedItemIds)->isEmpty()
            && $assignedItemIds->diff($availableItemIds)->isEmpty();
        $hasConfiguration = $allAssignmentRows !== [] && collect($allAssignmentRows)->every(function ($assignment) use (
            $location,
            $generalContactId
        ): bool {
            $programming = $assignment['vehicle_programming'];
            $start = trim((string) ($programming['fecha_inicio'] ?? ''))
                ?: trim((string) ($location['fecha_inicio'] ?? ''));
            $end = trim((string) ($programming['fecha_fin'] ?? ''))
                ?: trim((string) ($location['fecha_fin'] ?? ''));
            $address = trim((string) ($programming['ubicacion'] ?? ''))
                ?: trim((string) ($location['ubicacion'] ?? ''));
            $latitude = trim((string) ($programming['latitud'] ?? ''))
                ?: trim((string) ($location['latitud'] ?? ''));
            $longitude = trim((string) ($programming['longitud'] ?? ''))
                ?: trim((string) ($location['longitud'] ?? ''));
            $contactId = trim((string) ($programming['contacto_idcontacto'] ?? '')) ?: $generalContactId;

            return Carbon::hasFormat($start, 'Y-m-d\TH:i')
                && Carbon::hasFormat($end, 'Y-m-d\TH:i')
                && Carbon::parse($end)->greaterThan(Carbon::parse($start))
                && $address !== ''
                && is_numeric($latitude)
                && (float) $latitude >= -90
                && (float) $latitude <= 90
                && is_numeric($longitude)
                && (float) $longitude >= -180
                && (float) $longitude <= 180
                && (ctype_digit($contactId) || str_starts_with($contactId, 'tmp_'));
        });
        $assignmentsComplete = $hasReadyRow && $platesAreUnique && $allItemsAssigned;

        $processedItemIds = collect($processedAssignmentRows)
            ->flatMap(fn ($assignment) => $assignment['selected_items'])
            ->map(fn ($id) => (string) $id)
            ->all();
        $displayCategories = $categorizedItems;
        if ($vistaId === 8 && $processedItemIds !== []) {
            $processedItemLookup = array_fill_keys($processedItemIds, true);
            foreach ($displayCategories as $category => $categoryItems) {
                $displayCategories[$category] = collect($categoryItems)
                    ->reject(fn ($item) => isset($processedItemLookup[(string) $item->assignment_key]))
                    ->values()
                    ->all();
            }
        }

        $extraData = [
            'operationFlow' => 'accessory_installation',
            'cotizaciones' => $cotizaciones,
            'customer' => $cotizaciones->first(),
            'clienteId' => $clienteIds[0] ?? null,
            'ticketContactId' => trim((string) (
                data_get($location, 'contacto_idcontacto')
                ?: data_get($decodedTempData, 'contacto_general_id')
                ?: ($ticket->contacto_idcontacto ?? '')
            )),
            'existingVehicles' => $existingVehicles,
            'plans' => collect($displayCategories['plans']),
            'services' => collect($displayCategories['services']),
            'sensors' => collect($displayCategories['sensors']),
            'accessories' => collect($displayCategories['accessories']),
            'quoteItems' => $items,
            'selectedItems' => $selectedItems,
            'assignmentRows' => $assignmentRows,
            'allAssignmentRows' => $allAssignmentRows,
            'processedAssignmentRows' => $processedAssignmentRows,
            'accessoryInstallationPendingCount' => count($pendingAssignmentRows),
            'accessoryInstallationPendingVehicleCount' => collect($pendingAssignmentRows)
                ->map(fn ($assignment) => mb_strtoupper(trim((string) ($assignment['vehicle_plate'] ?? ''))))
                ->filter()
                ->unique()
                ->count(),
            'tempData' => $decodedTempData,
            'operationData' => $viewData,
            'accessoryInstallationComplete' => $assignmentsComplete && $hasConfiguration,
        ];

        if ($vistaId >= 9) {
            $dispatchData = $this->buildAccessoryInstallationDispatchData(
                $ticketId,
                $categorizedItems,
                $vistaId === 13 ? $allAssignmentRows : $assignmentRows,
                $existingVehicles,
                $decodedTempData
            );
            $extraData['accessoryInstallationDispatchRows'] = $dispatchData['rows'];
            $extraData['accessoryInstallationDispatchComponents'] = $dispatchData['components'];
            $extraData['accessoryInstallationDispatchError'] = $dispatchData['error'];
            $extraData['accessoryInstallationReviewRows'] = $dispatchData['rows'];
            $scheduledSourceRows = match ($vistaId) {
                13 => $allAssignmentRows,
                12 => $unfilteredActiveBatchRows,
                default => $activeBatchRows,
            };
            $extraData['accessoryInstallationScheduledRows'] = $this->buildAccessoryInstallationScheduledRows(
                $ticketId,
                $scheduledSourceRows,
                $categorizedItems,
                $decodedTempData
            );
            $extraData['programmedAssignments'] = $extraData['accessoryInstallationScheduledRows'];
            $extraData['accessoryInstallationHasPendingAssignments'] = $this->accessoryInstallationHasPendingAssignments(
                $allAssignmentRows
            );
            $extraData['accessoryInstallationCanFinalize'] = !$extraData['accessoryInstallationHasPendingAssignments']
                && collect($extraData['accessoryInstallationScheduledRows'])
                    ->isNotEmpty()
                && collect($extraData['accessoryInstallationScheduledRows'])
                    ->every(fn ($assignment) => ($assignment['status'] ?? '') === 'Finalizado');
        }

        return $extraData;
    }

    /**
     * Builds the sensor/accessory IMEI dispatch rows for operation 13 without
     * using the NI equipment assignments or their temporary fields.
     *
     * @return array{rows: array<int,array<string,mixed>>, components: array<int,array<string,mixed>>, error: ?string}
     */
    private function buildAccessoryInstallationDispatchData(
        int $ticketId,
        array $categorizedItems,
        array $assignmentRows,
        $existingVehicles,
        array $decodedTempData
    ): array {
        $empty = ['rows' => [], 'components' => [], 'error' => null];
        $itemsByKey = collect($categorizedItems['sensors'] ?? [])
            ->mapWithKeys(fn ($item) => [(string) $item->assignment_key => [
                'item' => $item,
                'category' => 'sensors',
            ]])
            ->merge(collect($categorizedItems['accessories'] ?? [])
                ->mapWithKeys(fn ($item) => [(string) $item->assignment_key => [
                    'item' => $item,
                    'category' => 'accessories',
                ]]));
        $serviceItemsByKey = collect($categorizedItems['services'] ?? [])
            ->keyBy(fn ($item) => (string) $item->assignment_key);

        $operationKey = 'operation_' . self::ACCESSORY_INSTALLATION_OPERATION_ID;
        $view9Data = data_get($decodedTempData, $operationKey . '.view_9', []);
        $savedImeis = is_array($view9Data['component_imeis'] ?? null)
            ? $view9Data['component_imeis']
            : [];

        $reservedResources = $this->getReservedTempResources($ticketId);
        $deviceIds = $itemsByKey
            ->pluck('item.almacen_idalmacen')
            ->filter(fn ($id) => is_numeric($id) && (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
        $availableImeisByDevice = collect();
        if ($deviceIds !== []) {
            $releasedOperationDetailIds = $this->releasedOperationDetailIds();
            $availableImeisByDevice = DB::table('elementoalmacen')
                ->whereIn('dispositivo_iddispositivo', $deviceIds)
                ->whereIn('estado', [1, 2, 4])
                ->whereNotExists(function ($query): void {
                    $query->select(DB::raw(1))
                        ->from('dispositivocliente as dc')
                        ->whereColumn('dc.iddispositivoCliente', 'elementoalmacen.imei')
                        ->where('dc.estado', '1');
                })
                ->whereNotExists(function ($query): void {
                    $query->select(DB::raw(1))
                        ->from('detalle_serviciodispositivo as dsd')
                        ->join('serviciocliente as sc', 'sc.idservicioCliente', '=', 'dsd.servicioCliente_idservicioCliente')
                        ->whereColumn('dsd.dispositivoCliente_iddispositivoCliente', 'elementoalmacen.imei')
                        ->where('dsd.estado', 1)
                        ->where('sc.estado', 'activo');
                })
                ->whereNotExists(function ($query) use ($releasedOperationDetailIds): void {
                    $query->select(DB::raw(1))
                        ->from('complementoOperacion as co')
                        ->join('detalleOperacion as dop', 'dop.iddetalleOperacion', '=', 'co.detalleOperacion_iddetalleOperacion')
                        ->join('operacion as op', 'op.idoperacion', '=', 'dop.operacion_idoperacion')
                        ->join('ticket as reserved_ticket', 'reserved_ticket.idticket', '=', 'op.ticket_idticket')
                        ->whereColumn('co.identificador', 'elementoalmacen.imei')
                        ->whereNotIn(
                            DB::raw("LOWER(COALESCE(reserved_ticket.estado, ''))"),
                            ['cancelado', 'anulado']
                        );
                    if ($releasedOperationDetailIds !== []) {
                        $query->whereNotIn('dop.iddetalleOperacion', $releasedOperationDetailIds);
                    }
                })
                ->orderBy('imei')
                ->get(['dispositivo_iddispositivo', 'imei'])
                ->groupBy('dispositivo_iddispositivo')
                ->map(fn ($rows) => $rows
                    ->pluck('imei')
                    ->reject(fn ($imei) => isset($reservedResources['imeis'][mb_strtoupper(trim((string) $imei))]))
                    ->values()
                    ->all());
        }

        $rows = [];
        $components = [];
        foreach ($assignmentRows as $assignment) {
            if (empty($assignment['ready']) || !empty($assignment['processed'])) {
                continue;
            }
            $plate = trim((string) ($assignment['vehicle_plate'] ?? ''));
            if ($plate === '') {
                continue;
            }

            $row = [
                'vehicle_plate' => $plate,
                'platform' => trim((string) (
                    collect($existingVehicles)->firstWhere('placa', $plate)->plataforma ?? ''
                )),
                'services' => [],
                'sensors' => [],
                'accessories' => [],
            ];
            foreach ($assignment['selected_items'] ?? [] as $assignmentKey) {
                $assignmentKey = (string) $assignmentKey;
                $entry = $itemsByKey->get($assignmentKey);
                if (!$entry) {
                    $serviceItem = $serviceItemsByKey->get($assignmentKey);
                    if ($serviceItem) {
                        $serviceName = trim((string) ($serviceItem->producto ?? ''))
                            ?: trim((string) ($serviceItem->detalle ?? ''));
                        $row['services'][] = $serviceName !== '' ? $serviceName : 'Servicio';
                    }
                    continue;
                }

                $item = $entry['item'];
                if (!preg_match('/^(\d+)_unit_(\d+)$/', $assignmentKey, $matches)) {
                    continue;
                }
                $detailId = (int) $matches[1];
                $unitIndex = (int) $matches[2];
                $savedImei = trim((string) data_get($savedImeis, $detailId . '.' . $unitIndex, ''));
                $availableImeis = $availableImeisByDevice->get((int) $item->almacen_idalmacen, []);
                if ($savedImei !== '' && !in_array($savedImei, $availableImeis, true)) {
                    $availableImeis[] = $savedImei;
                }

                $component = [
                    'detailId' => $detailId,
                    'unitIndex' => $unitIndex,
                    'vehicle_plate' => $plate,
                    'almacenId' => (int) $item->almacen_idalmacen,
                    'product' => (string) ($item->producto ?? ''),
                    'category' => $entry['category'],
                    'selectedImei' => $savedImei,
                    'availableImeis' => array_values(array_unique($availableImeis)),
                ];
                $row[$entry['category']][] = $component;
                $components[] = $component;
            }
            $rows[] = $row;
        }

        $empty['rows'] = $rows;
        $empty['components'] = $components;
        return $empty;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function buildAccessoryInstallationScheduledRows(
        int $ticketId,
        array $assignmentRows,
        array $categorizedItems,
        array $decodedTempData = []
    ): array {
        $tempDevicesByPlate = $this->accessoryInstallationTempDevicesByPlate(
            $assignmentRows,
            $categorizedItems,
            $decodedTempData
        );
        $operationId = DB::table('operacion')
            ->where('ticket_idticket', $ticketId)
            ->value('idoperacion');
        if (!$operationId || $assignmentRows === []) {
            return [];
        }

        $plates = collect($assignmentRows)
            ->pluck('vehicle_plate')
            ->map(fn ($plate) => mb_strtoupper(trim((string) $plate)))
            ->filter()
            ->unique()
            ->values()
            ->all();
        if ($plates === []) {
            return [];
        }

        $detailColumns = [
            'd.iddetalleOperacion',
            'd.detalleCotizacion_iddetalleCotizacion as service_id',
            'd.vehiculo_placa as plate',
            'd.estado',
            'd.observacion',
            'd.locacion as location',
            'd.coordenadas as coordinates',
            'd.fechaHoraInicioProgramada as start',
            'd.fechaHoraFinProgramada as end',
            'a.detalle as product',
            'a.usaRedMovil',
            'te.nombre as type',
            'vehicle.marca as vehicle_brand',
            'vehicle.modelo as vehicle_model',
            'technician.dniPersonal as technician_id',
            'technician.nombre as technician_name',
            'technician.apellido as technician_surname',
            'co.identificador as identifier',
            'co.marca as brand',
            'co.modelo as model',
        ];
        if (Schema::hasColumn('detalleOperacion', 'imagen')) {
            $detailColumns[] = 'd.imagen as imagePath';
        }

        $details = DB::table('detalleOperacion as d')
            ->leftJoin('detallecotizacion as qd', 'qd.iddetalleCotizacion', '=', 'd.detalleCotizacion_iddetalleCotizacion')
            ->leftJoin('almacen as a', 'a.idalmacen', '=', 'qd.almacen_idalmacen')
            ->leftJoin('tipoelemento as te', 'te.idtipoElemento', '=', 'a.tipoElemento_idtipoElemento')
            ->leftJoin('personal as technician', 'technician.dniPersonal', '=', 'd.tecnico')
            ->leftJoin('vehiculo as vehicle', 'vehicle.placa', '=', 'd.vehiculo_placa')
            ->when(Schema::hasTable('complementoOperacion'), fn ($query) =>
                $query->leftJoin('complementoOperacion as co', 'co.detalleOperacion_iddetalleOperacion', '=', 'd.iddetalleOperacion'))
            ->where('d.operacion_idoperacion', $operationId)
            ->whereNotNull('d.tecnico')
            ->whereIn(DB::raw('UPPER(TRIM(d.vehiculo_placa))'), $plates)
            ->orderBy('d.iddetalleOperacion')
            ->get($detailColumns);

        $itemsById = collect($categorizedItems)
            ->flatten(1)
            ->keyBy(fn ($item) => (string) $item->iddetalleCotizacion);
        $deviceIdentifiers = $details->pluck('identifier')
            ->map(fn ($identifier): string => trim((string) $identifier))
            ->filter()
            ->unique()
            ->values();
        $deviceCatalog = collect();
        if ($deviceIdentifiers->isNotEmpty()
            && Schema::hasTable('elementoalmacen')
            && Schema::hasTable('almacen')
            && Schema::hasTable('tipoelemento')) {
            $deviceCatalog = DB::table('elementoalmacen as stockDevice')
                ->join('almacen as deviceProduct', 'deviceProduct.idalmacen', '=', 'stockDevice.dispositivo_iddispositivo')
                ->leftJoin('tipoelemento as deviceType', 'deviceType.idtipoElemento', '=', 'deviceProduct.tipoElemento_idtipoElemento')
                ->whereIn('stockDevice.imei', $deviceIdentifiers->all())
                ->get([
                    'stockDevice.imei as identifier',
                    'deviceProduct.detalle as product',
                    'deviceType.nombre as type',
                ])
                ->keyBy(fn (object $device): string => mb_strtoupper(trim((string) $device->identifier)));
        }

        return $details
            ->filter(fn ($detail) => $detail->service_id !== null && trim((string) $detail->plate) !== '')
            ->groupBy(fn ($detail) => mb_strtoupper(trim((string) $detail->plate)))
            ->map(function (Collection $group) use ($itemsById, $deviceCatalog, $tempDevicesByPlate): array {
                $first = $group->first();
                $category = \App\Support\TicketAssignmentCategory::forService(
                    $first->type ?? null,
                    $first->usaRedMovil ?? null
                );
                $plateKey = mb_strtoupper(trim((string) $first->plate));
                $services = $group
                    ->map(function ($detail) use ($itemsById): string {
                        $item = $itemsById->get((string) $detail->service_id);
                        return trim((string) ($detail->product ?? $item->producto ?? '')) ?: 'Elemento de cotización';
                    })
                    ->unique()
                    ->values()
                    ->all();
                $devices = $group
                    ->filter(fn ($detail) => trim((string) ($detail->identifier ?? '')) !== '')
                    ->unique(fn ($detail): string => mb_strtoupper(trim((string) $detail->identifier)))
                    ->map(fn ($detail): array => [
                        'identifier' => (string) $detail->identifier,
                        'brand' => (string) ($detail->brand ?? ''),
                        'model' => (string) ($detail->model ?? ''),
                        'product' => (string) ($deviceCatalog->get(
                            mb_strtoupper(trim((string) $detail->identifier))
                        )->product ?? ''),
                        'type' => (string) ($deviceCatalog->get(
                            mb_strtoupper(trim((string) $detail->identifier))
                        )->type ?? ''),
                    ])
                    ->values()
                    ->all();
                if ($devices === [] && isset($tempDevicesByPlate[$plateKey])) {
                    $devices = $tempDevicesByPlate[$plateKey];
                }
                $allFinalized = $group->every(fn ($detail) => (string) $detail->estado === '2');

                return [
                    'completion_key' => $plateKey,
                    'service_id' => (int) $first->service_id,
                    'service_name' => implode(', ', $services),
                    'services' => $services,
                    'category' => $category,
                    'plate' => (string) $first->plate,
                    'image_path' => (string) ($group->first(fn ($detail) => trim((string) ($detail->imagePath ?? '')) !== '')->imagePath ?? ''),
                    'vehicle_brand' => trim((string) ($first->vehicle_brand ?? '')),
                    'vehicle_model' => trim((string) ($first->vehicle_model ?? '')),
                    'status' => $allFinalized ? 'Finalizado' : 'En proceso',
                    'status_value' => $allFinalized ? '2' : '1',
                    'observation' => (string) ($group->first(fn ($detail) => trim((string) $detail->observacion) !== '')->observacion ?? ''),
                    'start' => $group->min('start'),
                    'end' => $group->max('end'),
                    'location' => (string) ($group->first(fn ($detail) => trim((string) $detail->location) !== '')->location ?? ''),
                    'coordinates' => (string) ($group->first(fn ($detail) => trim((string) $detail->coordinates) !== '')->coordinates ?? ''),
                    'technicians' => $group->map(fn ($detail): array => [
                        'id' => (string) ($detail->technician_id ?? ''),
                        'name' => trim((string) ($detail->technician_name ?? '') . ' ' . (string) ($detail->technician_surname ?? '')),
                    ])->filter(fn (array $technician): bool => $technician['name'] !== '')
                        ->unique('id')
                        ->values()
                        ->all(),
                    'detail_operation_ids' => $group->pluck('iddetalleOperacion')->map(fn ($id) => (int) $id)->unique()->values()->all(),
                    'devices' => $devices,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  array<int,array<string,mixed>>  $assignmentRows
     * @param  array<string,array<int,object>>  $categorizedItems
     * @param  array<string,mixed>  $decodedTempData
     * @return array<string,array<int,array<string,string>>>
     */
    private function accessoryInstallationTempDevicesByPlate(
        array $assignmentRows,
        array $categorizedItems,
        array $decodedTempData
    ): array {
        $itemsByKey = collect([
            'Sensor' => $categorizedItems['sensors'] ?? [],
            'Accesorio' => $categorizedItems['accessories'] ?? [],
        ])->flatMap(function (array $items, string $typeLabel): array {
            $mapped = [];
            foreach ($items as $item) {
                $key = (string) ($item->assignment_key ?? '');
                if ($key !== '') {
                    $mapped[$key] = ['type' => $typeLabel, 'item' => $item];
                }
            }
            return $mapped;
        });

        $savedImeis = (array) data_get(
            $decodedTempData,
            'operation_' . self::ACCESSORY_INSTALLATION_OPERATION_ID . '.view_9.component_imeis',
            []
        );
        $byPlate = [];
        foreach ($assignmentRows as $assignment) {
            if (!is_array($assignment)) {
                continue;
            }
            $plateKey = mb_strtoupper(trim((string) ($assignment['vehicle_plate'] ?? '')));
            if ($plateKey === '') {
                continue;
            }
            foreach ((array) ($assignment['selected_items'] ?? []) as $assignmentKey) {
                $entry = $itemsByKey->get((string) $assignmentKey);
                if (!$entry || !preg_match('/^(\d+)_unit_(\d+)$/', (string) $assignmentKey, $matches)) {
                    continue;
                }
                $imei = trim((string) data_get($savedImeis, $matches[1] . '.' . $matches[2], ''));
                $byPlate[$plateKey][] = [
                    'identifier' => $imei,
                    'brand' => '',
                    'model' => '',
                    'product' => (string) ($entry['item']->producto ?? ''),
                    'type' => $entry['type'],
                ];
            }
        }

        return $byPlate;
    }

    /**
     * @param  array<int,array<string,mixed>>  $scheduledRows
     * @param  array<string,string>  $statuses
     */
    public function persistAccessoryInstallationView12Statuses(
        int $ticketId,
        array $scheduledRows,
        array $statuses,
        string $comment,
        ?array $selectedCompletionKeys = null
    ): void {
        $operationId = DB::table('operacion')
            ->where('ticket_idticket', $ticketId)
            ->value('idoperacion');
        if (!$operationId || $scheduledRows === []) {
            throw ValidationException::withMessages([
                'assignment_status' => 'No hay elementos NIA activos para finalizar.',
            ]);
        }

        $expectedRows = collect($scheduledRows)->keyBy(
            fn (array $row) => (string) ($row['completion_key'] ?? '')
        );
        if ($statuses === []
            || array_diff(array_keys($statuses), $expectedRows->keys()->all()) !== []
            || collect($statuses)->contains(fn ($status): bool => !in_array((string) $status, ['1', '2'], true))) {
            throw ValidationException::withMessages([
                'assignment_status' => 'La selección de estados de los servicios no es válida.',
            ]);
        }

        if ($selectedCompletionKeys === null) {
            $selectedCompletionKeys = array_keys($statuses);
        }
        $selectedCompletionKeys = array_values(array_unique(array_map('strval', $selectedCompletionKeys)));
        if (array_diff($selectedCompletionKeys, $expectedRows->keys()->all()) !== []) {
            throw ValidationException::withMessages([
                'assignment_status' => 'La selección de elementos a finalizar no es válida.',
            ]);
        }

        $selectedRows = $expectedRows->only($selectedCompletionKeys);
        foreach ($selectedRows as $key => $row) {
            if (($statuses[$key] ?? null) !== '2') {
                throw ValidationException::withMessages([
                    'assignment_status' => 'Solo puedes seleccionar servicios con estado Finalizado.',
                ]);
            }
        }

        foreach ($expectedRows->only(array_keys($statuses)) as $key => $row) {
            $detailOperationIds = array_map('intval', (array) ($row['detail_operation_ids'] ?? []));
            if ($detailOperationIds === []) {
                throw ValidationException::withMessages([
                    'assignment_status' => 'No se encontraron detalles de operación para actualizar.',
                ]);
            }

            $status = (string) $statuses[$key];
            $commentToSave = mb_substr($comment, 0, 200);
            DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->whereIn('iddetalleOperacion', $detailOperationIds)
                ->update([
                    'estado' => $status,
                    'observacion' => $commentToSave,
                ]);
            $persistedCount = DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->whereIn('iddetalleOperacion', $detailOperationIds)
                ->where('estado', $status)
                ->where('observacion', $commentToSave)
                ->count();
            if ($persistedCount !== count($detailOperationIds)) {
                throw ValidationException::withMessages([
                    'assignment_status' => 'No se pudieron actualizar todos los elementos de operación.',
                ]);
            }
            if ($status !== '2'
                || !$selectedRows->has($key)
                || !Schema::hasTable('complementoOperacion')) {
                continue;
            }

            $components = DB::table('complementoOperacion')
                ->whereIn('detalleOperacion_iddetalleOperacion', $detailOperationIds)
                ->whereNotNull('identificador')
                ->where('identificador', '<>', '')
                ->get(['identificador', 'marca', 'modelo']);
            foreach ($components as $component) {
                $imei = trim((string) $component->identificador);
                if ($imei === '') {
                    continue;
                }
                if (!DB::table('vehiculo')->where('placa', (string) $row['plate'])->exists()) {
                    throw ValidationException::withMessages([
                        'assignment_status' => 'No se encontró el vehículo para asociar el IMEI ' . $imei . '.',
                    ]);
                }

                DB::table('dispositivocliente')->updateOrInsert(
                    ['iddispositivoCliente' => $imei],
                    [
                        'vehiculo_placa' => (string) $row['plate'],
                        'marcaDispositivo' => mb_substr(trim((string) ($component->marca ?? '')), 0, 50) ?: null,
                        'modeloDispositivo' => mb_substr(trim((string) ($component->modelo ?? '')), 0, 100) ?: null,
                        'fechaInstalacion' => now()->format('Y-m-d H:i:s'),
                        'estado' => '1',
                    ]
                );
            }
        }

        $ticket = DB::table('ticket')
            ->where('idticket', $ticketId)
            ->lockForUpdate()
            ->first(['temp_data']);
        $tempData = json_decode((string) ($ticket->temp_data ?? ''), true);
        $tempData = is_array($tempData) ? $tempData : [];
        $operationKey = 'operation_' . self::ACCESSORY_INSTALLATION_OPERATION_ID;
        $view8Data = is_array(data_get($tempData, $operationKey . '.view_8'))
            ? data_get($tempData, $operationKey . '.view_8')
            : [];
        $assignments = is_array($view8Data['assignments'] ?? null) ? $view8Data['assignments'] : [];
        $selectedPlateLookup = $selectedRows
            ->pluck('plate')
            ->map(fn ($plate): string => mb_strtoupper(trim((string) $plate)))
            ->filter()
            ->flip()
            ->all();

        foreach ($assignments as &$assignment) {
            if (!is_array($assignment) || empty($assignment['ready']) || !empty($assignment['processed'])) {
                continue;
            }

            $plate = trim((string) ($assignment['vehicle_plate'] ?? ''));
            if (!isset($selectedPlateLookup[mb_strtoupper($plate)])) {
                continue;
            }
            $selectedItems = is_array($assignment['selected_items'] ?? null)
                ? $assignment['selected_items']
                : [];
            $allFinalized = $plate !== '' && $selectedItems !== [];
            foreach ($selectedItems as $assignmentKey) {
                if (!is_scalar($assignmentKey)
                    || !preg_match('/^(\d+)_unit_\d+$/', (string) $assignmentKey, $matches)) {
                    $allFinalized = false;
                    break;
                }
                $itemDetails = DB::table('detalleOperacion')
                    ->where('operacion_idoperacion', $operationId)
                    ->where('detalleCotizacion_iddetalleCotizacion', (int) $matches[1])
                    ->where('vehiculo_placa', $plate)
                    ->get(['estado']);
                if ($itemDetails->isEmpty()
                    || $itemDetails->contains(fn ($detail) => (string) $detail->estado !== '2')) {
                    $allFinalized = false;
                    break;
                }
            }

            if ($allFinalized) {
                $assignment['processed'] = true;
            }
        }
        unset($assignment);

        $view8Data['assignments'] = $assignments;
        $configurations = is_array($view8Data['vehicle_configurations'] ?? null)
            ? $view8Data['vehicle_configurations']
            : [];
        foreach ($configurations as &$configuration) {
            if (!is_array($configuration)) {
                continue;
            }
            $plateKey = mb_strtoupper(trim((string) ($configuration['vehicle_plate'] ?? '')));
            $processedPlates = collect($assignments)
                ->filter(fn ($assignment) => !empty($assignment['processed']))
                ->map(fn ($assignment) => mb_strtoupper(trim((string) ($assignment['vehicle_plate'] ?? ''))))
                ->all();
            if ($plateKey !== '' && in_array($plateKey, $processedPlates, true)) {
                $configuration['processed'] = true;
            }
        }
        unset($configuration);
        $view8Data['vehicle_configurations'] = $configurations;
        $tempData[$operationKey]['view_8'] = $view8Data;
        $view12Data = is_array(data_get($tempData, $operationKey . '.view_12'))
            ? data_get($tempData, $operationKey . '.view_12')
            : [];
        $view12Data['selected_vehicle_plates'] = $selectedRows
            ->pluck('plate')
            ->map(fn ($plate) => mb_strtoupper(trim((string) $plate)))
            ->filter()
            ->unique()
            ->values()
            ->all();
        $view12Data['selected_completion_keys'] = $selectedRows->keys()->values()->all();
        $tempData[$operationKey]['view_12'] = $view12Data;
        DB::table('ticket')->where('idticket', $ticketId)->update([
            'temp_data' => json_encode($tempData, JSON_UNESCAPED_UNICODE),
        ]);

        $allDetailsFinalized = DB::table('detalleOperacion')
            ->where('operacion_idoperacion', $operationId)
            ->where(function ($query): void {
                $query->whereNull('estado')->orWhere('estado', '<>', '2');
            })
            ->doesntExist();
        DB::table('operacion')->where('idoperacion', $operationId)->update([
            'estado' => !$this->accessoryInstallationHasPendingAssignments($assignments)
                && $allDetailsFinalized
                ? '2'
                : '1',
        ]);
    }

    public function accessoryInstallationHasPendingAssignments(array $assignments): bool
    {
        return collect($assignments)->contains(fn ($assignment) =>
            is_array($assignment)
            && trim((string) ($assignment['vehicle_plate'] ?? '')) !== ''
            && empty($assignment['processed'])
        );
    }

    public function accessoryInstallationView9Error(
        array $viewData,
        array $submittedImeis,
        array $selectedPlates = []
    ): ?string
    {
        $components = $viewData['accessoryInstallationDispatchComponents'] ?? [];
        if (!is_array($components) || $components === []) {
            if (!empty($viewData['accessoryInstallationDispatchRows'])) {
                return null;
            }

            return trim((string) ($viewData['accessoryInstallationDispatchError'] ?? ''))
                ?: 'No hay sensores o accesorios configurados para despachar.';
        }

        $selectedPlateLookup = array_fill_keys(
            array_map(
                fn ($plate) => mb_strtoupper(trim((string) $plate)),
                array_filter($selectedPlates, 'is_scalar')
            ),
            true
        );
        $selectedImeis = [];
        foreach ($components as $component) {
            $componentPlate = mb_strtoupper(trim((string) ($component['vehicle_plate'] ?? '')));
            if ($selectedPlates !== []
                && !isset($selectedPlateLookup[mb_strtoupper(trim((string) $componentPlate))])) {
                continue;
            }
            $detailId = (string) ($component['detailId'] ?? '');
            $unitIndex = (string) ($component['unitIndex'] ?? '');
            $submittedImei = data_get($submittedImeis, $detailId . '.' . $unitIndex, '');
            $imei = is_scalar($submittedImei) ? trim((string) $submittedImei) : '';
            if ($imei === '') {
                $imei = trim((string) ($component['selectedImei'] ?? ''));
            }
            if ($imei === '') {
                return 'Selecciona el IMEI de cada sensor y accesorio antes de confirmar.';
            }

            $availableImeis = array_map('strval', (array) ($component['availableImeis'] ?? []));
            if (!in_array($imei, $availableImeis, true)) {
                return 'Uno de los IMEI seleccionados ya no está disponible para ese sensor o accesorio.';
            }

            $normalizedImei = mb_strtoupper($imei);
            if (isset($selectedImeis[$normalizedImei])) {
                return 'IMEI duplicado. Selecciona un IMEI único.';
            }
            $selectedImeis[$normalizedImei] = true;
        }

        return null;
    }

    public function persistAccessoryInstallationView9Imeis(
        int $ticketId,
        array $viewData,
        array $submittedImeis,
        array $selectedPlates = []
    ): void {
        $operationKey = 'operation_' . self::ACCESSORY_INSTALLATION_OPERATION_ID;
        $ticket = DB::table('ticket')
            ->where('idticket', $ticketId)
            ->lockForUpdate()
            ->first(['temp_data', 'tipoOperacion_idtipoOperacion']);
        if (!$ticket
            || (int) $ticket->tipoOperacion_idtipoOperacion !== self::ACCESSORY_INSTALLATION_OPERATION_ID) {
            throw new \RuntimeException('La asignación de IMEI solo está disponible para la operación 13.');
        }
        $tempData = json_decode((string) ($ticket->temp_data ?? ''), true);
        $tempData = is_array($tempData) ? $tempData : [];
        $view9Data = is_array(data_get($tempData, $operationKey . '.view_9'))
            ? data_get($tempData, $operationKey . '.view_9')
            : [];
        $savedImeis = is_array($view9Data['component_imeis'] ?? null)
            ? $view9Data['component_imeis']
            : [];

        foreach ($viewData['accessoryInstallationDispatchComponents'] as $component) {
            $componentPlate = mb_strtoupper(trim((string) ($component['vehicle_plate'] ?? '')));
            if ($selectedPlates !== []
                && !in_array($componentPlate, array_map('strtoupper', $selectedPlates), true)) {
                continue;
            }
            $detailId = (int) $component['detailId'];
            $unitIndex = (int) $component['unitIndex'];
            $submittedImei = data_get($submittedImeis, $detailId . '.' . $unitIndex, '');
            $imei = is_scalar($submittedImei) ? trim((string) $submittedImei) : '';
            if ($imei === ''
                && trim((string) ($savedImeis[$detailId][$unitIndex] ?? '')) !== '') {
                continue;
            }
            $savedImeis[$detailId][$unitIndex] = $imei;
        }

        $view9Data['component_imeis'] = $savedImeis;
        $view9Data['selected_vehicle_plates'] = array_values(array_unique(array_map(
            fn ($plate) => mb_strtoupper(trim((string) $plate)),
            $selectedPlates
        )));
        $tempData[$operationKey]['view_9'] = $view9Data;
        DB::table('ticket')
            ->where('idticket', $ticketId)
            ->update(['temp_data' => json_encode($tempData, JSON_UNESCAPED_UNICODE)]);
    }

    /**
     * @param  array<int,string>  $selectedPlates
     */
    public function persistAccessoryInstallationViewSelectedPlates(
        int $ticketId,
        int $vistaId,
        array $selectedPlates
    ): void {
        if (!in_array($vistaId, [10, 11], true)) {
            throw ValidationException::withMessages([
                'operation_13_selected_plates' => 'La vista NIA seleccionada no es válida.',
            ]);
        }

        $selectedPlates = collect($selectedPlates)
            ->filter(fn ($plate) => is_scalar($plate))
            ->map(fn ($plate) => mb_strtoupper(trim((string) $plate)))
            ->filter()
            ->unique()
            ->values()
            ->all();
        if ($selectedPlates === []) {
            throw ValidationException::withMessages([
                'operation_13_selected_plates' => 'Selecciona al menos un vehículo para continuar.',
            ]);
        }

        $ticket = DB::table('ticket')
            ->where('idticket', $ticketId)
            ->lockForUpdate()
            ->first(['temp_data', 'tipoOperacion_idtipoOperacion']);
        if (!$ticket
            || (int) $ticket->tipoOperacion_idtipoOperacion !== self::ACCESSORY_INSTALLATION_OPERATION_ID) {
            throw ValidationException::withMessages([
                'operation_13_selected_plates' => 'La selección solo está disponible para la operación NIA.',
            ]);
        }

        $tempData = json_decode((string) ($ticket->temp_data ?? ''), true);
        $tempData = is_array($tempData) ? $tempData : [];
        $operationKey = 'operation_' . self::ACCESSORY_INSTALLATION_OPERATION_ID;
        $viewKey = 'view_' . $vistaId;
        $viewData = is_array(data_get($tempData, $operationKey . '.' . $viewKey))
            ? data_get($tempData, $operationKey . '.' . $viewKey)
            : [];
        $viewData['selected_vehicle_plates'] = $selectedPlates;
        $tempData[$operationKey][$viewKey] = $viewData;

        DB::table('ticket')->where('idticket', $ticketId)->update([
            'temp_data' => json_encode($tempData, JSON_UNESCAPED_UNICODE),
        ]);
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
    public function programmedAssignmentsForTicket(
        int $ticketId,
        array $tempData = [],
        bool $separateEquipmentUnits = false
    ): array
    {
        $temporaryVehiclesByPlate = collect($tempData['vehiculos'] ?? [])
            ->filter(fn ($vehicle): bool => is_array($vehicle))
            ->mapWithKeys(function (array $vehicle): array {
                $plate = mb_strtoupper(trim((string) ($vehicle['placa'] ?? '')));

                return $plate === '' ? [] : [$plate => $vehicle];
            });
        $phoneNumbersByServiceAndPlate = [];
        $phoneNumbersByUnitKey = [];
        $equipmentDevicesByUnitKey = [];
        $equipmentDevicesByPlate = [];
        $deviceIdentifiersByUnitKey = [];
        $temporaryEquipment = is_array($tempData['imeis'] ?? null) ? $tempData['imeis'] : [];
        $equipmentDetailIds = collect(array_keys($temporaryEquipment))
            ->filter(fn ($id): bool => is_numeric($id))
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values();
        $equipmentProductsByDetail = collect();
        if ($equipmentDetailIds->isNotEmpty()) {
            $equipmentProductsByDetail = DB::table('detallecotizacion as equipmentDetail')
                ->join('almacen as equipmentProduct', 'equipmentProduct.idalmacen', '=', 'equipmentDetail.almacen_idalmacen')
                ->leftJoin('tipoelemento as equipmentType', 'equipmentType.idtipoElemento', '=', 'equipmentProduct.tipoElemento_idtipoElemento')
                ->leftJoin('modelo as equipmentModel', 'equipmentModel.idmodelo', '=', 'equipmentProduct.modelo_idmodelo')
                ->leftJoin('marca as equipmentBrand', 'equipmentBrand.idmarca', '=', 'equipmentModel.marca_idmarca')
                ->whereIn('equipmentDetail.iddetalleCotizacion', $equipmentDetailIds)
                ->get([
                    'equipmentDetail.iddetalleCotizacion as detailId',
                    'equipmentProduct.detalle as product',
                    'equipmentType.nombre as type',
                    'equipmentBrand.nombreMarca as brand',
                    'equipmentModel.nombreModelo as model',
                ])
                ->keyBy(fn (object $product): string => (string) $product->detailId);
        }

        foreach ($temporaryEquipment as $equipmentId => $units) {
            if (!is_array($units)) {
                continue;
            }

            $product = $equipmentProductsByDetail->get((string) $equipmentId);
            foreach ($units as $unitIndex => $imeiValues) {
                $plate = mb_strtoupper(trim((string) ($tempData['placas'][$equipmentId][$unitIndex] ?? '')));
                if ($plate === '') {
                    continue;
                }

                $identifiers = collect(is_array($imeiValues) ? $imeiValues : [$imeiValues])
                    ->flatten()
                    ->map(fn ($identifier): string => trim((string) $identifier))
                    ->filter()
                    ->unique()
                    ->values();
                $unitKey = (string) $equipmentId . ':' . (string) $unitIndex;
                foreach ($identifiers as $identifier) {
                    $equipmentDevicesByUnitKey[$unitKey][] = [
                        'brand' => trim((string) ($product->brand ?? '')),
                        'model' => trim((string) ($product->model ?? '')),
                        'identifier' => $identifier,
                        'type' => trim((string) ($product->type ?? '')) ?: 'Equipo',
                        'product' => trim((string) ($product->product ?? '')) ?: 'Equipo asignado',
                        'category' => 'equipment',
                    ];
                    $equipmentDevicesByPlate[$plate][] = [
                        'brand' => trim((string) ($product->brand ?? '')),
                        'model' => trim((string) ($product->model ?? '')),
                        'identifier' => $identifier,
                        'type' => trim((string) ($product->type ?? '')) ?: 'Equipo',
                        'product' => trim((string) ($product->product ?? '')) ?: 'Equipo asignado',
                        'category' => 'equipment',
                    ];
                    $deviceIdentifiersByUnitKey[$unitKey][mb_strtoupper($identifier)] = true;
                }
            }
        }

        foreach (($tempData['planes'] ?? []) as $equipmentId => $units) {
            if (! is_array($units)) {
                continue;
            }

            foreach ($units as $unitIndex => $assignedServices) {
                $plate = trim((string) ($tempData['placas'][$equipmentId][$unitIndex] ?? ''));
                $phoneNumber = trim((string) ($tempData['numeros'][$equipmentId][$unitIndex] ?? ''));
                if ($plate === '') {
                    continue;
                }
                $unitKey = (string) $equipmentId . ':' . (string) $unitIndex;

                foreach (is_array($assignedServices) ? $assignedServices : [$assignedServices] as $assignedService) {
                    [$serviceId] = array_pad(explode('_', (string) $assignedService, 2), 2, '');
                    if ($serviceId === '') {
                        continue;
                    }

                    $key = $serviceId.'|'.mb_strtoupper($plate);
                    if ($phoneNumber !== '') {
                        $phoneNumbersByServiceAndPlate[$key] ??= $phoneNumber;
                        $phoneNumbersByUnitKey[$unitKey][$key] = $phoneNumber;
                    }
                }
            }
        }

        foreach (($tempData['planes'] ?? []) as $equipmentId => $units) {
            if (!is_array($units)) {
                continue;
            }
            foreach ($units as $unitIndex => $assignedServices) {
                $unitKey = (string) $equipmentId . ':' . (string) $unitIndex;
                foreach (is_array($assignedServices) ? $assignedServices : [$assignedServices] as $assignedService) {
                    [$componentId, $componentUnit] = array_pad(explode('_', (string) $assignedService, 2), 2, '');
                    if ($componentId === '' || $componentUnit === '') {
                        continue;
                    }
                    $imeiValues = data_get($tempData, 'component_imeis.' . $componentId . '.' . $componentUnit);
                    if ($imeiValues === null) {
                        continue;
                    }
                    foreach (collect(is_array($imeiValues) ? $imeiValues : [$imeiValues])->flatten() as $identifier) {
                        $identifier = trim((string) $identifier);
                        if ($identifier !== '') {
                            $deviceIdentifiersByUnitKey[$unitKey][mb_strtoupper($identifier)] = true;
                        }
                    }
                }
            }
        }

        $operation = DB::table('operacion')
            ->where('ticket_idticket', $ticketId)
            ->first(['idoperacion', 'estado']);

        if (! $operation || ! in_array((string) $operation->estado, ['0', '1', '2', '3'], true)) {
            return [
                'programmedOperation' => null,
                'programmedAssignments' => [],
            ];
        }

        $detailColumns = [
            'detail.iddetalleOperacion as detailId',
            'detail.assignment as assignmentKey',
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
        ];
        if (Schema::hasColumn('detalleOperacion', 'imagen')) {
            $detailColumns[] = 'detail.imagen as imagePath';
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
            ->get($detailColumns);

        if ($rows->isEmpty()) {
            return [
                'programmedOperation' => [
                    'id' => (int) $operation->idoperacion,
                    'status' => (string) $operation->estado,
                    'status_label' => match ((string) $operation->estado) {
                        '2' => 'Finalizado',
                        '3' => 'Excluido',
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

        $assignmentUnitByDetailId = [];
        $serviceCountsByUnit = [];
        if ($separateEquipmentUnits) {
            $candidateUnitsByServicePlate = [];
            $candidateUnitsByAssignmentKey = [];
            foreach ((array) ($tempData['planes'] ?? []) as $equipmentId => $units) {
                if (!is_array($units)) {
                    continue;
                }
                foreach ($units as $unitIndex => $assignedServices) {
                    $plate = mb_strtoupper(trim((string) ($tempData['placas'][$equipmentId][$unitIndex] ?? '')));
                    if ($plate === '') {
                        continue;
                    }
                    $unitKey = (string) $equipmentId . ':' . (string) $unitIndex;
                    $assignmentOccurrences = [];
                    foreach (is_array($assignedServices) ? $assignedServices : [$assignedServices] as $assignedService) {
                        [$serviceId] = array_pad(explode('_', (string) $assignedService, 2), 2, '');
                        if ($serviceId === '') {
                            continue;
                        }
                        $assignedServiceKey = (string) $assignedService;
                        $occurrence = $assignmentOccurrences[$assignedServiceKey] ?? 0;
                        $assignmentOccurrences[$assignedServiceKey] = $occurrence + 1;
                        $assignmentKey = hash('sha256', implode('|', [
                            'vista1',
                            (string) $equipmentId,
                            (string) $unitIndex,
                            $assignedServiceKey,
                            (string) $occurrence,
                        ]));
                        $candidateUnitsByAssignmentKey[$assignmentKey] = $unitKey;
                        $candidateUnitsByServicePlate[$serviceId . '|' . $plate][] = $unitKey;
                        $serviceCountsByUnit[$unitKey][$serviceId] =
                            ($serviceCountsByUnit[$unitKey][$serviceId] ?? 0) + 1;
                    }
                }
            }

            foreach ($rows as $detail) {
                $assignmentKey = trim((string) ($detail->assignmentKey ?? ''));
                if ($assignmentKey !== '' && isset($candidateUnitsByAssignmentKey[$assignmentKey])) {
                    $assignmentUnitByDetailId[(string) $detail->detailId] =
                        $candidateUnitsByAssignmentKey[$assignmentKey];
                }
            }

            foreach ($rows
                ->filter(fn (object $detail): bool =>
                    !isset($assignmentUnitByDetailId[(string) $detail->detailId])
                )
                ->groupBy(fn (object $detail): string =>
                    (string) $detail->serviceId . '|'
                    . mb_strtoupper(trim((string) $detail->plate))
                ) as $servicePlateKey => $details
            ) {
                $candidateUnitKeys = array_values(array_unique(
                    $candidateUnitsByServicePlate[$servicePlateKey] ?? []
                ));
                $orderedDetails = $details->sortBy('detailId')->values();
                foreach ($orderedDetails as $index => $detail) {
                    $assignmentUnitByDetailId[(string) $detail->detailId] =
                        $candidateUnitKeys[$index]
                        ?? (count($candidateUnitKeys) === 1
                            ? $candidateUnitKeys[0]
                            : 'detail:' . $detail->detailId);
                }
            }
        }

        $assignments = $rows
            ->groupBy(function (object $row) use ($separateEquipmentUnits, $assignmentUnitByDetailId): string {
                if (!$separateEquipmentUnits) {
                    return mb_strtoupper(trim((string) $row->plate));
                }

                return $assignmentUnitByDetailId[(string) $row->detailId]
                    ?? 'detail:' . $row->detailId;
            })
            ->map(function (Collection $details, string $unitKey) use (
                $devicesByDetail,
                $deviceTypesByIdentifier,
                $phoneNumbersByServiceAndPlate,
                $phoneNumbersByUnitKey,
                $equipmentDevicesByUnitKey,
                $equipmentDevicesByPlate,
                $deviceIdentifiersByUnitKey,
                $serviceCountsByUnit,
                $temporaryVehiclesByPlate,
                $separateEquipmentUnits
            ): array {
                $first = $details->first();
                $plateKey = mb_strtoupper(trim((string) $first->plate));
                $serviceIds = $details->pluck('serviceId')
                    ->map(fn ($id): int => (int) $id)
                    ->filter(fn (int $id): bool => $id > 0)
                    ->unique()
                    ->values()
                    ->all();
                $services = $details
                    ->map(fn (object $detail): string => trim((string) ($detail->serviceName ?? '')) ?: 'Servicio del ticket')
                    ->unique()
                    ->values()
                    ->all();
                $servicesWithQuantity = $details
                    ->groupBy(fn (object $detail): int => (int) $detail->serviceId)
                    ->map(function (Collection $serviceDetails, int $serviceId) use ($serviceCountsByUnit, $unitKey): array {
                        $serviceName = trim((string) ($serviceDetails->first()->serviceName ?? '')) ?: 'Servicio del ticket';

                        return [
                            'name' => $serviceName,
                            'quantity' => max(1, (int) ($serviceCountsByUnit[$unitKey][$serviceId] ?? 1)),
                        ];
                    })
                    ->values()
                    ->all();
                $phoneNumber = (string) ($details
                    ->map(fn (object $detail): string => trim((string) (
                        $phoneNumbersByServiceAndPlate[(int) $detail->serviceId.'|'.$plateKey] ?? ''
                    )))
                    ->first(fn (string $phone): bool => $phone !== '') ?? '');
                if ($separateEquipmentUnits && isset($phoneNumbersByUnitKey[$unitKey])) {
                    $phoneNumber = (string) collect($phoneNumbersByUnitKey[$unitKey])
                        ->first(fn (string $phone): bool => $phone !== '');
                }
                $temporaryVehicle = $temporaryVehiclesByPlate->get($plateKey, []);
                $vehicleBrand = trim((string) ($first->vehicleBrand ?? ''));
                $vehicleModel = trim((string) ($first->vehicleModel ?? ''));

                if ($vehicleBrand === '') {
                    $vehicleBrand = trim((string) ($temporaryVehicle['marca'] ?? ''));
                }
                if ($vehicleModel === '') {
                    $vehicleModel = trim((string) ($temporaryVehicle['modelo'] ?? ''));
                }
                $actualStart = $details->min('actual_start');
                $actualEnd = $details->max('actual_end');
                $hasActualSchedule = trim((string) ($actualStart ?? '')) !== ''
                    && trim((string) ($actualEnd ?? '')) !== '';
                $start = $hasActualSchedule ? $actualStart : $details->min('start');
                $end = $hasActualSchedule ? $actualEnd : $details->max('end');
                $allExcluded = $details->every(fn (object $detail): bool => (string) $detail->estado === '3');
                $allFinalized = $details->every(fn (object $detail): bool => (string) $detail->estado === '2');
                $allScheduled = $details->every(fn (object $detail): bool => (string) $detail->estado === '0');
                $isFuture = $start !== null
                    && Carbon::parse($start)->toDateString() > Carbon::today()->toDateString();
                $imagePath = (string) ($details
                    ->first(fn (object $detail): bool => trim((string) ($detail->imagePath ?? '')) !== '')
                    ->imagePath ?? '');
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
                $exactUnitIdentifiers = $separateEquipmentUnits
                    ? ($deviceIdentifiersByUnitKey[$unitKey] ?? [])
                    : [];
                if ($exactUnitIdentifiers !== []) {
                    $devices = collect($devices)
                        ->filter(fn (array $device): bool =>
                            isset($exactUnitIdentifiers[mb_strtoupper(trim((string) ($device['identifier'] ?? '')))])
                        )
                        ->values()
                        ->all();
                }
                $exactEquipmentIdentifiers = collect($equipmentDevicesByUnitKey[$unitKey] ?? [])
                    ->map(fn (array $device): string => mb_strtoupper(trim((string) ($device['identifier'] ?? ''))))
                    ->filter()
                    ->all();
                $exactEquipmentLookup = array_fill_keys($exactEquipmentIdentifiers, true);
                $devices = collect($devices)
                    ->map(function (array $device) use ($exactEquipmentLookup): array {
                        $identifier = mb_strtoupper(trim((string) ($device['identifier'] ?? '')));
                        $type = mb_strtolower(trim((string) ($device['type'] ?? '')), 'UTF-8');
                        $device['category'] = isset($exactEquipmentLookup[$identifier])
                            ? 'equipment'
                            : (str_contains($type, 'sensor') ? 'sensor' : 'accessory');

                        return $device;
                    })
                    ->values()
                    ->all();
                $hasEquipmentDevice = collect($devices)->contains(function (array $device): bool {
                    $type = mb_strtolower(trim((string) ($device['type'] ?? '')), 'UTF-8');

                    return !str_contains($type, 'sensor') && !str_contains($type, 'accesor');
                });
                if (!$hasEquipmentDevice) {
                    $devices = array_merge(
                        $devices,
                        $separateEquipmentUnits
                            ? ($equipmentDevicesByUnitKey[$unitKey] ?? [])
                            : ($equipmentDevicesByPlate[$plateKey] ?? [])
                    );
                }

                return [
                    'completion_key' => $separateEquipmentUnits ? $unitKey : $plateKey,
                    'unit_key' => $separateEquipmentUnits ? $unitKey : null,
                    'detail_ids' => $details->pluck('detailId')->map(fn ($id): int => (int) $id)->all(),
                    'detail_id' => (int) $first->detailId,
                    'service_id' => (int) $first->serviceId,
                    'service_ids' => $serviceIds,
                    'service_name' => implode(', ', $services),
                    'services' => $services,
                    'services_with_quantity' => $servicesWithQuantity,
                    'plate' => (string) $first->plate,
                    'image_path' => $imagePath,
                    'phone_number' => $phoneNumber,
                    'vehicle_brand' => $vehicleBrand,
                    'vehicle_model' => $vehicleModel,
                    'start' => $start,
                    'end' => $end,
                    'location' => (string) ($first->location ?? ''),
                    'coordinates' => (string) ($first->coordinates ?? ''),
                    'observation' => (string) ($details->first(fn (object $detail): bool => trim((string) ($detail->observation ?? '')) !== '')->observation ?? ''),
                    'status' => $allExcluded
                        ? 'Excluido'
                        : ($allFinalized
                            ? 'Finalizado'
                            : ($allScheduled && $isFuture ? 'Programado' : 'En proceso')),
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
                    '3' => 'Excluido',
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

            $excludedUnitLookup = array_fill_keys(
                TicketVista6Exclusions::equipmentUnitKeys($tempData),
                true
            );
            $excludedComponentLookup = TicketVista6Exclusions::componentKeyLookup($tempData);
            foreach (['imeis' => 'imeis', 'component_imeis' => 'imeis', 'numeros' => 'numbers'] as $field => $resourceType) {
                foreach (is_array($tempData[$field] ?? null) ? $tempData[$field] : [] as $detailId => $units) {
                    if (!is_array($units)) {
                        continue;
                    }

                    foreach ($units as $unitIndex => $value) {
                        $reservationKey = (string) $detailId . ':' . (string) $unitIndex;
                        if (($field === 'component_imeis' && isset($excludedComponentLookup[$reservationKey]))
                            || ($field !== 'component_imeis' && isset($excludedUnitLookup[$reservationKey]))) {
                            continue;
                        }
                        foreach (is_array($value) ? $value : [$value] as $resourceValue) {
                            if (!is_scalar($resourceValue)) {
                                continue;
                            }

                            $normalized = mb_strtoupper(trim((string) $resourceValue));
                            if ($normalized !== '') {
                                $reserved[$resourceType][$normalized] = true;
                            }
                        }
                    }
                }
            }

            $niaComponentImeis = data_get(
                $tempData,
                'operation_' . self::ACCESSORY_INSTALLATION_OPERATION_ID . '.view_9.component_imeis',
                []
            );
            if (is_array($niaComponentImeis)) {
                foreach (collect($niaComponentImeis)->flatten() as $value) {
                    if (!is_scalar($value)) {
                        continue;
                    }

                    $normalized = mb_strtoupper(trim((string) $value));
                    if ($normalized !== '') {
                        $reserved['imeis'][$normalized] = true;
                    }
                }
            }
        }

        return $reserved;
    }

    /**
     * @return array<int, int>
     */
    private function releasedOperationDetailIds(): array
    {
        if (!Schema::hasTable('ticket')
            || !Schema::hasTable('operacion')
            || !Schema::hasTable('detalleOperacion')) {
            return [];
        }

        $excludedPlatesByTicket = [];
        $tickets = DB::table('ticket')
            ->whereNotNull('temp_data')
            ->whereNotIn(DB::raw("LOWER(COALESCE(estado, ''))"), ['resuelto', 'cancelado', 'anulado'])
            ->get(['idticket', 'temp_data']);
        foreach ($tickets as $ticket) {
            $tempData = json_decode((string) ($ticket->temp_data ?? ''), true);
            if (!is_array($tempData)) {
                continue;
            }

            $excludedPlates = TicketVista6Exclusions::plateLookup($tempData);
            if ($excludedPlates === []) {
                continue;
            }

            $excludedPlatesByTicket[(int) $ticket->idticket] = $excludedPlates;
        }
        if ($excludedPlatesByTicket === []) {
            return [];
        }

        $operations = DB::table('operacion')
            ->whereIn('ticket_idticket', array_keys($excludedPlatesByTicket))
            ->get(['idoperacion', 'ticket_idticket']);
        $ticketIdsByOperation = $operations->mapWithKeys(fn (object $operation): array => [
            (int) $operation->idoperacion => (int) $operation->ticket_idticket,
        ]);
        if ($ticketIdsByOperation->isEmpty()) {
            return [];
        }

        $releasedDetailIds = [];
        $details = DB::table('detalleOperacion')
            ->whereIn('operacion_idoperacion', $ticketIdsByOperation->keys())
            ->get(['iddetalleOperacion', 'operacion_idoperacion', 'vehiculo_placa']);
        foreach ($details as $detail) {
            $ticketId = $ticketIdsByOperation->get((int) $detail->operacion_idoperacion);
            $plate = mb_strtoupper(trim((string) ($detail->vehiculo_placa ?? '')));
            if ($ticketId !== null
                && $plate !== ''
                && isset($excludedPlatesByTicket[$ticketId][$plate])) {
                $releasedDetailIds[] = (int) $detail->iddetalleOperacion;
            }
        }

        return array_values(array_unique($releasedDetailIds));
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

                $planItem = $servicios->firstWhere('iddetalleCotizacion', $detailId);
                $credentialAlreadySaved = $this->credentialAlreadySavedForPlan(
                    (string) $primeraCot->cliente_idcliente,
                    (int) ($planItem->almacen_idalmacen ?? 0)
                );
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

    private function credentialAlreadySavedForPlan(string $clientId, int $warehouseId): bool
    {
        if ($clientId === '' || $warehouseId <= 0) {
            return false;
        }

        return DB::table('credenciales as c')
            ->join(
                'serviciocliente as sc',
                'sc.idservicioCliente',
                '=',
                'c.servicioCliente_idservicioCliente'
            )
            ->where('c.cliente_idcliente', $clientId)
            ->where('sc.cliente_idcliente', $clientId)
            ->where('sc.almacen_idalmacen', $warehouseId)
            ->exists();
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
            $cotizacionesToUpdate = DB::table('cotizacion')
                ->where('batch_id', $ref)
                ->get(['nroCotizacion', 'estado', 'total']);

            foreach ($cotizacionesToUpdate as $cotizacion) {
                $estadoAnterior = (string) $cotizacion->estado;
                if ($estadoAnterior === \App\Services\CotizacionService::STATE_ANULADO) {
                    continue;
                }
                $nuevoEstado = $this->quotationStateAfterTicketCompletion(
                    (string) $cotizacion->nroCotizacion,
                    (float) ($cotizacion->total ?? 0)
                );
                if ($estadoAnterior === $nuevoEstado) {
                    continue;
                }

                DB::table('cotizacion')->where('nroCotizacion', $cotizacion->nroCotizacion)->update([
                    'estado' => $nuevoEstado,
                ]);
                ($publishEvent)('ventas.cotizaciones', (string) $cotizacion->nroCotizacion, 'updated', [
                    'estado' => $nuevoEstado,
                ]);
            }
        } else {
            $cotizacion = DB::table('cotizacion')
                ->where('nroCotizacion', $ref)
                ->first(['estado', 'total']);
            if ($cotizacion) {
                $estadoAnterior = (string) $cotizacion->estado;
                if ($estadoAnterior === \App\Services\CotizacionService::STATE_ANULADO) {
                    return;
                }
                $nuevoEstado = $this->quotationStateAfterTicketCompletion($ref, (float) ($cotizacion->total ?? 0));
                if ($estadoAnterior === $nuevoEstado) {
                    return;
                }

                DB::table('cotizacion')->where('nroCotizacion', $ref)->update([
                    'estado' => $nuevoEstado,
                ]);
                ($publishEvent)('ventas.cotizaciones', (string) $ref, 'updated', [
                    'estado' => $nuevoEstado,
                ]);
            }
        }
    }

    private function quotationStateAfterTicketCompletion(string $quoteId, float $total): string
    {
        if ($total <= 0.01) {
            return \App\Services\CotizacionService::STATE_FINALIZADO;
        }

        if (Schema::hasColumn('cotizacion', 'fechaPago')) {
            $paymentDate = DB::table('cotizacion')->where('nroCotizacion', $quoteId)->value('fechaPago');
            if (!empty($paymentDate)) {
                return \App\Services\CotizacionService::STATE_FINALIZADO;
            }
        } elseif (Schema::hasColumn('cotizacion', 'fecha_pago')) {
            $paymentDate = DB::table('cotizacion')->where('nroCotizacion', $quoteId)->value('fecha_pago');
            if (!empty($paymentDate)) {
                return \App\Services\CotizacionService::STATE_FINALIZADO;
            }
        }

        if (Schema::hasTable('cuentasporcobrar')) {
            $receivable = DB::table('cuentasporcobrar')
                ->where('descripcion', 'COTIZACION:' . $quoteId)
                ->orderByDesc('idcuentasPorCobrar')
                ->first(['estado']);
            $receivableState = mb_strtoupper(trim((string) ($receivable->estado ?? '')), 'UTF-8');
            if (in_array($receivableState, ['CANCELADO', 'APROBADO', '3'], true)) {
                return \App\Services\CotizacionService::STATE_FINALIZADO;
            }
        }

        return \App\Services\CotizacionService::STATE_EJECUTADO_SP;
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
     * @return array<int, array{detailId:string,label:string,platform:string,suggestedUser:string,suggestedPassword:string}>
     */
    private function buildCredentialServices(iterable $servicios, array $assignments, iterable $cotizaciones = []): array
    {
        $servicesById = collect($servicios)->keyBy(fn ($service) => (string) $service->iddetalleCotizacion);
        $credentialServices = [];
        $seenLabels = [];
        $customerName = trim((string) collect($cotizaciones)
            ->map(fn ($cotizacion) => trim((string) (
                $cotizacion->razonSocial
                    ?? $cotizacion->nombreComercial
                    ?? $cotizacion->cliente_label
                    ?? ''
            )))
            ->first(fn (string $name): bool => $name !== ''));
        $customerNameParts = $customerName === ''
            ? []
            : preg_split('/\s+/u', $customerName, 2);
        $suggestedUser = trim((string) ($customerNameParts[0] ?? ''));
        $suggestedPassword = 'Peru1234$';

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
                        'suggestedUser' => $suggestedUser,
                        'suggestedPassword' => $suggestedPassword,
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

    public function ensureOperationForCompletedAccessoryInstallationView8(int $ticketId): ?int
    {
        return DB::transaction(function () use ($ticketId): ?int {
            $ticket = DB::table('ticket')
                ->where('idticket', $ticketId)
                ->lockForUpdate()
                ->first(['idticket', 'pedidoReferencia', 'temp_data', 'tipoOperacion_idtipoOperacion']);

            if (!$ticket
                || (int) $ticket->tipoOperacion_idtipoOperacion !== self::ACCESSORY_INSTALLATION_OPERATION_ID) {
                return null;
            }

            $view8Completed = DB::table('historialflujo')
                ->where('ticket_idticket', $ticketId)
                ->where('vista_idvista', 8)
                ->where(function ($query): void {
                    $query->whereIn('resultado', ['completado', 'finalizado'])
                        ->orWhere(function ($partialQuery): void {
                            $partialQuery->where('resultado', 'pendiente')
                                ->where('detalle', 'like', 'Avance parcial:%');
                        });
                })
                ->exists();
            if (!$view8Completed) {
                return null;
            }

            $tempData = json_decode((string) ($ticket->temp_data ?? ''), true);
            $operationKey = 'operation_' . self::ACCESSORY_INSTALLATION_OPERATION_ID;
            $assignments = data_get(
                is_array($tempData) ? $tempData : [],
                $operationKey . '.view_8.assignments',
                []
            );
            $plates = collect(is_array($assignments) ? $assignments : [])
                ->filter(fn ($assignment) => is_array($assignment)
                    && is_scalar($assignment['ready'] ?? null)
                    && filter_var($assignment['ready'] ?? false, FILTER_VALIDATE_BOOLEAN))
                ->pluck('vehicle_plate')
                ->map(fn ($plate) => trim((string) $plate))
                ->filter()
                ->unique(fn ($plate) => mb_strtoupper($plate))
                ->values();
            if ($plates->isEmpty()) {
                return null;
            }

            $detail = mb_substr(
                'Instalación de accesorio en unidad existente: ' . $plates->implode(', '),
                0,
                200
            );
            $existingOperation = DB::table('operacion')
                ->where('ticket_idticket', $ticketId)
                ->first(['idoperacion', 'detalle']);
            if ($existingOperation) {
                if ((string) ($existingOperation->detalle ?? '') !== $detail) {
                    DB::table('operacion')
                        ->where('idoperacion', $existingOperation->idoperacion)
                        ->update(['detalle' => $detail]);
                }

                return (int) $existingOperation->idoperacion;
            }

            $pedidoReferencia = trim((string) ($ticket->pedidoReferencia ?? ''));
            if ($pedidoReferencia === '' || mb_strlen($pedidoReferencia) > 15) {
                $pedidoReferencia = null;
            }

            $operationId = (int) DB::table('operacion')->insertGetId([
                'ticket_idticket' => $ticketId,
                'pedidoReferencia' => $pedidoReferencia,
                'coordinador' => null,
                'fechaHoraInicio' => null,
                'fechaHoraFin' => null,
                'estado' => '0',
                'detalle' => $detail,
            ]);

            return $operationId;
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
            $ticketColumns = ['temp_data', 'tipoOperacion_idtipoOperacion'];
            if (Schema::hasColumn('ticket', 'contacto_idcontacto')) {
                $ticketColumns[] = 'contacto_idcontacto';
            }
            $ticket = DB::table('ticket')
                ->where('idticket', $ticketId)
                ->lockForUpdate()
                ->first($ticketColumns);
            if (!$ticket) {
                throw new \RuntimeException('No se encontró el ticket para guardar los datos temporales.');
            }

            $decodedTempData = json_decode((string) ($ticket->temp_data ?? ''), true);
            $tempData = is_array($decodedTempData) ? $decodedTempData : [];

            if ($vistaId === 8
                && (int) $ticket->tipoOperacion_idtipoOperacion === self::ACCESSORY_INSTALLATION_OPERATION_ID) {
                $tempData = $this->persistAccessoryInstallationView8(
                    $request,
                    $tempData,
                    trim((string) ($ticket->contacto_idcontacto ?? '')),
                    $currentUser
                );
                DB::table('ticket')
                    ->where('idticket', $ticketId)
                    ->update(['temp_data' => json_encode($tempData, JSON_UNESCAPED_UNICODE)]);

                return $tempData;
            }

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

            $isAccessoryInstallationReview = (int) $ticket->tipoOperacion_idtipoOperacion
                === self::ACCESSORY_INSTALLATION_OPERATION_ID
                && in_array($vistaId, [9, 10, 11, 12], true);
            if ($isAccessoryInstallationReview && $request->has('comentario')) {
                $operationKey = 'operation_' . self::ACCESSORY_INSTALLATION_OPERATION_ID;
                $tempData[$operationKey]['view_' . $vistaId] = is_array(
                    $tempData[$operationKey]['view_' . $vistaId] ?? null
                ) ? $tempData[$operationKey]['view_' . $vistaId] : [];
                $tempData[$operationKey]['view_' . $vistaId]['comment'] = trim((string) $request->input('comentario'));
            }

            if (!$isAccessoryInstallationReview
                && $request->has('comentario')
                && $request->input('action') !== 'back_to_2'
                && ($request->input('action') !== 'save_progress'
                    || trim((string) $request->input('comentario')) !== '')
                && ($request->input('action') !== 'partial_save'
                    || trim((string) $request->input('comentario')) !== '')) {
                if ($vistaId === 1) {
                    $tempData['comentario_vista1'] = trim((string) $request->input('comentario'));
                    $tempData['comentario_vista1_usuario'] = $currentUser;
                }

                if ($vistaId === 3) {
                    $tempData['comentario_vista3'] = trim((string) $request->input('comentario'));
                }

                if ($vistaId === 4) {
                    $tempData['comentario_vista4'] = trim((string) $request->input('comentario'));
                }

                if ($vistaId === 5) {
                    $tempData['comentario_vista5'] = trim((string) $request->input('comentario'));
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
                if ($vistaId === 4) {
                    $tempData['comentario_devolucion_vista4'] = trim((string) $request->input('comentario_devolucion'));
                }
                if ($vistaId === 3) {
                    $tempData['comentario_devolucion_vista3'] = trim((string) $request->input('comentario_devolucion'));
                }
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
                && $request->has('credenciales')) {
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
                if ($vistaId === 5 && $request->exists('row_completion_pending')) {
                    $tempData['row_completion_pending'] = is_array($tempData['row_completion_pending'] ?? null)
                        ? $tempData['row_completion_pending']
                        : [];
                    $pendingRows = $request->input("row_completion_pending.{$vistaId}", []);
                    $tempData['row_completion_pending'][$vistaId] = is_array($pendingRows)
                        ? array_values(array_unique(array_map(
                            'strval',
                            array_filter($pendingRows, 'is_scalar')
                        )))
                        : [];
                }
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
                    foreach (['fecha_inicio', 'fecha_fin', 'ubicacion', 'latitud', 'longitud', 'contacto_idcontacto'] as $referenceKey) {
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

    private function persistAccessoryInstallationView8(
        \Illuminate\Http\Request $request,
        array $tempData,
        string $ticketContactId = '',
        string $currentUser = ''
    ): array {
        $operationKey = 'operation_' . self::ACCESSORY_INSTALLATION_OPERATION_ID;
        $operationData = is_array($tempData[$operationKey] ?? null)
            ? $tempData[$operationKey]
            : [];
        $storedView8Data = is_array($operationData['view_8'] ?? null)
            ? $operationData['view_8']
            : [];
        $storedProcessedAssignments = collect($storedView8Data['assignments'] ?? [])
            ->filter(fn ($assignment) => is_array($assignment) && !empty($assignment['processed']))
            ->values()
            ->all();
        $storedProcessedConfigurations = collect($storedView8Data['vehicle_configurations'] ?? [])
            ->filter(fn ($configuration) => is_array($configuration) && !empty($configuration['processed']))
            ->values()
            ->all();
        $location = $request->input('referencia_cliente', []);
        $location = is_array($location) ? $location : [];
        $rawAssignments = $request->input('assignments', []);
        if (!is_array($rawAssignments) || $rawAssignments === []) {
            $rawAssignments = [[
                'vehicle_plate' => $request->input('vehicle_plate', ''),
                'ready' => $request->input('ready', false),
                'selected_items' => $request->input('selected_items', []),
                'vehicle_programming' => $request->input('vehicle_programming', []),
            ]];
        }
        $assignedItemIds = [];
        $assignmentRows = collect($rawAssignments)
            ->filter(fn ($assignment) => is_array($assignment))
            ->map(function (array $assignment) use (&$assignedItemIds): array {
                $selectedIds = collect(is_array($assignment['selected_items'] ?? null)
                    ? $assignment['selected_items']
                    : [])
                    ->map(fn ($id) => trim((string) $id))
                    ->filter()
                    ->unique()
                    ->filter(function (string $id) use (&$assignedItemIds): bool {
                        if (isset($assignedItemIds[$id])) {
                            return false;
                        }

                        $assignedItemIds[$id] = true;
                        return true;
                    })
                    ->values()
                    ->all();
                $programming = is_array($assignment['vehicle_programming'] ?? null)
                    ? $assignment['vehicle_programming']
                    : [];
                $contactIsSpecific = is_scalar($programming['contacto_especifico'] ?? null)
                    && filter_var($programming['contacto_especifico'], FILTER_VALIDATE_BOOLEAN);

                return [
                    'vehicle_plate' => trim((string) ($assignment['vehicle_plate'] ?? '')),
                    'ready' => is_scalar($assignment['ready'] ?? null)
                        && filter_var($assignment['ready'], FILTER_VALIDATE_BOOLEAN),
                    'processed' => false,
                    'selected_items' => $selectedIds,
                    'vehicle_programming' => [
                        'fecha_inicio' => trim((string) ($programming['fecha_inicio'] ?? '')),
                        'fecha_fin' => trim((string) ($programming['fecha_fin'] ?? '')),
                        'ubicacion' => trim((string) ($programming['ubicacion'] ?? '')),
                        'latitud' => trim((string) ($programming['latitud'] ?? '')),
                        'longitud' => trim((string) ($programming['longitud'] ?? '')),
                        'contacto_idcontacto' => $contactIsSpecific
                            ? trim((string) ($programming['contacto_idcontacto'] ?? ''))
                            : '',
                        'contacto_especifico' => $contactIsSpecific ? '1' : '0',
                    ],
                ];
            })
            ->values()
            ->all();
        if ($assignmentRows === []) {
            $assignmentRows = [[
                'vehicle_plate' => '',
                'ready' => false,
                'processed' => false,
                'selected_items' => [],
                'vehicle_programming' => [],
            ]];
        }
        $referenceConfiguration = collect([
            'fecha_inicio',
            'fecha_fin',
            'ubicacion',
            'latitud',
            'longitud',
            'contacto_idcontacto',
        ])->mapWithKeys(fn ($key) => [$key => trim((string) ($location[$key] ?? ''))])->all();
        $generalContactId = $referenceConfiguration['contacto_idcontacto'] !== ''
            ? $referenceConfiguration['contacto_idcontacto']
            : trim((string) $ticketContactId);
        $vehicleConfigurations = collect($assignmentRows)
            ->map(function (array $assignment) use ($referenceConfiguration, $generalContactId): array {
                $programming = $assignment['vehicle_programming'];

                return [
                    'vehicle_plate' => $assignment['vehicle_plate'],
                    'ready' => $assignment['ready'],
                    'processed' => false,
                    'selected_items' => $assignment['selected_items'],
                    'fecha_inicio' => $programming['fecha_inicio'] !== ''
                        ? $programming['fecha_inicio']
                        : $referenceConfiguration['fecha_inicio'],
                    'fecha_fin' => $programming['fecha_fin'] !== ''
                        ? $programming['fecha_fin']
                        : $referenceConfiguration['fecha_fin'],
                    'ubicacion' => $programming['ubicacion'] !== ''
                        ? $programming['ubicacion']
                        : $referenceConfiguration['ubicacion'],
                    'latitud' => $programming['latitud'] !== ''
                        ? $programming['latitud']
                        : $referenceConfiguration['latitud'],
                    'longitud' => $programming['longitud'] !== ''
                        ? $programming['longitud']
                        : $referenceConfiguration['longitud'],
                    'contacto_idcontacto' => $programming['contacto_idcontacto'] !== ''
                        ? $programming['contacto_idcontacto']
                        : $generalContactId,
                ];
            })
            ->values()
            ->all();
        $assignmentRows = array_merge($storedProcessedAssignments, $assignmentRows);
        $vehicleConfigurations = array_merge($storedProcessedConfigurations, $vehicleConfigurations);
        $firstAssignment = $assignmentRows[0];
        $selectedItems = collect($assignmentRows)
            ->flatMap(fn ($assignment) => $assignment['selected_items'])
            ->unique()
            ->values()
            ->all();

        $operationData['view_8'] = [
            'assignments' => $assignmentRows,
            'vehicle_configurations' => $vehicleConfigurations,
            'general_contacto_idcontacto' => $generalContactId,
            'vehicle_plate' => $firstAssignment['vehicle_plate'],
            'ready' => $firstAssignment['ready'],
            'selected_items' => $selectedItems,
            'location' => [
                'fecha_inicio' => trim((string) ($location['fecha_inicio'] ?? '')),
                'fecha_fin' => trim((string) ($location['fecha_fin'] ?? '')),
                'ubicacion' => trim((string) ($location['ubicacion'] ?? '')),
                'latitud' => trim((string) ($location['latitud'] ?? '')),
                'longitud' => trim((string) ($location['longitud'] ?? '')),
                'contacto_idcontacto' => $generalContactId,
            ],
            'vehicle_programming' => $firstAssignment['vehicle_programming'],
            'comment' => trim((string) $request->input('comentario', '')),
            'comment_user' => $currentUser,
        ];
        $tempData[$operationKey] = $operationData;

        return $tempData;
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
            8 => ['operation_13.view_8.comment'],
            9 => ['operation_13.view_9.comment'],
            10 => ['operation_13.view_10.comment'],
            11 => ['operation_13.view_11.comment'],
            12 => ['operation_13.view_12.comment'],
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
                $isReturnedUnit = ($tempData['returned_equipment_units'][$unitKey]['status'] ?? '') === 'returned';
                $isLocked = $field === 'component_imeis'
                    ? isset($lockedComponents[$unitKey])
                    : isset($persistedUnitKeys[$unitKey]);
                if ($isLocked && !$isReturnedUnit) {
                    continue;
                }

                $previous = $existing[$detailId][$unitIndex] ?? null;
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
        $partialEquipmentRule = null;
        $partialEquipmentMissing = 0;
        $partialEquipmentUser = '';

        if ($ticketId > 0) {
            $historialRow = $this->getLatestHistorialForTicket($ticketId);
            if (!$historialRow && $tipoOperacionId > 0) {
                $historialRow = $this->ensureInitialHistorialForTicket(
                    $ticketId,
                    $tipoOperacionId,
                    (string) ($row->historial_usuario ?? $row->usuarioEmisor ?? $row->lock_usuario ?? '')
                );
            }
            $ticket = DB::table('ticket')
                ->where('idticket', $ticketId)
                ->first(['pedidoReferencia', 'temp_data']);
            if ($ticket) {
                $partialEquipmentMissing = $this->pendingPartialEquipmentMissingCount($ticket);
                $tempData = json_decode((string) ($ticket->temp_data ?? ''), true);
                $partialEquipmentUser = trim((string) (
                    is_array($tempData)
                        ? ($tempData['row_completion_users'][6] ?? '')
                        : ''
                ));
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
                    if ($partialEquipmentMissing > 0) {
                        $partialEquipmentRule = $reglas
                            ->filter(fn ($rule): bool => in_array(
                                (int) $rule->vista_idvista,
                                [1, 2, 3, 4, 5, 6],
                                true
                            ))
                            ->sortBy('vista_idvista')
                            ->last();
                    }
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
                    if ($partialEquipmentRule) {
                        $lastActivityRule = $partialEquipmentRule;
                        $lastActivityIndex = $reglas->search(
                            fn ($rule): bool => (int) $rule->idflujoregla
                                === (int) $partialEquipmentRule->idflujoregla
                        );
                        $nextPendingRule = $lastActivityIndex === false
                            ? $nextPendingRule
                            : $reglas->values()->get($lastActivityIndex + 1);
                        $progressedCount = $lastActivityIndex + 1;
                    }
                    $faseTexto = 'Avance: ' . $progressedCount . ' de ' . $reglas->count();
                    $etapaRealizada = $lastActivityRule
                        ? (trim((string) ($lastActivityRule->vista_nombre ?? '')) ?: 'Vista ' . $lastActivityRule->vista_idvista)
                        : '-';
                    $lastActivityProgress = $lastActivityRule
                        ? $latestRuleProgress->get($lastActivityRule->idflujoregla)
                        : null;
                    $lastActivityUsername = $partialEquipmentRule
                        ? $partialEquipmentUser
                        : trim((string) ($lastActivityProgress->usuario_usuario ?? ''));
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

    public function pendingPartialEquipmentMissingCount(object $ticket): int
    {
        $tempData = json_decode((string) ($ticket->temp_data ?? ''), true);
        $tempData = is_array($tempData) ? $tempData : [];
        $persistedUnits = array_keys((array) ($tempData['persisted_units'] ?? []));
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
        $excludedUnitLookup = array_fill_keys(
            TicketVista6Exclusions::equipmentUnitKeys($tempData),
            true
        );
        $missingUnits = 0;
        foreach ($expectedUnits as $item) {
            for ($unitIndex = 0; $unitIndex < (int) $item->cantidad; $unitIndex++) {
                $unitKey = $item->iddetalleCotizacion . ':' . $unitIndex;
                if (!isset($persistedLookup[$unitKey]) && !isset($excludedUnitLookup[$unitKey])) {
                    $missingUnits++;
                }
            }
        }

        return $missingUnits;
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
