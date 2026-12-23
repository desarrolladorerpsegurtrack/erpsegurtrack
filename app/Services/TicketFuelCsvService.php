<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

class TicketFuelCsvService
{
    private const EVIDENCE_DESCRIPTION_PREFIX = 'Tabla combustible ';

    /**
     * @return array<int, array{
     *     key: string,
     *     equipmentUnitKey: string,
     *     equipmentDetailId: string,
     *     equipmentIndex: int,
     *     serviceId: string,
     *     serviceUnitIndex: int,
     *     plate: string,
     *     label: string,
     *     detailIds: array<int, int>
     * }>
     */
    public function requirements(array $viewData): array
    {
        $requirements = [];
        $equipmentById = collect($viewData['equipamiento'] ?? [])
            ->keyBy(fn ($item): string => (string) ($item->iddetalleCotizacion ?? ''));
        $tempPlates = (array) data_get($viewData, 'tempData.placas', []);
        $programmedAssignmentsByUnit = collect($viewData['programmedAssignments'] ?? [])
            ->filter(fn ($assignment): bool => is_array($assignment))
            ->keyBy(fn (array $assignment): string => (string) ($assignment['unit_key'] ?? ''));

        foreach (['sensors', 'accessories'] as $category) {
            foreach ((array) data_get($viewData, "componentAssignments.{$category}", []) as $component) {
                if (stripos((string) ($component['tipo_nombre'] ?? ''), 'combustible') === false) {
                    continue;
                }

                $serviceId = (string) ($component['detailId'] ?? '');
                $serviceUnitIndex = $component['unitIndex'] ?? null;
                $equipmentDetailId = (string) ($component['equipmentDetailId'] ?? '');
                $equipmentIndex = $component['equipmentIndex'] ?? null;
                $key = (string) ($component['key'] ?? '');
                if (!ctype_digit($serviceId)
                    || !is_numeric($serviceUnitIndex)
                    || !ctype_digit($equipmentDetailId)
                    || !is_numeric($equipmentIndex)
                    || !preg_match('/^\d+_\d+$/', $key)) {
                    continue;
                }

                $equipmentIndex = (int) $equipmentIndex;
                $equipment = $equipmentById->get($equipmentDetailId);
                $plate = trim((string) (
                    $tempPlates[$equipmentDetailId][$equipmentIndex]
                    ?? ($equipment->placas_seleccionadas[$equipmentIndex] ?? '')
                ));
                $programmedAssignment = $programmedAssignmentsByUnit->get(
                    $equipmentDetailId . ':' . $equipmentIndex
                );
                $detailIds = is_array($programmedAssignment)
                    ? array_values(array_unique(array_filter(
                        array_map('intval', (array) ($programmedAssignment['detail_ids'] ?? [])),
                        fn (int $detailId): bool => $detailId > 0
                    )))
                    : [];
                $requirements[] = [
                    'key' => $key,
                    'equipmentUnitKey' => $equipmentDetailId . ':' . $equipmentIndex,
                    'equipmentDetailId' => $equipmentDetailId,
                    'equipmentIndex' => $equipmentIndex,
                    'serviceId' => $serviceId,
                    'serviceUnitIndex' => (int) $serviceUnitIndex,
                    'plate' => $plate,
                    'label' => trim((string) ($component['producto'] ?? 'Sensor de combustible')),
                    'detailIds' => $detailIds,
                ];
            }
        }

        return $requirements;
    }

