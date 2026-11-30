@extends('layouts.crud-table')

@push('styles')
    <style>
        #list-table-wrapper.programaciones-operaciones-table table td {
            max-width: 380px !important;
        }

        #list-table-wrapper.programaciones-operaciones-table table tr > td:nth-child(7) {
            text-align: center !important;
        }
    </style>
@endpush

@push('scripts')
    <script>
        window.programacionesAttendanceConfig = {
            dataUrlTemplate: @json(route('modules.programaciones.operaciones.attendance.show', ['operationId' => '__OPERATION_ID__'])),
            locationSearchUrl: @json(route('modules.programaciones.operaciones.location.search')),
            locationReverseUrl: @json(route('modules.programaciones.operaciones.location.reverse')),
            storeUrl: @json(route('modules.programaciones.operaciones.attend')),
            csrfToken: @json(csrf_token()),
        };
    </script>
    @vite('resources/js/programaciones-operaciones.js')
@endpush
