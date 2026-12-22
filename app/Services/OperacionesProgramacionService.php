<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use App\Support\TicketVista6Exclusions;
use Illuminate\Validation\ValidationException;

class OperacionesProgramacionService
{
    private const DETAIL_STATUS_EXCLUDED = '3';

    /**
     * @return array{scheduled: int, total: int}
     */
    public function serviceProgress(object $ticket, int $operationId): array
    {
        $assignments = $this->serviceAssignmentsForTicket(
            $ticket,
            $this->quoteNumbers((string) ($ticket->pedidoReferencia ?? ''))
        );
        $assignments = $this->withoutVista6ExcludedAssignments($assignments, $ticket);
        $publicAssignments = $this->publicServiceAssignments(
            $assignments,
            $this->registeredServiceRows($operationId)
        );
        $scheduled = collect($publicAssignments)
            ->filter(fn (array $assignment): bool => $assignment['registered'])
            ->count();

        return [
            'scheduled' => $scheduled,
            'total' => count($assignments),
        ];
    }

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
            $assignments = collect($this->withoutVista6ExcludedAssignments($assignments->all(), $ticket));
            $hasUnassignedSelectedUnits = $this->hasSelectedUnpersistedUnitWithoutPlate($ticket);
            if ($assignments->isEmpty()) {
                $registered = collect($this->registeredServiceRows((int) $operation->idoperacion));
                $activeRegistered = $registered->reject(
                    fn (array $assignment): bool => $assignment['status'] === 'Excluido'
                );
                if ($registered->isNotEmpty() && $activeRegistered->isEmpty()) {
                    $hasFinalizedRows = $registered->contains(
                        fn (array $assignment): bool => $assignment['status'] === 'Finalizado'
                    );
                    $targetStatus = $hasFinalizedRows ? '2' : self::DETAIL_STATUS_EXCLUDED;
                    DB::table('operacion')
                        ->where('idoperacion', $operation->idoperacion)
                        ->update(['estado' => $targetStatus]);
                } elseif ($hasUnassignedSelectedUnits && (string) $operation->estado !== '0') {
                    DB::table('operacion')
                        ->where('idoperacion', $operation->idoperacion)
                        ->update(['estado' => '0']);
                }

                return;
            }