    /**
     * Builds fuel CSV requirements for the NIA/accessory-installation flow.
     * Each requirement belongs to a plate and to a sensor or accessory item
     * assigned to that plate.
     *
     * @return array<int, array<string, mixed>>
     */
    public function niaRequirements(array $viewData): array
    {
        $requirements = [];
        $assignments = (array) ($viewData['allAssignmentRows'] ?? []);

        foreach (['sensors', 'accessories'] as $category) {
            $items = $viewData[$category] ?? [];
            foreach (collect($items)->values() as $item) {
                if (stripos((string) ($item->tipo_nombre ?? ''), 'combustible') === false) {
                    continue;
                }

                $assignmentKey = (string) ($item->assignment_key ?? '');
                if (!preg_match('/^(\d+)_unit_(\d+)$/', $assignmentKey, $matches)) {
                    continue;
                }

                $serviceId = $matches[1];
                $unitIndex = (int) $matches[2];
                $key = $serviceId . '_' . $unitIndex;
                $label = trim((string) ($item->producto ?? $item->detalle ?? 'Elemento combustible'));

                foreach ($assignments as $assignment) {
                    if (!is_array($assignment)) {
                        continue;
                    }
                    $selectedItems = (array) ($assignment['selected_items'] ?? []);
                    if (!in_array($assignmentKey, array_map('strval', $selectedItems), true)) {
                        continue;
                    }

                    $plate = mb_strtoupper(trim((string) ($assignment['vehicle_plate'] ?? '')));
                    if ($plate === '') {
                        continue;
                    }

                    $requirements[] = [
                        'key' => $key,
                        'equipmentUnitKey' => $plate,
                        'equipmentDetailId' => $serviceId,
                        'equipmentIndex' => $unitIndex - 1,
                        'serviceId' => $serviceId,
                        'serviceUnitIndex' => $unitIndex,
                        'plate' => $plate,
                        'label' => $label,
                    ];
                }
            }
        }

        $requirements = collect($requirements)
            ->unique(fn (array $requirement): string =>
                $requirement['key'] . '|' . $requirement['plate'])
            ->values()
            ->all();

        return $requirements;
    }

    /**
     * @param array<int, array<string, mixed>> $requirements
     * @return array<string, array{path: string, name: string, evidenceId: int|null}>
     */
    public function availableFiles(int $ticketId, array $requirements, array $tempData): array
    {
        $files = [];
        foreach ((array) ($tempData['combustible_csv'] ?? []) as $key => $metadata) {
            if (!is_array($metadata)) {
                continue;
            }
            $path = trim((string) ($metadata['path'] ?? ''));
            if ($path === '') {
                continue;
            }
            $files[(string) $key] = [
                'path' => $path,
                'name' => trim((string) ($metadata['name'] ?? '')) ?: basename($path),
                'evidenceId' => null,
            ];
        }

        if ($requirements === []
            || !Schema::hasTable('evidencia')
            || !Schema::hasColumn('evidencia', 'csv')
            || !Schema::hasTable('detalleOperacion')) {
            return $files;
        }

        $operationId = DB::table('operacion')
            ->where('ticket_idticket', $ticketId)
            ->value('idoperacion');
        if (!$operationId) {
            return $files;
        }

        $serviceIds = collect($requirements)->pluck('serviceId')->unique()->all();
        $evidenceRows = DB::table('evidencia as evidence')
            ->join(
                'detalleOperacion as detail',
                'detail.iddetalleOperacion',
                '=',
                'evidence.detalleOperacion_iddetalleOperacion'
            )
            ->where('detail.operacion_idoperacion', $operationId)
            ->whereIn('detail.detalleCotizacion_iddetalleCotizacion', $serviceIds)
            ->whereNotNull('evidence.csv')
            ->where('evidence.csv', '<>', '')
            ->orderBy('evidence.iddetTecnicoInstalacion')
            ->get([
                'evidence.iddetTecnicoInstalacion as evidenceId',
                'evidence.descripcion',
                'evidence.csv as path',
                'detail.detalleCotizacion_iddetalleCotizacion as serviceId',
                'detail.vehiculo_placa as plate',
            ]);

        $requirementsByMarker = collect($requirements)->keyBy(
            fn (array $requirement): string => $this->evidenceDescription($requirement['key'])
        );
        $unmarkedByAssignment = [];
        foreach ($evidenceRows as $row) {
            $path = trim((string) ($row->path ?? ''));
            if ($path === '') {
                continue;
            }

            $description = trim((string) ($row->descripcion ?? ''));
            $requirement = $requirementsByMarker->get($description);
            if ($requirement !== null) {
                $files[$requirement['key']] ??= [
                    'path' => $path,
                    'name' => basename($path),
                    'evidenceId' => (int) $row->evidenceId,
                ];
                continue;
            }

            $assignmentKey = (string) $row->serviceId . '|' . mb_strtoupper(trim((string) $row->plate));
            $unmarkedByAssignment[$assignmentKey][$path] = [
                'path' => $path,
                'name' => basename($path),
                'evidenceId' => (int) $row->evidenceId,
            ];
        }

        foreach ($requirements as $requirement) {
            if (isset($files[$requirement['key']]) || trim($requirement['plate']) === '') {
                continue;
            }

            $assignmentKey = $requirement['serviceId'] . '|' . mb_strtoupper($requirement['plate']);
            $available = $unmarkedByAssignment[$assignmentKey] ?? [];
            $file = array_shift($available);
            if ($file !== null) {
                $files[$requirement['key']] = $file;
                $unmarkedByAssignment[$assignmentKey] = $available;
            }
        }

        return $files;
    }

