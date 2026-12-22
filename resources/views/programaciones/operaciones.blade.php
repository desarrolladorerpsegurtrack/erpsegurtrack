@extends('layouts.crud-table')

@push('styles')
    <style>
        #list-table-wrapper.programaciones-operaciones-table table td {
            max-width: 325px !important;
        }

        #list-table-wrapper.programaciones-operaciones-table table tbody tr > td:nth-child(3) > span,
        #list-table-wrapper.programaciones-operaciones-table table tbody tr > td:nth-child(5) > span {
            display: block;
            max-width: 110px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap !important;
        }

        #list-table-wrapper.programaciones-operaciones-table table tr > td:nth-child(9) {
            text-align: center !important;
        }
    </style>
@endpush

@push('scripts')
    <script>
        window.programacionesAttendanceConfig = {
            dataUrlTemplate: @json(route('modules.programaciones.operaciones.attendance.show', ['operationId' => '__OPERATION_ID__'])),
            serviceStatusUrlTemplate: @json(route('modules.programaciones.operaciones.service-status.update', ['operationId' => '__OPERATION_ID__'])),
            serviceDeleteUrlTemplate: @json(route('modules.programaciones.operaciones.services.destroy', ['operationId' => '__OPERATION_ID__'])),
            technicianAvailabilityUrl: @json(route('modules.programaciones.operaciones.technicians.availability')),
            locationSearchUrl: @json(route('modules.programaciones.operaciones.location.search')),
            locationReverseUrl: @json(route('modules.programaciones.operaciones.location.reverse')),
            storeUrl: @json(route('modules.programaciones.operaciones.attend')),
            canEditServiceStatus: @json($canEditServiceStatus),
            canDeleteServiceSchedule: @json($canDeleteServiceSchedule),
            canAttendOperations: @json($canAttendOperations),
            csrfToken: @json(csrf_token()),
        };
    </script>
    @vite('resources/js/programaciones-operaciones.js')
@endpush
