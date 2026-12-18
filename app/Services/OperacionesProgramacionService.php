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
    public function refreshPendingAssignmentStatus(int $ticketId): void
    {
        if (! Schema::hasTable('operacion') || ! Schema::hasTable('detalleOperacion')) {
            return;
        }

        DB::transaction(function () use ($ticketId): void {
            $operation = DB::table('operacion')
                ->where('ticket_idticket', $ticketId)
                ->lockForUpdate()
                ->first(['idoperacion', 'estado']);

            if (! $operation) {
                return;
            }

            $ticket = DB::table('ticket')
                ->where('idticket', $ticketId)
                ->first(['idticket', 'pedidoReferencia', 'temp_data']);

            if (! $ticket) {
                throw new \RuntimeException('No se encontró el ticket asociado a la operación.');
            }

            $assignments = collect($this->serviceAssignmentsForTicket(
                $ticket,
                $this->quoteNumbers((string) ($ticket->pedidoReferencia ?? ''))
            ));
            $isAccessoryInstallation = data_get(
                json_decode((string) ($ticket->temp_data ?? ''), true),
                'operation_13.view_8.assignments'
            ) !== null;
            $hasUnassignedSelectedUnits = $this->hasSelectedUnpersistedUnitWithoutPlate($ticket);
            if ($assignments->isEmpty()) {
                if ($hasUnassignedSelectedUnits && (string) $operation->estado !== '0') {
                    DB::table('operacion')
                        ->where('idoperacion', $operation->idoperacion)
                        ->update(['estado' => '0']);
                }

                return;
            }

            $registered = collect($this->registeredServiceRows((int) $operation->idoperacion))
                ->keyBy(fn (array $service): string => $this->serviceAssignmentKey(
                    $service['service_id'],
                    $service['plate']
                ));
            $hasPendingAssignments = $assignments->contains(function (array $assignment) use (
                $registered,
                $isAccessoryInstallation
            ): bool {
                $registeredAssignment = $registered->get(
                    $this->serviceAssignmentKey($assignment['service_id'], $assignment['plate'])
                );
                return $registeredAssignment === null
                    || ($isAccessoryInstallation
                        && empty($registeredAssignment['technicians']));
            });
            $hasRegisteredAssignments = $assignments->contains(function (array $assignment) use (
                $registered,
                $isAccessoryInstallation
            ): bool {
                $registeredAssignment = $registered->get(
                    $this->serviceAssignmentKey($assignment['service_id'], $assignment['plate'])
                );
                return $registeredAssignment !== null
                    && (!$isAccessoryInstallation || !empty($registeredAssignment['technicians']));
            });
            $allAssignmentsFinalized = !$hasPendingAssignments
                && !$hasUnassignedSelectedUnits
                && $assignments->every(fn (array $assignment): bool => (
                    $registered->get($this->serviceAssignmentKey(
                        $assignment['service_id'],
                        $assignment['plate']
                    ))['status'] ?? ''
                ) === 'Finalizado');
            $targetStatus = $allAssignmentsFinalized ? '2' : ($hasRegisteredAssignments ? '1' : '0');

            if ((string) $operation->estado !== $targetStatus) {
                DB::table('operacion')
                    ->where('idoperacion', $operation->idoperacion)
                    ->update(['estado' => $targetStatus]);
            }
        });
    }

    private function hasSelectedUnpersistedUnitWithoutPlate(object $ticket): bool
    {
        $tempData = json_decode((string) ($ticket->temp_data ?? ''), true);
        if (!is_array($tempData)) {
            return false;
        }

        foreach ($this->selectedUnpersistedEquipmentUnitKeys($ticket) as $unitKey) {
            [$equipmentId, $unitIndex] = array_pad(explode(':', $unitKey, 2), 2, '');
            if ($equipmentId === '' || !ctype_digit($unitIndex)
                || trim((string) ($tempData['placas'][$equipmentId][$unitIndex] ?? '')) === '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    private function selectedUnpersistedEquipmentUnitKeys(object $ticket): array
    {
        $tempData = json_decode((string) ($ticket->temp_data ?? ''), true);
        if (!is_array($tempData) || empty($tempData['row_completion_saved'][1])) {
            return [];
        }

        $selectedUnits = $tempData['row_completion'][1] ?? [];
        if (!is_array($selectedUnits)) {
            return [];
        }

        $persistedUnits = array_fill_keys(
            array_map('strval', array_keys((array) ($tempData['persisted_units'] ?? []))),
            true
        );

        return array_values(array_filter(
            $selectedUnits,
            fn ($unitKey): bool => is_scalar($unitKey)
                && !isset($persistedUnits[(string) $unitKey])
        ));
    }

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
                't.contacto_idcontacto',
                'contact.nombreApellido as contact_name',
                'contact.numero as contact_phone',
                'contactType.detalle as contact_type',
            ]);

        if (! $operation) {
            abort(404, 'No se encontró la operación solicitada.');
        }

        $tempData = json_decode((string) ($operation->temp_data ?? ''), true);
        $isAccessoryInstallation = data_get($tempData, 'operation_13.view_8.assignments') !== null;
        $sourceViewName = $isAccessoryInstallation ? 'Vista 8' : 'Vista 1';
        $sourceViewComment = trim((string) (
            $isAccessoryInstallation
                ? data_get($tempData, 'operation_13.view_8.comment', '')
                : data_get($tempData, 'comentario_vista1', '')
        ));
        $sourceViewAuthor = trim((string) (
            $isAccessoryInstallation
                ? data_get($tempData, 'operation_13.view_8.comment_user', '')
                : data_get($tempData, 'comentario_vista1_usuario', '')
        ));
        if ($sourceViewAuthor === '' && Schema::hasColumn('historialflujo', 'usuario_usuario')) {
            $sourceViewAuthor = trim((string) (
                DB::table('historialflujo')
                    ->where('ticket_idticket', $operation->idticket)
                    ->where('vista_idvista', $isAccessoryInstallation ? 8 : 1)
                    ->whereIn('resultado', ['completado', 'finalizado'])
                    ->orderByDesc('idhistorialflujo')
                    ->value('usuario_usuario') ?? ''
            ));
        }
        $sourceViewAuthorName = '';
        if ($sourceViewAuthor !== '') {
            $sourceViewAuthorRow = DB::table('usuario as u')
                ->leftJoin('personal as p', 'p.dniPersonal', '=', 'u.personal_dniPersonal')
                ->where('u.usuario', $sourceViewAuthor)
                ->first(['p.nombre', 'p.apellido']);
            $sourceViewAuthorName = trim(
                (string) ($sourceViewAuthorRow->nombre ?? '') . ' '
                . (string) ($sourceViewAuthorRow->apellido ?? '')
            );
            if ($sourceViewAuthorName === '') {
                $sourceViewAuthorName = $sourceViewAuthor;
            }
        }
        if ($sourceViewAuthorName === '') {
            $sourceViewAuthorName = 'Usuario no identificado';
        }
        $reference = $isAccessoryInstallation
            ? (is_array(data_get($tempData, 'operation_13.view_8.location'))
                ? data_get($tempData, 'operation_13.view_8.location')
                : [])
            : (is_array($tempData['referencia_cliente'] ?? null)
                ? $tempData['referencia_cliente']
                : []);
        $generalContactId = trim((string) (
            ($isAccessoryInstallation
                ? data_get($tempData, 'operation_13.view_8.location.contacto_idcontacto')
                : data_get($tempData, 'contacto_general_id'))
            ?: ($operation->contacto_idcontacto ?? '')
        ));
        $generalContact = null;
        $persistedMappings = is_array($tempData['contactos_temporales_persistidos'] ?? null)
            ? $tempData['contactos_temporales_persistidos']
            : [];
        $mappedGeneralContactId = trim((string) ($persistedMappings[$generalContactId] ?? $generalContactId));
        if (ctype_digit($mappedGeneralContactId)) {
            $generalContact = DB::table('contacto as contact')
                ->leftJoin('tipocontacto as contactType', 'contactType.idtipoContacto', '=', 'contact.tipoContacto_idtipoContacto')
                ->where('contact.idcontacto', (int) $mappedGeneralContactId)
                ->first([
                    'contact.nombreApellido as name',
                    'contact.numero as phone',
                    'contactType.detalle as type',
                ]);
        }
        if (!$generalContact) {
            $draftGeneralContact = collect($tempData['contactos_temporales'] ?? [])
                ->first(fn ($contact) => is_array($contact)
                    && (string) ($contact['tempId'] ?? '') === $generalContactId);
            if (is_array($draftGeneralContact)) {
                $generalContact = (object) [
                    'name' => (string) ($draftGeneralContact['nombreApellido'] ?? ''),
                    'phone' => (string) ($draftGeneralContact['numero'] ?? ''),
                    'type' => (string) ($draftGeneralContact['tipoDetalle'] ?? ''),
                ];
            }
        }
        $quoteNumbers = $this->quoteNumbers((string) ($operation->pedidoReferencia ?? ''));
        $assignments = $this->serviceAssignmentsForTicket($operation, $quoteNumbers);
        $devices = $this->devicesForTicket($operation, $quoteNumbers);
        $registered = $this->registeredServiceRows($operationId);
        $persistedPlates = $this->persistedPlateLookup((string) ($operation->temp_data ?? ''));
        $registered = array_map(function (array $service) use ($persistedPlates): array {
            $service['editable'] = !isset($persistedPlates[mb_strtoupper(trim((string) $service['plate']))]);

            return $service;
        }, $registered);

        $clientName = $quoteNumbers->isEmpty()
            ? ''
            : (string) (DB::table('cotizacion as q')
                ->leftJoin('cliente as c', 'c.idcliente', '=', 'q.cliente_idcliente')
                ->whereIn('q.nroCotizacion', $quoteNumbers)
                ->value(DB::raw("COALESCE(NULLIF(TRIM(c.razonSocial), ''), NULLIF(TRIM(c.nombreComercial), ''))")) ?? '');
        $companies = $quoteNumbers->isEmpty()
            ? []
            : DB::table('cotizacion as quote')
                ->leftJoin('cliente as client', 'client.idcliente', '=', 'quote.cliente_idcliente')
                ->whereIn('quote.nroCotizacion', $quoteNumbers)
                ->get([
                    'quote.cliente_idcliente as id',
                    'client.razonSocial',
                    'client.nombreComercial',
                ])
                ->map(fn (object $company): array => [
                    'id' => (string) ($company->id ?? ''),
                    'name' => trim((string) ($company->razonSocial ?: $company->nombreComercial)),
                ])
                ->filter(fn (array $company): bool => $company['id'] !== '' && $company['name'] !== '')
                ->unique('id')
                ->values()
                ->all();

        return [
            'operation' => [
                'id' => (int) $operation->idoperacion,
                'ticket' => (int) $operation->idticket,
                'status' => (string) $operation->estado,
                'reference' => (string) ($operation->pedidoReferencia ?? ''),
                'client' => $clientName,
                'source_view_name' => $sourceViewName,
                'source_view_author_name' => $sourceViewAuthorName,
                'source_view_comment' => $sourceViewComment,
                'companies' => $companies,
                'contact' => [
                    'name' => trim((string) (
                        $generalContact->name
                        ?? $operation->contact_name
                        ?? ''
                    )),
                    'phone' => trim((string) (
                        $generalContact->phone
                        ?? $operation->contact_phone
                        ?? ''
                    )),
                    'type' => trim((string) (
                        $generalContact->type
                        ?? $operation->contact_type
                        ?? ''
                    )),
                ],
                'client_reference' => [
                    'start' => trim((string) ($reference['fecha_inicio'] ?? '')),
                    'end' => trim((string) ($reference['fecha_fin'] ?? '')),
                    'location' => trim((string) ($reference['ubicacion'] ?? '')),
                    'latitude' => trim((string) ($reference['latitud'] ?? '')),
                    'longitude' => trim((string) ($reference['longitud'] ?? '')),
                ],
            ],
            'assignments' => $this->publicServiceAssignments($assignments, $registered),
            'technicians' => $this->technicalStaff(),
            'registered' => $registered,
            'devices' => $devices,
        ];
    }

    /**
     * @return array<int, array{dni: string, name: string, reason: string}>
     */
    public function unavailableTechnicians(
        Carbon $startAt,
        Carbon $endAt,
        ?int $exceptOperationId = null,
        bool $lockForUpdate = false
    ): array {
        $staff = collect($this->technicalStaff())->keyBy('dni');
        if ($staff->isEmpty()) {
            return [];
        }

        $query = DB::table('detalleOperacion as detail')
            ->join('operacion as operation', 'operation.idoperacion', '=', 'detail.operacion_idoperacion')
            ->join('ticket as ticket', 'ticket.idticket', '=', 'operation.ticket_idticket')
            ->whereIn('detail.tecnico', $staff->keys())
            ->whereNotNull('detail.fechaHoraInicioProgramada')
            ->whereNotNull('detail.fechaHoraFinProgramada')
            ->where('detail.fechaHoraInicioProgramada', '<', $endAt->format('Y-m-d H:i:s'))
            ->where('detail.fechaHoraFinProgramada', '>', $startAt->format('Y-m-d H:i:s'))
            ->where(function ($statusQuery): void {
                $statusQuery->whereNull('detail.estado')
                    ->orWhere('detail.estado', '!=', '2');
            })
            ->whereRaw("LOWER(TRIM(COALESCE(ticket.estado, ''))) NOT IN (?, ?)", ['anulado', 'cancelado']);

        if ($exceptOperationId !== null) {
            $query->where('detail.operacion_idoperacion', '!=', $exceptOperationId);
        }

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $occupied = $query->get([
            'detail.tecnico',
            'detail.vehiculo_placa',
            'detail.fechaHoraInicioProgramada',
            'detail.fechaHoraFinProgramada',
        ]);

        return $occupied
            ->groupBy('tecnico')
            ->map(function (Collection $details, string $dni) use ($staff): array {
                $detail = $details->first();
                $start = Carbon::parse($detail->fechaHoraInicioProgramada)->format('d/m H:i');
                $end = Carbon::parse($detail->fechaHoraFinProgramada)->format('d/m H:i');

                return [
                    'dni' => $dni,
                    'name' => $staff->get($dni)['name'],
                    'reason' => sprintf(
                        'Ocupado: placa %s (%s–%s)',
                        trim((string) $detail->vehiculo_placa) ?: 'otra',
                        $start,
                        $end
                    ),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function calendarServiceAssignmentsForOperation(int $operationId): array
    {
        $ticket = DB::table('operacion as o')
            ->join('ticket as t', 't.idticket', '=', 'o.ticket_idticket')
            ->where('o.idoperacion', $operationId)
            ->first([
                'o.idoperacion',
                't.idticket',
                't.pedidoReferencia',
                't.temp_data',
                't.contacto_idcontacto',
            ]);

        if (! $ticket) {
            abort(404, 'No se encontró el ticket asociado a la programación.');
        }

        $quoteNumbers = $this->quoteNumbers((string) ($ticket->pedidoReferencia ?? ''));
        return $this->serviceAssignmentsForTicket($ticket, $quoteNumbers);
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array{message: string, completed: bool, operation_status: string, assignments: array<int, array<string, mixed>>, registered: array<int, array<string, mixed>>}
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

            if (! $operation || ! \in_array((string) $operation->estado, ['0', '1'], true)) {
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
            $tempData = json_decode((string) ($ticket->temp_data ?? ''), true);
            $tempData = is_array($tempData) ? $tempData : [];
            $isAccessoryInstallation = data_get($tempData, 'operation_13.view_8.assignments') !== null;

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
            if ($endAt->lessThanOrEqualTo($startAt)) {
                throw ValidationException::withMessages([
                    'fechaHoraFin' => 'La fecha y hora de fin debe ser posterior al inicio.',
                ]);
            }

            $selectedTechnicians = collect($request['services'])
                ->flatMap(fn (array $serviceRequest) => $serviceRequest['technicians'] ?? [])
                ->map(fn ($dni) => trim((string) $dni))
                ->filter()
                ->unique()
                ->values();
            $this->assertTechniciansAvailable($selectedTechnicians, $startAt, $endAt);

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

                $alreadyRegisteredQuery = DB::table('detalleOperacion')
                    ->where('operacion_idoperacion', $operationId)
                    ->where('detalleCotizacion_iddetalleCotizacion', $serviceId)
                    ->where('vehiculo_placa', $plate);
                if ($isAccessoryInstallation) {
                    $alreadyRegisteredQuery->whereNotNull('tecnico');
                }
                $alreadyRegistered = $alreadyRegisteredQuery->exists();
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
                        'ubicacionDispositivo' => null,
                        'coordenadas' => number_format((float) $request['latitude'], 7, '.', '').' , '.number_format((float) $request['longitude'], 7, '.', ''),
                        'fechaHoraInicioProgramada' => $startAt->format('Y-m-d H:i:s'),
                        'fechaHoraFinProgramada' => $endAt->format('Y-m-d H:i:s'),
                        'fechaHoraInicio' => null,
                        'fechaHoraFin' => null,
                        'estado' => $this->detailStatusForStartDate($startAt),
                        'observacion' => trim((string) $request['observacion']),
                    ]);

                    $this->insertAssignmentDevices((int) $detailId, $assignment);
                }
            }

            $dateRange = DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->selectRaw('MIN(fechaHoraInicioProgramada) as fechaHoraInicio, MAX(fechaHoraFinProgramada) as fechaHoraFin')
                ->first();
            $registeredKeys = $isAccessoryInstallation
                ? collect($this->registeredServiceRows($operationId))
                    ->filter(fn (array $registered): bool => !empty($registered['technicians']))
                    ->mapWithKeys(fn (array $registered): array => [
                        $this->serviceAssignmentKey(
                            $registered['service_id'],
                            $registered['plate']
                        ) => true,
                    ])
                : DB::table('detalleOperacion')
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
            $allRegistered = $allRegistered && !$this->hasSelectedUnpersistedUnitWithoutPlate($ticket);
            $hasRegisteredAssignments = $assignments->keys()->contains(
                fn (string $assignmentKey): bool => $registeredKeys->has($assignmentKey)
            );
            $operationStatus = $hasRegisteredAssignments ? '1' : '0';

            DB::table('operacion')
                ->where('idoperacion', $operationId)
                ->update([
                    'coordinador' => $coordinator,
                    'fechaHoraInicio' => $dateRange->fechaHoraInicio,
                    'fechaHoraFin' => $dateRange->fechaHoraFin,
                    'estado' => $operationStatus,
                ]);

            return [
                'message' => $allRegistered
                    ? 'Se registraron los servicios. La gestión quedó programada.'
                    : 'Se registraron los servicios seleccionados.',
                'completed' => $allRegistered,
                'operation_status' => $operationStatus,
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

            if (! $operation || ! \in_array((string) $operation->estado, ['0', '1'], true)) {
                throw ValidationException::withMessages([
                    'operation_id' => 'Solo se pueden reprogramar servicios en proceso de gestiones no finalizadas.',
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
            if ($endAt->lessThanOrEqualTo($startAt)) {
                throw ValidationException::withMessages([
                    'fechaHoraFin' => 'La fecha y hora de fin debe ser posterior al inicio.',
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
                $this->assertTechniciansAvailable($selectedTechnicians, $startAt, $endAt, $operationId);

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
                if ($existingDetails->contains(fn (object $detail): bool => (string) $detail->estado === '2')) {
                    throw ValidationException::withMessages([
                        'services' => 'No se puede reprogramar un servicio que ya fue finalizado.',
                    ]);
                }

                $assignment = $assignments->get($key);
                foreach ($selectedTechnicians->values() as $index => $dni) {
                    $detailValues = [
                        'tecnico' => $dni,
                        'locacion' => trim((string) $request['location_name']),
                        'coordenadas' => number_format((float) $request['latitude'], 7, '.', '').' , '.number_format((float) $request['longitude'], 7, '.', ''),
                        'fechaHoraInicioProgramada' => $startAt->format('Y-m-d H:i:s'),
                        'fechaHoraFinProgramada' => $endAt->format('Y-m-d H:i:s'),
                        'estado' => $this->detailStatusForStartDate($startAt),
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
                        'ubicacionDispositivo' => null,
                        'fechaHoraInicio' => null,
                        'fechaHoraFin' => null,
                        'estado' => $this->detailStatusForStartDate($startAt),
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
                ->selectRaw('MIN(fechaHoraInicioProgramada) as fechaHoraInicio, MAX(fechaHoraFinProgramada) as fechaHoraFin')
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
     * Reopens a mistakenly finalized operation while its ticket is still before Vista 6.
     *
     * @return array{message: string}
     */
    public function reopenFinalizedOperation(int $operationId): array
    {
        return DB::transaction(function () use ($operationId): array {
            $operation = DB::table('operacion')
                ->where('idoperacion', $operationId)
                ->lockForUpdate()
                ->first(['idoperacion', 'ticket_idticket', 'estado']);

            if (! $operation || (string) $operation->estado !== '2') {
                throw ValidationException::withMessages([
                    'operation_id' => 'Solo se puede reabrir una operación que esté Finalizada.',
                ]);
            }

            $vistaSixCompleted = DB::table('historialflujo')
                ->where('ticket_idticket', $operation->ticket_idticket)
                ->where('vista_idvista', 6)
                ->whereIn('resultado', ['completado', 'finalizado'])
                ->exists();

            if ($vistaSixCompleted) {
                throw ValidationException::withMessages([
                    'operation_id' => 'No se puede reabrir la operación porque el ticket ya completó la Vista 6.',
                ]);
            }

            $finalizedDetailIds = DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->where('estado', '2')
                ->pluck('iddetalleOperacion');
            DB::table('detalleOperacion')
                ->whereIn('iddetalleOperacion', $finalizedDetailIds)
                ->update(['estado' => '1']);
            DB::table('detalleOperacion')
                ->whereIn('iddetalleOperacion', $finalizedDetailIds)
                ->whereDate('fechaHoraInicioProgramada', '>', Carbon::today()->toDateString())
                ->update(['estado' => '0']);
            DB::table('operacion')
                ->where('idoperacion', $operationId)
                ->update(['estado' => '1']);

            return ['message' => 'La operación volvió al estado En proceso.'];
        });
    }

    /**
     * @return array{message: string, operation_status: string, assignments: array<int, array<string, mixed>>, registered: array<int, array<string, mixed>>}
     */
    public function updateServiceAssignmentStatus(
        int $operationId,
        int $serviceId,
        string $plate,
        string $status,
        bool $validateTechnicianAvailability = true
    ): array {
        return DB::transaction(function () use (
            $operationId,
            $serviceId,
            $plate,
            $status,
            $validateTechnicianAvailability
        ): array {
            $operation = DB::table('operacion')
                ->where('idoperacion', $operationId)
                ->lockForUpdate()
                ->first(['idoperacion', 'ticket_idticket']);

            if (! $operation) {
                abort(404, 'No se encontró la operación solicitada.');
            }

            $ticket = DB::table('ticket')
                ->where('idticket', $operation->ticket_idticket)
                ->first(['pedidoReferencia', 'temp_data']);

            if (! $ticket) {
                throw ValidationException::withMessages([
                    'operation_id' => 'No se encontró el ticket asociado a la operación.',
                ]);
            }

            $quoteNumbers = $this->quoteNumbers((string) ($ticket->pedidoReferencia ?? ''));
            $assignments = $this->serviceAssignmentsForTicket($ticket, $quoteNumbers);
            if ($this->isLatestVistaSixComplete((int) $operation->ticket_idticket)) {
                throw ValidationException::withMessages([
                    'status' => 'No se puede modificar el estado porque la gestión ya completó la Vista 6.',
                ]);
            }
            $persistedPlates = $this->persistedPlateLookup((string) ($ticket->temp_data ?? ''));
            if (isset($persistedPlates[mb_strtoupper(trim($plate))])) {
                throw ValidationException::withMessages([
                    'status' => 'No se puede modificar el estado de un vehículo que ya se guardó en la Vista 6.',
                ]);
            }
            $assignmentKey = $this->serviceAssignmentKey($serviceId, $plate);
            $assignmentExists = collect($assignments)->contains(
                fn (array $assignment): bool => $this->serviceAssignmentKey(
                    $assignment['service_id'],
                    $assignment['plate']
                ) === $assignmentKey
            );

            if (! $assignmentExists) {
                throw ValidationException::withMessages([
                    'service_id' => 'El servicio y la placa no pertenecen a esta operación.',
                ]);
            }

            if ($status === '2') {
                $fuelCsvService = app(TicketFuelCsvService::class);
                $fuelViewData = app(TicketsService::class)->buildShowExtraData(
                    (object) [
                        'pedidoReferencia' => $ticket->pedidoReferencia,
                        'temp_data' => $ticket->temp_data,
                    ],
                    6,
                    (int) $operation->ticket_idticket
                );
                $fuelRequirements = $fuelCsvService->requirements($fuelViewData);
                $fuelTempData = json_decode((string) ($ticket->temp_data ?? ''), true);
                $fuelCsvFiles = $fuelCsvService->availableFiles(
                    (int) $operation->ticket_idticket,
                    $fuelRequirements,
                    is_array($fuelTempData) ? $fuelTempData : []
                );
                if (isset($fuelCsvService->platesMissingCsv($fuelRequirements, $fuelCsvFiles)[mb_strtoupper(trim($plate))])) {
                    throw ValidationException::withMessages([
                        'status' => 'No se puede finalizar la placa ' . $plate . ' hasta cargar los CSV requeridos de combustible en la Vista 5.',
                    ]);
                }
            }

            $detailIds = DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->where('detalleCotizacion_iddetalleCotizacion', $serviceId)
                ->where('vehiculo_placa', $plate)
                ->lockForUpdate()
                ->get([
                    'iddetalleOperacion',
                    'tecnico',
                    'fechaHoraInicioProgramada',
                    'fechaHoraFinProgramada',
                    'estado',
                ]);

            if ($detailIds->isEmpty()) {
                throw ValidationException::withMessages([
                    'service_id' => 'No se encontró el servicio programado que deseas actualizar.',
                ]);
            }

            if ($status === '0' || ($status === '1' && $validateTechnicianAvailability)) {
                $startAt = $detailIds->min('fechaHoraInicioProgramada');
                $endAt = $detailIds->max('fechaHoraFinProgramada');
                if ($startAt === null || $endAt === null || Carbon::parse($endAt)->lessThanOrEqualTo(Carbon::parse($startAt))) {
                    throw ValidationException::withMessages([
                        'status' => 'No se puede actualizar el estado porque el servicio no tiene un horario válido.',
                    ]);
                }

                if ($status === '0' && $this->detailStatusForStartDate(Carbon::parse($startAt)) !== '0') {
                    throw ValidationException::withMessages([
                        'status' => 'Solo se puede marcar como Programado un servicio cuya fecha sea futura.',
                    ]);
                }

                $this->assertTechniciansAvailable(
                    $detailIds->pluck('tecnico')->filter()->unique()->values(),
                    Carbon::parse($startAt),
                    Carbon::parse($endAt),
                    $operationId
                );
            }

            $wasFinalized = $detailIds->every(fn (object $detail): bool => (string) $detail->estado === '2');
            $detailUpdates = ['estado' => $status];
            if ($status === '2' && !$wasFinalized) {
                $detailUpdates['fechaHoraFin'] = now()->format('Y-m-d H:i:s');
            } elseif ($status !== '2') {
                $detailUpdates['fechaHoraFin'] = null;
            }

            DB::table('detalleOperacion')
                ->whereIn('iddetalleOperacion', $detailIds->pluck('iddetalleOperacion'))
                ->update($detailUpdates);

            $registered = $this->registeredServiceRows($operationId);
            $registeredByKey = collect($registered)->keyBy(
                fn (array $row): string => $this->serviceAssignmentKey($row['service_id'], $row['plate'])
            );
            $expectedKeys = collect($assignments)->map(
                fn (array $assignment): string => $this->serviceAssignmentKey(
                    $assignment['service_id'],
                    $assignment['plate']
                )
            );
            $allRegistered = $expectedKeys->isNotEmpty()
                && $expectedKeys->every(fn (string $key): bool => $registeredByKey->has($key));
            $hasUnassignedSelectedUnits = $this->hasSelectedUnpersistedUnitWithoutPlate($ticket);
            $allFinalized = $allRegistered
                && !$hasUnassignedSelectedUnits
                && collect($registered)->every(fn (array $row): bool => $row['status'] === 'Finalizado');
            $hasRegisteredAssignments = $expectedKeys->contains(
                fn (string $key): bool => $registeredByKey->has($key)
            );
            $operationStatus = $allFinalized ? '2' : ($hasRegisteredAssignments ? '1' : '0');

            DB::table('operacion')
                ->where('idoperacion', $operationId)
                ->update(['estado' => $operationStatus]);

            return [
                'message' => match ($status) {
                    '0' => 'El servicio se marcó como Programado.',
                    '2' => 'El servicio se marcó como Finalizado.',
                    default => 'El servicio volvió al estado En proceso.',
                },
                'operation_status' => $operationStatus,
                'assignments' => $this->publicServiceAssignments($assignments, $registered),
                'registered' => $registered,
            ];
        });
    }

    public function validateTicketAssignmentsFinalized(int $ticketId): void
    {
        DB::transaction(function () use ($ticketId): void {
            $operation = DB::table('operacion as o')
                ->join('ticket as t', 't.idticket', '=', 'o.ticket_idticket')
                ->where('o.ticket_idticket', $ticketId)
                ->lockForUpdate()
                ->first([
                    'o.idoperacion',
                    't.pedidoReferencia',
                    't.temp_data',
                ]);

            if (! $operation) {
                return;
            }

            $quoteNumbers = $this->quoteNumbers((string) ($operation->pedidoReferencia ?? ''));
            $assignments = $this->serviceAssignmentsForTicket($operation, $quoteNumbers);
            $registered = $this->registeredServiceRows((int) $operation->idoperacion);
            $registeredByKey = collect($registered)->keyBy(
                fn (array $row): string => $this->serviceAssignmentKey($row['service_id'], $row['plate'])
            );
            $missingAssignments = collect($assignments)->contains(
                fn (array $assignment): bool => ! $registeredByKey->has(
                    $this->serviceAssignmentKey($assignment['service_id'], $assignment['plate'])
                )
            );

            if ($missingAssignments) {
                throw ValidationException::withMessages([
                    'services' => 'No puedes completar la Vista 6: todavía hay servicios sin programar.',
                ]);
            }

            if (collect($registered)->contains(
                fn (array $assignment): bool => $assignment['status'] !== 'Finalizado'
            )) {
                throw ValidationException::withMessages([
                    'services' => 'No puedes completar la Vista 6: finaliza todos los servicios programados.',
                ]);
            }
        });
    }

    /**
     * Return plates with at least one registered, finalized service assignment.
     *
     * @return array<string, string> Normalized plate => stored plate.
     */
    public function finalizedAssignmentPlates(int $ticketId): array
    {
        $operation = DB::table('operacion as o')
            ->join('ticket as t', 't.idticket', '=', 'o.ticket_idticket')
            ->where('o.ticket_idticket', $ticketId)
            ->first([
                'o.idoperacion',
                't.pedidoReferencia',
                't.temp_data',
            ]);

        if (!$operation) {
            return [];
        }

        $expected = $this->serviceAssignmentsForTicket(
            $operation,
            $this->quoteNumbers((string) ($operation->pedidoReferencia ?? ''))
        );
        $registered = collect($this->registeredServiceRows((int) $operation->idoperacion))
            ->keyBy(fn (array $row): string => $this->serviceAssignmentKey($row['service_id'], $row['plate']));

        return collect($expected)
            ->groupBy(fn (array $assignment): string => mb_strtoupper(trim((string) $assignment['plate'])))
            ->filter(function (Collection $plateAssignments) use ($registered): bool {
                return $plateAssignments->contains(function (array $assignment) use ($registered): bool {
                        $row = $registered->get($this->serviceAssignmentKey(
                            $assignment['service_id'],
                            $assignment['plate']
                        ));

                        return $row !== null && $row['status'] === 'Finalizado';
                    });
            })
            ->mapWithKeys(fn (Collection $plateAssignments, string $normalizedPlate): array => [
                $normalizedPlate => trim((string) $plateAssignments->first()['plate']),
            ])
            ->all();
    }

    private function isLatestVistaSixComplete(int $ticketId): bool
    {
        return DB::table('historialflujo as latest')
            ->where('latest.ticket_idticket', $ticketId)
            ->where('latest.vista_idvista', 6)
            ->whereRaw(
                'latest.idhistorialflujo = (
                    SELECT MAX(history.idhistorialflujo)
                    FROM historialflujo AS history
                    WHERE history.ticket_idticket = latest.ticket_idticket
                        AND history.vista_idvista = latest.vista_idvista
                )'
            )
            ->whereIn('latest.resultado', ['completado', 'finalizado'])
            ->exists();
    }

    /**
     * @return array<string, bool>
     */
    private function persistedPlateLookup(string $rawTempData): array
    {
        $tempData = json_decode($rawTempData, true);
        if (!is_array($tempData)) {
            return [];
        }

        $plates = [];
        foreach (array_keys((array) ($tempData['persisted_units'] ?? [])) as $unitKey) {
            [$detailId, $unitIndex] = array_pad(explode(':', (string) $unitKey, 2), 2, '');
            $plate = trim((string) ($tempData['placas'][$detailId][$unitIndex] ?? ''));
            if ($plate !== '') {
                $plates[mb_strtoupper($plate)] = true;
            }
        }

        return $plates;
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
        $tempData = json_decode((string) ($ticket->temp_data ?? ''), true);
        $tempData = is_array($tempData) ? $tempData : [];
        if (data_get($tempData, 'operation_13.view_8.assignments') !== null) {
            $operationId = (int) ($ticket->idoperacion ?? 0);
            if ($operationId === 0 && !empty($ticket->idticket)) {
                $operationId = (int) DB::table('operacion')
                    ->where('ticket_idticket', (int) $ticket->idticket)
                    ->value('idoperacion');
            }
            if ($operationId > 0) {
                return $this->accessoryInstallationServiceAssignments($operationId, $tempData);
            }
        }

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
        $reference = is_array($tempData['referencia_cliente'] ?? null)
            ? $tempData['referencia_cliente']
            : [];
        $vehicleProgramming = is_array($tempData['vehiculo_programacion'] ?? null)
            ? $tempData['vehiculo_programacion']
            : [];
        $planAssignments = is_array($tempData['planes'] ?? null) ? $tempData['planes'] : [];
        $operatorAssignments = is_array($tempData['operadores'] ?? null) ? $tempData['operadores'] : [];
        $operatorIds = collect($operatorAssignments)
            ->flatMap(fn ($operators) => is_array($operators) ? $operators : [])
            ->map(fn ($operatorId): string => (string) $operatorId)
            ->filter()
            ->unique()
            ->values();
        $operatorNames = $operatorIds->isNotEmpty() && Schema::hasTable('operador')
            ? DB::table('operador')->whereIn('idoperador', $operatorIds)->pluck('nombre', 'idoperador')
            : collect();
        $persistedMappings = is_array($tempData['contactos_temporales_persistidos'] ?? null)
            ? $tempData['contactos_temporales_persistidos']
            : [];
        $draftContacts = collect($tempData['contactos_temporales'] ?? [])
            ->filter(fn ($contact) => is_array($contact) && !empty($contact['tempId']))
            ->keyBy(fn (array $contact): string => (string) $contact['tempId']);
        $contactIds = collect([
            (string) (
                data_get($tempData, 'contacto_general_id')
                ?: ($ticket->contacto_idcontacto ?? '')
            ),
        ])
            ->merge(collect($vehicleProgramming)
                ->flatMap(fn ($units) => is_array($units) ? $units : [])
                ->map(fn ($unit) => is_array($unit) ? (string) ($unit['contacto_idcontacto'] ?? '') : ''))
            ->map(fn (string $contactId): string => trim((string) ($persistedMappings[$contactId] ?? $contactId)))
            ->filter(fn (string $id): bool => ctype_digit($id) && (int) $id > 0)
            ->unique()
            ->values();
        $contactDetails = $contactIds->isEmpty()
            ? collect()
            : DB::table('contacto as contact')
                ->leftJoin('tipocontacto as contactType', 'contactType.idtipoContacto', '=', 'contact.tipoContacto_idtipoContacto')
                ->whereIn('contact.idcontacto', $contactIds)
                ->get([
                    'contact.idcontacto as id',
                    'contact.nombreApellido as name',
                    'contact.numero as phone',
                    'contactType.detalle as type',
                ])
                ->keyBy(fn (object $contact): string => (string) $contact->id);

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

                    $unitProgramming = is_array($vehicleProgramming[$equipmentId][$unitIndex] ?? null)
                        ? $vehicleProgramming[$equipmentId][$unitIndex]
                        : [];
                    $start = trim((string) ($unitProgramming['fecha_inicio'] ?? ''))
                        ?: trim((string) ($reference['fecha_inicio'] ?? ''));
                    $end = trim((string) ($unitProgramming['fecha_fin'] ?? ''))
                        ?: trim((string) ($reference['fecha_fin'] ?? ''));
                    $location = trim((string) ($unitProgramming['ubicacion'] ?? ''))
                        ?: trim((string) ($reference['ubicacion'] ?? ''));
                    $latitude = trim((string) ($unitProgramming['latitud'] ?? ''))
                        ?: trim((string) ($reference['latitud'] ?? ''));
                    $longitude = trim((string) ($unitProgramming['longitud'] ?? ''))
                        ?: trim((string) ($reference['longitud'] ?? ''));
                    $contactId = trim((string) ($unitProgramming['contacto_idcontacto'] ?? ''))
                        ?: trim((string) (
                            data_get($tempData, 'contacto_general_id')
                            ?: ($ticket->contacto_idcontacto ?? '')
                        ));
                    $draftContactId = $contactId;
                    $mappedContactId = trim((string) ($persistedMappings[$contactId] ?? $contactId));
                    $contact = ctype_digit($mappedContactId)
                        ? $contactDetails->get($mappedContactId)
                        : null;
                    if (!$contact && $draftContacts->has($draftContactId)) {
                        $draftContact = $draftContacts->get($draftContactId);
                        $contact = (object) [
                            'id' => $draftContactId,
                            'name' => (string) ($draftContact['nombreApellido'] ?? ''),
                            'phone' => (string) ($draftContact['numero'] ?? ''),
                            'type' => (string) ($draftContact['tipoDetalle'] ?? ''),
                        ];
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
                        'phone_number' => trim((string) ($tempData['numeros'][$equipmentId][$unitIndex] ?? '')),
                        'operator' => trim((string) $operatorNames->get(
                            (string) ($operatorAssignments[$equipmentId][$unitIndex] ?? ''),
                            ''
                        )),
                        'vehicle_brand' => '',
                        'vehicle_model' => '',
                        'devices' => $plateDevices,
                        'components' => $components,
                        'contact' => $contact ? [
                            'id' => (string) ($contact->id ?? ''),
                            'name' => trim((string) ($contact->name ?? '')),
                            'phone' => trim((string) ($contact->phone ?? '')),
                            'type' => trim((string) ($contact->type ?? '')),
                        ] : null,
                        'suggested_schedule' => [
                            'start' => $start,
                            'end' => $end,
                            'location' => $location,
                            'coordinates' => $latitude !== '' && $longitude !== ''
                                ? $latitude.', '.$longitude
                                : '',
                        ],
                    ];
                }
            }
        }

        $vehicleDetails = $this->vehicleDetailsForPlates(
            array_values(array_unique(array_column($result, 'plate')))
        );
        $temporaryVehicles = collect(is_array($tempData['vehiculos'] ?? null) ? $tempData['vehiculos'] : [])
            ->mapWithKeys(function (array $vehicle): array {
                $plate = mb_strtoupper(trim((string) ($vehicle['placa'] ?? '')));

                return $plate !== '' ? [$plate => [
                    'brand' => trim((string) ($vehicle['marca'] ?? '')),
                    'model' => trim((string) ($vehicle['modelo'] ?? '')),
                ]] : [];
            });
        foreach ($result as &$assignment) {
            $plate = mb_strtoupper(trim((string) $assignment['plate']));
            $temporaryVehicle = $temporaryVehicles->get($plate, []);
            $persistedVehicle = $vehicleDetails[$plate] ?? [];
            $assignment['vehicle_brand'] = trim((string) ($temporaryVehicle['brand'] ?? ''))
                ?: trim((string) ($persistedVehicle['brand'] ?? ''));
            $assignment['vehicle_model'] = trim((string) ($temporaryVehicle['model'] ?? ''))
                ?: trim((string) ($persistedVehicle['model'] ?? ''));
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
     * @return array<int, array<string, mixed>>
     */
    private function accessoryInstallationServiceAssignments(int $operationId, array $tempData): array
    {
        $detailFields = [
            'd.iddetalleOperacion',
            'd.detalleCotizacion_iddetalleCotizacion as service_id',
            'd.vehiculo_placa as plate',
            'd.locacion as location',
            'd.coordenadas as coordinates',
            'd.fechaHoraInicioProgramada as start',
            'd.fechaHoraFinProgramada as end',
            'a.detalle as service_name',
            'te.nombre as service_type',
            'a.usaRedMovil as usa_red_movil',
        ];
        if (Schema::hasColumn('detalleOperacion', 'contacto_idcontacto')) {
            $detailFields[] = 'd.contacto_idcontacto as contact_id';
        }
        $details = DB::table('detalleOperacion as d')
            ->leftJoin('detallecotizacion as dc', 'dc.iddetalleCotizacion', '=', 'd.detalleCotizacion_iddetalleCotizacion')
            ->leftJoin('almacen as a', 'a.idalmacen', '=', 'dc.almacen_idalmacen')
            ->leftJoin('tipoelemento as te', 'te.idtipoElemento', '=', 'a.tipoElemento_idtipoElemento')
            ->where('d.operacion_idoperacion', $operationId)
            ->whereNotNull('d.detalleCotizacion_iddetalleCotizacion')
            ->whereNotNull('d.vehiculo_placa')
            ->orderBy('d.iddetalleOperacion')
            ->get($detailFields);
        if ($details->isEmpty()) {
            return [];
        }

        $componentsByDetail = collect();
        if (Schema::hasTable('complementoOperacion')) {
            $componentsByDetail = DB::table('complementoOperacion')
                ->whereIn('detalleOperacion_iddetalleOperacion', $details->pluck('iddetalleOperacion'))
                ->get(['detalleOperacion_iddetalleOperacion', 'identificador', 'marca', 'modelo'])
                ->groupBy('detalleOperacion_iddetalleOperacion');
        }

        $view8 = data_get($tempData, 'operation_13.view_8', []);
        $generalReference = is_array($view8['location'] ?? null) ? $view8['location'] : [];
        $configurations = collect($view8['vehicle_configurations'] ?? [])
            ->filter(fn ($configuration) => is_array($configuration))
            ->keyBy(fn (array $configuration): string => mb_strtoupper(trim((string) ($configuration['vehicle_plate'] ?? ''))));
        $draftContacts = collect($tempData['contactos_temporales'] ?? [])
            ->filter(fn ($contact) => is_array($contact) && !empty($contact['tempId']))
            ->keyBy(fn (array $contact): string => (string) $contact['tempId']);
        $persistedMappings = is_array($tempData['contactos_temporales_persistidos'] ?? null)
            ? $tempData['contactos_temporales_persistidos']
            : [];

        $installationDetails = $details->filter(fn (object $detail): bool => str_starts_with(
            Str::upper(Str::ascii(trim((string) $detail->service_name))),
            'SERVICIO TECNICO:'
        ));
        $componentsByPlate = $details
            ->reject(fn (object $detail): bool => str_starts_with(
                Str::upper(Str::ascii(trim((string) $detail->service_name))),
                'SERVICIO TECNICO:'
            ))
            ->groupBy(fn (object $detail): string => mb_strtoupper(trim((string) $detail->plate)));
        $existingVehicleDevices = $this->existingVehicleDevicesForPlates(
            $installationDetails->pluck('plate')->map(fn ($plate): string => (string) $plate)->all()
        );

        $assignments = $installationDetails
            ->groupBy(fn (object $detail): string => $this->serviceAssignmentKey(
                $detail->service_id,
                $detail->plate
            ))
            ->map(function (Collection $rows) use (
                $componentsByPlate,
                $componentsByDetail,
                $configurations,
                $generalReference,
                $draftContacts,
                $persistedMappings,
                $existingVehicleDevices
            ): array {
                $first = $rows->first();
                $plateKey = mb_strtoupper(trim((string) $first->plate));
                $existingDevice = $existingVehicleDevices[$plateKey] ?? [];
                $configuration = $configurations->get($plateKey, []);
                $contactId = trim((string) ($configuration['contacto_idcontacto'] ?? ''))
                    ?: trim((string) ($first->contact_id ?? ''))
                    ?: trim((string) ($generalReference['contacto_idcontacto'] ?? ''));
                $mappedContactId = trim((string) ($persistedMappings[$contactId] ?? $contactId));
                $contact = ctype_digit($mappedContactId)
                    ? DB::table('contacto as c')
                        ->leftJoin('tipocontacto as tc', 'tc.idtipoContacto', '=', 'c.tipoContacto_idtipoContacto')
                        ->where('c.idcontacto', (int) $mappedContactId)
                        ->first([
                            'c.nombreApellido as name',
                            'c.numero as phone',
                            'tc.detalle as type',
                        ])
                    : null;
                if (!$contact && $draftContacts->has($contactId)) {
                    $draftContact = $draftContacts->get($contactId);
                    $contact = (object) [
                        'name' => (string) ($draftContact['nombreApellido'] ?? ''),
                        'phone' => (string) ($draftContact['numero'] ?? ''),
                        'type' => (string) ($draftContact['tipoDetalle'] ?? ''),
                    ];
                }

                $components = $componentsByPlate
                    ->get($plateKey, collect())
                    ->flatMap(function (object $componentDetail) use ($componentsByDetail): array {
                        $componentRows = $componentsByDetail->get(
                            (int) $componentDetail->iddetalleOperacion,
                            collect()
                        );
                        $category = \App\Support\TicketAssignmentCategory::forService(
                            $componentDetail->service_type ?? null,
                            $componentDetail->usa_red_movil ?? null
                        );
                        if (!in_array($category, ['sensor', 'accesorio'], true)) {
                            return [];
                        }

                        $componentData = [
                            'product' => trim((string) ($componentDetail->service_name ?? '')),
                            'brand' => '',
                            'model' => '',
                            'category' => $category,
                        ];
                        if ($componentRows->isEmpty()) {
                            return [[
                                'identifier' => '',
                                ...$componentData,
                            ]];
                        }

                        return $componentRows
                            ->map(fn (object $component): array => [
                                'identifier' => trim((string) ($component->identificador ?? '')),
                                'product' => $componentData['product'],
                                'brand' => trim((string) ($component->marca ?? '')),
                                'model' => trim((string) ($component->modelo ?? '')),
                                'category' => $category,
                            ])
                            ->all();
                    })
                    ->values()
                    ->all();
                $start = trim((string) ($configuration['fecha_inicio'] ?? ''))
                    ?: trim((string) ($generalReference['fecha_inicio'] ?? ''));
                $end = trim((string) ($configuration['fecha_fin'] ?? ''))
                    ?: trim((string) ($generalReference['fecha_fin'] ?? ''));
                $location = trim((string) ($configuration['ubicacion'] ?? ''))
                    ?: trim((string) ($generalReference['ubicacion'] ?? ''));
                $latitude = trim((string) ($configuration['latitud'] ?? ''))
                    ?: trim((string) ($generalReference['latitud'] ?? ''));
                $longitude = trim((string) ($configuration['longitud'] ?? ''))
                    ?: trim((string) ($generalReference['longitud'] ?? ''));

                return [
                    'service_id' => (int) $first->service_id,
                    'service_name' => trim((string) ($first->service_name ?? '')) ?: 'Elemento de cotización',
                    'service_type' => trim((string) ($first->service_type ?? '')),
                    'plate' => (string) $first->plate,
                    'equipment' => (string) ($existingDevice['equipment'] ?? 'Vehículo existente'),
                    'imei' => (string) ($existingDevice['imei'] ?? ''),
                    'phone_number' => (string) ($existingDevice['phone_number'] ?? ''),
                    'operator' => (string) ($existingDevice['operator'] ?? ''),
                    'vehicle_brand' => '',
                    'vehicle_model' => '',
                    'devices' => $components,
                    'components' => $components,
                    'operation_flow' => 'accessory_installation',
                    'contact' => [
                        'name' => trim((string) ($contact->name ?? '')),
                        'phone' => trim((string) ($contact->phone ?? '')),
                        'type' => trim((string) ($contact->type ?? '')),
                    ],
                    'suggested_schedule' => [
                        'start' => $start,
                        'end' => $end,
                        'location' => $location,
                        'latitude' => $latitude,
                        'longitude' => $longitude,
                        'coordinates' => $latitude !== '' && $longitude !== ''
                            ? $latitude . ' , ' . $longitude
                            : '',
                    ],
                ];
            })
            ->values()
            ->all();

        $vehicleDetails = $this->vehicleDetailsForPlates(
            array_values(array_unique(array_column($assignments, 'plate')))
        );
        foreach ($assignments as &$assignment) {
            $vehicle = $vehicleDetails[mb_strtoupper(trim((string) $assignment['plate']))] ?? [];
            $assignment['vehicle_brand'] = trim((string) ($vehicle['brand'] ?? ''));
            $assignment['vehicle_model'] = trim((string) ($vehicle['model'] ?? ''));
        }
        unset($assignment);

        return $assignments;
    }

    /**
     * @param  array<int, string>  $plates
     * @return array<string, array{equipment: string, imei: string, phone_number: string, operator: string}>
     */
    private function existingVehicleDevicesForPlates(array $plates): array
    {
        $plates = collect($plates)
            ->map(fn (string $plate): string => trim($plate))
            ->filter()
            ->unique(fn (string $plate): string => mb_strtoupper($plate))
            ->values();
        if ($plates->isEmpty() || !Schema::hasTable('dispositivocliente')) {
            return [];
        }

        $deviceQuery = DB::table('dispositivocliente as dc')
            ->whereIn('dc.vehiculo_placa', $plates)
            ->where('dc.estado', '1');
        if (Schema::hasTable('elementoalmacen') && Schema::hasTable('almacen')) {
            $deviceQuery
                ->leftJoin('elementoalmacen as ea', 'ea.imei', '=', 'dc.iddispositivoCliente')
                ->leftJoin('almacen as a', 'a.idalmacen', '=', 'ea.dispositivo_iddispositivo');
        }

        $deviceColumns = [
            'dc.iddispositivoCliente',
            'dc.vehiculo_placa',
            'dc.marcaDispositivo',
            'dc.modeloDispositivo',
            'dc.fechaInstalacion',
        ];
        if (Schema::hasTable('elementoalmacen') && Schema::hasTable('almacen')) {
            $deviceColumns[] = 'a.detalle as equipment';
        }

        $devicesByPlate = $deviceQuery
            ->orderBy('dc.vehiculo_placa')
            ->orderByDesc('dc.fechaInstalacion')
            ->orderByDesc('dc.iddispositivoCliente')
            ->get($deviceColumns)
            ->groupBy(fn (object $device): string => mb_strtoupper(trim((string) $device->vehiculo_placa)))
            ->map(fn (Collection $devices): object => $devices->first());
        $deviceIds = $devicesByPlate
            ->map(fn (object $device): string => (string) $device->iddispositivoCliente)
            ->values();
        $numbersByDevice = collect();
        if ($deviceIds->isNotEmpty() && Schema::hasTable('detnumerosdispositivo')) {
            $numbersByDevice = DB::table('detnumerosdispositivo')
                ->whereIn('dispositivoCliente_iddispositivoCliente', $deviceIds)
                ->orderByDesc('fechaAsignacion')
                ->orderByDesc('iddetNumerosDispositivo')
                ->get([
                    'dispositivoCliente_iddispositivoCliente',
                    'numeroTelefonico_numeroTelefonico',
                ])
                ->groupBy('dispositivoCliente_iddispositivoCliente')
                ->map(fn (Collection $numbers): string => trim((string) (
                    $numbers->first()->numeroTelefonico_numeroTelefonico ?? ''
                )));
        }

        $numbers = $numbersByDevice->filter()->unique()->values();
        $operatorsByNumber = collect();
        if ($numbers->isNotEmpty()
            && Schema::hasTable('detallesimcard')
            && Schema::hasTable('simcard')
            && Schema::hasTable('operador')) {
            $operatorsByNumber = DB::table('detallesimcard as ds')
                ->join('simcard as s', 's.idsimCard', '=', 'ds.simCard_idsimCard')
                ->join('operador as o', 'o.idoperador', '=', 's.operador_idoperador')
                ->whereIn('ds.numeroTelefonico_numeroTelefonico', $numbers)
                ->where('ds.estado', '0')
                ->orderByDesc('ds.iddetalleSimCard')
                ->get([
                    'ds.numeroTelefonico_numeroTelefonico',
                    'o.nombre as operator',
                ])
                ->groupBy('numeroTelefonico_numeroTelefonico')
                ->map(fn (Collection $rows): string => trim((string) ($rows->first()->operator ?? '')));
        }

        return $devicesByPlate
            ->mapWithKeys(function (object $device, string $plate) use (
                $numbersByDevice,
                $operatorsByNumber
            ): array {
                $deviceId = (string) $device->iddispositivoCliente;
                $phoneNumber = $numbersByDevice->get($deviceId, '');
                $equipment = trim((string) ($device->equipment ?? ''));
                if ($equipment === '') {
                    $equipment = trim(
                        (string) ($device->marcaDispositivo ?? '') . ' '
                        . (string) ($device->modeloDispositivo ?? '')
                    );
                }

                return [$plate => [
                    'equipment' => $equipment !== '' ? $equipment : 'Vehículo existente',
                    'imei' => $deviceId,
                    'phone_number' => $phoneNumber,
                    'operator' => $operatorsByNumber->get($phoneNumber, ''),
                ]];
            })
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
            $isAccessoryInstallation = ($assignment['operation_flow'] ?? '') === 'accessory_installation';

            return [
                'service_id' => $assignment['service_id'],
                'service_name' => $assignment['service_name'],
                'service_type' => $assignment['service_type'],
                'operation_flow' => $assignment['operation_flow'] ?? null,
                'plate' => $assignment['plate'],
                'equipment' => $assignment['equipment'],
                'imei' => $assignment['imei'],
                'phone_number' => $assignment['phone_number'],
                'operator' => $assignment['operator'],
                'vehicle_brand' => $assignment['vehicle_brand'],
                'vehicle_model' => $assignment['vehicle_model'],
                'devices' => $assignment['devices'],
                'components' => $assignment['components'],
                'contact' => $assignment['contact'],
                'suggested_schedule' => $assignment['suggested_schedule'],
                'registered' => $saved !== null
                    && (!$isAccessoryInstallation || !empty($saved['technicians'])),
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
            ->join('operacion as o', 'o.idoperacion', '=', 'd.operacion_idoperacion')
            ->join('ticket as t', 't.idticket', '=', 'o.ticket_idticket')
            ->leftJoin('personal as p', 'p.dniPersonal', '=', 'd.tecnico')
            ->leftJoin('detallecotizacion as dc', 'dc.iddetalleCotizacion', '=', 'd.detalleCotizacion_iddetalleCotizacion')
            ->leftJoin('almacen as a', 'a.idalmacen', '=', 'dc.almacen_idalmacen')
            ->where('d.operacion_idoperacion', $operationId)
            ->whereNotNull('d.detalleCotizacion_iddetalleCotizacion')
            ->whereNotNull('d.vehiculo_placa')
            ->orderBy('d.fechaHoraInicioProgramada')
            ->get([
                'd.detalleCotizacion_iddetalleCotizacion as service_id',
                'd.vehiculo_placa as plate',
                'd.locacion as location',
                'd.coordenadas as coordinates',
                'd.fechaHoraInicioProgramada as start',
                'd.fechaHoraFinProgramada as end',
                'd.fechaHoraInicio as actual_start',
                'd.fechaHoraFin as actual_end',
                'd.estado',
                'd.observacion as observation',
                't.tipoOperacion_idtipoOperacion as operation_type',
                'a.detalle as service_name',
                'p.dniPersonal as technician_id',
                'p.nombre as technician_name',
                'p.apellido as technician_lastname',
            ]);

        return $rows->groupBy(fn (object $row): string => $this->serviceAssignmentKey($row->service_id, $row->plate))
            ->map(function (Collection $details): array {
                $first = $details->first();
                $isAccessoryInstallation = (int) $first->operation_type
                    === TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID;
                $scheduleDetails = $isAccessoryInstallation
                    ? $details->filter(fn (object $detail): bool => trim((string) $detail->technician_id) !== ''
                        || trim((string) ($detail->actual_start ?? '')) !== ''
                        || trim((string) ($detail->actual_end ?? '')) !== '')
                    : $details;
                $start = $scheduleDetails
                    ->map(fn (object $detail): ?string => trim((string) ($detail->actual_start ?? '')) !== ''
                        ? (string) $detail->actual_start
                        : ($detail->start !== null ? (string) $detail->start : null))
                    ->filter()
                    ->min();
                $end = $scheduleDetails
                    ->map(fn (object $detail): ?string => trim((string) ($detail->actual_end ?? '')) !== ''
                        ? (string) $detail->actual_end
                        : ($detail->end !== null ? (string) $detail->end : null))
                    ->filter()
                    ->max();
                $allFinalized = $scheduleDetails->isNotEmpty()
                    && $scheduleDetails->every(fn (object $detail): bool => (string) $detail->estado === '2');
                $allScheduled = $scheduleDetails->isNotEmpty()
                    && $scheduleDetails->every(fn (object $detail): bool => (string) $detail->estado === '0');
                $isFuture = $start !== null
                    && Carbon::parse($start)->toDateString() > Carbon::today()->toDateString();
                $status = $allFinalized ? 'Finalizado' : ($allScheduled && $isFuture ? 'Programado' : 'En proceso');
                $statusCode = $allFinalized ? '2' : ($allScheduled && $isFuture ? '0' : '1');

                return [
                    'service_id' => (int) $first->service_id,
                    'service_name' => trim((string) ($first->service_name ?? '')) ?: 'Servicio del ticket',
                    'plate' => (string) $first->plate,
                    'location' => (string) ($first->location ?? ''),
                    'coordinates' => (string) ($first->coordinates ?? ''),
                    'start' => $start,
                    'end' => $end,
                    'observation' => (string) ($first->observation ?? ''),
                    'status' => $status,
                    'status_code' => $statusCode,
                    'reopen_status_code' => $this->detailStatusForStartDate(
                        $start === null ? Carbon::today() : Carbon::parse($start)
                    ),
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

    private function detailStatusForStartDate(Carbon $startAt): string
    {
        return $startAt->toDateString() > Carbon::today()->toDateString() ? '0' : '1';
    }

    /**
     * @param  Collection<int, string>  $technicianIds
     */
    private function assertTechniciansAvailable(
        Collection $technicianIds,
        Carbon $startAt,
        Carbon $endAt,
        ?int $exceptOperationId = null
    ): void {
        $technicianIds = $technicianIds->values();
        DB::table('personal')
            ->whereIn('dniPersonal', $technicianIds)
            ->orderBy('dniPersonal')
            ->lockForUpdate()
            ->get(['dniPersonal']);

        $unavailable = collect($this->unavailableTechnicians(
            $startAt,
            $endAt,
            $exceptOperationId,
            true
        ))->keyBy('dni');
        $conflictingNames = $technicianIds
            ->filter(fn (string $dni): bool => $unavailable->has($dni))
            ->map(fn (string $dni): string => (string) $unavailable->get($dni)['name'])
            ->filter()
            ->unique()
            ->implode(', ');

        if ($conflictingNames !== '') {
            throw ValidationException::withMessages([
                'services' => 'No se puede asignar a '.$conflictingNames.' porque ya tiene otra programación en ese horario.',
            ]);
        }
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
                'a.usaRedMovil',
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
                            'category' => \App\Support\TicketAssignmentCategory::forService(
                                $product->type ?? null,
                                $product->usaRedMovil ?? null
                            ),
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
                    'a.usaRedMovil',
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
                    'category' => \App\Support\TicketAssignmentCategory::forService(
                        $device->type ?? null,
                        $device->usaRedMovil ?? null
                    ),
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
                    if (! $service || ! in_array(
                        \App\Support\TicketAssignmentCategory::forService(
                            $service->type ?? null,
                            $service->usaRedMovil ?? null
                        ),
                        ['sensor', 'accesorio'],
                        true
                    )) {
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