    /**
     * @param array<int, array<string, mixed>> $requirements
     * @param array<string, array<string, mixed>> $files
     * @return array<int, string>
     */
    public function missingEquipmentUnitKeys(array $requirements, array $files): array
    {
        return collect($requirements)
            ->filter(fn (array $requirement): bool => empty($files[$requirement['key']]['path']))
            ->pluck('equipmentUnitKey')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param array<int, array<string, mixed>> $requirements
     * @param array<string, array<string, mixed>> $files
     * @return array<string, string>
     */
    public function platesMissingCsv(array $requirements, array $files): array
    {
        $missing = [];
        foreach ($requirements as $requirement) {
            $plate = trim((string) $requirement['plate']);
            if ($plate !== '' && empty($files[$requirement['key']]['path'])) {
                $missing[mb_strtoupper($plate)] = $plate;
            }
        }

        return $missing;
    }

    /**
     * Save Vista 5 uploads and retain them until the corresponding operation detail exists.
     *
     * @param array<int, array<string, mixed>> $requirements
     * @param array<string, mixed> $uploads
     * @return array<int, string> Stored paths, for cleanup if a later request validation fails.
     */
    public function saveUploads(
        int $ticketId,
        string $username,
        array $requirements,
        mixed $uploads
    ): array {
        if (!is_array($uploads)) {
            throw ValidationException::withMessages([
                'combustible_csv' => 'La selección de archivos CSV no es válida.',
            ]);
        }

        $requirementLookup = collect($requirements)->keyBy('key');
        $validatedUploads = [];
        foreach ($uploads as $key => $file) {
            if ($file === null) {
                continue;
            }
            if (!is_string($key)
                || !$requirementLookup->has($key)
                || !$file instanceof UploadedFile) {
                throw ValidationException::withMessages([
                    'combustible_csv' => 'Uno de los CSV seleccionados no corresponde a un sensor de combustible.',
                ]);
            }

            $validator = Validator::make(
                ['file' => $file],
                ['file' => ['required', 'file', 'mimes:csv,xlsx', 'max:10240']],
                [
                    'file.mimes' => 'El archivo debe ser CSV o XLSX válido.',
                    'file.max' => 'El archivo no debe superar los 10 MB.',
                ]
            );
            $extension = strtolower($file->getClientOriginalExtension());
            if ($validator->fails() || !in_array($extension, ['csv', 'xlsx'], true)) {
                throw ValidationException::withMessages([
                    'combustible_csv' => $validator->fails()
                        ? $validator->errors()->all()
                        : 'El archivo debe tener extensión .csv o .xlsx.',
                ]);
            }

            $validatedUploads[$key] = $file;
        }

        if ($validatedUploads === []) {
            return [];
        }
        if (!Schema::hasTable('evidencia') || !Schema::hasColumn('evidencia', 'csv')) {
            throw ValidationException::withMessages([
                'combustible_csv' => 'La columna evidencia.csv no está disponible para guardar la tabla de combustible.',
            ]);
        }

        $storedPaths = [];
        $metadata = [];
        try {
            foreach ($validatedUploads as $key => $file) {
                $extension = strtolower($file->getClientOriginalExtension());
                $filename = Str::lower(Str::random(32)) . '.' . $extension;
                $path = $file->storeAs('fc', $filename, 'local');
                if (!is_string($path) || $path === '') {
                    throw ValidationException::withMessages([
                        'combustible_csv' => 'No se pudo guardar uno de los archivos CSV.',
                    ]);
                }
                $storedPaths[] = $path;
                $metadata[$key] = [
                    'path' => $path,
                    'name' => basename($file->getClientOriginalName()),
                    'uploaded_by' => $username,
                    'uploaded_at' => now()->format('Y-m-d H:i:s'),
                ];
            }

            DB::transaction(function () use ($ticketId, $requirements, $metadata): void {
                $ticket = DB::table('ticket')
                    ->where('idticket', $ticketId)
                    ->lockForUpdate()
                    ->first(['temp_data']);
                if (!$ticket) {
                    throw ValidationException::withMessages([
                        'combustible_csv' => 'No se encontró el ticket para guardar el CSV.',
                    ]);
                }

                $tempData = json_decode((string) ($ticket->temp_data ?? ''), true);
                $tempData = is_array($tempData) ? $tempData : [];
                $tempData['combustible_csv'] = is_array($tempData['combustible_csv'] ?? null)
                    ? $tempData['combustible_csv']
                    : [];
                foreach ($metadata as $key => $fileMetadata) {
                    $tempData['combustible_csv'][$key] = $fileMetadata;
                }
                DB::table('ticket')
                    ->where('idticket', $ticketId)
                    ->update(['temp_data' => json_encode($tempData, JSON_UNESCAPED_UNICODE)]);

                $this->syncEvidenceRows($ticketId, $requirements, $tempData);
            });
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($storedPaths);
            throw $exception;
        }

        return $storedPaths;
    }

    /**
     * Backfill uploads saved before their Vista 6 operation details were scheduled.
     *
     * @param array<int, array<string, mixed>> $requirements
     */
    public function syncPendingEvidence(int $ticketId, array $requirements, array $tempData): void
    {
        $this->syncEvidenceRows($ticketId, $requirements, $tempData);
    }

    /**
     * Remove fuel CSV uploads that are cleared by a ticket regression.
     *
     * @param array<string, mixed> $tempData
     * @param array<int, string> $persistedUnitKeys
     * @return array{tempData: array<string, mixed>, paths: array<int, string>}
     */
    public function cleanupRegressionUploads(array $tempData, array $persistedUnitKeys): array
    {
        $uploads = is_array($tempData['combustible_csv'] ?? null)
            ? $tempData['combustible_csv']
            : [];
        if ($uploads === []) {
            return ['tempData' => $tempData, 'paths' => []];
        }

        $preservedKeys = [];
        foreach ($persistedUnitKeys as $unitKey) {
            [$detailId, $unitIndex] = array_pad(explode(':', (string) $unitKey, 2), 2, '');
            if ($detailId === '' || !ctype_digit($unitIndex)) {
                continue;
            }
            foreach ((array) ($tempData['planes'][$detailId][$unitIndex] ?? []) as $assignment) {
                [$serviceId, $serviceUnit] = array_pad(explode('_', (string) $assignment, 2), 2, '');
                if ($serviceId !== '' && $serviceUnit !== '') {
                    $preservedKeys[$serviceId . '_' . $serviceUnit] = true;
                }
            }
        }

        $paths = [];
        foreach ($uploads as $key => $metadata) {
            if (isset($preservedKeys[(string) $key])) {
                continue;
            }
            $path = is_array($metadata) ? trim((string) ($metadata['path'] ?? '')) : '';
            if ($path !== '') {
                $paths[] = $path;
            }
            unset($uploads[$key]);
        }

        if ($uploads === []) {
            unset($tempData['combustible_csv']);
        } else {
            $tempData['combustible_csv'] = $uploads;
        }

        return ['tempData' => $tempData, 'paths' => array_values(array_unique($paths))];
    }

    /**
     * @param array<int, string> $paths
     */
    public function clearEvidencePaths(array $paths): void
    {
        if ($paths === []
            || !Schema::hasTable('evidencia')
            || !Schema::hasColumn('evidencia', 'csv')) {
            return;
        }

        DB::table('evidencia')
            ->whereIn('csv', $paths)
            ->update(['csv' => null]);
    }

    /**
     * @param array<int, string> $paths
     */
    public function deleteStoredFiles(array $paths): void
    {
        if ($paths !== []) {
            Storage::disk('local')->delete($paths);
        }
    }

    private function syncEvidenceRows(int $ticketId, array $requirements, array $tempData): void
    {
        if ($requirements === []
            || !Schema::hasTable('evidencia')
            || !Schema::hasColumn('evidencia', 'csv')
            || !Schema::hasTable('detalleOperacion')) {
            return;
        }

        $operationId = DB::table('operacion')
            ->where('ticket_idticket', $ticketId)
            ->value('idoperacion');
        if (!$operationId) {
            return;
        }

        foreach ($requirements as $requirement) {
            $metadata = $tempData['combustible_csv'][$requirement['key']] ?? null;
            $path = is_array($metadata) ? trim((string) ($metadata['path'] ?? '')) : '';
            $plate = trim((string) ($requirement['plate'] ?? ''));
            if ($path === '' || $plate === '') {
                continue;
            }

            $detailIds = array_values(array_unique(array_filter(
                array_map('intval', (array) ($requirement['detailIds'] ?? [])),
                fn (int $detailId): bool => $detailId > 0
            )));
            $detailId = $detailIds === []
                ? DB::table('detalleOperacion')
                    ->where('operacion_idoperacion', $operationId)
                    ->where('detalleCotizacion_iddetalleCotizacion', $requirement['serviceId'])
                    ->whereRaw('UPPER(TRIM(vehiculo_placa)) = ?', [mb_strtoupper($plate)])
                    ->orderBy('iddetalleOperacion')
                    ->value('iddetalleOperacion')
                : DB::table('detalleOperacion')
                    ->where('operacion_idoperacion', $operationId)
                    ->whereIn('iddetalleOperacion', $detailIds)
                    ->whereRaw('UPPER(TRIM(vehiculo_placa)) = ?', [mb_strtoupper($plate)])
                    ->orderBy('iddetalleOperacion')
                    ->value('iddetalleOperacion');
            if (!$detailId) {
                continue;
            }

            $description = $this->evidenceDescription($requirement['key']);
            $existingEvidence = DB::table('evidencia')
                ->where('detalleOperacion_iddetalleOperacion', $detailId)
                ->where('descripcion', $description)
                ->first(['iddetTecnicoInstalacion']);
            if ($existingEvidence) {
                DB::table('evidencia')
                    ->where('iddetTecnicoInstalacion', $existingEvidence->iddetTecnicoInstalacion)
                    ->update(['csv' => $path]);
                continue;
            }

            DB::table('evidencia')->insert([
                'detalleOperacion_iddetalleOperacion' => $detailId,
                'descripcion' => $description,
                'csv' => $path,
            ]);
        }
    }

    private function evidenceDescription(string $key): string
    {
        return self::EVIDENCE_DESCRIPTION_PREFIX . $key;
    }
}
