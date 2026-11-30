<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OperacionesProgramacionService
{
    public function attendanceData(int $operationId): array
    {
        $operation = DB::table('operacion as o')
            ->join('ticket as t', 't.idticket', '=', 'o.ticket_idticket')
            ->leftJoin('contacto as contact', 'contact.idcontacto', '=', 't.contacto_idcontacto')
            ->leftJoin('tipocontacto as contactType', 'contactType.idtipoContacto', '=', 'contact.tipoContacto_idtipoContacto')
            ->where('o.idoperacion', $operationId)
            ->first([
                'o.idoperacion',
                'o.estado',
                't.idticket',
                't.pedidoReferencia',
                't.temp_data',
                'contact.nombreApellido as contact_name',
                'contact.numero as contact_phone',
                'contactType.detalle as contact_type',
            ]);

        if (! $operation) {
            abort(404, 'No se encontró la operación solicitada.');
        }

        $quoteNumbers = $this->quoteNumbers((string) ($operation->pedidoReferencia ?? ''));
        $assignments = $this->serviceAssignmentsForTicket($operation, $quoteNumbers);
        $devices = $this->devicesForTicket($operation, $quoteNumbers);
        $registered = $this->registeredServiceRows($operationId);

        $clientName = $quoteNumbers->isEmpty()
            ? ''
            : (string) (DB::table('cotizacion as q')
                ->leftJoin('cliente as c', 'c.idcliente', '=', 'q.cliente_idcliente')
                ->whereIn('q.nroCotizacion', $quoteNumbers)
                ->value(DB::raw("COALESCE(NULLIF(TRIM(c.razonSocial), ''), NULLIF(TRIM(c.nombreComercial), ''))")) ?? '');

        return [
            'operation' => [
                'id' => (int) $operation->idoperacion,
                'ticket' => (int) $operation->idticket,
                'status' => (string) $operation->estado,
                'reference' => (string) ($operation->pedidoReferencia ?? ''),
                'client' => $clientName,
                'contact' => [
                    'name' => trim((string) ($operation->contact_name ?? '')),
                    'phone' => trim((string) ($operation->contact_phone ?? '')),
                    'type' => trim((string) ($operation->contact_type ?? '')),
                ],
            ],
            'assignments' => $this->publicServiceAssignments($assignments, $registered),
            'technicians' => $this->technicalStaff(),
            'registered' => $registered,
            'devices' => $devices,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function calendarServiceAssignmentsForOperation(int $operationId): array
    {
        $ticket = DB::table('operacion as o')
            ->join('ticket as t', 't.idticket', '=', 'o.ticket_idticket')
            ->where('o.idoperacion', $operationId)
            ->first(['t.pedidoReferencia', 't.temp_data']);

        if (! $ticket) {
            abort(404, 'No se encontró el ticket asociado a la programación.');
        }

        $quoteNumbers = $this->quoteNumbers((string) ($ticket->pedidoReferencia ?? ''));

        return $this->serviceAssignmentsForTicket($ticket, $quoteNumbers);
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    public function registerServices(int $operationId, array $request, string $username): array
    {
        $coordinator = $this->coordinatorName($username);
        $technicians = collect($this->technicalStaff())->keyBy('dni');

        return DB::transaction(function () use ($operationId, $request, $coordinator, $technicians): array {
            $operation = DB::table('operacion')
                ->where('idoperacion', $operationId)
                ->lockForUpdate()
                ->first();

            if (! $operation || (string) $operation->estado !== '0') {
                throw ValidationException::withMessages([
                    'operation_id' => 'Esta gestión ya no está disponible para programar.',
                ]);
            }

            $ticket = DB::table('ticket')
                ->where('idticket', $operation->ticket_idticket)
                ->first(['idticket', 'pedidoReferencia', 'temp_data']);

            if (! $ticket) {
                throw ValidationException::withMessages([
                    'operation_id' => 'No se encontró el ticket asociado a la gestión.',
                ]);
            }

            $quoteNumbers = $this->quoteNumbers((string) ($ticket->pedidoReferencia ?? ''));
            $assignments = collect($this->serviceAssignmentsForTicket($ticket, $quoteNumbers))
                ->keyBy(fn (array $assignment): string => $this->serviceAssignmentKey(
                    $assignment['service_id'],
                    $assignment['plate']
                ));

            if ($assignments->isEmpty()) {
                throw ValidationException::withMessages([
                    'services' => 'El ticket no tiene servicios técnicos asociados a una placa.',
                ]);
            }

            $startAt = Carbon::parse($request['fechaHoraInicio']);
            $endAt = Carbon::parse($request['fechaHoraFin']);
            if ($endAt->lt($startAt)) {
                throw ValidationException::withMessages([
                    'fechaHoraFin' => 'La fecha y hora de fin no puede ser anterior al inicio.',
                ]);
            }

            $submittedKeys = [];
            foreach ($request['services'] as $serviceRequest) {
                $serviceId = (int) $serviceRequest['service_id'];
                $plate = trim((string) $serviceRequest['vehicle_plate']);
                $key = $this->serviceAssignmentKey($serviceId, $plate);

                if (isset($submittedKeys[$key]) || ! $assignments->has($key)) {
                    throw ValidationException::withMessages([
                        'services' => 'Uno de los servicios no pertenece a la placa seleccionada.',
                    ]);
                }
                $submittedKeys[$key] = true;

                $alreadyRegistered = DB::table('detalleOperacion')
                    ->where('operacion_idoperacion', $operationId)
                    ->where('detalleCotizacion_iddetalleCotizacion', $serviceId)
                    ->where('vehiculo_placa', $plate)
                    ->exists();
                if ($alreadyRegistered) {
                    throw ValidationException::withMessages([
                        'services' => 'Ese servicio ya fue registrado para la placa '.$plate.'.',
                    ]);
                }

                $selectedTechnicians = collect($serviceRequest['technicians'] ?? [])
                    ->map(fn ($dni) => trim((string) $dni))
                    ->filter()
                    ->unique()
                    ->values();
                if ($selectedTechnicians->isEmpty()) {
                    throw ValidationException::withMessages([
                        'services' => 'Selecciona al menos un técnico para cada servicio.',
                    ]);
                }

                foreach ($selectedTechnicians as $dni) {
                    if (! $technicians->has($dni)) {
                        throw ValidationException::withMessages([
                            'services' => 'Uno de los técnicos ya no está activo o no pertenece al Área técnica.',
                        ]);
                    }
                }

                $assignment = $assignments->get($key);
                foreach ($selectedTechnicians as $dni) {
                    $detailId = DB::table('detalleOperacion')->insertGetId([
                        'operacion_idoperacion' => $operationId,
                        'detalleCotizacion_iddetalleCotizacion' => $serviceId,
                        'vehiculo_placa' => $plate,
                        'locacion' => trim((string) $request['location_name']),
                        'tecnico' => $dni,
                        'detNumerosDispositivo_iddetNumerosDispositivo' => null,
                        'ubicacionDispositivo' => number_format((float) $request['latitude'], 7, '.', '').' , '.number_format((float) $request['longitude'], 7, '.', ''),
                        'fechaHoraProgramada' => now()->format('Y-m-d H:i:s'),
                        'fechaHoraInicio' => $startAt->format('Y-m-d H:i:s'),
                        'fechaHoraFin' => $endAt->format('Y-m-d H:i:s'),
                        'estado' => '0',
                        'observacion' => trim((string) $request['observacion']),
                    ]);

                    $this->insertAssignmentDevices((int) $detailId, $assignment);
                }
            }

            $dateRange = DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->selectRaw('MIN(fechaHoraInicio) as fechaHoraInicio, MAX(fechaHoraFin) as fechaHoraFin')
                ->first();
            $registeredKeys = DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->whereNotNull('detalleCotizacion_iddetalleCotizacion')
                ->whereNotNull('vehiculo_placa')
                ->get(['detalleCotizacion_iddetalleCotizacion', 'vehiculo_placa'])
                ->mapWithKeys(fn (object $detail): array => [
                    $this->serviceAssignmentKey($detail->detalleCotizacion_iddetalleCotizacion, $detail->vehiculo_placa) => true,
                ]);
            $allRegistered = true;
            foreach ($assignments->keys() as $assignmentKey) {
                if (! $registeredKeys->has($assignmentKey)) {
                    $allRegistered = false;
                    break;
                }
            }

            DB::table('operacion')
                ->where('idoperacion', $operationId)
                ->update([
                    'coordinador' => $coordinator,
                    'fechaHoraInicio' => $dateRange->fechaHoraInicio,
                    'fechaHoraFin' => $dateRange->fechaHoraFin,
                    'estado' => $allRegistered ? '1' : '0',
                ]);

            return [
                'message' => $allRegistered
                    ? 'Se registraron los servicios. La gestión quedó programada.'
                    : 'Se registraron los servicios seleccionados.',
                'completed' => $allRegistered,
                'assignments' => $this->publicServiceAssignments(
                    $this->serviceAssignmentsForTicket($ticket, $quoteNumbers),
                    $this->registeredServiceRows($operationId)
                ),
                'registered' => $this->registeredServiceRows($operationId),
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    public function reprogramServices(int $operationId, array $request, string $username): array
    {
        $coordinator = $this->coordinatorName($username);
        $technicians = collect($this->technicalStaff())->keyBy('dni');

        return DB::transaction(function () use ($operationId, $request, $coordinator, $technicians): array {
            $operation = DB::table('operacion')
                ->where('idoperacion', $operationId)
                ->lockForUpdate()
                ->first();

            if (! $operation || (string) $operation->estado !== '1') {
                throw ValidationException::withMessages([
                    'operation_id' => 'Solo se pueden reprogramar gestiones que aún no estén finalizadas.',
                ]);
            }

            $ticket = DB::table('ticket')
                ->where('idticket', $operation->ticket_idticket)
                ->first(['idticket', 'pedidoReferencia', 'temp_data']);

            if (! $ticket) {
                throw ValidationException::withMessages([
                    'operation_id' => 'No se encontró el ticket asociado a la gestión.',
                ]);
            }

            $quoteNumbers = $this->quoteNumbers((string) ($ticket->pedidoReferencia ?? ''));
            $assignments = collect($this->serviceAssignmentsForTicket($ticket, $quoteNumbers))
                ->keyBy(fn (array $assignment): string => $this->serviceAssignmentKey(
                    $assignment['service_id'],
                    $assignment['plate']
                ));
            $startAt = Carbon::parse($request['fechaHoraInicio']);
            $endAt = Carbon::parse($request['fechaHoraFin']);
            if ($endAt->lt($startAt)) {
                throw ValidationException::withMessages([
                    'fechaHoraFin' => 'La fecha y hora de fin no puede ser anterior al inicio.',
                ]);
            }

            $submittedKeys = [];
            foreach ($request['services'] as $serviceRequest) {
                $serviceId = (int) $serviceRequest['service_id'];
                $plate = trim((string) $serviceRequest['vehicle_plate']);
                $key = $this->serviceAssignmentKey($serviceId, $plate);

                if (isset($submittedKeys[$key]) || ! $assignments->has($key)) {
                    throw ValidationException::withMessages([
                        'services' => 'Uno de los servicios no pertenece a la placa seleccionada.',
                    ]);
                }
                $submittedKeys[$key] = true;

                $selectedTechnicians = collect($serviceRequest['technicians'] ?? [])
                    ->map(fn ($dni) => trim((string) $dni))
                    ->filter()
                    ->unique()
                    ->values();
                if ($selectedTechnicians->isEmpty()) {
                    throw ValidationException::withMessages([
                        'services' => 'Selecciona al menos un técnico para cada servicio.',
                    ]);
                }
                foreach ($selectedTechnicians as $dni) {
                    if (! $technicians->has($dni)) {
                        throw ValidationException::withMessages([
                            'services' => 'Uno de los técnicos ya no está activo o no pertenece al Área técnica.',
                        ]);
                    }
                }

                $existingDetails = DB::table('detalleOperacion')
                    ->where('operacion_idoperacion', $operationId)
                    ->where('detalleCotizacion_iddetalleCotizacion', $serviceId)
                    ->where('vehiculo_placa', $plate)
                    ->orderBy('iddetalleOperacion')
                    ->lockForUpdate()
                    ->get(['iddetalleOperacion', 'estado']);

                if ($existingDetails->isEmpty()) {
                    throw ValidationException::withMessages([
                        'services' => 'Solo se pueden reprogramar servicios que ya estén registrados.',
                    ]);
                }
                if ($existingDetails->contains(fn (object $detail): bool => (string) $detail->estado === '1')) {
                    throw ValidationException::withMessages([
                        'services' => 'No se puede reprogramar un servicio que ya fue finalizado.',
                    ]);
                }

                $assignment = $assignments->get($key);
                foreach ($selectedTechnicians->values() as $index => $dni) {
                    $detailValues = [
                        'tecnico' => $dni,
                        'locacion' => trim((string) $request['location_name']),
                        'ubicacionDispositivo' => number_format((float) $request['latitude'], 7, '.', '').' , '.number_format((float) $request['longitude'], 7, '.', ''),
                        'fechaHoraInicio' => $startAt->format('Y-m-d H:i:s'),
                        'fechaHoraFin' => $endAt->format('Y-m-d H:i:s'),
                        'observacion' => trim((string) $request['observacion']),
                    ];

                    if (isset($existingDetails[$index])) {
                        DB::table('detalleOperacion')
                            ->where('iddetalleOperacion', $existingDetails[$index]->iddetalleOperacion)
                            ->update($detailValues);
                        continue;
                    }

                    $detailId = DB::table('detalleOperacion')->insertGetId(array_merge([
                        'operacion_idoperacion' => $operationId,
                        'detalleCotizacion_iddetalleCotizacion' => $serviceId,
                        'vehiculo_placa' => $plate,
                    ], $detailValues, [
                        'detNumerosDispositivo_iddetNumerosDispositivo' => null,
                        'fechaHoraProgramada' => now()->format('Y-m-d H:i:s'),
                        'estado' => '0',
                    ]));
                    $this->insertAssignmentDevices((int) $detailId, $assignment);
                }

                $removedDetailIds = $existingDetails->slice($selectedTechnicians->count())
                    ->pluck('iddetalleOperacion')
                    ->all();
                if ($removedDetailIds !== []) {
                    DB::table('complementoOperacion')
                        ->whereIn('detalleOperacion_iddetalleOperacion', $removedDetailIds)
                        ->delete();
                    DB::table('detalleOperacion')->whereIn('iddetalleOperacion', $removedDetailIds)->delete();
                }
            }

            $dateRange = DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->whereNotNull('detalleCotizacion_iddetalleCotizacion')
                ->whereNotNull('vehiculo_placa')
                ->selectRaw('MIN(fechaHoraInicio) as fechaHoraInicio, MAX(fechaHoraFin) as fechaHoraFin')
                ->first();
            DB::table('operacion')
                ->where('idoperacion', $operationId)
                ->update([
                    'coordinador' => $coordinator,
                    'fechaHoraInicio' => $dateRange->fechaHoraInicio,
                    'fechaHoraFin' => $dateRange->fechaHoraFin,
                ]);

            $registered = $this->registeredServiceRows($operationId);

            return [
                'message' => 'Se actualizaron los servicios reprogramados.',
                'completed' => true,
                'assignments' => $this->publicServiceAssignments(
                    $this->serviceAssignmentsForTicket($ticket, $quoteNumbers),
                    $registered
                ),
                'registered' => $registered,
            ];
        });
    }

    /**
     * @return array{assignmentFinalized: bool, operationFinalized: bool}
     */
    public function finalizeTicketAssignment(int $ticketId, int $detailId): array
    {
        return DB::transaction(function () use ($ticketId, $detailId): array {
            $operation = DB::table('operacion')
                ->where('ticket_idticket', $ticketId)
                ->lockForUpdate()
                ->first(['idoperacion', 'estado']);

            if (! $operation || (string) $operation->estado !== '1') {
                throw ValidationException::withMessages([
                    'programacion' => 'La operación no está programada o ya fue finalizada.',
                ]);
            }

            $detail = DB::table('detalleOperacion')
                ->where('iddetalleOperacion', $detailId)
                ->where('operacion_idoperacion', $operation->idoperacion)
                ->first(['detalleCotizacion_iddetalleCotizacion', 'vehiculo_placa']);

            if (! $detail || $detail->detalleCotizacion_iddetalleCotizacion === null || trim((string) $detail->vehiculo_placa) === '') {
                throw ValidationException::withMessages([
                    'programacion' => 'No se encontró el servicio programado para finalizar.',
                ]);
            }

            $assignmentDetails = DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operation->idoperacion)
                ->where('detalleCotizacion_iddetalleCotizacion', $detail->detalleCotizacion_iddetalleCotizacion)
                ->where('vehiculo_placa', $detail->vehiculo_placa);
            $assignmentFinalized = ! (clone $assignmentDetails)
                ->where(fn ($query) => $query->whereNull('estado')->orWhere('estado', '!=', '1'))
                ->exists();

            if (! $assignmentFinalized) {
                $assignmentDetails->update(['estado' => '1']);
            }

            $hasPendingDetails = DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operation->idoperacion)
                ->whereNotNull('detalleCotizacion_iddetalleCotizacion')
                ->whereNotNull('vehiculo_placa')
                ->where(fn ($query) => $query->whereNull('estado')->orWhere('estado', '!=', '1'))
                ->exists();
            $operationFinalized = ! $hasPendingDetails;

            if ($operationFinalized) {
                DB::table('operacion')
                    ->where('idoperacion', $operation->idoperacion)
                    ->update(['estado' => '2']);
            }

            return [
                'assignmentFinalized' => true,
                'operationFinalized' => $operationFinalized,
            ];
        });
    }

    /**
     * @return Collection<int, object>
     */
    private function quoteNumbers(string $reference): Collection
    {
        if ($reference === '') {
            return collect();
        }

        return DB::table('cotizacion')
            ->where('nroCotizacion', $reference)
            ->orWhere('batch_id', $reference)
            ->pluck('nroCotizacion')
            ->unique()
            ->values();
    }

    /**
     * @param  Collection<int, mixed>  $quoteNumbers
     * @return Collection<int, object>
     */
    private function servicesForQuotes(Collection $quoteNumbers): Collection
    {
        if ($quoteNumbers->isEmpty()) {
            return collect();
        }

        return DB::table('detallecotizacion as d')
            ->join('almacen as a', 'a.idalmacen', '=', 'd.almacen_idalmacen')
            ->join('tipoelemento as te', 'te.idtipoElemento', '=', 'a.tipoElemento_idtipoElemento')
            ->whereIn('d.cotizacion_nroCotizacion', $quoteNumbers)
            ->orderBy('d.iddetalleCotizacion')
            ->get([
                'd.iddetalleCotizacion',
                'd.cantidad',
                'a.detalle as producto',
                'te.nombre as tipoServicio',
            ])
            ->filter(fn (object $service): bool => str_starts_with(
                Str::upper(Str::ascii(trim((string) $service->producto))),
                'SERVICIO TECNICO:'
            ))
            ->values();
    }

    /**
     * @param  Collection<int, mixed>  $quoteNumbers
     * @return array<int, array<string, mixed>>
     */
    private function serviceAssignmentsForTicket(object $ticket, Collection $quoteNumbers): array
    {
        if ($quoteNumbers->isEmpty()) {
            return [];
        }

        $products = DB::table('detallecotizacion as d')
            ->join('almacen as a', 'a.idalmacen', '=', 'd.almacen_idalmacen')
            ->join('tipoelemento as te', 'te.idtipoElemento', '=', 'a.tipoElemento_idtipoElemento')
            ->leftJoin('modelo as mo', 'mo.idmodelo', '=', 'a.modelo_idmodelo')
            ->leftJoin('marca as ma', 'ma.idmarca', '=', 'mo.marca_idmarca')
            ->whereIn('d.cotizacion_nroCotizacion', $quoteNumbers)
            ->get([
                'd.iddetalleCotizacion',
                'd.cantidad',
                'a.detalle as producto',
                'te.nombre as tipoServicio',
                'ma.nombreMarca as marca',
                'mo.nombreModelo as modelo',
            ])
            ->keyBy(fn (object $product): int => (int) $product->iddetalleCotizacion);
        $services = $this->servicesForQuotes($quoteNumbers)->keyBy(
            fn (object $service): int => (int) $service->iddetalleCotizacion
        );
        $equipmentRows = $products->filter(fn (object $product): bool => str_starts_with(
            Str::upper(Str::ascii(trim((string) $product->tipoServicio))),
            'EQUIPO'
        ));
        $tempData = json_decode((string) ($ticket->temp_data ?? ''), true);
        $tempData = is_array($tempData) ? $tempData : [];
        $planAssignments = is_array($tempData['planes'] ?? null) ? $tempData['planes'] : [];

        if ($planAssignments === []) {
            $equipmentSlots = [];
            foreach ($equipmentRows as $equipment) {
                for ($index = 0; $index < (int) $equipment->cantidad; $index++) {
                    $equipmentSlots[] = [(string) $equipment->iddetalleCotizacion, $index];
                }
            }

            if ($equipmentSlots !== []) {
                $planUnitIndex = 0;
                foreach ($products->reject(fn (object $product): bool => str_starts_with(
                    Str::upper(Str::ascii(trim((string) $product->tipoServicio))),
                    'EQUIPO'
                )) as $product) {
                    for ($index = 1; $index <= (int) $product->cantidad; $index++) {
                        [$equipmentId, $equipmentIndex] = $equipmentSlots[$planUnitIndex % count($equipmentSlots)];
                        $planAssignments[$equipmentId][$equipmentIndex][] = $product->iddetalleCotizacion.'_'.$index;
                        $planUnitIndex++;
                    }
                }
            }
        }

        $devicesByPlate = collect($this->devicesForTicket($ticket, $quoteNumbers))
            ->filter(fn (array $device): bool => trim((string) $device['vehicle']) !== '')
            ->groupBy(fn (array $device): string => mb_strtoupper(trim((string) $device['vehicle'])));
        $componentIdentifiers = [];
        foreach (is_array($tempData['component_imeis'] ?? null) ? $tempData['component_imeis'] : [] as $unitValues) {
            foreach ($this->flattenIdentifiers($unitValues) as $identifier) {
                $componentIdentifiers[mb_strtoupper($identifier)] = true;
            }
        }
        $result = [];

        foreach ($equipmentRows as $equipment) {
            $equipmentId = (string) $equipment->iddetalleCotizacion;
            $equipmentAssignments = is_array($planAssignments[$equipmentId] ?? null)
                ? $planAssignments[$equipmentId]
                : [];

            foreach ($equipmentAssignments as $unitIndex => $assignedServices) {
                $plate = trim((string) ($tempData['placas'][$equipmentId][$unitIndex] ?? ''));
                if ($plate === '') {
                    continue;
                }

                $assignedServices = is_array($assignedServices) ? $assignedServices : [$assignedServices];
                foreach ($assignedServices as $assignedService) {
                    [$serviceId] = array_pad(explode('_', (string) $assignedService, 2), 2, '');
                    $service = $services->get((int) $serviceId);
                    if (! $service) {
                        continue;
                    }

                    $key = $this->serviceAssignmentKey($serviceId, $plate);
                    if (isset($result[$key])) {
                        continue;
                    }

                    $imeiValues = $tempData['imeis'][$equipmentId][$unitIndex] ?? [];
                    $plateDevices = $devicesByPlate->get(mb_strtoupper($plate), collect())->values()->all();
                    $components = collect($plateDevices)
                        ->filter(fn (array $device): bool => isset($componentIdentifiers[mb_strtoupper($device['identifier'])]))
                        ->values()
                        ->all();
                    $result[$key] = [
                        'service_id' => (int) $serviceId,
                        'service_name' => trim((string) ($service->producto ?? '')) ?: 'Servicio sin nombre',
                        'service_type' => trim((string) ($service->tipoServicio ?? '')),
                        'plate' => $plate,
                        'equipment' => trim((string) ($equipment->producto ?? '')) ?: 'Equipo',
                        'imei' => $this->flattenIdentifiers($imeiValues)[0] ?? '',
                        'vehicle_brand' => '',
                        'vehicle_model' => '',
                        'devices' => $plateDevices,
                        'components' => $components,
                    ];
                }
            }
        }

        $vehicleDetails = $this->vehicleDetailsForPlates(
            array_values(array_unique(array_column($result, 'plate')))
        );
        foreach ($result as &$assignment) {
            $vehicle = $vehicleDetails[mb_strtoupper($assignment['plate'])] ?? [];
            $assignment['vehicle_brand'] = $vehicle['brand'] ?? '';
            $assignment['vehicle_model'] = $vehicle['model'] ?? '';
        }
        unset($assignment);

        return array_values($result);
    }

    /**
     * @param  array<int, string>  $plates
     * @return array<string, array{brand: string, model: string}>
     */
    private function vehicleDetailsForPlates(array $plates): array
    {
        if ($plates === [] || ! Schema::hasTable('vehiculo')) {
            return [];
        }

        return DB::table('vehiculo')
            ->whereIn('placa', $plates)
            ->get(['placa', 'marca', 'modelo'])
            ->mapWithKeys(fn (object $vehicle): array => [
                mb_strtoupper(trim((string) $vehicle->placa)) => [
                    'brand' => trim((string) ($vehicle->marca ?? '')),
                    'model' => trim((string) ($vehicle->modelo ?? '')),
                ],
            ])
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $assignments
     * @param  array<int, array<string, mixed>>  $registered
     * @return array<int, array<string, mixed>>
     */
    private function publicServiceAssignments(array $assignments, array $registered): array
    {
        $registeredByKey = collect($registered)->keyBy(
            fn (array $row): string => $this->serviceAssignmentKey($row['service_id'], $row['plate'])
        );

        return collect($assignments)->map(function (array $assignment) use ($registeredByKey): array {
            $key = $this->serviceAssignmentKey($assignment['service_id'], $assignment['plate']);
            $saved = $registeredByKey->get($key);

            return [
                'service_id' => $assignment['service_id'],
                'service_name' => $assignment['service_name'],
                'service_type' => $assignment['service_type'],
                'plate' => $assignment['plate'],
                'equipment' => $assignment['equipment'],
                'imei' => $assignment['imei'],
                'vehicle_brand' => $assignment['vehicle_brand'],
                'vehicle_model' => $assignment['vehicle_model'],
                'devices' => $assignment['devices'],
                'components' => $assignment['components'],
                'registered' => $saved !== null,
                'technicians' => $saved['technicians'] ?? [],
                'schedule' => $saved === null ? null : [
                    'start' => $saved['start'],
                    'end' => $saved['end'],
                    'location' => $saved['location'],
                    'coordinates' => $saved['coordinates'],
                    'observation' => $saved['observation'],
                    'status' => $saved['status'],
                ],
            ];
        })->values()->all();
    }

    /**
     * @param  array<string, mixed>  $assignment
     */
    private function insertAssignmentDevices(int $detailId, array $assignment): void
    {
        foreach ($assignment['devices'] as $device) {
            DB::table('complementoOperacion')->insert([
                'detalleOperacion_iddetalleOperacion' => $detailId,
                'marca' => $device['brand'] !== '' ? mb_substr($device['brand'], 0, 50) : null,
                'modelo' => $device['model'] !== '' ? mb_substr($device['model'], 0, 50) : null,
                'identificador' => mb_substr($device['identifier'], 0, 50),
            ]);
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function registeredServiceRows(int $operationId): array
    {
        $rows = DB::table('detalleOperacion as d')
            ->leftJoin('personal as p', 'p.dniPersonal', '=', 'd.tecnico')
            ->leftJoin('detallecotizacion as dc', 'dc.iddetalleCotizacion', '=', 'd.detalleCotizacion_iddetalleCotizacion')
            ->leftJoin('almacen as a', 'a.idalmacen', '=', 'dc.almacen_idalmacen')
            ->where('d.operacion_idoperacion', $operationId)
            ->whereNotNull('d.detalleCotizacion_iddetalleCotizacion')
            ->whereNotNull('d.vehiculo_placa')
            ->orderBy('d.fechaHoraInicio')
            ->get([
                'd.detalleCotizacion_iddetalleCotizacion as service_id',
                'd.vehiculo_placa as plate',
                'd.locacion as location',
                'd.ubicacionDispositivo as coordinates',
                'd.fechaHoraInicio as start',
                'd.fechaHoraFin as end',
                'd.estado',
                'd.observacion as observation',
                'a.detalle as service_name',
                'p.dniPersonal as technician_id',
                'p.nombre as technician_name',
                'p.apellido as technician_lastname',
            ]);

        return $rows->groupBy(fn (object $row): string => $this->serviceAssignmentKey($row->service_id, $row->plate))
            ->map(function (Collection $details): array {
                $first = $details->first();

                return [
                    'service_id' => (int) $first->service_id,
                    'service_name' => trim((string) ($first->service_name ?? '')) ?: 'Servicio del ticket',
                    'plate' => (string) $first->plate,
                    'location' => (string) ($first->location ?? ''),
                    'coordinates' => (string) ($first->coordinates ?? ''),
                    'start' => $details->min('start'),
                    'end' => $details->max('end'),
                    'observation' => (string) ($first->observation ?? ''),
                    'status' => $details->every(fn (object $detail): bool => (string) $detail->estado === '1')
                        ? 'Finalizado'
                        : 'En proceso',
                    'technicians' => $details->map(fn (object $detail): array => [
                        'dni' => (string) ($detail->technician_id ?? ''),
                        'name' => trim((string) ($detail->technician_name ?? '').' '.(string) ($detail->technician_lastname ?? '')),
                    ])->filter(fn (array $technician): bool => $technician['name'] !== '')
                        ->unique('dni')
                        ->values()
                        ->all(),
                ];
            })
            ->values()
            ->all();
    }

    private function serviceAssignmentKey(int|string $serviceId, string $plate): string
    {
        return (int) $serviceId.'|'.mb_strtoupper(trim($plate));
    }

    /**
     * @return array<int, array{dni: string, name: string}>
     */
    private function technicalStaff(): array
    {
        return DB::table('personal as p')
            ->join('cargopersonal as c', 'c.idcargoPersonal', '=', 'p.cargoPersonal_idcargoPersonal')
            ->where('p.estado', '1')
            ->get(['p.dniPersonal', 'p.nombre', 'p.apellido', 'c.descripcion'])
            ->filter(fn (object $person): bool => Str::lower(Str::ascii(trim((string) $person->descripcion))) === 'area tecnica')
            ->map(fn (object $person): array => [
                'dni' => (string) $person->dniPersonal,
                'name' => trim((string) ($person->nombre ?? '').' '.(string) ($person->apellido ?? '')),
            ])
            ->filter(fn (array $person): bool => $person['name'] !== '')
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, mixed>  $quoteNumbers
     * @return array<int, array{product: string, type: string, brand: string, model: string, identifier: string, vehicle: string}>
     */
    private function devicesForTicket(object $ticket, Collection $quoteNumbers): array
    {
        if ($quoteNumbers->isEmpty()) {
            return [];
        }

        $productRows = DB::table('detallecotizacion as d')
            ->join('almacen as a', 'a.idalmacen', '=', 'd.almacen_idalmacen')
            ->join('tipoelemento as te', 'te.idtipoElemento', '=', 'a.tipoElemento_idtipoElemento')
            ->leftJoin('modelo as mo', 'mo.idmodelo', '=', 'a.modelo_idmodelo')
            ->leftJoin('marca as ma', 'ma.idmarca', '=', 'mo.marca_idmarca')
            ->whereIn('d.cotizacion_nroCotizacion', $quoteNumbers)
            ->get([
                'd.iddetalleCotizacion',
                'd.cantidad',
                'a.detalle as product',
                'te.nombre as type',
                'ma.nombreMarca as brand',
                'mo.nombreModelo as model',
            ])
            ->keyBy(fn (object $row): int => (int) $row->iddetalleCotizacion);

        $vehicleByIdentifier = $this->vehiclePlatesForTicket($ticket, $productRows);
        $devices = [];
        $tempData = json_decode((string) ($ticket->temp_data ?? ''), true);

        foreach (['imeis', 'component_imeis'] as $field) {
            $assignments = is_array($tempData) && is_array($tempData[$field] ?? null)
                ? $tempData[$field]
                : [];

            foreach ($assignments as $detailId => $values) {
                $product = $productRows->get((int) $detailId);
                if (! $product) {
                    continue;
                }

                foreach (is_array($values) ? $values : [$values] as $unitValues) {
                    foreach ($this->flattenIdentifiers($unitValues) as $identifier) {
                        $devices[mb_strtoupper($identifier)] = [
                            'product' => trim((string) ($product->product ?? '')) ?: 'Dispositivo del ticket',
                            'type' => trim((string) ($product->type ?? '')),
                            'brand' => trim((string) ($product->brand ?? '')),
                            'model' => trim((string) ($product->model ?? '')),
                            'identifier' => $identifier,
                            'vehicle' => $vehicleByIdentifier[mb_strtoupper($identifier)] ?? '',
                        ];
                    }
                }
            }
        }

        if (
            Schema::hasTable('pedido')
            && Schema::hasTable('detallepedido')
            && Schema::hasTable('ordenpedidoalmacen')
        ) {
            $orderDevices = DB::table('pedido as p')
                ->join('detallepedido as dp', 'dp.pedido_idpedido', '=', 'p.idpedido')
                ->join('ordenpedidoalmacen as opa', 'opa.detallePedido_iddetallePedido', '=', 'dp.iddetallePedido')
                ->join('almacen as a', 'a.idalmacen', '=', 'dp.almacen_idalmacen')
                ->join('tipoelemento as te', 'te.idtipoElemento', '=', 'a.tipoElemento_idtipoElemento')
                ->leftJoin('modelo as mo', 'mo.idmodelo', '=', 'a.modelo_idmodelo')
                ->leftJoin('marca as ma', 'ma.idmarca', '=', 'mo.marca_idmarca')
                ->where(function ($query) use ($quoteNumbers): void {
                    foreach ($quoteNumbers as $reference) {
                        $reference = (string) $reference;
                        $query->orWhere('p.documentoReferencia', $reference)
                            ->orWhere('p.documentoReferencia', 'like', $reference.',%')
                            ->orWhere('p.documentoReferencia', 'like', '%,'.$reference.',%')
                            ->orWhere('p.documentoReferencia', 'like', '%,'.$reference);
                    }
                })
                ->get([
                    'a.detalle as product',
                    'te.nombre as type',
                    'ma.nombreMarca as brand',
                    'mo.nombreModelo as model',
                    'opa.elementoAlmacen_imei as identifier',
                ]);

            foreach ($orderDevices as $device) {
                $identifier = trim((string) ($device->identifier ?? ''));
                if ($identifier === '') {
                    continue;
                }

                $devices[mb_strtoupper($identifier)] ??= [
                    'product' => trim((string) ($device->product ?? '')) ?: 'Dispositivo del ticket',
                    'type' => trim((string) ($device->type ?? '')),
                    'brand' => trim((string) ($device->brand ?? '')),
                    'model' => trim((string) ($device->model ?? '')),
                    'identifier' => $identifier,
                    'vehicle' => $vehicleByIdentifier[mb_strtoupper($identifier)] ?? '',
                ];
            }
        }

        return array_values($devices);
    }

    /**
     * @param  Collection<int, object>  $productRows
     * @return array<string, string>
     */
    private function vehiclePlatesForTicket(object $ticket, Collection $productRows): array
    {
        $tempData = json_decode((string) ($ticket->temp_data ?? ''), true);
        if (! is_array($tempData)) {
            return [];
        }

        $platesByIdentifier = [];

        foreach (is_array($tempData['imeis'] ?? null) ? $tempData['imeis'] : [] as $detailId => $unitValues) {
            foreach (is_array($unitValues) ? $unitValues : [$unitValues] as $unitIndex => $value) {
                $plate = trim((string) ($tempData['placas'][$detailId][$unitIndex] ?? ''));
                if ($plate === '') {
                    continue;
                }

                foreach ($this->flattenIdentifiers($value) as $identifier) {
                    $platesByIdentifier[mb_strtoupper($identifier)] = $plate;
                }
            }
        }

        $equipmentRows = $productRows->filter(
            fn (object $row): bool => str_starts_with(Str::upper(Str::ascii(trim((string) $row->type))), 'EQUIPO')
        );
        $serviceRows = $productRows->reject(
            fn (object $row): bool => str_starts_with(Str::upper(Str::ascii(trim((string) $row->type))), 'EQUIPO')
        );

        $assignments = is_array($tempData['planes'] ?? null) ? $tempData['planes'] : [];
        if ($assignments === []) {
            $equipmentSlots = [];
            foreach ($equipmentRows as $equipment) {
                for ($index = 0; $index < (int) $equipment->cantidad; $index++) {
                    $equipmentSlots[] = [(string) $equipment->iddetalleCotizacion, $index];
                }
            }

            if ($equipmentSlots !== []) {
                $planUnitIndex = 0;
                foreach ($serviceRows as $service) {
                    for ($index = 1; $index <= (int) $service->cantidad; $index++) {
                        [$equipmentId, $equipmentIndex] = $equipmentSlots[$planUnitIndex % count($equipmentSlots)];
                        $assignments[$equipmentId][$equipmentIndex][] = $service->iddetalleCotizacion.'_'.$index;
                        $planUnitIndex++;
                    }
                }
            }
        }

        foreach ($equipmentRows as $equipment) {
            $equipmentId = (string) $equipment->iddetalleCotizacion;
            foreach ($assignments[$equipmentId] ?? [] as $equipmentIndex => $assignedServices) {
                $plate = trim((string) ($tempData['placas'][$equipmentId][$equipmentIndex] ?? ''));
                if ($plate === '') {
                    continue;
                }

                foreach (is_array($assignedServices) ? $assignedServices : [$assignedServices] as $assignedService) {
                    [$serviceId, $unitIndex] = array_pad(explode('_', (string) $assignedService, 2), 2, '');
                    $service = $productRows->get((int) $serviceId);
                    $serviceType = Str::lower(Str::ascii(trim((string) ($service->type ?? ''))));
                    if (! $service || (! str_contains($serviceType, 'sensor') && ! str_contains($serviceType, 'accesorio'))) {
                        continue;
                    }

                    $componentIdentifier = trim((string) ($tempData['component_imeis'][$serviceId][$unitIndex] ?? ''));
                    if ($componentIdentifier !== '') {
                        $platesByIdentifier[mb_strtoupper($componentIdentifier)] = $plate;
                    }
                }
            }
        }

        return $platesByIdentifier;
    }

    /**
     * @return array<int, string>
     */
    private function flattenIdentifiers(mixed $value): array
    {
        if (! is_array($value)) {
            $identifier = trim((string) $value);

            return $identifier === '' ? [] : [$identifier];
        }

        $identifiers = [];
        foreach ($value as $nestedValue) {
            array_push($identifiers, ...$this->flattenIdentifiers($nestedValue));
        }

        return $identifiers;
    }

    private function coordinatorName(string $username): string
    {
        $person = DB::table('usuario as u')
            ->join('personal as p', 'p.dniPersonal', '=', 'u.personal_dniPersonal')
            ->where('u.usuario', $username)
            ->first(['p.nombre', 'p.apellido']);

        $name = trim((string) ($person->nombre ?? '').' '.(string) ($person->apellido ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages([
                'coordinador' => 'Tu usuario no tiene un nombre completo asociado en Personal.',
            ]);
        }

        return mb_substr($name, 0, 50);
    }
}
