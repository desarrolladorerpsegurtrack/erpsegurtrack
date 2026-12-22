<?php

namespace App\Http\Controllers;

use App\Services\OperacionesProgramacionService;
use App\Support\ErpPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class ProgramacionesController extends Controller
{
    public function calendario(Request $request, OperacionesProgramacionService $programmingService): View
    {
        $authData = $request->session()->get('erp_auth', []);
        $roles = collect($authData['roles'] ?? [])
            ->map(fn ($role): string => mb_strtolower(trim((string) $role)))
            ->filter();
        $permissions = collect($authData['permissions'] ?? []);
        $calendarActions = collect($permissions->get('programaciones.calendario', []))
            ->map(fn ($action): ?string => ErpPermission::normalizeAction((string) $action))
            ->filter();
        $canCreateCalendar = $roles->contains('admin') || $calendarActions->contains('crear');
        $canEditCalendar = $roles->contains('admin') || $calendarActions->contains('editar');

        $rows = DB::table('detalleOperacion as detail')
            ->join('operacion as operation', 'operation.idoperacion', '=', 'detail.operacion_idoperacion')
            ->join('ticket', 'ticket.idticket', '=', 'operation.ticket_idticket')
            ->leftJoin('tipooperacion as operationType', 'operationType.idtipoOperacion', '=', 'ticket.tipoOperacion_idtipoOperacion')
            ->leftJoin('contacto as contact', 'contact.idcontacto', '=', 'ticket.contacto_idcontacto')
            ->leftJoin('tipocontacto as contactType', 'contactType.idtipoContacto', '=', 'contact.tipoContacto_idtipoContacto')
            ->leftJoin('detallecotizacion as quoteDetail', 'quoteDetail.iddetalleCotizacion', '=', 'detail.detalleCotizacion_iddetalleCotizacion')
            ->leftJoin('almacen as service', 'service.idalmacen', '=', 'quoteDetail.almacen_idalmacen')
            ->leftJoin('personal as technician', 'technician.dniPersonal', '=', 'detail.tecnico')
            ->whereNotNull('detail.fechaHoraInicioProgramada')
            ->whereNotNull('detail.fechaHoraFinProgramada')
            ->whereRaw("LOWER(TRIM(COALESCE(ticket.estado, ''))) <> ?", ['anulado'])
            ->orderBy('detail.fechaHoraInicioProgramada')
            ->orderBy('detail.iddetalleOperacion')
            ->get([
                'detail.iddetalleOperacion',
                'detail.assignment as assignmentKey',
                'detail.operacion_idoperacion as operationId',
                'detail.detalleCotizacion_iddetalleCotizacion as serviceId',
                'detail.vehiculo_placa as plate',
                'detail.fechaHoraInicioProgramada as fechaHoraInicio',
                'detail.fechaHoraFinProgramada as fechaHoraFin',
                'detail.coordenadas as coordinates',
                'detail.estado as detailStatus',
                'detail.locacion',
                'detail.observacion',
                'ticket.pedidoReferencia as ticketReference',
                'operationType.idtipoOperacion as operationTypeId',
                'operationType.nomenclatura as operationCode',
                'operationType.detalle as operationTypeDetail',
                'service.detalle as serviceName',
                'technician.nombre as technicianName',
                'technician.apellido as technicianSurname',
                'technician.dniPersonal as technicianId',
                'ticket.idticket',
                'contact.nombreApellido as contactName',
                'contact.numero as contactPhone',
                'contactType.detalle as contactType',
            ]);
        $ticketReferences = $rows->pluck('ticketReference')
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
                    'quote.cliente_idcliente',
                    'client.razonSocial',
                    'client.nombreComercial',
                ]);
        $companiesByReference = $ticketReferences->mapWithKeys(function (string $reference) use ($quotes): array {
            $companies = $quotes
                ->filter(fn ($quote) => (string) $quote->nroCotizacion === $reference || (string) $quote->batch_id === $reference)
                ->map(fn ($quote): array => [
                    'id' => (string) ($quote->cliente_idcliente ?? ''),
                    'name' => trim((string) ($quote->razonSocial ?: $quote->nombreComercial)),
                ])
                ->filter(fn (array $company): bool => $company['id'] !== '' && $company['name'] !== '')
                ->unique('id')
                ->values()
                ->all();

            return [$reference => $companies];
        });
        $rows->transform(function (object $row) use ($companiesByReference): object {
            $row->companies = $companiesByReference->get((string) $row->ticketReference, []);

            return $row;
        });
        $assignmentKey = fn (
            int|string $serviceId,
            string $plate,
            ?string $sourceAssignmentKey = null
        ): string => trim((string) $sourceAssignmentKey) !== ''
            ? 'assignment|'.trim((string) $sourceAssignmentKey)
            : (int) $serviceId.'|'.mb_strtoupper(trim($plate));
        $assignmentsByOperation = $rows->pluck('operationId')
            ->unique()
            ->mapWithKeys(function (int|string $operationId) use ($assignmentKey, $programmingService): array {
                $assignments = collect($programmingService->calendarServiceAssignmentsForOperation((int) $operationId));

                return [
                    (int) $operationId => $assignments->keyBy(
                        fn (array $assignment): string => $assignmentKey(
                            $assignment['service_id'],
                            $assignment['plate'],
                            $assignment['assignment_key'] ?? null
                        )
                    )->all(),
                ];
            });
        $claimedAssignments = [];
        $events = $rows->groupBy(function (object $detail): string {
            $start = Carbon::parse($detail->fechaHoraInicio)->format('Y-m-d H:i:s');
            $end = Carbon::parse($detail->fechaHoraFin)->format('Y-m-d H:i:s');

            return implode('|', [
                (int) $detail->operationId,
                (int) $detail->serviceId,
                mb_strtoupper(trim((string) $detail->plate)),
                trim((string) ($detail->assignmentKey ?? '')),
                $start,
                $end,
            ]);
        })
            ->map(function (Collection $details) use (
                $assignmentsByOperation,
                $canEditCalendar,
                &$claimedAssignments
            ): array {
                $detail = $details->first();
                $technicians = $details->map(fn (object $row): array => [
                    'id' => (string) ($row->technicianId ?? ''),
                    'name' => trim((string) ($row->technicianName ?? '').' '.(string) ($row->technicianSurname ?? '')),
                ])->filter(fn (array $technician): bool => $technician['name'] !== '')
                    ->unique('id')
                    ->values();
                $serviceName = trim((string) ($detail->serviceName ?? ''));
                $plate = trim((string) ($detail->plate ?? ''));
                $title = collect([
                    '#'.$detail->idticket,
                    $plate,
                    $serviceName ?: 'Programación técnica',
                ])->filter()->implode(' · ');
                $assignment = [];
                if ($detail->serviceId && $plate !== '') {
                    $assignmentGroupKey = implode('|', [
                        (int) $detail->operationId,
                        (int) $detail->serviceId,
                        mb_strtoupper($plate),
                    ]);
                    $assignment = $this->findCalendarAssignment(
                        array_values($assignmentsByOperation->get((int) $detail->operationId, [])),
                        (string) ($detail->assignmentKey ?? ''),
                        (int) $detail->serviceId,
                        $plate,
                        $claimedAssignments[$assignmentGroupKey] ?? []
                    );
                    $resolvedAssignmentKey = trim((string) ($assignment['assignment_key'] ?? ''));
                    if ($resolvedAssignmentKey !== '') {
                        $claimedAssignments[$assignmentGroupKey][] = $resolvedAssignmentKey;
                    }
                }
                $start = Carbon::parse($details->min('fechaHoraInicio'));
                $end = Carbon::parse($details->max('fechaHoraFin'));
                $operationCode = trim((string) ($detail->operationCode ?? ''));
                $operationTypeDetail = trim((string) ($detail->operationTypeDetail ?? ''));
                $isExcluded = $details->every(
                    fn (object $row): bool => (string) $row->detailStatus === '3'
                );
                $isFinalized = $details->every(
                    fn (object $row): bool => (string) $row->detailStatus === '2'
                );
                $isScheduled = ! $isFinalized
                    && ! $isExcluded
                    && $details->every(fn (object $row): bool => (string) $row->detailStatus === '0')
                    && $start->toDateString() > Carbon::today()->toDateString();
                $status = $isExcluded
                    ? 'excluded'
                    : ($isFinalized ? 'finalized' : ($isScheduled ? 'scheduled' : 'in-progress'));
                $contact = is_array($assignment['contact'] ?? null) ? $assignment['contact'] : [];

                return [
                    'id' => (int) $detail->iddetalleOperacion,
                    'title' => $title,
                    'start' => $start->toIso8601String(),
                    'end' => $end->toIso8601String(),
                    'classNames' => [
                        'programaciones-event--'.$status,
                    ],
                    'extendedProps' => [
                        'status' => $status,
                        'statusLabel' => match ($status) {
                            'scheduled' => 'Programado',
                            'finalized' => 'Finalizado',
                            'excluded' => 'Excluido',
                            default => 'En proceso',
                        },
                        'operationId' => (int) $detail->operationId,
                        'detailId' => (int) $detail->iddetalleOperacion,
                        'serviceId' => (int) $detail->serviceId,
                        'assignmentKey' => (string) (
                            $assignment['assignment_key'] ?? $detail->assignmentKey ?? ''
                        ),
                        'canReprogram' => $canEditCalendar && ! $isFinalized && ! $isExcluded,
                        'ticket' => (int) $detail->idticket,
                        'service' => $serviceName,
                        'plate' => $plate,
                        'technician' => $technicians->pluck('name')->implode(', '),
                        'technicians' => $technicians->values()->all(),
                        'company' => collect($detail->companies)->pluck('name')->implode(', '),
                        'companies' => $detail->companies,
                        'operationTypeId' => (string) ($detail->operationTypeId ?? ''),
                        'operationType' => $operationCode,
                        'operationTypeLabel' => collect([$operationCode, $operationTypeDetail])->filter()->implode(' - '),
                        'startDateTime' => $start->toIso8601String(),
                        'endDateTime' => $end->toIso8601String(),
                        'timeKey' => $start->format('Y-m-d H:i:s').'|'.$end->format('Y-m-d H:i:s'),
                        'timeLabel' => $start->isSameDay($end)
                            ? $start->format('H:i').' – '.$end->format('H:i')
                            : $start->format('d/m/Y H:i').' – '.$end->format('d/m/Y H:i'),
                        'equipment' => $assignment['equipment'] ?? '',
                        'imei' => $assignment['imei'] ?? '',
                        'phoneNumber' => $assignment['phone_number'] ?? '',
                        'operator' => $assignment['operator'] ?? '',
                        'vehicleBrand' => $assignment['vehicle_brand'] ?? '',
                        'vehicleModel' => $assignment['vehicle_model'] ?? '',
                        'components' => $assignment['components'] ?? [],
                        'contactName' => trim((string) ($contact['name'] ?? $detail->contactName ?? '')),
                        'contactPhone' => trim((string) ($contact['phone'] ?? $detail->contactPhone ?? '')),
                        'contactType' => trim((string) ($contact['type'] ?? $detail->contactType ?? '')),
                        'location' => (string) ($detail->locacion ?? ''),
                        'coordinates' => (string) ($detail->coordinates ?? ''),
                        'observation' => (string) ($detail->observacion ?? ''),
                    ],
                ];
            })
            ->values()
            ->all();
        $upcomingEvents = collect($events)
            ->filter(fn (array $event): bool => Carbon::parse($event['end'])->greaterThanOrEqualTo(now()))
            ->take(8)
            ->values();

        return view('programaciones.calendario', [
            'title' => 'Programacion: Calendario',
            'events' => $events,
            'upcomingEvents' => $upcomingEvents,
            'canCreateCalendar' => $canCreateCalendar,
        ]);
    }

    public function detalleCalendario(
        Request $request,
        int $operationId,
        OperacionesProgramacionService $programmingService
    ): JsonResponse {
        $validated = $request->validate([
            'serviceId' => ['required', 'integer', 'min:1'],
            'detailId' => ['nullable', 'integer', 'min:1'],
            'plate' => ['required', 'string', 'max:20'],
            'assignmentKey' => ['nullable', 'string', 'max:128'],
        ]);
        $assignment = $this->findCalendarAssignment(
            $programmingService->calendarServiceAssignmentsForOperation($operationId),
            (string) ($validated['assignmentKey'] ?? ''),
            (int) $validated['serviceId'],
            trim((string) $validated['plate'])
        );

        if ($assignment === []) {
            return response()->json([
                'message' => 'No se encontró información actual para esta asignación.',
            ], 404);
        }
        $coordinatesQuery = DB::table('detalleOperacion')
            ->where('operacion_idoperacion', $operationId)
            ->where('detalleCotizacion_iddetalleCotizacion', (int) $validated['serviceId'])
            ->where('vehiculo_placa', trim((string) $validated['plate']))
            ->whereNotNull('coordenadas');
        if (! empty($validated['detailId'])) {
            $coordinatesQuery->where('iddetalleOperacion', (int) $validated['detailId']);
        }
        $coordinates = $coordinatesQuery
            ->orderByDesc('iddetalleOperacion')
            ->value('coordenadas');

        $contact = is_array($assignment['contact'] ?? null) ? $assignment['contact'] : [];

        return response()->json([
            'assignment' => [
                'equipment' => (string) ($assignment['equipment'] ?? ''),
                'imei' => (string) ($assignment['imei'] ?? ''),
                'phoneNumber' => (string) ($assignment['phone_number'] ?? ''),
                'operator' => (string) ($assignment['operator'] ?? ''),
                'vehicleBrand' => (string) ($assignment['vehicle_brand'] ?? ''),
                'vehicleModel' => (string) ($assignment['vehicle_model'] ?? ''),
                'components' => is_array($assignment['components'] ?? null) ? $assignment['components'] : [],
                'coordinates' => trim((string) ($coordinates ?? ''))
                    ?: trim((string) data_get($assignment, 'suggested_schedule.coordinates', '')),
                'contactName' => trim((string) ($contact['name'] ?? '')),
                'contactPhone' => trim((string) ($contact['phone'] ?? '')),
                'contactType' => trim((string) ($contact['type'] ?? '')),
                'location' => (string) data_get($assignment, 'suggested_schedule.location', ''),
            ],
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $assignments
     * @return array<string, mixed>
     */
    private function findCalendarAssignment(
        array $assignments,
        string $assignmentKey,
        int $serviceId,
        string $plate,
        array $claimedKeys = []
    ): array {
        $assignmentKey = trim($assignmentKey);
        if ($assignmentKey !== '') {
            $exactMatch = collect($assignments)->first(
                fn (array $assignment): bool => trim((string) ($assignment['assignment_key'] ?? '')) === $assignmentKey
            );
            if ($exactMatch !== null) {
                return $exactMatch;
            }
        }

        $matches = collect($assignments)
            ->filter(fn (array $assignment): bool => (int) ($assignment['service_id'] ?? 0) === $serviceId
                && mb_strtoupper(trim((string) ($assignment['plate'] ?? ''))) === mb_strtoupper(trim($plate))
                && ! in_array(
                    trim((string) ($assignment['assignment_key'] ?? '')),
                    $claimedKeys,
                    true
                ))
            ->values();

        return $matches->first() ?? [];
    }
}