            $publicAssignments = collect($this->publicServiceAssignments(
                $assignments->all(),
                $this->registeredServiceRows((int) $operation->idoperacion)
            ));
            $hasPendingAssignments = $publicAssignments->contains(
                fn (array $assignment): bool => !$assignment['registered']
            );
            $hasRegisteredAssignments = $publicAssignments->contains(
                fn (array $assignment): bool => $assignment['registered']
            );
            $allAssignmentsFinalized = !$hasPendingAssignments
                && !$hasUnassignedSelectedUnits
                && $publicAssignments->every(fn (array $assignment): bool => (
                    $assignment['schedule']['status'] ?? ''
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
        $assignments = $this->withoutVista6ExcludedAssignments(
            $this->serviceAssignmentsForTicket($operation, $quoteNumbers),
            $operation
        );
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
                    ->orWhereNotIn('detail.estado', ['2', self::DETAIL_STATUS_EXCLUDED]);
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
     * Mark Vista 6-excluded service rows so their technicians are no longer reserved.
     *
     * @param  array<string, array<string, mixed>>  $exclusions
     */
    public function excludeVista6Assignments(int $ticketId, array $exclusions): void
    {
        $excludedPlates = TicketVista6Exclusions::plateLookup([
            'vista6_excluded_assignments' => $exclusions,
        ]);
        if ($excludedPlates === []) {
            return;
        }

        DB::transaction(function () use ($ticketId, $excludedPlates): void {
            $operation = DB::table('operacion')
                ->where('ticket_idticket', $ticketId)
                ->lockForUpdate()
                ->first(['idoperacion']);
            if (!$operation) {
                return;
            }

            DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operation->idoperacion)
                ->whereNotNull('detalleCotizacion_iddetalleCotizacion')
                ->whereNotNull('vehiculo_placa')
                ->whereIn(DB::raw('UPPER(TRIM(vehiculo_placa))'), array_keys($excludedPlates))
                ->where(function ($statusQuery): void {
                    $statusQuery->whereNull('estado')
                        ->orWhereNotIn('estado', ['2', self::DETAIL_STATUS_EXCLUDED]);
                })
                ->update(['estado' => self::DETAIL_STATUS_EXCLUDED]);

            $detailStatuses = DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operation->idoperacion)
                ->whereNotNull('detalleCotizacion_iddetalleCotizacion')
                ->whereNotNull('vehiculo_placa')
                ->pluck('estado');
            if ($detailStatuses->isEmpty()) {
                return;
            }

            $allExcluded = $detailStatuses->every(
                fn ($status): bool => (string) $status === self::DETAIL_STATUS_EXCLUDED
            );
            $allResolved = $detailStatuses->every(
                fn ($status): bool => in_array((string) $status, ['2', self::DETAIL_STATUS_EXCLUDED], true)
            );
            $operationStatus = $allExcluded
                ? self::DETAIL_STATUS_EXCLUDED
                : ($allResolved ? '2' : '1');

            DB::table('operacion')
                ->where('idoperacion', $operation->idoperacion)
                ->update(['estado' => $operationStatus]);
        });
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
            $quoteNumbers = $this->quoteNumbers((string) ($ticket->pedidoReferencia ?? ''));
            $assignmentRows = $this->withoutVista6ExcludedAssignments(
                $this->serviceAssignmentsForTicket($ticket, $quoteNumbers),
                $ticket
            );
            $assignments = collect($assignmentRows)
                ->keyBy(fn (array $assignment): string => $this->assignmentIdentity($assignment));
            $registeredAssignments = collect($this->publicServiceAssignments(
                $assignmentRows,
                $this->registeredServiceRows($operationId)
            ))
                ->filter(fn (array $assignment): bool => $assignment['registered'])
                ->keyBy(fn (array $assignment): string => $this->assignmentIdentity($assignment));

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
                $key = $this->resolveRequestedAssignmentKey($assignments, $serviceRequest);

                if ($key === null || isset($submittedKeys[$key])) {
                    throw ValidationException::withMessages([
                        'services' => 'Uno de los servicios no pertenece a la placa seleccionada.',
                    ]);
                }
                $submittedKeys[$key] = true;

                if ($registeredAssignments->has($key)) {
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
                        'assignment' => $assignment['assignment_key'],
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
            $updatedPublicAssignments = collect($this->publicServiceAssignments(
                $assignmentRows,
                $this->registeredServiceRows($operationId)
            ));
            $allRegistered = $updatedPublicAssignments->every(
                fn (array $assignment): bool => $assignment['registered']
            );
            $allRegistered = $allRegistered && !$this->hasSelectedUnpersistedUnitWithoutPlate($ticket);
            $hasRegisteredAssignments = $updatedPublicAssignments->contains(
                fn (array $assignment): bool => $assignment['registered']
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
                'assignments' => $this->publicServiceAssignments($assignmentRows, $this->registeredServiceRows($operationId)),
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
            $assignmentRows = $this->withoutVista6ExcludedAssignments(
                $this->serviceAssignmentsForTicket($ticket, $quoteNumbers),
                $ticket
            );
            $assignments = collect($assignmentRows)
                ->keyBy(fn (array $assignment): string => $this->assignmentIdentity($assignment));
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
                $key = $this->resolveRequestedAssignmentKey($assignments, $serviceRequest);

                if ($key === null || isset($submittedKeys[$key])) {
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

                $assignment = $assignments->get($key);
                $matchingAssignments = $assignments->filter(
                    fn (array $candidate): bool => (int) $candidate['service_id'] === $serviceId
                        && mb_strtoupper(trim((string) $candidate['plate'])) === mb_strtoupper($plate)
                );
                $existingDetails = DB::table('detalleOperacion')
                    ->where('operacion_idoperacion', $operationId)
                    ->where('detalleCotizacion_iddetalleCotizacion', $serviceId)
                    ->where('vehiculo_placa', $plate)
                    ->where('assignment', $assignment['assignment_key']);
                if ($matchingAssignments->keys()->first() === $key) {
                    $existingDetails->orWhere(function ($legacyQuery) use ($operationId, $serviceId, $plate): void {
                        $legacyQuery->where('operacion_idoperacion', $operationId)
                            ->where('detalleCotizacion_iddetalleCotizacion', $serviceId)
                            ->where('vehiculo_placa', $plate)
                            ->whereNull('assignment');
                    });
                }
                $existingDetails = $existingDetails
                    ->orderBy('iddetalleOperacion')
                    ->lockForUpdate()
                    ->get(['iddetalleOperacion', 'estado']);

                if ($existingDetails->isEmpty()) {
                    throw ValidationException::withMessages([
                        'services' => 'Solo se pueden reprogramar servicios que ya estén registrados.',
                    ]);
                }
                if ($existingDetails->contains(
                    fn (object $detail): bool => ! in_array((string) $detail->estado, ['0', '1'], true)
                )) {
                    throw ValidationException::withMessages([
                        'services' => 'Solo se pueden reprogramar servicios Programados o En proceso.',
                    ]);
                }

                foreach ($selectedTechnicians->values() as $index => $dni) {
                    $detailValues = [
                        'assignment' => $assignment['assignment_key'],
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
                        'assignment' => $assignment['assignment_key'],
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
                'assignments' => $this->publicServiceAssignments($assignmentRows, $registered),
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
        bool $validateTechnicianAvailability = true,
        ?string $requestedAssignmentKey = null,
        array $requestedDetailIds = [],
        ?string $requestedUnitKey = null
    ): array {
        return DB::transaction(function () use (
            $operationId,
            $serviceId,
            $plate,
            $status,
            $validateTechnicianAvailability,
            $requestedAssignmentKey,
            $requestedDetailIds,
            $requestedUnitKey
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
            $persistedUnits = [];
            if ($requestedUnitKey !== null && trim($requestedUnitKey) !== '') {
                $decodedTempData = json_decode((string) ($ticket->temp_data ?? ''), true);
                $persistedUnits = array_fill_keys(
                    array_map('strval', array_keys((array) ($decodedTempData['persisted_units'] ?? []))),
                    true
                );
            }
            $isRequestedUnitPersisted = $requestedUnitKey !== null
                && isset($persistedUnits[trim($requestedUnitKey)]);
            $persistedPlates = $this->persistedPlateLookup((string) ($ticket->temp_data ?? ''));
            if ($isRequestedUnitPersisted
                || ($requestedUnitKey === null
                    && isset($persistedPlates[mb_strtoupper(trim($plate))]))) {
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
                ->where('vehiculo_placa', $plate);
            if ($requestedAssignmentKey !== null && trim($requestedAssignmentKey) !== '') {
                $detailIds->where('assignment', trim($requestedAssignmentKey));
            }
            if ($requestedDetailIds !== []) {
                $detailIds->whereIn('iddetalleOperacion', $requestedDetailIds);
            }
            $detailIds = $detailIds->lockForUpdate()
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
            $publicAssignments = collect($this->publicServiceAssignments($assignments, $registered));
            $allRegistered = $publicAssignments->isNotEmpty()
                && $publicAssignments->every(fn (array $assignment): bool => $assignment['registered']);
            $hasUnassignedSelectedUnits = $this->hasSelectedUnpersistedUnitWithoutPlate($ticket);
            $allFinalized = $allRegistered
                && !$hasUnassignedSelectedUnits
                && $publicAssignments->every(fn (array $assignment): bool => (
                    $assignment['schedule']['status'] ?? ''
                ) === 'Finalizado');
            $hasRegisteredAssignments = $publicAssignments->contains(
                fn (array $assignment): bool => $assignment['registered']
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
            $tempData = json_decode((string) ($operation->temp_data ?? ''), true);
            $excludedPlates = TicketVista6Exclusions::plateLookup(
                is_array($tempData) ? $tempData : []
            );
            if ($excludedPlates !== []) {
                $assignments = array_values(array_filter(
                    $assignments,
                    fn (array $assignment): bool => !isset(
                        $excludedPlates[mb_strtoupper(trim((string) ($assignment['plate'] ?? '')))]
                    )
                ));
                $registered = array_values(array_filter(
                    $registered,
                    fn (array $assignment): bool => !isset(
                        $excludedPlates[mb_strtoupper(trim((string) ($assignment['plate'] ?? '')))]
                    )
                ));
            }
            $publicAssignments = collect($this->publicServiceAssignments($assignments, $registered));
            $missingAssignments = $publicAssignments->contains(
                fn (array $assignment): bool => !$assignment['registered']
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
     * @return array{message: string, operation_status: string, assignments: array<int, array<string, mixed>>, registered: array<int, array<string, mixed>>}
     */
    public function deleteServiceAssignment(
        int $operationId,
        int $serviceId,
        string $plate,
        ?string $requestedAssignmentKey = null
    ): array {
        return DB::transaction(function () use ($operationId, $serviceId, $plate, $requestedAssignmentKey): array {
            $operation = DB::table('operacion')
                ->where('idoperacion', $operationId)
                ->lockForUpdate()
                ->first(['idoperacion', 'ticket_idticket', 'estado']);

            if (! $operation) {
                abort(404, 'No se encontró la operación solicitada.');
            }
            if (! in_array((string) $operation->estado, ['0', '1'], true)) {
                throw ValidationException::withMessages([
                    'operation_id' => 'Solo se puede eliminar una programación en estado Programado o En proceso.',
                ]);
            }

            $ticket = DB::table('ticket')
                ->where('idticket', $operation->ticket_idticket)
                ->lockForUpdate()
                ->first(['idticket', 'pedidoReferencia', 'temp_data']);

            if (! $ticket) {
                throw ValidationException::withMessages([
                    'operation_id' => 'No se encontró el ticket asociado a la operación.',
                ]);
            }
            if ($this->isLatestVistaSixComplete((int) $ticket->idticket)) {
                throw ValidationException::withMessages([
                    'operation_id' => 'No se puede eliminar la programación porque el ticket ya completó la Vista 6.',
                ]);
            }

            $normalizedPlate = mb_strtoupper(trim($plate));
            $persistedPlates = $this->persistedPlateLookup((string) ($ticket->temp_data ?? ''));
            if (isset($persistedPlates[$normalizedPlate])) {
                throw ValidationException::withMessages([
                    'plate' => 'No se puede eliminar la programación de un vehículo que ya se guardó en la Vista 6.',
                ]);
            }

            $quoteNumbers = $this->quoteNumbers((string) ($ticket->pedidoReferencia ?? ''));
            $assignments = collect($this->withoutVista6ExcludedAssignments(
                $this->serviceAssignmentsForTicket($ticket, $quoteNumbers),
                $ticket
            ))->keyBy(fn (array $assignment): string => $this->assignmentIdentity($assignment));
            $matchingAssignments = $assignments->filter(
                fn (array $assignment): bool => (int) $assignment['service_id'] === $serviceId
                    && mb_strtoupper(trim((string) $assignment['plate'])) === $normalizedPlate
            );
            if ($matchingAssignments->isEmpty()) {
                throw ValidationException::withMessages([
                    'service_id' => 'El servicio y la placa no pertenecen a esta gestión.',
                ]);
            }

            $requestedAssignmentKey = trim((string) $requestedAssignmentKey);
            $assignmentIdentity = $requestedAssignmentKey !== ''
                ? 'assignment|'.$requestedAssignmentKey
                : $matchingAssignments->keys()->first();
            if (! $matchingAssignments->has($assignmentIdentity)) {
                throw ValidationException::withMessages([
                    'assignment_key' => 'La asignación seleccionada ya no pertenece al servicio y la placa.',
                ]);
            }

            $assignment = $matchingAssignments->get($assignmentIdentity);
            $includeLegacyDetails = $matchingAssignments->keys()->first() === $assignmentIdentity;
            $detailsQuery = DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->where('detalleCotizacion_iddetalleCotizacion', $serviceId)
                ->whereRaw('UPPER(TRIM(vehiculo_placa)) = ?', [$normalizedPlate]);
            if (trim((string) ($assignment['assignment_key'] ?? '')) !== '') {
                $detailsQuery->where(function ($query) use ($assignment, $includeLegacyDetails): void {
                    $query->where('assignment', $assignment['assignment_key']);
                    if ($includeLegacyDetails) {
                        $query->orWhereNull('assignment');
                    }
                });
            } else {
                $detailsQuery->whereNull('assignment');
            }

            $detailColumns = [
                'iddetalleOperacion',
                'estado',
            ];
            $details = $detailsQuery
                ->orderBy('iddetalleOperacion')
                ->lockForUpdate()
                ->get($detailColumns);
            if ($details->isEmpty()) {
                throw ValidationException::withMessages([
                    'service_id' => 'No se encontró la programación que deseas eliminar.',
                ]);
            }
            if ($details->contains(
                fn (object $detail): bool => ! in_array((string) $detail->estado, ['0', '1'], true)
            )) {
                throw ValidationException::withMessages([
                    'service_id' => 'Solo se puede eliminar una programación en estado Programado o En proceso.',
                ]);
            }

            $detailIds = $details->pluck('iddetalleOperacion');
            if (Schema::hasTable('evidencia')
                && Schema::hasColumn('evidencia', 'detalleOperacion_iddetalleOperacion')) {
                DB::table('evidencia')
                    ->whereIn('detalleOperacion_iddetalleOperacion', $detailIds)
                    ->delete();
            }

            if (Schema::hasTable('complementoOperacion')) {
                DB::table('complementoOperacion')
                    ->whereIn('detalleOperacion_iddetalleOperacion', $detailIds)
                    ->delete();
            }
            DB::table('detalleOperacion')
                ->whereIn('iddetalleOperacion', $detailIds)
                ->delete();

            $registered = $this->registeredServiceRows($operationId);
            $publicAssignments = collect($this->publicServiceAssignments($assignments->all(), $registered));
            $hasRegisteredAssignments = $publicAssignments->contains(
                fn (array $item): bool => $item['registered']
            );
            $operationStatus = $hasRegisteredAssignments ? '1' : '0';
            $dateRange = DB::table('detalleOperacion')
                ->where('operacion_idoperacion', $operationId)
                ->selectRaw('MIN(COALESCE(fechaHoraInicio, fechaHoraInicioProgramada)) as fechaHoraInicio, MAX(COALESCE(fechaHoraFin, fechaHoraFinProgramada)) as fechaHoraFin')
                ->first();

            DB::table('operacion')
                ->where('idoperacion', $operationId)
                ->update([
                    'estado' => $operationStatus,
                    'fechaHoraInicio' => $dateRange->fechaHoraInicio,
                    'fechaHoraFin' => $dateRange->fechaHoraFin,
                ]);

            return [
                'message' => 'Se eliminó la programación y el servicio volvió a quedar pendiente.',
                'operation_status' => $operationStatus,
                'schedule' => [
                    'start' => $dateRange->fechaHoraInicio,
                    'end' => $dateRange->fechaHoraFin,
                ],
                'assignments' => $this->publicServiceAssignments($assignments->all(), $registered),
                'registered' => $registered,
            ];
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
        $tempData = json_decode((string) ($operation->temp_data ?? ''), true);
        $excludedPlates = TicketVista6Exclusions::plateLookup(
            is_array($tempData) ? $tempData : []
        );
        $registered = $this->registeredServiceRows((int) $operation->idoperacion);
        if ($excludedPlates !== []) {
            $expected = array_values(array_filter(
                $expected,
                fn (array $assignment): bool => !isset(
                    $excludedPlates[mb_strtoupper(trim((string) ($assignment['plate'] ?? '')))]
                )
            ));
            $registered = array_values(array_filter(
                $registered,
                fn (array $assignment): bool => !isset(
                    $excludedPlates[mb_strtoupper(trim((string) ($assignment['plate'] ?? '')))]
                )
            ));
        }
        $publicAssignments = collect($this->publicServiceAssignments($expected, $registered));

        return $publicAssignments
            ->groupBy(fn (array $assignment): string => mb_strtoupper(trim((string) $assignment['plate'])))
            ->filter(function (Collection $plateAssignments): bool {
                return $plateAssignments->contains(fn (array $assignment): bool => (
                    $assignment['schedule']['status'] ?? ''
                ) === 'Finalizado');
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
            return $this->accessoryInstallationServiceAssignments($ticket, $quoteNumbers, $tempData);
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
                $assignmentOccurrences = [];
                foreach ($assignedServices as $assignedService) {
                    [$serviceId] = array_pad(explode('_', (string) $assignedService, 2), 2, '');
                    $service = $services->get((int) $serviceId);
                    if (! $service) {
                        continue;
                    }
                    $assignedServiceKey = (string) $assignedService;
                    $occurrence = $assignmentOccurrences[$assignedServiceKey] ?? 0;
                    $assignmentOccurrences[$assignedServiceKey] = $occurrence + 1;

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
                    $result[] = [
                        'assignment_key' => hash('sha256', implode('|', [
                            'vista1',
                            (string) $equipmentId,
                            (string) $unitIndex,
                            $assignedServiceKey,
                            (string) $occurrence,
                        ])),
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
     * @param  array<int, array<string, mixed>>  $assignments
     * @return array<int, array<string, mixed>>
     */
    private function withoutVista6ExcludedAssignments(array $assignments, object $ticket): array
    {
        $tempData = json_decode((string) ($ticket->temp_data ?? ''), true);
        $excludedPlates = TicketVista6Exclusions::plateLookup(
            is_array($tempData) ? $tempData : []
        );

        return array_values(array_filter(
            $assignments,
            fn (array $assignment): bool => !isset(
                $excludedPlates[mb_strtoupper(trim((string) ($assignment['plate'] ?? '')))]
            )
        ));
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
    private function accessoryInstallationServiceAssignments(
        object $ticket,
        Collection $quoteNumbers,
        array $tempData
    ): array
    {
        if ($quoteNumbers->isEmpty()) {
            return [];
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
        $products = DB::table('detallecotizacion as dc')
            ->join('almacen as a', 'a.idalmacen', '=', 'dc.almacen_idalmacen')
            ->leftJoin('tipoelemento as te', 'te.idtipoElemento', '=', 'a.tipoElemento_idtipoElemento')
            ->leftJoin('modelo as mo', 'mo.idmodelo', '=', 'a.modelo_idmodelo')
            ->leftJoin('marca as ma', 'ma.idmarca', '=', 'mo.marca_idmarca')
            ->whereIn('dc.cotizacion_nroCotizacion', $quoteNumbers)
            ->get([
                'dc.iddetalleCotizacion',
                'a.detalle as product',
                'a.usaRedMovil',
                'te.nombre as service_type',
                'ma.nombreMarca as brand',
                'mo.nombreModelo as model',
            ])
            ->keyBy(fn (object $product): int => (int) $product->iddetalleCotizacion);
        $services = $this->servicesForQuotes($quoteNumbers)->keyBy(
            fn (object $service): int => (int) $service->iddetalleCotizacion
        );
        $savedImeis = data_get($tempData, 'operation_13.view_9.component_imeis', []);
        $componentsByPlate = [];
        $serviceRows = [];
        $serviceItemOccurrences = [];

        foreach (is_array($view8['assignments'] ?? null) ? $view8['assignments'] : [] as $assignment) {
            if (!is_array($assignment)
                || empty($assignment['ready'])
                || empty($assignment['vehicle_plate'])) {
                continue;
            }
            $plate = trim((string) $assignment['vehicle_plate']);
            $plateKey = mb_strtoupper($plate);
            $configuration = $configurations->get($plateKey, []);
            foreach (is_array($assignment['selected_items'] ?? null) ? $assignment['selected_items'] : [] as $itemKey) {
                if (!is_scalar($itemKey) || !preg_match('/^(\d+)_unit_(\d+)$/', (string) $itemKey, $matches)) {
                    continue;
                }
                $detailId = (int) $matches[1];
                $unitIndex = (int) $matches[2];
                $product = $products->get($detailId);
                if (!$product) {
                    continue;
                }
                $category = \App\Support\TicketAssignmentCategory::forService(
                    $product->service_type ?? null,
                    $product->usaRedMovil ?? null
                );
                if (in_array($category, ['sensor', 'accesorio'], true)) {
                    $componentsByPlate[$plateKey][] = [
                        'identifier' => trim((string) data_get($savedImeis, $detailId . '.' . $unitIndex, '')),
                        'product' => trim((string) ($product->product ?? '')),
                        'brand' => trim((string) ($product->brand ?? '')),
                        'model' => trim((string) ($product->model ?? '')),
                        'category' => $category,
                    ];
                }
                $service = $services->get($detailId);
                if (!$service) {
                    continue;
                }
                $itemIdentity = $plateKey.'|'.(string) $itemKey;
                $itemOccurrence = $serviceItemOccurrences[$itemIdentity] ?? 0;
                $serviceItemOccurrences[$itemIdentity] = $itemOccurrence + 1;
                $serviceRows[] = [
                    'service' => $service,
                    'plate' => $plate,
                    'plate_key' => $plateKey,
                    'configuration' => is_array($configuration) ? $configuration : [],
                    'assignment_key' => hash('sha256', implode('|', [
                        'accessory_installation',
                        $plateKey,
                        (string) $itemKey,
                        (string) $itemOccurrence,
                    ])),
                ];
            }
        }

        if ($serviceRows === []) {
            return [];
        }

        $existingVehicleDevices = $this->existingVehicleDevicesForPlates(
            array_column($serviceRows, 'plate')
        );
        $vehicleDetails = $this->vehicleDetailsForPlates(array_column($serviceRows, 'plate'));
        $assignments = [];
        foreach ($serviceRows as $serviceRow) {
            $service = $serviceRow['service'];
            $plate = $serviceRow['plate'];
            $plateKey = $serviceRow['plate_key'];
            $configuration = $serviceRow['configuration'];
            $existingDevice = $existingVehicleDevices[$plateKey] ?? [];
            $contactId = trim((string) ($configuration['contacto_idcontacto'] ?? ''))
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
            $components = $componentsByPlate[$plateKey] ?? [];
            $vehicle = $vehicleDetails[$plateKey] ?? [];
            $assignments[] = [
                'assignment_key' => $serviceRow['assignment_key'],
                'service_id' => (int) $service->iddetalleCotizacion,
                'service_name' => trim((string) ($service->producto ?? '')) ?: 'Servicio del ticket',
                'service_type' => trim((string) ($service->tipoServicio ?? '')),
                'plate' => $plate,
                'equipment' => (string) ($existingDevice['equipment'] ?? 'Vehículo existente'),
                'imei' => (string) ($existingDevice['imei'] ?? ''),
                'phone_number' => (string) ($existingDevice['phone_number'] ?? ''),
                'operator' => (string) ($existingDevice['operator'] ?? ''),
                'vehicle_brand' => trim((string) ($vehicle['brand'] ?? '')),
                'vehicle_model' => trim((string) ($vehicle['model'] ?? '')),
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
        }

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
        $registeredByKey = collect($registered)
            ->filter(fn (array $row): bool => trim((string) ($row['assignment_key'] ?? '')) !== '')
            ->keyBy(fn (array $row): string => $this->assignmentIdentity($row));
        $legacyRegistered = collect($registered)
            ->filter(fn (array $row): bool => trim((string) ($row['assignment_key'] ?? '')) === '')
            ->groupBy(fn (array $row): string => $this->serviceAssignmentKey($row['service_id'], $row['plate']))
            ->map(fn (Collection $rows): Collection => $rows->values());

        return collect($assignments)->map(function (array $assignment) use ($registeredByKey, $legacyRegistered): array {
            $saved = $registeredByKey->get($this->assignmentIdentity($assignment));
            if ($saved === null) {
                $legacyKey = $this->serviceAssignmentKey($assignment['service_id'], $assignment['plate']);
                $saved = $legacyRegistered->get($legacyKey)?->shift();
            }
            $isAccessoryInstallation = ($assignment['operation_flow'] ?? '') === 'accessory_installation';

            return [
                'assignment_key' => $assignment['assignment_key'] ?? null,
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
    private function assignmentIdentity(array $assignment): string
    {
        $assignmentKey = trim((string) ($assignment['assignment_key'] ?? ''));

        return $assignmentKey !== ''
            ? 'assignment|'.$assignmentKey
            : $this->serviceAssignmentKey($assignment['service_id'], $assignment['plate']);
    }

    /**
     * @param  Collection<string, array<string, mixed>>  $assignments
     * @param  array<string, mixed>  $request
     */
    private function resolveRequestedAssignmentKey(Collection $assignments, array $request): ?string
    {
        $serviceId = (int) ($request['service_id'] ?? 0);
        $plate = mb_strtoupper(trim((string) ($request['vehicle_plate'] ?? '')));
        $assignmentKey = trim((string) ($request['assignment_key'] ?? ''));
        $candidates = $assignments->filter(
            fn (array $assignment): bool => (int) $assignment['service_id'] === $serviceId
                && mb_strtoupper(trim((string) $assignment['plate'])) === $plate
        );

        if ($assignmentKey !== '') {
            $identity = 'assignment|'.$assignmentKey;

            return $candidates->has($identity) ? $identity : null;
        }

        return $candidates->count() === 1
            ? $candidates->keys()->first()
            : null;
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
                'd.assignment as assignment_key',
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

        return $rows->groupBy(fn (object $row): string => trim((string) ($row->assignment_key ?? '')) !== ''
            ? 'assignment|'.trim((string) $row->assignment_key)
            : $this->serviceAssignmentKey($row->service_id, $row->plate))
            ->filter(function (Collection $details): bool {
                $first = $details->first();
                if ((int) ($first->operation_type ?? 0) !== TicketsService::ACCESSORY_INSTALLATION_OPERATION_ID) {
                    return true;
                }

                return $details->contains(fn (object $detail): bool => trim((string) $detail->technician_id) !== '');
            })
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
                $allExcluded = $scheduleDetails->isNotEmpty()
                    && $scheduleDetails->every(
                        fn (object $detail): bool => (string) $detail->estado === self::DETAIL_STATUS_EXCLUDED
                    );
                $allFinalized = $scheduleDetails->isNotEmpty()
                    && $scheduleDetails->every(fn (object $detail): bool => (string) $detail->estado === '2');
                $allScheduled = $scheduleDetails->isNotEmpty()
                    && $scheduleDetails->every(fn (object $detail): bool => (string) $detail->estado === '0');
                $isFuture = $start !== null
                    && Carbon::parse($start)->toDateString() > Carbon::today()->toDateString();
                $status = $allExcluded
                    ? 'Excluido'
                    : ($allFinalized ? 'Finalizado' : ($allScheduled && $isFuture ? 'Programado' : 'En proceso'));
                $statusCode = $allExcluded ? self::DETAIL_STATUS_EXCLUDED : ($allFinalized ? '2' : ($allScheduled && $isFuture ? '0' : '1'));

                return [
                    'assignment_key' => trim((string) ($first->assignment_key ?? '')) ?: null,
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
