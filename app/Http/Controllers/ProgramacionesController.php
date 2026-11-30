<?php

namespace App\Http\Controllers;

use App\Services\OperacionesProgramacionService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class ProgramacionesController extends Controller
{
    public function calendario(OperacionesProgramacionService $programmingService): View
    {
        $rows = DB::table('detalleOperacion as detail')
            ->join('operacion as operation', 'operation.idoperacion', '=', 'detail.operacion_idoperacion')
            ->join('ticket', 'ticket.idticket', '=', 'operation.ticket_idticket')
            ->leftJoin('contacto as contact', 'contact.idcontacto', '=', 'ticket.contacto_idcontacto')
            ->leftJoin('tipocontacto as contactType', 'contactType.idtipoContacto', '=', 'contact.tipoContacto_idtipoContacto')
            ->leftJoin('detallecotizacion as quoteDetail', 'quoteDetail.iddetalleCotizacion', '=', 'detail.detalleCotizacion_iddetalleCotizacion')
            ->leftJoin('almacen as service', 'service.idalmacen', '=', 'quoteDetail.almacen_idalmacen')
            ->leftJoin('personal as technician', 'technician.dniPersonal', '=', 'detail.tecnico')
            ->whereIn('operation.estado', ['1', '2'])
            ->whereNotNull('detail.fechaHoraInicio')
            ->whereNotNull('detail.fechaHoraFin')
            ->orderBy('detail.fechaHoraInicio')
            ->get([
                'detail.iddetalleOperacion',
                'detail.operacion_idoperacion as operationId',
                'detail.detalleCotizacion_iddetalleCotizacion as serviceId',
                'detail.vehiculo_placa as plate',
                'detail.fechaHoraInicio',
                'detail.fechaHoraFin',
                'detail.locacion',
                'detail.observacion',
                'service.detalle as serviceName',
                'technician.nombre as technicianName',
                'technician.apellido as technicianSurname',
                'technician.dniPersonal as technicianId',
                'ticket.idticket',
                'contact.nombreApellido as contactName',
                'contact.numero as contactPhone',
                'contactType.detalle as contactType',
            ]);
        $assignmentKey = fn (int|string $serviceId, string $plate): string => (int) $serviceId.'|'.mb_strtoupper(trim($plate));
        $assignmentsByOperation = $rows->pluck('operationId')
            ->unique()
            ->mapWithKeys(function (int|string $operationId) use ($assignmentKey, $programmingService): array {
                $assignments = collect($programmingService->calendarServiceAssignmentsForOperation((int) $operationId));

                return [
                    (int) $operationId => $assignments->keyBy(
                        fn (array $assignment): string => $assignmentKey($assignment['service_id'], $assignment['plate'])
                    )->all(),
                ];
            });
        $events = $rows->groupBy(fn (object $detail): string => $detail->serviceId && $detail->plate
            ? $detail->operationId.'|'.$detail->serviceId.'|'.$detail->plate
            : 'detail|'.$detail->iddetalleOperacion)
            ->map(function (Collection $details) use ($assignmentKey, $assignmentsByOperation): array {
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
                    $key = $assignmentKey($detail->serviceId, $plate);
                    $assignment = $assignmentsByOperation->get((int) $detail->operationId, [])[$key] ?? [];
                }

                return [
                    'id' => (int) $detail->iddetalleOperacion,
                    'title' => $title,
                    'start' => Carbon::parse($details->min('fechaHoraInicio'))->toIso8601String(),
                    'end' => Carbon::parse($details->max('fechaHoraFin'))->toIso8601String(),
                    'extendedProps' => [
                        'ticket' => (int) $detail->idticket,
                        'service' => $serviceName,
                        'plate' => $plate,
                        'technician' => $technicians->pluck('name')->implode(', '),
                        'equipment' => $assignment['equipment'] ?? '',
                        'imei' => $assignment['imei'] ?? '',
                        'vehicleBrand' => $assignment['vehicle_brand'] ?? '',
                        'vehicleModel' => $assignment['vehicle_model'] ?? '',
                        'components' => $assignment['components'] ?? [],
                        'contactName' => trim((string) ($detail->contactName ?? '')),
                        'contactPhone' => trim((string) ($detail->contactPhone ?? '')),
                        'contactType' => trim((string) ($detail->contactType ?? '')),
                        'location' => (string) ($detail->locacion ?? ''),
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
        ]);
    }
}
