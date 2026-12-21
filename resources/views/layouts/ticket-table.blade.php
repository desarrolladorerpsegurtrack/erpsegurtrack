@extends('dashboard.overview-1')

@section('title', $title ?? 'Gestiones')
@section('header', $title ?? 'Gestiones')

@section('breadcrumb')
    <nav aria-label="breadcrumb" class="flex hidden flex-1 xl:block">
        <ol class="flex items-center text-theme-1">
            <li><a href="{{ route('home') }}">Inicio</a></li>
            <li class="relative ml-5 pl-0.5 before:content-[''] before:w-[14px] before:h-[14px] before:bg-chevron-black before:transform before:rotate-[-90deg] before:bg-[length:100%] before:-ml-[1.125rem] before:absolute before:my-auto before:inset-y-0 text-slate-600 cursor-text">
                <span>{{ $title ?? 'Gestiones' }}</span>
            </li>
        </ol>
    </nav>
@endsection

@section('content')
    {{-- Layout ticket-table. --}}
    @if(!empty($listResource))
        <input type="hidden" id="erp-list-resource" value="{{ $listResource }}">
    @endif
    <div class="grid w-full grid-cols-12 gap-x-6 gap-y-10">
        <div class="col-span-12">
            <!-- HEADER CON TÍTULO Y BOTÓN NUEVO -->
            <div class="flex flex-col gap-y-3 md:h-10 md:flex-row md:items-center">
                <div class="text-3xl font-bold ticket-board__title pl-5 group-[.mode--light]:text-white">
                    {{ $title ?? 'Listado' }}
                </div>
                @php
                $authData = session('erp_auth', []);
                $userRoles = collect($authData['roles'] ?? [])
                    ->map(fn ($role) => mb_strtolower(trim((string) $role)))
                    ->filter()
                    ->values();
                $isAdmin = $userRoles->contains('admin');
                $currentRouteName = optional(request()->route())->getName();
                $currentPermissionKey = App\Support\ErpPermission::resolvePermissionKeyFromRouteName($currentRouteName);
                if ($currentPermissionKey === null) {
                    $currentPermissionKey = App\Support\ErpPermission::normalizeRouteModule($currentRouteName);
                }

                $currentPermissions = collect($authData['permissions'][$currentPermissionKey] ?? [])
                    ->map(fn ($value) => App\Support\ErpPermission::normalizeAction((string) $value))
                    ->filter()
                    ->unique()
                    ->values();

                if (!$isAdmin && is_string($currentPermissionKey) && str_contains($currentPermissionKey, '.') && $currentPermissions->isEmpty()) {
                    $parentModule = App\Support\ErpPermission::permissionKeyToModule($currentPermissionKey);
                    $currentPermissions = collect($authData['permissions'][$parentModule] ?? [])
                        ->map(fn ($value) => App\Support\ErpPermission::normalizeAction((string) $value))
                        ->filter()
                        ->unique()
                        ->values();
                }

                $canCreate = $isAdmin || $currentPermissions->contains('crear');
                $canAttend = $isAdmin || $currentPermissions->contains('ver');
                $canSeeFlow = $isAdmin || $currentPermissions->contains('ver_flujo');
                @endphp
                <div class="flex flex-col gap-x-3 gap-y-2 sm:flex-row md:ml-auto ticket-board__new">
                    @if(!empty($createRoute) && $canCreate)
                        <a href="{{ $createRoute }}" data-ticket-create-link class="transition duration-200 border shadow-sm inline-flex items-center justify-center py-2 px-3 rounded-md font-medium cursor-pointer focus:ring-4 focus:ring-primary focus:ring-opacity-20 focus-visible:outline-none dark:focus:ring-slate-700 dark:focus:ring-opacity-50 [&:hover:not(:disabled)]:bg-opacity-90 [&:hover:not(:disabled)]:border-opacity-90 [&:not(button)]:text-center disabled:opacity-70 disabled:cursor-not-allowed dark:border-danger/70 dark:text-danger" style="background-color:#c71010;color:#ffffff;">
                            <i data-tw-merge="" data-lucide="plus" class="mr-2 h-4 w-4 stroke-[1.3]"></i>
                            Nuevo {{ $singularTitle ?? 'Registro' }}
                        </a>
                    @endif
                </div>
            </div>

            <div class="mt-3.5 flex flex-col gap-4">
                {{-- ALERTAS DE SESIÓN: se envuelven en un contenedor ancho para igualar la tabla --}}
                <div class="session-alerts-container w-full">
                    @if(session('success'))
                        <div class="mb-4 rounded-lg border px-4 py-3 text-base font-semibold relative session-alert session-alert--success" style="border-color:#16a34a;background-color:#dcfce7;color:#14532d;">
                            <span class="session-alert__icon">✓</span>
                            <span class="session-alert__message">{{ session('success') }}</span>
                            <button type="button" class="session-alert__close" onclick="this.parentElement.style.display='none';">&times;</button>
                        </div>
                    @endif
                    @if(session('error'))
                        <div class="mb-4 rounded-lg border px-4 py-3 text-base font-semibold relative session-alert session-alert--error" style="border-color:#a31616;background-color:#fcdcdc;color:#531414;">
                            <span class="session-alert__icon">✕</span>
                            <span class="session-alert__message">{{ session('error') }}</span>
                            <button type="button" class="session-alert__close" onclick="this.parentElement.style.display='none';">&times;</button>
                        </div>
                    @endif
                    @if(session('info'))
                        <div class="mb-4 rounded-lg border px-4 py-3 text-base font-semibold relative session-alert session-alert--info" style="border-color:#2563eb;background-color:#dbeafe;color:#1e3a8a;">
                            <span class="session-alert__icon">ℹ</span>
                            <span class="session-alert__message">{{ session('info') }}</span>
                            <button type="button" class="session-alert__close" onclick="this.parentElement.style.display='none';">&times;</button>
                        </div>
                    @endif
                    @if(session('warning'))
                        <div class="mb-4 rounded-lg border px-4 py-3 text-base font-semibold relative session-alert session-alert--warning" style="border-color:#d97706;background-color:#fef3c7;color:#78350f;">
                            <span class="session-alert__icon">!</span>
                            <span class="session-alert__message">{{ session('warning') }}</span>
                            <button type="button" class="session-alert__close" onclick="this.parentElement.style.display='none';">&times;</button>
                        </div>
                    @endif
                    @if($errors->any())
                        <div class="mb-4 rounded-lg border border-red-700 bg-red-600 px-4 py-3 text-sm font-semibold text-white session-alert session-alert--errorlist">
                            <ul class="list-disc pl-5">
                                @foreach($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </div>
                @php
                    $resultCount = $items instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator
                        ? $items->total()
                        : collect($items ?? [])->count();
                    $resultsLabel = $resultsLabel ?? trim((string) preg_replace('/^Módulo\s+/u', '', $title ?? 'Registros'));
                @endphp
                <div id="list-table-wrapper" class="flex w-full flex-col gap-8">
                    <!-- ESTADÍSTICAS -->
                        <div class="ticket-stats-white w-full">
                            <div class="ticket-stats-grid">
                                @foreach($stats ?? [] as $stat)
                                    @php
                                        $statLabel = (string) ($stat['label'] ?? '');
                                        $normalizedStatLabel = mb_strtolower($statLabel);
                                        $statTone = str_contains($normalizedStatLabel, 'pend')
                                            ? 'pending'
                                            : (str_contains($normalizedStatLabel, 'proceso') ? 'progress' : 'found');
                                        $statIcon = match ($statTone) {
                                            'pending' => 'clipboard-check',
                                            'progress' => 'refresh-cw',
                                            default => 'layers',
                                        };
                                    @endphp
                                    <div class="ticket-stat-card">
                                        <span class="ticket-stat-icon ticket-stat-icon--{{ $statTone }}">
                                            <i data-lucide="{{ $statIcon }}" aria-hidden="true"></i>
                                        </span>
                                        <div class="min-w-0">
                                            <div class="ticket-stat-label">{{ $statLabel }}</div>
                                            <div class="ticket-stat-value">{{ $stat['value'] ?? 0 }}</div>
                                        </div>
                                    </div>
                                @endforeach
                                <div class="ticket-stat-card">
                                    <span class="ticket-stat-icon ticket-stat-icon--found">
                                        <i data-lucide="layers" aria-hidden="true"></i>
                                    </span>
                                    <div class="min-w-0">
                                        <div class="ticket-stat-label">{{ $resultsLabel }} encontrados</div>
                                        <div class="ticket-stat-value" data-list-result-stat>{{ number_format($resultCount, 0, ',', '.') }}</div>
                                    </div>
                                </div>
                            </div>
                        </div>

                    <!-- TABLA -->
                    <div class="ticket-filters-panel w-full">
                    @php
                        $filters = $filters ?? [];
                        $showGroupClientsColumn = $showGroupClientsColumn ?? false;
                        $activeFilters = collect($filters)
                            ->filter(function ($filter) {
                                $name = $filter['name'] ?? '';
                                return $name !== '' && request()->has($name) && request($name) !== '';
                            })
                            ->count();
                    @endphp
                    <div class="p-3">
                        <div class="mb-3 text-xs font-bold uppercase tracking-wide text-slate-500">Buscar y filtrar</div>
                        <form id="list-filter-form" method="GET" action="{{ url()->current() }}" class="ticket-filters-bar">
                            <div class="ticket-filters-track ">
                                <div class="ticket-filter-item ticket-filter-item--wide">
                                    <label class="ticket-filter-label">Buscar</label>
                                    <div class="ticket-filter-search relative">
                                        <i data-lucide="search" class="absolute inset-y-0 left-0 z-10 my-auto ml-3 h-4 w-4 stroke-[1.3]" aria-hidden="true"></i>
                                        <input type="text" name="q" autocomplete="off" value="{{ request('q') }}" placeholder="Buscar Gestiones" title="Buscar Gestiones" class="ticket-filter-control pl-9">
                                    </div>
                                </div>

                                @foreach($filters as $filter)
                                    @php
                                        $filterName = $filter['name'] ?? '';
                                        $filterLabel = $filter['label'] ?? 'Filtro';
                                        $filterType = $filter['type'] ?? 'select';
                                        $filterOptions = $filter['options'] ?? [];
                                        $filterPlaceholder = $filter['placeholder'] ?? 'Todos';
                                        $filterValue = (string) request($filterName, '');
                                        $isTomFilter = in_array($filterName, ['estado', 'tipo_operacion', 'emisor', 'etapa'], true);
                                    @endphp
                                    @continue($filterName === '')

                                    <div class="ticket-filter-item {{ $isTomFilter ? 'ticket-filter-item--tom' : '' }} {{ $filterName === 'etapa' ? 'ticket-filter-item--etapa' : '' }} {{ $filterType === 'date' ? 'ticket-filter-item--date' : '' }}">
                                        <label class="ticket-filter-label">{{ $filterLabel }}</label>
                                        @if($filterType === 'date')
                                            <div class="ticket-filter-date relative">
                                                <i data-lucide="calendar" class="absolute inset-y-0 left-0 z-10 my-auto ml-3 h-4 w-4 stroke-[1.3]" aria-hidden="true"></i>
                                                <input
                                                    type="text"
                                                    name="{{ $filterName }}"
                                                    value="{{ $filterValue }}"
                                                    placeholder="Selecciona la Fecha"
                                                    autocomplete="off"
                                                    class="ticket-filter-control datepicker pl-9"
                                                    data-no-default="true"
                                                    data-auto-apply="true"
                                                >
                                            </div>
                                        @elseif($filterType === 'select' || !empty($filterOptions))
                                            @php
                                                $selectClasses = 'ticket-filter-control ticket-filter-control--select';
                                                if ($isTomFilter) {
                                                    $selectClasses .= ' tom-select tom-select--compact';
                                                }
                                            @endphp
                                            <select
                                                name="{{ $filterName }}"
                                                class="{{ $selectClasses }}"
                                                data-placeholder="{{ $filterPlaceholder }}"
                                                @if($filterName === 'emisor') data-max-options="{{ count($filterOptions) + 1 }}" @endif
                                            >
                                                @if($filterName !== 'estado')
                                                    <option value="">{{ $filterPlaceholder }}</option>
                                                @endif
                                                @foreach($filterOptions as $option)
                                                    @php
                                                        $optionValue = (string) ($option['value'] ?? '');
                                                        $optionLabel = (string) ($option['label'] ?? $optionValue);
                                                    @endphp
                                                    <option value="{{ $optionValue }}" @selected($filterValue === $optionValue)>{{ $optionLabel }}</option>
                                                @endforeach
                                            </select>
                                        @else
                                            <input
                                                type="text"
                                                name="{{ $filterName }}"
                                                value="{{ $filterValue }}"
                                                placeholder="{{ $filterPlaceholder }}"
                                                class="ticket-filter-control"
                                            >
                                        @endif
                                    </div>
                                @endforeach

                                <div class="ticket-filter-item ticket-filter-item--checkbox">
                                    <label class="ticket-filter-label" for="filter-pro-interno">Pro. interno</label>
                                    <div class="ticket-filter-checkbox">
                                        <input type="hidden" name="pro_interno" value="0">
                                        <input id="filter-pro-interno" name="pro_interno" type="checkbox" value="1" @checked((string) request('pro_interno', '1') !== '0')>
                                    </div>
                                </div>
                            </div>

                            <div class="ticket-filters-actions">
                                <button type="submit" class="erp-btn-primary transition duration-200 border shadow-sm inline-flex items-center justify-center py-2 px-3 rounded-md font-medium cursor-pointer focus:ring-4 focus:ring-primary focus:ring-opacity-20 focus-visible:outline-none dark:focus:ring-slate-700 dark:focus:ring-opacity-50 bg-primary border-primary text-white gap-1">
                                    <i data-lucide="list-filter" aria-hidden="true"></i> Aplicar
                                </button>
                                <a href="{{ url()->current() }}" data-list-clear="true" class="transition duration-200 border shadow-sm inline-flex items-center justify-center py-2 px-3 rounded-md font-medium cursor-pointer focus:ring-4 focus:ring-primary focus:ring-opacity-20 focus-visible:outline-none" style="border-color: #000000; color: #000000;">
                                    Limpiar
                                </a>
                            </div>
                        </form>
                    </div>

                    </div>
                    <div class="ticket-table-white flex w-full flex-col">
                    <div class="overflow-auto xl:overflow-visible">
                        @php
                            $ticketColumnWidths = [
                                'idticket' => '4%',
                                'cliente' => '15%',
                                'usuarioEmisor' => '5%',
                                'etapa_pendiente' => '13%',
                                'etapa_realizada' => '13%',
                                'tipo_operacion' => '4%',
                                'doc_referencia' => '5%',
                                'fechaHoraRegistro' => '8%',
                                'fecha_ultima_modificacion' => '7%',
                                'estado' => '6%',
                            ];
                        @endphp
                        <table data-tw-merge="" class="w-full table-fixed text-left" style="width: 100%; min-width: 1350px; table-layout: fixed;">
                            <colgroup>
                                @foreach($columns as $column)
                                    <col style="width: {{ $ticketColumnWidths[$column['key'] ?? ''] ?? '10%' }};">
                                    @if(($showActionsColumn ?? true) && ($actionsColumnAfterFirst ?? false) && $loop->first)
                                        <col style="width: 5%;">
                                    @endif
                                @endforeach
                                @if(($showActionsColumn ?? true) && !($actionsColumnAfterFirst ?? false))
                                    <col style="width: 5%;">
                                @endif
                            </colgroup>
                            <thead data-tw-merge="" class="">
                                <tr data-tw-merge="" class="">
                                    @foreach($columns as $column)
                                        @php
                                            $sortColumnIndex = $loop->index;
                                            if (($showActionsColumn ?? true) && ($actionsColumnAfterFirst ?? false) && $sortColumnIndex > 0) {
                                                $sortColumnIndex++;
                                            }
                                        @endphp
                                        @if(($column['key'] ?? '') === 'estado')
                                            <td data-tw-merge="" class="px-0.5 text-center align-middle border-b dark:border-darkmode-300 border-t border-slate-200/60 bg-slate-200 py-2 font-medium text-slate-700 @if(in_array(($column['key'] ?? ''), ['etapa_pendiente', 'etapa_realizada'], true)) ticket-stage-header @endif @if(!empty($column['wrap'] ?? false)) w-[38%] @endif" style="@if(($column['key'] ?? '') === 'etapa_pendiente') background-color: #b91c1c !important; color: #ffffff !important; @elseif(($column['key'] ?? '') === 'etapa_realizada') background-color: #b91c1c !important; color: #ffffff !important; @endif">
                                                <div class="th-sort th-sort--center" role="button" tabindex="0" data-sort-index="{{ $sortColumnIndex }}" aria-label="Ordenar {{ $column['label'] }}">
                                                    <span class="th-sort__label">{{ $column['label'] }}</span>
                                                    <span class="th-sort__icon" aria-hidden="true"></span>
                                                </div>
                                            </td>
                                        @else
                                            <td data-tw-merge="" class="px-0.5 border-b dark:border-darkmode-300 border-t border-slate-200/60 bg-slate-200 px-2 py-2 font-medium text-slate-700 @if(in_array(($column['key'] ?? ''), ['etapa_pendiente', 'etapa_realizada'], true)) ticket-stage-header @endif @if(!empty($column['wrap'] ?? false)) w-[38%] @endif" style="@if(($column['key'] ?? '') === 'etapa_pendiente') background-color: #b91c1c !important; color: #ffffff !important; @elseif(($column['key'] ?? '') === 'etapa_realizada') background-color: #b91c1c !important; color: #ffffff !important; @endif">
                                                <div class="{{ ($column['key'] ?? '') === 'tipo_operacion' ? 'th-sort th-sort--center' : 'th-sort' }}" role="button" tabindex="0" data-sort-index="{{ $sortColumnIndex }}" aria-label="Ordenar {{ $column['label'] }}">
                                                    <span class="th-sort__label">{{ $column['label'] }}</span>
                                                    <span class="th-sort__icon" aria-hidden="true"></span>
                                                </div>
                                            </td>
                                        @endif
                                        @if(($showActionsColumn ?? true) && ($actionsColumnAfterFirst ?? false) && $loop->first)
                                            <td data-tw-merge="" class="px-0.5 text-center align-middle border-b dark:border-darkmode-300 border-t border-slate-200/60 bg-slate-200 py-2 font-bold text-slate-700">
                                                Acción
                                            </td>
                                        @endif
                                    @endforeach                         
                                    @if(($showActionsColumn ?? true) && !($actionsColumnAfterFirst ?? false))
                                        <td data-tw-merge="" class="px-0.5 text-center align-middle border-b dark:border-darkmode-300 border-t border-slate-200/60 bg-slate-200 py-2 font-bold text-slate-700">
                                            Acción
                                        </td>
                                    @endif
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($items as $row)
                                    <tr data-tw-merge="" class="[&_td]:last:border-b-0">
                                        @foreach($columns as $columnIndex => $column)
                                            @php
                                                $operationCode = mb_strtoupper(trim((string) (data_get($row, 'tipo_operacion') ?? '')));
                                                $operationCellStyles = \App\Support\OperationTypeStyle::inlineStyles($operationCode);
                                            @endphp
                                            <td data-tw-merge="" title="{{ data_get($row, $column['key']) ?? '-' }}" class="px-0.5 border-b dark:border-darkmode-300 border-dashed py-2 px-2 dark:bg-darkmode-600 @if(in_array(($column['key'] ?? ''), ['estado', 'tipo_operacion'], true)) text-center align-middle @endif" style="max-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; @if(($column['key'] ?? '') === 'etapa_pendiente') background-color: #fed7aa !important; @elseif(($column['key'] ?? '') === 'etapa_realizada') background-color: #bfdbfe !important; @elseif(($column['key'] ?? '') === 'tipo_operacion') {{ $operationCellStyles }} @endif">
                                                @switch($column['type'] ?? 'text')
                                                    @case('text')
                                                        @if(($column['key'] ?? '') === 'etapa_realizada')
                                                            <span class="block w-full truncate whitespace-nowrap font-bold">
                                                                {{ data_get($row, $column['key']) ?? '-' }}
                                                            </span>
                                                            @if(!empty($row->etapa_realizada_usuario))
                                                                <span class="block w-full truncate whitespace-nowrap text-[11px] font-medium text-slate-500">
                                                                    Último en atender: {{ $row->etapa_realizada_usuario }}
                                                                </span>
                                                            @endif
                                                        @elseif(($column['key'] ?? '') === 'vista_actual')
                                                            <span class="block w-full truncate whitespace-nowrap font-bold">
                                                                {{ data_get($row, $column['key']) ?? '-' }}
                                                            </span>
                                                        @elseif(($column['key'] ?? '') === 'tipo_operacion')
                                                            @php
                                                                $operationCode = mb_strtoupper(trim((string) (data_get($row, $column['key']) ?? '')));
                                                            @endphp
                                                            <span class="block w-full text-base font-bold leading-none">
                                                                {{ $operationCode !== '' ? $operationCode : '-' }}
                                                            </span>
                                                        @else
                                                            <span class="block w-full truncate whitespace-nowrap {{ ($column['key'] ?? '') === 'etapa_pendiente' ? 'font-bold' : 'font-medium' }} {{ in_array(($column['key'] ?? ''), ['idticket', 'doc_referencia'], true) ? 'text-center' : '' }}">
                                                                @if($column['key'] === 'idticket' && data_get($row, $column['key']))
                                                                    # {{ data_get($row, $column['key']) }}
                                                                @else
                                                                    {{ data_get($row, $column['key']) ?? '-' }}
                                                                @endif
                                                            </span>
                                                        @endif
                                                    @break
                                                    @case('date')
                                                        @php
                                                            $rawDate = data_get($row, $column['key']);
                                                            $formattedDate = '-';
                                                            if (!empty($rawDate) && $rawDate !== '0000-00-00 00:00:00') {
                                                                 try {
                                                                    $carbonDate = \Illuminate\Support\Carbon::parse($rawDate);
                                                                    $monthNames = ['ene.', 'feb.', 'mar.', 'abr.', 'may.', 'jun.', 'jul.', 'ago.', 'sep.', 'oct.', 'nov.', 'dic.'];
                                                                    $formattedDate = sprintf(
                                                                        '%s %s %s, %s',
                                                                        $carbonDate->format('d'),
                                                                        $monthNames[(int) $carbonDate->format('m') - 1],
                                                                        $carbonDate->format('Y'),
                                                                        $carbonDate->format('H:i')
                                                                    );
                                                                } catch (\Throwable $e) {
                                                                    $formattedDate = (string) $rawDate;
                                                                }
                                                            }
                                                        @endphp
                                                        <span class="block w-full truncate whitespace-nowrap font-medium">{{ $formattedDate }}</span>
                                                    @break
                                                    @case('truncated_modal')
                                                        @php
                                                            $value = data_get($row, $column['key']) ?? '-';
                                                            $maxLength = $column['maxLength'] ?? 40;
                                                            $isLong = mb_strlen((string) $value) > $maxLength;
                                                            $summary = $isLong ? mb_substr((string) $value, 0, $maxLength) . '...' : (string) $value;
                                                        @endphp
                                                        @if($value === '-')
                                                            <span class="font-medium text-slate-700">-</span>
                                                        @else
                                                            <button type="button"
                                                                class="font-medium text-slate-700 text-left transition duration-150 hover:text-slate-900 focus:outline-none focus:ring-2 focus:ring-primary focus:ring-opacity-50"
                                                                data-open-audit-action-detail
                                                                data-audit-action-full="{{ e($value) }}"
                                                                title="{{ $value }}">
                                                                <span class="block max-w-[20rem] truncate">
                                                                    {{ $summary }}
                                                                </span>
                                                            </button>
                                                        @endif
                                                    @break
                                                    @case('estado')
                                                        @php
                                                            $estadoValue = data_get($row, $column['key']) ?? '';
                                                            $estadoLabel = trim((string) $estadoValue) !== '' ? trim((string) $estadoValue) : 'Sin estado';
                                                            $estadoNormalized = mb_strtolower($estadoLabel);
                                                            $estadoColores = match($estadoNormalized) {
                                                                'pendiente' => ['bg' => '#D97706', 'text' => '#FFFFFF'],
                                                                'en proceso' => ['bg' => '#0284C7', 'text' => '#FFFFFF'],
                                                                'resuelto' => ['bg' => '#15803d', 'text' => '#FFFFFF'],
                                                                'anulado' => ['bg' => '#B41B29', 'text' => '#FFFFFF'],
                                                                default       => ['bg' => '#f9fafb', 'text' => '#6b7280'],
                                                            };
                                                        @endphp
                                                        <button
                                                            type="button"
                                                            class="ticket-flow-status-trigger flex w-full flex-col items-center gap-1 focus:outline-none focus:ring-2 focus:ring-red-300"
                                                            data-ticket-flow-status-trigger
                                                            data-ticket-flow-status-url="{{ route('modules.tickets.flow-status', ['ticketId' => $row->idticket] + request()->only(['q', 'estado', 'tipo_operacion', 'emisor', 'etapa', 'desde', 'hasta', 'pro_interno', 'perPage', 'page'])) }}"
                                                            data-ticket-id="{{ $row->idticket }}"
                                                            aria-haspopup="dialog"
                                                            aria-expanded="false"
                                                            aria-label="Ver etapas de la gestión {{ $row->idticket }}">
                                                            <span class="inline-flex items-center whitespace-nowrap rounded-md border px-2 py-1 text-xs font-semibold" style="background-color: {{ $estadoColores['bg'] }}; color: {{ $estadoColores['text'] }};">
                                                                {{ $estadoLabel }}
                                                            </span>
                                                            @if(!empty($row->estado_fase_texto))
                                                                <span class="whitespace-nowrap text-xs font-bold text-slate-500">
                                                                    {{ $row->estado_fase_texto }}
                                                                </span>
                                                            @endif
                                                        </button>
                                                    @break
                                                    @case('custom')
                                                        {!! data_get($row, $column['key']) ?? '-' !!}
                                                    @break
                                                    @case('user_profile')
                                                        @php
                                                            $photo = data_get($row, $column['photo_key'] ?? 'foto');
                                                            $subtitleKey = $column['subtitle_key'] ?? null;
                                                            $subtitle = $subtitleKey ? data_get($row, $subtitleKey) : null;
                                                            $name = data_get($row, $column['key']) ?? 'Usuario';
                                                            $nameParts = preg_split('/\s+/', trim((string) $name));
                                                            $initials = '';
                                                            foreach ($nameParts as $part) {
                                                                if ($part === '') {
                                                                    continue;
                                                                }
                                                                $initials .= mb_substr(mb_strtoupper($part), 0, 1);
                                                                if (mb_strlen($initials) >= 2) {
                                                                    break;
                                                                }
                                                            }
                                                            $initials = $initials ?: 'US';
                                                        @endphp
                                                        <div class="flex items-center">
                                                            <div class="w-10 h-10 flex-none overflow-hidden rounded-full bg-slate-100 text-slate-700 shadow-[0px_0px_0px_2px_#fff,_1px_1px_5px_rgba(0,0,0,0.12)] dark:bg-slate-700 dark:text-slate-200">
                                                                @if($photo)
                                                                    <img alt="Perfil" class="h-full w-full object-cover" src="{{ asset('storage/' . $photo) }}">
                                                                @else
                                                                    <span class="flex h-full w-full items-center justify-center text-sm font-semibold">{{ $initials }}</span>
                                                                @endif
                                                            </div>
                                                            <div class="ml-4">
                                                                <span class="font-medium whitespace-nowrap text-slate-800 dark:text-slate-100">{{ $name }}</span>
                                                                @if($subtitle)
                                                                    <div class="text-slate-500 text-sm whitespace-nowrap mt-0.5">{{ $subtitle }}</div>
                                                                @endif
                                                            </div>
                                                        </div>
                                                    @break
                                                @endswitch
                                            </td>
                                            @if(($showActionsColumn ?? true) && ($actionsColumnAfterFirst ?? false) && $loop->first)
                                                @include('ticket.partials.actions-cell')
                                            @endif
                                        @endforeach
                                        @if(($showActionsColumn ?? true) && !($actionsColumnAfterFirst ?? false))
                                            @include('ticket.partials.actions-cell')
                                        @endif
                                    </tr>
                                    
                                @empty
                                    <tr>
                                        <td colspan="{{ count($columns) + ($showGroupClientsColumn ? 1 : 0) + (($showActionsColumn ?? true) ? 1 : 0) }}" class="px-5 py-10 text-center text-slate-500">
                                            No hay registros.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                        @if($items instanceof \Illuminate\Contracts\Pagination\Paginator)
                            <div class="flex-reverse flex flex-col-reverse flex-wrap items-center gap-y-2 p-5 sm:flex-row">
                               <div class="mr-auto w-full flex-1 sm:w-auto">
                                    {{ $items->onEachSide(1)->links('layouts.pagination') }}
                                </div>
                               <select data-tw-merge="" name="perPage" id="list-per-page" class="transition duration-200 ease-in-out w-full text-sm border-slate-200 shadow-sm py-2 px-3 pr-8 focus:ring-4 focus:ring-primary focus:ring-opacity-20 focus:border-primary focus:border-opacity-40 dark:bg-darkmode-800 dark:border-transparent dark:focus:ring-slate-700 dark:focus:ring-opacity-50 group-[.form-inline]:flex-1 rounded-[0.5rem] sm:w-20">
                                    @foreach([10, 25, 50, 100] as $limit)
                                        <option value="{{ $limit }}" @if(request('perPage', 10) == $limit) selected @endif>{{ $limit }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>        

    <div data-ticket-flow-dialog hidden role="dialog" aria-modal="false" aria-labelledby="ticket-flow-dialog-title" class="ticket-flow-dialog">
        <div class="ticket-flow-dialog__header">
            <h2 id="ticket-flow-dialog-title" data-ticket-flow-dialog-title class="text-sm font-semibold text-slate-800"></h2>
            <button type="button" data-ticket-flow-dialog-close class="ticket-flow-dialog__close" aria-label="Cerrar">&times;</button>
        </div>
        <p data-ticket-flow-dialog-message class="mb-2 text-xs text-slate-500">Etapas de la gestión</p>
        <ul data-ticket-flow-dialog-list class="ticket-flow-dialog__list"></ul>
    </div>

    <div data-ticket-regress-modal hidden class="ticket-flow-regress-backdrop" role="dialog" aria-modal="true" aria-labelledby="ticket-flow-regress-title">
        <div class="ticket-flow-regress-modal">
            <div class="ticket-flow-regress-modal__header">
                <h2 id="ticket-flow-regress-title">Confirmar regreso</h2>
                <button type="button" data-ticket-regress-close aria-label="Cerrar">&times;</button>
            </div>
            <p data-ticket-regress-message></p>
            <p data-ticket-regress-error hidden role="alert"></p>
            <div class="ticket-flow-regress-modal__actions">
                <button type="button" data-ticket-regress-no>No</button>
                <button type="button" data-ticket-regress-yes>Sí, regresar</button>
            </div>
        </div>
    </div>

    <script>
        (() => {
            const closeMenus = () => {
                document.querySelectorAll('[data-ticket-vistas-menu]').forEach((menu) => {
                    menu.classList.add('hidden');
                    const dropdown = menu.closest('[data-ticket-vistas-dropdown]');
                    dropdown?.querySelectorAll('[data-ticket-vistas-toggle]')
                        .forEach((button) => button.setAttribute('aria-expanded', 'false'));
                });
            };

            const positionMenu = (dropdown, menu) => {
                const button = dropdown.querySelector('[data-ticket-vistas-toggle]');
                const rect = button.getBoundingClientRect();
                const width = Math.min(
                    Math.max(rect.width + (dropdown.offsetWidth - button.offsetWidth), 224),
                    window.innerWidth - 16
                );
                menu.style.width = `${width}px`;
                menu.style.maxHeight = `${Math.max(40, Math.min(256, window.innerHeight - rect.bottom - 8))}px`;
                menu.style.zIndex = '99999';
                const left = Math.max(8, Math.min(rect.right - width, window.innerWidth - width - 8));
                const top = rect.bottom + 4;
                menu.style.left = `${left}px`;
                menu.style.top = `${top}px`;
            };

            const loadViews = async (dropdown, menu) => {
                menu.replaceChildren();
                menu.dataset.loaded = 'false';
                const loading = document.createElement('div');
                loading.className = 'px-3 py-1.5 text-xs text-slate-500';
                loading.textContent = 'Cargando...';
                menu.appendChild(loading);

                try {
                    const response = await fetch(dropdown.dataset.ticketVistasUrl, {
                        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    });
                    const result = await response.json();
                    if (!response.ok) {
                        throw new Error(result.message || 'No se pudieron cargar las vistas.');
                    }

                    menu.replaceChildren();
                    if (!Array.isArray(result.vistas) || result.vistas.length === 0) {
                        const empty = document.createElement('div');
                        empty.className = 'px-3 py-1.5 text-xs text-slate-500';
                        empty.textContent = 'No hay vistas disponibles.';
                        menu.appendChild(empty);
                    } else {
                        result.vistas.forEach((vista) => {
                            const option = vista.disponible
                                ? document.createElement('a')
                                : document.createElement('button');
                            const looksLocked = !result.isAccessoryInstallation &&
                                Number(vista.orden) === 4 &&
                                !result.vista3RealizadaOParcial;
                            option.className = 'block w-full px-3 py-1.5 text-left text-sm text-slate-800 hover:bg-slate-100' +
                                (vista.disponible ? '' : ' cursor-not-allowed opacity-50') +
                                (looksLocked ? ' cursor-not-allowed opacity-50' : '');
                            option.setAttribute('role', 'menuitem');
                            option.textContent = `${vista.orden}. ${vista.nombre}`;
                            if (vista.completada) {
                                const realized = document.createElement('span');
                                realized.className = 'ml-1 font-semibold';
                                realized.style.color = '#b91c1c';
                                realized.textContent = '(Realizado)';
                                option.appendChild(realized);
                            } else if (vista.estado === 'Parcial') {
                                const partial = document.createElement('span');
                                partial.className = 'ml-1 font-semibold';
                                partial.style.color = '#2563eb';
                                partial.textContent = '(Parcial)';
                                option.appendChild(partial);
                            }

                            if (vista.disponible) {
                                option.href = vista.url;
                            } else {
                                option.type = 'button';
                                option.disabled = true;
                            }
                            menu.appendChild(option);
                        });
                        menu.dataset.loaded = 'true';
                    }
                } catch (error) {
                    menu.replaceChildren();
                    const errorMessage = document.createElement('div');
                    errorMessage.className = 'px-3 py-1.5 text-xs text-red-700';
                    errorMessage.textContent = error instanceof Error ? error.message : 'No se pudieron cargar las vistas.';
                    menu.appendChild(errorMessage);
                }
                positionMenu(dropdown, menu);
            };

            document.addEventListener('click', async (event) => {
                const trigger = event.target.closest('[data-ticket-vistas-toggle]');
                if (trigger) {
                    const dropdown = trigger.closest('[data-ticket-vistas-dropdown]');
                    const menu = dropdown.querySelector('[data-ticket-vistas-menu]');
                    if (!menu) return;
                    const wasOpen = !menu.classList.contains('hidden');
                    closeMenus();
                    if (wasOpen) return;

                    menu.classList.remove('hidden');
                    dropdown.querySelectorAll('[data-ticket-vistas-toggle]')
                        .forEach((button) => button.setAttribute('aria-expanded', 'true'));
                    positionMenu(dropdown, menu);
                    if (menu.dataset.loaded !== 'true') await loadViews(dropdown, menu);
                    return;
                }

                if (event.target.closest('[data-ticket-vistas-menu]')) return;
                if (!event.target.closest('[data-ticket-vistas-dropdown]')) closeMenus();
            });

            document.addEventListener('keydown', (event) => {
                if (event.key === 'Escape') {
                    closeMenus();
                }
            });

            window.addEventListener('resize', closeMenus);
            window.addEventListener('scroll', (event) => {
                if (event.target === document || event.target === document.documentElement) closeMenus();
            }, true);
        })();
    </script>

    <script>
            (() => {
                const dialog = document.querySelector('[data-ticket-flow-dialog]');
                if (!dialog) return;

                const dialogTitle = dialog.querySelector('[data-ticket-flow-dialog-title]');
                const dialogMessage = dialog.querySelector('[data-ticket-flow-dialog-message]');
                const dialogList = dialog.querySelector('[data-ticket-flow-dialog-list]');
                const regressModal = document.querySelector('[data-ticket-regress-modal]');
                const regressMessage = regressModal?.querySelector('[data-ticket-regress-message]');
                const regressError = regressModal?.querySelector('[data-ticket-regress-error]');
                const regressYes = regressModal?.querySelector('[data-ticket-regress-yes]');
                if (regressModal) document.body.appendChild(regressModal);
                let activeTrigger = null;
                let requestId = 0;
                let activeRegressUrl = null;
                let activeRegressTrigger = null;

                const positionDialog = (trigger) => {
                    const triggerRect = trigger.getBoundingClientRect();
                    const width = Math.min(460, window.innerWidth - 24);
                    dialog.style.width = `${width}px`;

                    if (window.innerWidth < 640) {
                        dialog.style.left = '12px';
                        const below = triggerRect.bottom + 8;
                        const maxTop = window.innerHeight - dialog.offsetHeight - 12;
                        dialog.style.top = `${Math.max(12, Math.min(below, maxTop))}px`;
                        return;
                    }

                    const right = triggerRect.right + 8;
                    const left = right + width <= window.innerWidth - 8
                        ? right
                        : Math.max(8, triggerRect.left - width - 8);
                    const top = Math.max(8, Math.min(
                        triggerRect.top,
                        window.innerHeight - dialog.offsetHeight - 8
                    ));
                    dialog.style.left = `${left}px`;
                    dialog.style.top = `${top}px`;
                };

                const closeDialog = () => {
                    requestId += 1;
                    dialog.hidden = true;
                    activeTrigger?.setAttribute('aria-expanded', 'false');
                    activeTrigger = null;
                };

                const closeRegressModal = () => {
                    if (!regressModal) return;
                    regressModal.hidden = true;
                    activeRegressUrl = null;
                    if (activeRegressTrigger) {
                        activeRegressTrigger.focus();
                        activeRegressTrigger = null;
                    }
                };

                const showError = (message) => {
                    dialogMessage.textContent = message;
                    dialogMessage.classList.add('text-red-700');
                    dialogList.replaceChildren();
                };

                regressModal?.addEventListener('click', (event) => event.stopPropagation());
                regressModal?.querySelector('[data-ticket-regress-close]')
                    ?.addEventListener('click', closeRegressModal);
                regressModal?.querySelector('[data-ticket-regress-no]')
                    ?.addEventListener('click', closeRegressModal);
                regressModal?.addEventListener('keydown', (event) => {
                    if (event.key === 'Escape') {
                        event.preventDefault();
                        event.stopPropagation();
                    }
                });
                regressYes?.addEventListener('click', async () => {
                    if (!activeRegressUrl || !regressModal) return;

                    regressYes.disabled = true;
                    if (regressError) {
                        regressError.hidden = true;
                        regressError.textContent = '';
                    }

                    try {
                        const response = await fetch(activeRegressUrl, {
                            method: 'POST',
                            headers: {
                                Accept: 'application/json',
                                'X-Requested-With': 'XMLHttpRequest',
                                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                            },
                        });
                        const result = await response.json();
                        if (!response.ok) {
                            throw new Error(result.message || 'No se pudo regresar a la etapa.');
                        }
                        window.location.reload();
                    } catch (error) {
                        if (regressError) {
                            regressError.textContent = error instanceof Error
                                ? error.message
                                : 'No se pudo regresar a la etapa.';
                            regressError.hidden = false;
                        }
                    } finally {
                        regressYes.disabled = false;
                    }
                });

                document.addEventListener('click', async (event) => {
                    const regressTrigger = event.target.closest('[data-ticket-flow-regress-trigger]');
                    if (regressTrigger) {
                        event.preventDefault();
                        if (!regressModal || !regressMessage || regressTrigger.disabled) return;
                        activeRegressUrl = regressTrigger.dataset.ticketFlowRegressUrl;
                        activeRegressTrigger = regressTrigger;
                        const message = regressTrigger.dataset.ticketFlowRegressMessage
                            || `¿Estás seguro de que deseas regresar a ${regressTrigger.dataset.ticketFlowRegressName}? Se limpiará el avance de las etapas posteriores.`;
                        regressMessage.textContent = message;
                        if (regressError) {
                            regressError.hidden = true;
                            regressError.textContent = '';
                        }
                        regressModal.hidden = false;
                        regressModal.querySelector('[data-ticket-regress-no]')?.focus();
                        return;
                    }

                    const trigger = event.target.closest('[data-ticket-flow-status-trigger]');
                    if (trigger) {
                        if (trigger === activeTrigger && !dialog.hidden) {
                            closeDialog();
                            return;
                        }

                        closeDialog();
                        activeTrigger = trigger;
                        activeTrigger.setAttribute('aria-expanded', 'true');
                        dialogTitle.textContent = `Gestión #${trigger.dataset.ticketId}`;
                        dialogMessage.textContent = 'Cargando etapas...';
                        dialogMessage.classList.remove('text-red-700');
                        dialogList.replaceChildren();
                        dialog.hidden = false;
                        const currentRequestId = requestId;
                        positionDialog(trigger);

                        try {
                            const response = await fetch(trigger.dataset.ticketFlowStatusUrl, {
                                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                            });
                            const result = await response.json();
                            if (!response.ok) {
                                throw new Error(result.message || 'No se pudieron cargar las etapas.');
                            }
                            if (currentRequestId !== requestId || activeTrigger !== trigger) return;

                            if (!Array.isArray(result.vistas) || result.vistas.length === 0) {
                                dialogMessage.textContent = 'Esta gestión no tiene etapas configuradas.';
                                return;
                            }

                            dialogMessage.textContent = 'Estado de cada etapa del flujo';
                            result.vistas.forEach((vista) => {
                                const item = document.createElement('li');
                                item.className = 'ticket-flow-dialog__item';

                                const name = document.createElement('span');
                                name.className = 'ticket-flow-dialog__name';
                                name.textContent = `${vista.orden}. ${vista.nombre}`;
                                
                                const user = document.createElement('div');
                                user.className = 'ticket-flow-dialog__user';
                                if (vista.usuario) {
                                    const userInfo = document.createElement('div');
                                    userInfo.className = 'ticket-flow-dialog__user-info';
                                    const userLabel = document.createElement('span');
                                    userLabel.className = 'ticket-flow-dialog__user-label';
                                    userLabel.textContent = 'Gestionado por:';

                                    const userName = document.createElement('span');
                                    userName.className = 'ticket-flow-dialog__user-name';
                                    userName.textContent = vista.usuario;
                                    userName.title = vista.usuario;

                                    userInfo.append(userLabel, userName);
                                    user.appendChild(userInfo);
                                } else {
                                    const userInfo = document.createElement('span');
                                    userInfo.className = 'ticket-flow-dialog__user-info';
                                    userInfo.textContent = '—';
                                    user.appendChild(userInfo);
                                }

                                let regressButton = null;
                                if (result.canRegresar && (vista.puedeRegresar || vista.motivoRegreso)) {
                                    regressButton = document.createElement('button');
                                    regressButton.type = 'button';
                                    regressButton.className = 'ticket-flow-dialog__regress';
                                    regressButton.textContent = '×';
                                    regressButton.setAttribute('aria-label', `Regresar a ${vista.nombre}`);
                                    regressButton.dataset.ticketFlowRegressTrigger = '';
                                    regressButton.dataset.ticketFlowRegressUrl = vista.regresarUrl;
                                    regressButton.dataset.ticketFlowRegressName = vista.nombre;
                                    if (vista.preservarEnviadas) {
                                        regressButton.dataset.ticketFlowRegressMessage = `¿Estás seguro de que deseas regresar a ${vista.nombre}? Se reiniciarán las etapas posteriores solo para los vehículos pendientes. Los ya enviados permanecerán intactos y bloqueados.`;
                                    }
                                    regressButton.disabled = !vista.puedeRegresar;
                                    if (vista.motivoRegreso) {
                                        regressButton.title = vista.motivoRegreso;
                                    }
                                }

                                const status = document.createElement('span');
                                status.className = 'ticket-flow-dialog__status';
                                if (vista.resuelta) {
                                    status.classList.add('ticket-flow-dialog__status--resolved');
                                } else if (vista.pendiente) {
                                    status.classList.add('ticket-flow-dialog__status--pending');
                                    if (Number(vista.faltan) > 0) {
                                        status.title = `Faltan: ${Number(vista.faltan)}`;
                                    }
                                }
                                status.textContent = vista.estado || (vista.resuelta ? 'Realizado' : 'No resuelto');

                                item.append(name, status, user);
                                if (regressButton) item.appendChild(regressButton);
                                dialogList.appendChild(item);
                            });
                        } catch (error) {
                            if (currentRequestId !== requestId || activeTrigger !== trigger) return;
                            showError(error instanceof Error ? error.message : 'No se pudieron cargar las etapas.');
                        }

                        if (activeTrigger === trigger) positionDialog(trigger);
                        return;
                    }

                    if (event.target.closest('[data-ticket-flow-dialog]')) {
                        if (event.target.closest('[data-ticket-flow-dialog-close]')) closeDialog();
                        return;
                    }

                    closeDialog();
                });

                document.addEventListener('keydown', (event) => {
                    if (regressModal && !regressModal.hidden) {
                        if (event.key === 'Escape') event.preventDefault();
                        return;
                    }
                    if (event.key === 'Escape' && !dialog.hidden) closeDialog();
                });
                window.addEventListener('resize', closeDialog);
                window.addEventListener('scroll', closeDialog, true);
            })();
    </script>

    <style>
        .ticket-stats-white {
            background: transparent !important;
            border: 0 !important;
            border-radius: 0 !important;
            box-shadow: none !important;
        }

        .ticket-stats-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 1rem;
        }

        @media (max-width: 1023px) {
            .ticket-stats-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 640px) {
            .ticket-stats-grid {
                grid-template-columns: minmax(0, 1fr);
            }
        }

        .ticket-stat-card {
            display: flex;
            min-width: 0;
            min-height: 5.75rem;
            align-items: center;
            gap: 1rem;
            border: 1px solid #e2e8f0;
            border-radius: 1rem;
            background: #ffffff;
            padding: 1rem 1.25rem;
            box-shadow: 0 5px 16px rgba(15, 23, 42, .08);
        }

        .ticket-stat-icon {
            display: inline-flex;
            width: 3.5rem;
            height: 3.5rem;
            flex: 0 0 auto;
            align-items: center;
            justify-content: center;
            border-radius: .9rem;
        }

        .ticket-stat-icon svg {
            width: 2.2rem;
            height: 2.2rem;
            stroke-width: 2;
        }

        .ticket-stat-icon--pending {
            background: #fff1f2;
            color: #be123c;
        }

        .ticket-stat-icon--progress {
            background: #fff7ed;
            color: #ea580c;
        }

        .ticket-stat-icon--found {
            background: #f5f3ff;
            color: #7c3aed;
        }

        .ticket-stat-label {
            color: #475569;
            font-size: 1.0rem;
            line-height: 1.25;
        }

        .ticket-stat-value {
            margin-top: .2rem;
            color: #1e293b;
            font-size: 2.0rem;
            font-weight: 700;
            line-height: 1;
        }

        .ticket-filters-panel {
            background: #ffffff;
            border-radius: 1rem;
            box-shadow: 0 8px 20px rgba(15, 23, 42, .12);
        }

        .ticket-table-white {
            background: #ffffff !important;
            box-shadow: 0 8px 20px rgba(15, 23, 42, .12) !important;
            border: 0 !important;
            border-radius: 1rem !important;
        }

        .ticket-table-white table {
            border-collapse: separate;
            border-spacing: 0;
        }

        .ticket-table-white tbody tr:nth-child(odd) > td {
            background-color: #fff3f3 !important;
        }

        .ticket-table-white tbody tr:nth-child(even) > td {
            background-color: #ffffff !important;
        }

        .ticket-table-white tbody tr:hover > td {
            background-color: #fad8d8 !important;
        }

        .ticket-flow-dialog {
            position: fixed;
            z-index: 100000;
            max-height: min(70vh, 32rem);
            overflow-y: auto;
            border: 1px solid #e2e8f0;
            border-radius: .65rem;
            background: #ffffff;
            padding: .85rem;
            box-shadow: 0 12px 32px rgba(15, 23, 42, .2);
        }

        .ticket-flow-dialog__header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: .75rem;
            margin-bottom: .35rem;
        }

        .ticket-flow-dialog__close {
            width: 1.75rem;
            height: 1.75rem;
            border-radius: .35rem;
            color: #64748b;
            font-size: 1.35rem;
            line-height: 1;
        }

        .ticket-flow-dialog__close:hover {
            background: #f1f5f9;
            color: #0f172a;
        }

        .ticket-flow-dialog__list {
            display: flex;
            flex-direction: column;
            gap: .35rem;
            margin: 0;
            padding: 0;
            list-style: none;
        }

        .ticket-flow-dialog__item {
            display: grid;
            grid-template-columns: minmax(0, 1fr) auto minmax(90px, .42fr) 1.75rem;
            align-items: center;
            gap: .5rem;
            border-radius: .35rem;
            background: #f8fafc;
            padding: .35rem .2rem;
            font-size: .78rem;
        }

        .ticket-flow-dialog__name {
            min-width: 0;
            color: #334155;
        }

        .ticket-flow-dialog__realized {
            color: #b91c1c;
            font-weight: 700;
        }

        .ticket-flow-dialog__details {
            display: flex;
            min-width: 0;
            flex-direction: column;
            gap: .15rem;
        }

        .ticket-flow-dialog__user {
            display: flex;
            min-width: 0;
            align-items: center;
            color: #64748b;
            font-size: .65rem;
            line-height: 1.25;
        }

        .ticket-flow-dialog__user-info {
            display: flex;
            min-width: 0;
            flex-direction: column;
        }

        .ticket-flow-dialog__user-label {
            white-space: nowrap;
        }

        .ticket-flow-dialog__user-name {
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .ticket-flow-dialog__regress {
            display: inline-flex;
            width: 1.5rem;
            height: 1.5rem;
            flex: none;
            align-items: center;
            justify-content: center;
            border: 1px solid #fecaca;
            border-radius: .25rem;
            color: #b91c1c;
            font-size: .95rem;
            font-weight: 700;
            line-height: 1;
        }

        .ticket-flow-dialog__regress:hover:not(:disabled) {
            background: #fee2e2;
        }

        .ticket-flow-dialog__regress:disabled {
            cursor: not-allowed;
            opacity: .4;
        }

        .ticket-flow-regress-backdrop {
            position: fixed;
            z-index: 2147483647 !important;
            inset: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1rem;
            background: rgba(0, 0, 0, 0.8);
        }

        [data-ticket-regress-modal][hidden] {
            display: none;
        }

        .ticket-flow-regress-modal {
            width: min(28rem, 100%);
            border-radius: .75rem;
            background: #fff;
            padding: 1rem;
            box-shadow: 0 20px 50px rgb(15 23 42 / 25%);
        }

        .ticket-flow-regress-modal__header,
        .ticket-flow-regress-modal__actions {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: .75rem;
        }

        .ticket-flow-regress-modal__header h2 {
            margin: 0;
            color: #1e293b;
            font-size: .95rem;
            font-weight: 700;
        }

        .ticket-flow-regress-modal__header button {
            color: #64748b;
            font-size: 1.2rem;
        }

        [data-ticket-regress-message] {
            margin: .85rem 0;
            color: #475569;
            font-size: .85rem;
        }

        [data-ticket-regress-error] {
            color: #b91c1c;
            font-size: .8rem;
        }

        .ticket-flow-regress-modal__actions {
            justify-content: flex-end;
        }

        .ticket-flow-regress-modal__actions button {
            border: 1px solid #cbd5e1;
            border-radius: .4rem;
            padding: .4rem .8rem;
            color: #334155;
            font-size: .8rem;
            font-weight: 600;
        }

        .ticket-flow-regress-modal__actions [data-ticket-regress-yes] {
            border-color: #b91c1c;
            background: #b91c1c;
            color: #fff;
        }

        .ticket-flow-regress-modal__actions button:disabled {
            cursor: wait;
            opacity: .6;
        }

        .ticket-flow-dialog__status {
            flex: none;
            border-radius: 9999px;
            background: #fee2e2;
            padding: .2rem .5rem;
            color: #b91c1c;
            font-size: .7rem;
            font-weight: 600;
        }

        .ticket-flow-dialog__status--resolved {
            background: #dcfce7;
            color: #15803d;
        }

        .ticket-flow-dialog__status--pending {
            background: #dbeafe;
            color: #2563eb;
        }

        .erp-btn-primary svg {
            width: 14px;
            height: 14px;
            stroke: currentColor;
            stroke-width: 2.2;
            fill: none;
            stroke-linecap: round;
            stroke-linejoin: round;
        }

        .ticket-filters-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .ticket-filters-track {
            display: flex;
            gap: 0.5rem;
            overflow: visible;
            justify-content:start;
            padding-bottom: 0.5rem;
        }

        .ticket-filter-item {
            min-width: 155px;
            display: flex;
            flex-direction: column;
            gap: 0.25rem;
            flex: 0 0 auto;
        }

        .ticket-filter-item--tom {
            width: 165px;
            min-width: 165px;
            max-width: 165px;
            position: relative;
            z-index: 30;
        }

        .ticket-filter-item--tom.ticket-filter-item--etapa {
            width: 205px;
            min-width: 205px;
            max-width: 205px;
        }

        .ticket-filter-item--tom:has(.dropdown-active) {
			z-index: 99 !important;
		}

        .ticket-filter-item--wide {
            min-width: 210px;
        }

        .ticket-filter-item--date {
            width: 138px;
            min-width: 138px;
            max-width: 138px;
        }

        .ticket-filter-item--checkbox {
            width: 100px;
            min-width: 100px;
        }

        .ticket-filter-checkbox {
            display: flex;
            width: 100%;
            align-items: center;
            min-height: 2.45rem;
            justify-content: center;
        }

        #filter-pro-interno {
            width: 1.40rem;
            height: 1.40rem;
            display: grid;
            place-content: center;
            margin: 0;
            appearance: none !important;
            -webkit-appearance: none !important;
            accent-color: #c71010 !important;
            border: 1.5px solid #c71010 !important;
            border-radius: 0.2rem;
            background: #fff !important;
            cursor: pointer;
        }

        #filter-pro-interno:checked {
            background-color: #c71010 !important;
            border-color: #c71010 !important;
        }

        #filter-pro-interno:checked::after {
            content: '';
            display: block;
            width: 0.45rem;
            height: 0.75rem;
            margin: 0;
            border: solid #fff;
            border-width: 0 2.5px 2.5px 0;
            transform: rotate(45deg);
        }

        #filter-pro-interno:focus-visible {
            outline: 2px solid rgb(199 16 16 / 30%);
            outline-offset: 2px;
        }

        .ticket-filter-label {
            font-size: 0.72rem;
            font-weight: 700;
            text-transform: uppercase;
            color: #64748b;
            letter-spacing: 0.04em;
        }

        .ticket-filter-control {
            width: 100%;
            border: 1px solid #d1d5db;
            border-radius: 0.5rem;
            padding: 0.48rem 0.65rem;
            font-size: 0.86rem;
            background: #fff;
            color: #0f172a;
        }

        .ticket-filter-date .ticket-filter-control,
        .ticket-filter-search .ticket-filter-control {
            padding-left: 2.25rem;
        }

        .ticket-filter-control--select {
            appearance: auto;
            -webkit-appearance: menulist;
            -moz-appearance: auto;
            min-height: 2.45rem;
            padding: 0.42rem 0.75rem;
            line-height: 1.2rem;
        }

        #list-filter-form .ts-wrapper,
        #list-filter-form .ts-wrapper.single,
        #list-filter-form .ts-wrapper.plugin-dropdown_input,
        #list-filter-form .ts-wrapper.plugin-dropdown_input.focus,
        #list-filter-form .ts-wrapper.plugin-dropdown_input.dropdown-active,
        .ticket-filter-item--tom .ts-wrapper,
        .ticket-filter-item--tom .ts-wrapper.single,
        .ticket-filter-item--tom .ts-wrapper.plugin-dropdown_input,
        .ticket-filter-item--tom .ts-wrapper.plugin-dropdown_input.focus,
        .ticket-filter-item--tom .ts-wrapper.plugin-dropdown_input.dropdown-active {
            width: 100% !important;
            max-width: 100% !important;
            min-width: 0 !important;
            display: block !important;
            box-sizing: border-box !important;
            flex: 1 1 auto !important;
        }

        /* Tom Select compacto para ticket-table, alineado con los demás inputs */
        #list-filter-form .tom-select.ts-wrapper,
        #list-filter-form .tom-select,
        #list-filter-form .tom-select.plugin-dropdown_input.focus.dropdown-active,
        .ticket-filter-item--tom .tom-select.ts-wrapper,
        .ticket-filter-item--tom .tom-select,
        .ticket-filter-item--tom .tom-select.plugin-dropdown_input.focus.dropdown-active {
            min-height: 2.45rem !important;
            height: 2.45rem !important;
            border: 1px solid #d1d5db !important;
            border-radius: 0.5rem !important;
            background-color: #fff !important;
            box-shadow: none !important;
            background-image: none !important;
            width: 100%;
            max-width: 100%;
            box-sizing: border-box;
        }

        #list-filter-form .tom-select.ts-wrapper .ts-control,
        #list-filter-form .tom-select .ts-control,  
        #list-filter-form .tom-select.plugin-dropdown_input.focus.dropdown-active .ts-control,
        .ticket-filter-item--tom .tom-select.ts-wrapper .ts-control,
        .ticket-filter-item--tom .tom-select .ts-control,
        .ticket-filter-item--tom .tom-select.plugin-dropdown_input.focus.dropdown-active .ts-control {
            min-height: 2.45rem !important;
            height: 2.45rem !important;
            border: 0 !important;
            box-shadow: none !important;
            background: transparent !important;
            padding: 0.35rem 0.1rem 0.15rem 0.1rem !important;
            display: flex !important;
            align-items: flex-start !important;
            font-size: 0.8rem;
            color: #0f172a;
            width: 100% !important;
            max-width: 100% !important;
            box-sizing: border-box !important;
        }

        #list-filter-form .tom-select.ts-wrapper .ts-control .item,
        #list-filter-form .tom-select.ts-wrapper .ts-control .items {
            line-height: 1.2rem !important;
            min-height: 1.6rem !important;
            margin: 0 !important;
        }

        #list-filter-form .tom-select.ts-wrapper .ts-control .item,
        .ticket-filter-item--tom .tom-select.ts-wrapper .ts-control .item {
            white-space: nowrap !important;
            overflow: hidden !important;
            text-overflow: ellipsis !important;
            max-width: calc(100% - 1.5rem) !important;
        }

        #list-filter-form .tom-select.ts-wrapper .ts-control .item {
            padding: 0 !important;
        }

        #list-filter-form .tom-select .ts-control input.ts-input,
        #list-filter-form .tom-select.plugin-dropdown_input.focus.dropdown-active .ts-control input.ts-input {
            font-size: 0.86rem !important;
            line-height: 1.1rem !important;
            height: auto !important;
            min-height: 1.1rem !important;
            padding: 0 !important;
            margin: 0 !important;
        }

        #list-filter-form .tom-select .ts-dropdown,
        .ts-dropdown.ts-dropdown-portal,
        .ticket-filter-item--tom .tom-select .ts-dropdown {
            z-index: 9999 !important;
            border: 1px solid #d1d5db !important;
            border-radius: 0.5rem !important;
            box-shadow: 0 12px 28px rgba(15, 23, 42, 0.12) !important;
            margin-top: 0.35rem !important;
            width: auto !important;
            min-width: 100% !important;
            background: #ffffff !important;
        }

        #list-filter-form .tom-select .ts-dropdown.ts-dropdown-portal {
            position: fixed !important;
            margin-top: 0 !important;
        }

        #list-filter-form .tom-select .ts-dropdown .dropdown-input-wrap,
        .ts-dropdown .dropdown-input-wrap {
            padding: 0.5rem !important;
        }

        #list-filter-form .tom-select .ts-dropdown .dropdown-input-wrap .dropdown-input,
        .ts-dropdown .dropdown-input-wrap .dropdown-input,
        .ticket-filter-item--tom .tom-select .ts-dropdown .dropdown-input-wrap .dropdown-input {
            border: 1px solid #d1d5db !important;
            border-radius: 0.45rem !important;
            font-size: 0.86rem !important;
            padding: 0.45rem 0.65rem !important;
            outline: none !important;
            box-shadow: none !important;
            color: #0f172a !important;
        }

        #list-filter-form .tom-select .ts-dropdown .dropdown-input-wrap .dropdown-input:focus,
        #list-filter-form .tom-select .ts-dropdown .dropdown-input-wrap .dropdown-input:focus-visible,
        .ts-dropdown .dropdown-input-wrap .dropdown-input:focus,
        .ts-dropdown .dropdown-input-wrap .dropdown-input:focus-visible,
        .ticket-filter-item--tom .tom-select .ts-dropdown .dropdown-input-wrap .dropdown-input:focus,
        .ticket-filter-item--tom .tom-select .ts-dropdown .dropdown-input-wrap .dropdown-input:focus-visible {
            border-color: #c71010 !important;
            box-shadow: 0 0 0 3px rgba(199, 16, 16, 0.15) !important;
            outline: none !important;
        }

        #list-filter-form .tom-select.ts-wrapper.focus,
        #list-filter-form .tom-select.ts-wrapper.dropdown-active,
        #list-filter-form .tom-select.plugin-dropdown_input.focus.dropdown-active {
            border-color: #c71010 !important;
            box-shadow: 0 0 0 3px rgba(199, 16, 16, 0.15) !important;
        }

        #list-filter-form .tom-select .ts-dropdown .ts-dropdown-content,
        .ts-dropdown .ts-dropdown-content,
        .ticket-filter-item--tom .tom-select .ts-dropdown .ts-dropdown-content {
            max-height: 150px !important;
            overflow-y: auto !important;
        }

        #list-filter-form .tom-select .ts-dropdown .option,
        .ts-dropdown .option,
        .ticket-filter-item--tom .tom-select .ts-dropdown .option {
            padding: 0.55rem 0.75rem;
            font-size: 0.86rem;
        }

        #list-filter-form .tom-select .ts-dropdown .option[data-selectable]:hover:not(.selected),
        #list-filter-form .tom-select .ts-dropdown .option[data-selectable].active:not(.selected),
        .ts-dropdown .option[data-selectable]:hover:not(.selected),
        .ts-dropdown .option[data-selectable].active:not(.selected),
        .ticket-filter-item--tom .tom-select .ts-dropdown .option[data-selectable]:hover:not(.selected),
        .ticket-filter-item--tom .tom-select .ts-dropdown .option[data-selectable].active:not(.selected) {
            background-color: #f8fafc;
        }

        #list-filter-form .tom-select .ts-dropdown .selected,
        .ts-dropdown .selected,
        .ticket-filter-item--tom .tom-select .ts-dropdown .selected {
            background-color: rgb(199 16 16 / 1) !important;
            color: #ffffff !important;
        }

        .ticket-filter-control:focus,
        .ticket-filter-control:focus-visible {
            outline: none;
            border-color: #c71010;
            box-shadow: 0 0 0 3px rgba(199, 16, 16, 0.15);
        }

        .ticket-filters-actions {
            display: flex;
            gap: 0.5rem;
            justify-content: center;
            margin-top: 0.8rem;
        }

        /* Mantener la alineación del título con la tabla */
        .ticket-board__title {
            padding-left: 0.25rem;
        }

        /* Tipografía compacta para mostrar las nuevas columnas */
        .ticket-table-white table th,
        .ticket-table-white table td {
            font-size: 0.82rem;
        }

        .ticket-table-white thead td {
            font-size: 1.0rem;
            text-align: center;
        }

        .ticket-table-white thead tr:first-child > td:first-child {
            border-top-left-radius: 1rem;
        }

        .ticket-table-white thead tr:first-child > td:last-child {
            border-top-right-radius: 1rem;
        }

        .th-sort {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 100%;
            gap: 8px;
            cursor: pointer;
            user-select: none;
            font-weight: 700;
        }

        .th-sort--center {
            justify-content: center;
            width: 100%;
        }

        .th-sort__icon {
            position: relative;
            width: 12px;
            height: 16px;
            display: inline-block;
            opacity: 0.65;
        }

        .th-sort__icon::before,
        .th-sort__icon::after {
            content: "";
            position: absolute;
            left: 50%;
            transform: translateX(-50%);
            border-left: 5px solid transparent;
            border-right: 5px solid transparent;
        }

        .th-sort__icon::before {
            top: 0;
            border-bottom: 6px solid #94a3b8;
        }

        .th-sort__icon::after {
            bottom: 0;
            border-top: 6px solid #94a3b8;
        }

        .ticket-table-white thead tr > td:not(.ticket-stage-header) {
            background-color: #b91c1c !important;
            color: #ffffff !important;
        }

        .ticket-table-white thead tr > td:not(.ticket-stage-header) .th-sort,
        .ticket-table-white thead tr > td:not(.ticket-stage-header) .th-sort__label {
            color: #ffffff !important;
        }

        .ticket-table-white thead tr > td:not(.ticket-stage-header) .th-sort__icon::before {
            border-bottom-color: #ffffff !important;
        }

        .ticket-table-white thead tr > td:not(.ticket-stage-header) .th-sort__icon::after {
            border-top-color: #ffffff !important;
        }

        .ticket-table-white thead .ticket-stage-header,
        .ticket-table-white thead .ticket-stage-header .th-sort,
        .ticket-table-white thead .ticket-stage-header .th-sort__label {
            color: #ffffff !important;
        }

        .ticket-table-white thead .ticket-stage-header .th-sort__icon::before {
            border-bottom-color: #ffffff !important;
        }

        .ticket-table-white thead .ticket-stage-header .th-sort__icon::after {
            border-top-color: #ffffff !important;
        }

        /* Estilos para alertas de sesión en el layout de tickets */
        .session-alerts-container {
            display: flex;
            flex-direction: column;
            align-items: stretch;
            width: 100%;
            padding-left: 1rem;
            padding-right: 1rem;
            box-sizing: border-box;
        }

        .session-alert {
            position: relative;
            display: flex;
            align-items: center;
            gap: 0.75rem;
            padding: 0.75rem 1rem;
            border-radius: 0.5rem;
            font-size: 1rem;
            line-height: 1.25;
            width: 100%;
        }

        .session-alert__icon {
            font-weight: 700;
            font-size: 1.05rem;
            display: inline-block;
            min-width: 1.25rem;
        }

        .session-alert__message {
            flex: 1 1 auto;
            display: inline-block;
        }

        .session-alert__close {
            position: absolute;
            right: 0.6rem;
            top: 0.4rem;
            background: transparent;
            border: none;
            font-size: 1.15rem;
            color: #374151;
            cursor: pointer;
            padding: 0.2rem 0.4rem;
        }

        .th-sort.is-asc .th-sort__icon::before {
            border-bottom-color: #c1121f;
        }

        .th-sort.is-asc .th-sort__icon::after {
            border-top-color: #cbd5e1;
            opacity: 0.6;
        }

        .th-sort.is-desc .th-sort__icon::after {
            border-top-color: #c1121f;
        }

        .th-sort.is-desc .th-sort__icon::before {
            border-bottom-color: #cbd5e1;
            opacity: 0.6;
        }

        /* Ampliar los paneles principales en pantallas grandes */
        @media (min-width: 1200px) {
            .ticket-stats-white,
            .ticket-filters-panel,
            .ticket-table-white,
            .session-alerts-container {
                width: calc(100% + 20rem) ;
                margin-left: -10rem ;
                margin-right: -12rem ;
            }
            .ticket-board__title {
                margin-left: -10rem ;
            }
            .ticket-board__new {
                margin-right: -9rem ;
            }
        }

        @media (max-width: 768px) {
            .ticket-filters-bar {
                flex-direction: column;
                align-items: stretch;
            }

            .ticket-filter-item,
            .ticket-filter-item--wide {
                min-width: 220px;
            }

        }

        /* Responsive fixes para barra de filtros en 'Gestiones' */
        @media (max-width: 768px) {
            .ticket-filters-bar {
                flex-direction: column;
                align-items: stretch;
                gap: 0.75rem;
                padding-left: 0.5rem;
                padding-right: 0.5rem;
            }

            .ticket-filters-track {
                display: flex;
                flex-wrap: wrap;
                gap: 0.6rem;
                justify-content: flex-start;
                padding-bottom: 0;
            }

            .ticket-filter-item,
            .ticket-filter-item--wide,
            .ticket-filter-item--tom {
                flex: 1 1 100%;
                min-width: 0 !important;
                width: 100% !important;
                max-width: 100% !important;
            }

            #list-filter-form .tom-select.ts-wrapper,
            #list-filter-form .tom-select,
            .ticket-filter-item--tom .tom-select.ts-wrapper,
            .ticket-filter-item--tom .tom-select {
                width: 100% !important;
                min-width: 0 !important;
                max-width: 100% !important;
                box-sizing: border-box !important;
            }

            .ticket-filters-actions {
                width: 100%;
                display: flex;
                gap: 0.5rem;
                justify-content: flex-start;
                margin-top: 0.5rem;
                flex-wrap: wrap;
            }

            .ticket-filters-actions > * {
                flex: 0 0 auto;
            }
        }

        /* Muy pequeño: botones apilados y controles full-width */
        @media (max-width: 420px) {
            .ticket-filters-track {
                gap: 0.5rem;
            }

            .ticket-filter-item,
            .ticket-filter-item--wide,
            .ticket-filter-item--tom {
                flex: 1 1 100%;
            }

            .ticket-filters-actions {
                flex-direction: column;
                gap: 0.5rem;
            }

            .ticket-filters-actions > * {
                width: 100%;
            }
        }

        </style>
    <script>
        (function () {
            const listWrapperId = 'list-table-wrapper';
            const formId = 'list-filter-form';
            let form = null;
            let wrapper = null;
            let searchInput = null;
            let searchClearBtn = null;
            let debounceTimer = null;
            let hasBoundOutsideDropdownClose = false;
            let hasBoundEscapeDropdownClose = false;
            let fetchController = null;
            let fetchRequestId = 0;

            const getWrapper = () => document.getElementById(listWrapperId);
            const getForm = () => document.getElementById(formId);
            const getSearchInput = () => (form ? form.querySelector('[name="q"]') : null);
            const getPageSizeElement = () => (wrapper ? wrapper.querySelector('[name="perPage"]') : null);
            const listControlDisabledStates = new WeakMap();
            const paginationLinkStates = new WeakMap();
            let activeTableSkeleton = null;

            const setPaginationLinkLoading = (link, loading) => {
                if (loading) {
                    if (!paginationLinkStates.has(link)) {
                        paginationLinkStates.set(link, {
                            pointerEvents: link.style.pointerEvents,
                            opacity: link.style.opacity,
                            ariaDisabled: link.getAttribute('aria-disabled'),
                            tabIndex: link.getAttribute('tabindex'),
                        });
                    }
                    link.style.pointerEvents = 'none';
                    link.style.opacity = '0.5';
                    link.setAttribute('aria-disabled', 'true');
                    link.setAttribute('tabindex', '-1');
                } else if (paginationLinkStates.has(link)) {
                    const state = paginationLinkStates.get(link);
                    link.style.pointerEvents = state.pointerEvents;
                    link.style.opacity = state.opacity;
                    if (state.ariaDisabled === null) link.removeAttribute('aria-disabled');
                    else link.setAttribute('aria-disabled', state.ariaDisabled);
                    if (state.tabIndex === null) link.removeAttribute('tabindex');
                    else link.setAttribute('tabindex', state.tabIndex);
                    paginationLinkStates.delete(link);
                }
            };

            const setListControlsLoading = (loading) => {
                const controls = new Set([
                    ...(form ? form.querySelectorAll('input:not([type="hidden"]):not([name="q"]), select, textarea, button[type="submit"], [data-list-clear-search]') : []),
                    ...(wrapper ? wrapper.querySelectorAll('[name="perPage"]') : []),
                ]);
                controls.forEach((control) => {
                    if (loading) {
                        if (!listControlDisabledStates.has(control)) {
                            listControlDisabledStates.set(control, control.disabled);
                        }
                        control.disabled = true;
                    } else if (listControlDisabledStates.has(control)) {
                        control.disabled = listControlDisabledStates.get(control);
                        listControlDisabledStates.delete(control);
                    }
                });

                form?.querySelectorAll('a[data-list-clear]').forEach((link) => setPaginationLinkLoading(link, loading));
                wrapper?.querySelectorAll('nav a[href]').forEach((link) => setPaginationLinkLoading(link, loading));
            };

            const setTableSkeletonLoading = (container, loading) => {
                if (loading) {
                    if (activeTableSkeleton) return;
                    const table = container?.querySelector('table');
                    const parent = table?.parentElement;
                    if (!table || !parent) return;

                    let animationStyle = document.getElementById('erp-table-skeleton-styles');
                    if (!animationStyle) {
                        animationStyle = document.createElement('style');
                        animationStyle.id = 'erp-table-skeleton-styles';
                        animationStyle.textContent = `
                            @keyframes erp-table-skeleton-shimmer { 100% { transform: translateX(100%); } }
                            .erp-table-skeleton-overlay { position:absolute; inset:0; z-index:20; overflow:hidden; background:rgba(255,255,255,.94); pointer-events:none; }
                            .erp-table-skeleton-overlay table { width:100%; min-width:100%; }
                            .erp-table-skeleton-overlay td { height:56px; }
                            .erp-table-skeleton-bar { display:block; position:relative; overflow:hidden; height:14px; width:88%; border-radius:999px; background:#e8ebf0; }
                            .erp-table-skeleton-bar::after { position:absolute; inset:0; content:''; transform:translateX(-100%); background:linear-gradient(90deg,transparent,rgba(255,255,255,.8),transparent); animation:erp-table-skeleton-shimmer 1.2s infinite; }
                            .erp-table-skeleton-overlay tr:nth-child(2n) .erp-table-skeleton-bar { width:76%; }
                            .erp-table-skeleton-overlay td:nth-child(3n) .erp-table-skeleton-bar { width:96%; }
                        `;
                        document.head.appendChild(animationStyle);
                    }

                    const skeleton = table.cloneNode(true);
                    const sourceRow = table.querySelector('tbody tr');
                    skeleton.removeAttribute('id');
                    skeleton.querySelectorAll('[id]').forEach((element) => element.removeAttribute('id'));
                    skeleton.querySelectorAll('button, input, select, a').forEach((element) => {
                        if (element.closest('thead')) element.replaceWith(document.createTextNode(element.textContent || ''));
                    });
                    skeleton.querySelectorAll('tbody, tfoot').forEach((section) => section.remove());
                    const body = document.createElement('tbody');
                    skeleton.appendChild(body);
                    const sourceCells = sourceRow
                        ? Array.from(sourceRow.children).filter((cell) => cell.tagName === 'TD')
                        : [];
                    const columnCount = Math.max(1, sourceCells.length || skeleton.querySelectorAll('thead tr:first-child th').length);
                    const pageSize = Number(getPageSizeElement()?.value || 10);
                    const rowCount = Math.max(1, Math.min(100, pageSize));
                    const previousMinHeight = parent.style.minHeight;
                    const skeletonHeight = Math.max(320, Math.min(560, window.innerHeight * 0.65));
                    parent.style.minHeight = `${Math.max(parent.clientHeight, skeletonHeight)}px`;
                    for (let rowIndex = 0; rowIndex < rowCount; rowIndex++) {
                        const row = sourceRow ? sourceRow.cloneNode(true) : document.createElement('tr');
                        if (sourceRow) row.replaceChildren();
                        row.removeAttribute('id');
                        for (let columnIndex = 0; columnIndex < columnCount; columnIndex++) {
                            const cell = sourceCells[columnIndex]?.cloneNode(false) || document.createElement('td');
                            cell.removeAttribute('id');
                            cell.replaceChildren();
                            const bar = document.createElement('span');
                            bar.className = 'erp-table-skeleton-bar';
                            cell.appendChild(bar);
                            row.appendChild(cell);
                        }
                        body.appendChild(row);
                    }

                    const previousPosition = parent.style.position;
                    if (getComputedStyle(parent).position === 'static') parent.style.position = 'relative';
                    const previousVisibility = table.style.visibility;
                    table.style.visibility = 'hidden';
                    const overlay = document.createElement('div');
                    overlay.className = 'erp-table-skeleton-overlay';
                    overlay.appendChild(skeleton);
                    parent.appendChild(overlay);
                    activeTableSkeleton = { table, parent, overlay, previousPosition, previousVisibility, previousMinHeight };
                    return;
                }

                if (!activeTableSkeleton) return;
                const { table, parent, overlay, previousPosition, previousVisibility, previousMinHeight } = activeTableSkeleton;
                overlay.remove();
                table.style.visibility = previousVisibility;
                parent.style.position = previousPosition;
                parent.style.minHeight = previousMinHeight;
                activeTableSkeleton = null;
            };

            const syncTomSelectControlWidth = (instance) => {
                if (!instance) {
                    return;
                }

                const stableWidth = instance?.input?.dataset?.tomselectBaseWidth;
                if (!stableWidth) {
                    return;
                }

                if (instance.wrapper) {
                    instance.wrapper.style.width = stableWidth;
                    instance.wrapper.style.minWidth = stableWidth;
                    instance.wrapper.style.maxWidth = stableWidth;
                    instance.wrapper.style.boxSizing = 'border-box';
                }

                if (instance.control) {
                    instance.control.style.width = stableWidth;
                    instance.control.style.minWidth = stableWidth;
                    instance.control.style.maxWidth = stableWidth;
                    instance.control.style.boxSizing = 'border-box';
                }
            };

            const resetTomSelectDropdown = (dropdown) => {
                if (!dropdown) {
                    return;
                }

                dropdown.style.position = '';
                dropdown.style.top = '';
                dropdown.style.left = '';
                dropdown.style.right = '';
                dropdown.style.bottom = '';
                dropdown.style.width = '';
                dropdown.style.minWidth = '';
                dropdown.style.maxWidth = '';
                dropdown.style.marginTop = '';
                dropdown.style.display = '';
                dropdown.classList.remove('ts-dropdown-portal');
            };

            const portalTomSelectDropdown = (instance) => {
                if (!instance || !instance.dropdown) {
                    return;
                }

                if (instance.settings.dropdownParent !== 'body') {
                    return;
                }

                const dropdown = instance.dropdown;
                if (dropdown.dataset.originalParent === undefined && dropdown.parentNode) {
                    dropdown.dataset.originalParent = '';
                }

                if (dropdown.parentNode !== document.body) {
                    dropdown.dataset.originalParent = dropdown.parentNode ? '1' : '';
                    document.body.appendChild(dropdown);
                }

                dropdown.classList.add('ts-dropdown-portal');
            };

            const cleanupTomSelectPortals = () => {
                try {
                    document.querySelectorAll('.ts-dropdown[data-erp-tomselect="1"]').forEach((el) => {
                        if (el && el.parentNode) {
                            el.parentNode.removeChild(el);
                        }
                    });
                } catch (error) {
                    console.warn('cleanupTomSelectPortals failed', error);
                }
            };

            const positionTomSelectDropdown = (instance) => {
                if (!instance || !instance.dropdown || !instance.control) {
                    return;
                }

                const dropdown = instance.dropdown;
                const control = instance.control;
                const rect = control.getBoundingClientRect();
                const dropdownHeight = dropdown.offsetHeight || dropdown.scrollHeight || 0;
                const spaceBelow = window.innerHeight - rect.bottom;
                const spaceAbove = rect.top;
                const openUp = dropdownHeight > 0 && spaceBelow < dropdownHeight && spaceAbove > spaceBelow;

                resetTomSelectDropdown(dropdown);

                if (instance.settings.dropdownParent === 'body') {
                    const gap = 6;
                    dropdown.style.position = 'fixed';
                    dropdown.style.left = `${Math.round(rect.left)}px`;
                    dropdown.style.width = `${Math.round(rect.width)}px`;
                    dropdown.style.maxWidth = `${Math.round(rect.width)}px`;
                    dropdown.style.marginTop = '0';
                    if (openUp) {
                        dropdown.style.top = `${Math.max(Math.round(rect.top - dropdownHeight - gap), 6)}px`;
                    } else {
                        dropdown.style.top = `${Math.round(rect.bottom + gap)}px`;
                    }
                    return;
                }

                if (openUp) {
                    dropdown.style.top = 'auto';
                    dropdown.style.bottom = '100%';
                    dropdown.style.marginTop = '0';
                    dropdown.style.marginBottom = '0.25rem';
                }
            };

            const initTomSelectFilters = () => {
                if (typeof window.TomSelect !== 'function') {
                    return;
                }

                cleanupTomSelectPortals();
                document.querySelectorAll('select.tom-select').forEach((select) => {
                    if (select.tomselect || select.tomSelect || select._tomselect) {
                        try {
                            (select.tomselect || select.tomSelect || select._tomselect).destroy();
                        } catch (error) {
                            console.warn('TomSelect destroy failed:', error);
                        }
                    }

                    const baseWidth = Math.ceil(select.getBoundingClientRect().width || select.offsetWidth || select.parentElement?.getBoundingClientRect().width || select.parentElement?.offsetWidth || 0);
                    if (baseWidth > 0) {
                        select.dataset.tomselectBaseWidth = `${baseWidth}px`;
                    }

                    const dropdownParent = select.closest('.ticket-filter-item--tom') || wrapper;

                    const maxOptions = select.dataset.maxOptions === undefined
                        ? 100
                        : Number(select.dataset.maxOptions);
                    const instance = new TomSelect(select, {
                        width: '100%',
                        allowEmptyOption: true,
                        create: false,
                        maxOptions,
                        placeholder: select.getAttribute('data-placeholder') || 'Selecciona una opción',
                        dropdownParent,
                        closeAfterSelect: true,
                        hidePlaceholder: true,
                        openOnFocus: true,
                        plugins: {
                            dropdown_input: {}
                        }
                    });

                    if (instance && instance.wrapper) {
                        instance.wrapper.style.width = select.dataset.tomselectBaseWidth || '100%';
                        instance.wrapper.style.maxWidth = select.dataset.tomselectBaseWidth || '100%';
                        instance.wrapper.style.minWidth = select.dataset.tomselectBaseWidth || '0';
                        instance.wrapper.style.boxSizing = 'border-box';
                    }

                    if (instance && instance.control) {
                        instance.control.style.width = select.dataset.tomselectBaseWidth || '100%';
                        instance.control.style.maxWidth = select.dataset.tomselectBaseWidth || '100%';
                        instance.control.style.minWidth = select.dataset.tomselectBaseWidth || '0';
                        instance.control.style.boxSizing = 'border-box';
                    }

                    syncTomSelectControlWidth(instance);

                    if (instance && typeof instance.on === 'function') {
                        instance.on('change', () => {
                            clearTimeout(debounceTimer);
                            debounceTimer = setTimeout(() => fetchList(buildUrl()), 150);
                        });
                        instance.on('dropdown_open', () => {
                            syncTomSelectControlWidth(instance);
                            if (instance.settings.dropdownParent === 'body') {
                                portalTomSelectDropdown(instance);
                                requestAnimationFrame(() => positionTomSelectDropdown(instance));
                            }
                        });
                        instance.on('dropdown_close', () => {
                            resetTomSelectDropdown(instance.dropdown);
                            syncTomSelectControlWidth(instance);
                        });
                    }
                });
            };

            const restoreIcons = () => {
                try {
                    if (typeof createIcons === 'function') {
                        createIcons({ icons, attrs: { 'stroke-width': 1.5 }, nameAttr: 'data-lucide' });
                        return;
                    }
                    if (window.lucide && typeof window.lucide.createIcons === 'function') {
                        window.lucide.createIcons();
                    }
                } catch (error) {
                    console.warn('restoreIcons failed:', error);
                }
            };

            const closeLocalDropdowns = (exceptDropdown = null) => {
                if (!wrapper) {
                    return;
                }

                wrapper.querySelectorAll('.dropdown').forEach((dropdown) => {
                    if (exceptDropdown && dropdown === exceptDropdown) {
                        return;
                    }
                    const toggle = dropdown.querySelector('[data-local-dropdown-toggle="true"]');
                    const menu = dropdown.querySelector('.dropdown-menu');
                    if (menu) {
                        menu.classList.add('hidden', 'invisible', 'opacity-0', 'pointer-events-none');
                        menu.classList.remove('visible', 'opacity-100', 'pointer-events-auto', 'show');
                        if (menu.dataset.prevPosition !== undefined) {
                            menu.style.position = menu.dataset.prevPosition || '';
                            menu.style.left = menu.dataset.prevLeft || '';
                            menu.style.right = menu.dataset.prevRight || '';
                            menu.style.top = menu.dataset.prevTop || '';
                            menu.style.zIndex = menu.dataset.prevZIndex || '';
                            menu.style.minWidth = menu.dataset.prevMinWidth || '';
                            menu.style.width = menu.dataset.prevWidth || '';
                            menu.style.maxWidth = menu.dataset.prevMaxWidth || '';
                            delete menu.dataset.prevPosition;
                            delete menu.dataset.prevLeft;
                            delete menu.dataset.prevRight;
                            delete menu.dataset.prevTop;
                            delete menu.dataset.prevZIndex;
                            delete menu.dataset.prevMinWidth;
                            delete menu.dataset.prevWidth;
                            delete menu.dataset.prevMaxWidth;
                            delete menu.dataset.portal;
                        }
                    }
                    if (toggle) {
                        toggle.setAttribute('aria-expanded', 'false');
                    }
                });
            };

            const positionMenu = (menu, toggle) => {
                const rect = toggle.getBoundingClientRect();
                const menuWidth = menu.offsetWidth;
                let left = rect.right - menuWidth;
                const viewportMargin = 12;

                if (left + menuWidth > window.innerWidth - viewportMargin) {
                    left = Math.max(viewportMargin, window.innerWidth - menuWidth - viewportMargin);
                }
                if (left < viewportMargin) {
                    left = viewportMargin;
                }

                menu.style.left = `${Math.round(left)}px`;
                menu.style.top = `${Math.round(rect.bottom + 8)}px`;
            };

            const attachMenuReposition = (menu, toggle) => {
                const handler = () => {
                    if (menu.dataset.portal !== 'true') {
                        return;
                    }
                    if (menu._repositionRaf) {
                        cancelAnimationFrame(menu._repositionRaf);
                    }
                    menu._repositionRaf = requestAnimationFrame(() => positionMenu(menu, toggle));
                };

                menu._repositionHandler = handler;
                if (window.visualViewport) {
                    window.visualViewport.addEventListener('resize', handler);
                    window.visualViewport.addEventListener('scroll', handler);
                }
                window.addEventListener('resize', handler);
                window.addEventListener('scroll', handler, true);
            };

            const detachMenuReposition = (menu) => {
                const handler = menu._repositionHandler;
                if (!handler) {
                    return;
                }
                if (window.visualViewport) {
                    window.visualViewport.removeEventListener('resize', handler);
                    window.visualViewport.removeEventListener('scroll', handler);
                }
                window.removeEventListener('resize', handler);
                window.removeEventListener('scroll', handler, true);
                if (menu._repositionRaf) {
                    cancelAnimationFrame(menu._repositionRaf);
                }
                delete menu._repositionHandler;
                delete menu._repositionRaf;
            };

            const initDropdowns = () => {
                if (!wrapper) {
                    return;
                }

                wrapper.querySelectorAll('.dropdown [data-local-dropdown-toggle="true"]').forEach((toggle) => {
                    toggle.onclick = (event) => {
                        event.preventDefault();
                        event.stopPropagation();

                        const dropdown = toggle.closest('.dropdown');
                        if (!dropdown) {
                            return;
                        }

                        const menu = dropdown.querySelector('.dropdown-menu');
                        if (!menu) {
                            return;
                        }

                        const isOpen = toggle.getAttribute('aria-expanded') === 'true'
                            || (menu.classList.contains('show') && !menu.classList.contains('hidden'));
                        closeLocalDropdowns(dropdown);

                        if (!isOpen) {
                            toggle.setAttribute('aria-expanded', 'true');
                            menu.dataset.prevPosition = menu.style.position || '';
                            menu.dataset.prevLeft = menu.style.left || '';
                            menu.dataset.prevRight = menu.style.right || '';
                            menu.dataset.prevTop = menu.style.top || '';
                            menu.dataset.prevZIndex = menu.style.zIndex || '';
                            menu.dataset.prevMinWidth = menu.style.minWidth || '';
                            menu.dataset.prevWidth = menu.style.width || '';
                            menu.dataset.prevMaxWidth = menu.style.maxWidth || '';
                            menu.dataset.portal = 'true';

                            menu.style.position = 'fixed';
                            menu.style.left = '-9999px';
                            menu.style.top = '-9999px';
                            menu.style.zIndex = '9999';
                            menu.style.width = 'auto';
                            menu.style.maxWidth = '90vw';
                            menu.style.visibility = 'hidden';
                            menu.style.pointerEvents = 'none';
                            menu.classList.remove('hidden');

                            requestAnimationFrame(() => {
                                try {
                                    const rect = toggle.getBoundingClientRect();
                                    const naturalWidth = Math.ceil(menu.scrollWidth || menu.offsetWidth || 120);
                                    const buttonWidth = Math.ceil(rect.width || toggle.offsetWidth || 0);
                                    const hasFormControls = Boolean(menu.querySelector('select, input[type="text"], input[type="search"], textarea, button[type="submit"], [data-list-clear]'));
                                    const desiredWidth = hasFormControls
                                        ? Math.min(Math.max(Math.ceil(naturalWidth + 16), buttonWidth, 230), 230)
                                        : Math.min(Math.max(buttonWidth, 110), 140);

                                    menu.style.minWidth = `${desiredWidth}px`;
                                    menu.style.right = 'auto';
                                    const inner = menu.querySelector('.dropdown-content');
                                    if (inner) {
                                        inner.style.boxSizing = 'border-box';
                                        inner.style.width = `${desiredWidth}px`;
                                        inner.style.minWidth = `${desiredWidth}px`;
                                        inner.style.maxWidth = `${desiredWidth}px`;
                                    }

                                    positionMenu(menu, toggle);
                                    menu.style.visibility = '';
                                    menu.style.pointerEvents = '';
                                    menu.style.transition = 'opacity 150ms ease-out';
                                    menu.style.transform = 'none';
                                    menu.classList.remove('invisible', 'opacity-0', 'pointer-events-none');
                                    menu.classList.add('visible', 'opacity-100', 'pointer-events-auto', 'show');
                                    attachMenuReposition(menu, toggle);
                                } catch (error) {
                                    console.warn('Dropdown portal positioning failed', error);
                                }
                            });
                        }
                    };
                });

                if (!hasBoundOutsideDropdownClose) {
                    document.addEventListener('click', (event) => {
                        if (!wrapper) {
                            return;
                        }
                        if (event.target.closest(`#${listWrapperId} .dropdown`)) {
                            return;
                        }
                        closeLocalDropdowns();
                    });
                    hasBoundOutsideDropdownClose = true;
                }

                if (!hasBoundEscapeDropdownClose) {
                    document.addEventListener('keydown', (event) => {
                        if (event.key === 'Escape') {
                            closeLocalDropdowns();
                        }
                    });
                    hasBoundEscapeDropdownClose = true;
                }
            };

            const getTableRows = () => {
                if (!wrapper) {
                    return [];
                }
                const tbody = wrapper.querySelector('tbody');
                if (!tbody) {
                    return [];
                }
                return Array.from(tbody.querySelectorAll('tr')).filter((row) => {
                    const firstCell = row.children[0];
                    return !(row.children.length === 1 && firstCell && firstCell.hasAttribute('colspan'));
                });
            };

            const initSortHeaders = () => {
                if (!wrapper) {
                    return;
                }

                const table = wrapper.querySelector('table');
                const tbody = wrapper.querySelector('tbody');
                if (!table || !tbody) {
                    return;
                }

                const headers = Array.from(wrapper.querySelectorAll('.th-sort[data-sort-index]'));
                const updateIndicators = (activeIndex, direction) => {
                    headers.forEach((header) => {
                        const index = Number(header.getAttribute('data-sort-index'));
                        header.classList.remove('is-asc', 'is-desc');
                        if (index === activeIndex) {
                            header.classList.add(direction === 'desc' ? 'is-desc' : 'is-asc');
                        }
                    });
                };

                const getCellValue = (row, index) => {
                    const cell = row.children[index];
                    return cell ? (cell.textContent || '').trim() : '';
                };

                const sortRows = (index, direction) => {
                    const rows = getTableRows();
                    const isNumeric = rows.every((row) => {
                        const value = getCellValue(row, index).replace(/[,\s]/g, '');
                        return value !== '' && !Number.isNaN(Number(value));
                    });

                    rows.sort((a, b) => {
                        const aVal = getCellValue(a, index);
                        const bVal = getCellValue(b, index);
                        if (isNumeric) {
                            const aNum = Number(aVal.replace(/[,\s]/g, ''));
                            const bNum = Number(bVal.replace(/[,\s]/g, ''));
                            return direction === 'desc' ? bNum - aNum : aNum - bNum;
                        }
                        const result = aVal.localeCompare(bVal, 'es', { numeric: true, sensitivity: 'base' });
                        return direction === 'desc' ? -result : result;
                    });

                    rows.forEach((row) => tbody.appendChild(row));
                };

                headers.forEach((header) => {
                    header.onclick = () => {
                        const index = Number(header.getAttribute('data-sort-index'));
                        const currentIndex = Number(table.dataset.sortIndex || '-1');
                        const currentDirection = table.dataset.sortDirection || 'asc';
                        const nextDirection = currentIndex === index && currentDirection === 'asc' ? 'desc' : 'asc';
                        table.dataset.sortIndex = String(index);
                        table.dataset.sortDirection = nextDirection;
                        sortRows(index, nextDirection);
                        updateIndicators(index, nextDirection);
                    };

                    header.onkeydown = (event) => {
                        if (event.key === 'Enter' || event.key === ' ') {
                            event.preventDefault();
                            header.click();
                        }
                    };
                });
            };

            const buildUrl = () => {
                const formData = new FormData(form);
                const params = new URLSearchParams();
                const dateIsoValues = {};

                for (const [key, value] of formData.entries()) {
                    if (key.endsWith('_iso')) {
                        const visibleKey = key.slice(0, -4);
                        if (String(value).trim() !== '') {
                            dateIsoValues[visibleKey] = value;
                        }
                        continue;
                    }
                    params.append(key, value);
                }

                Object.entries(dateIsoValues).forEach(([visibleKey, value]) => {
                    if (String(value).trim() !== '') {
                        params.set(visibleKey, value);
                    }
                });

                for (const [key, value] of Array.from(params.entries())) {
                    if (key !== 'estado' && (value === null || String(value).trim() === '')) {
                        params.delete(key);
                    }
                }

                const pageSizeElement = getPageSizeElement();
                if (pageSizeElement && pageSizeElement.value) {
                    params.set('perPage', pageSizeElement.value);
                }
                const url = new URL(form.action, window.location.origin);
                url.search = params.toString();
                return url.toString();
            };

            const closeOpenDropdowns = () => {
                closeLocalDropdowns();
            };

            const replaceWrapper = async (html, requestedUrl) => {
                const currentSearchInput = getSearchInput();
                const restoreSearchFocus = currentSearchInput && document.activeElement === currentSearchInput;
                const currentSearchValue = currentSearchInput?.value ?? '';
                const selectionStart = restoreSearchFocus ? currentSearchInput.selectionStart : null;
                const selectionEnd = restoreSearchFocus ? currentSearchInput.selectionEnd : null;
                const selectionDirection = restoreSearchFocus ? currentSearchInput.selectionDirection : null;
                const requestedSearchValue = (new URL(requestedUrl, window.location.origin).searchParams.get('q') ?? '').trim();
                closeOpenDropdowns();
                const parser = new DOMParser();
                const doc = parser.parseFromString(html, 'text/html');
                const nextWrapper = doc.getElementById(listWrapperId);
                if (!nextWrapper || !wrapper) {
                    return;
                }
				const currentResultStat = document.querySelector('[data-list-result-stat]');
				const nextResultStat = doc.querySelector('[data-list-result-stat]');
				if (currentResultStat && nextResultStat) {
					currentResultStat.textContent = nextResultStat.textContent;
				}
                cleanupTomSelectPortals();
                wrapper.innerHTML = nextWrapper.innerHTML;
                restoreIcons();
                initDropdowns();
                if (window.initLitepickers && typeof window.initLitepickers === 'function') {
                    window.initLitepickers(wrapper);
                }
                init();
                if (restoreSearchFocus && searchInput) {
                    searchInput.value = currentSearchValue;
                    searchInput.focus({ preventScroll: true });
                    if (selectionStart !== null && selectionEnd !== null) {
                        searchInput.setSelectionRange(selectionStart, selectionEnd, selectionDirection ?? 'none');
                    }
                    updateSearchClearVisibility();
                    if (currentSearchValue.trim() !== requestedSearchValue) {
                        handleSearchInput();
                    }
                }
            };

            const syncListNavigationState = (requestedUrl) => {
                const listUrl = new URL(requestedUrl, window.location.origin);
                if (listUrl.origin !== window.location.origin) {
                    return;
                }

                window.history.replaceState(window.history.state, '', `${listUrl.pathname}${listUrl.search}${listUrl.hash}`);
                const createLink = document.querySelector('[data-ticket-create-link]');
                if (createLink) {
                    const createUrl = new URL(createLink.href, window.location.origin);
                    createUrl.search = listUrl.search;
                    createLink.href = createUrl.toString();
                }
            };

            const fetchList = async (url) => {
                clearTimeout(debounceTimer);
                setListControlsLoading(true);
                setTableSkeletonLoading(wrapper, true);
                const requestId = ++fetchRequestId;

                if (fetchController) {
                    fetchController.abort();
                }

                const controller = new AbortController();
                fetchController = controller;

                closeOpenDropdowns();
                try {
                    const response = await fetch(url, {
                        headers: { 'X-Requested-With': 'XMLHttpRequest' },
                        signal: controller.signal,
                    });

                    if (!response.ok) {
                        return;
                    }

                    const html = await response.text();
                    if (requestId !== fetchRequestId) {
                        return;
                    }

                    syncListNavigationState(url);
                    await replaceWrapper(html, url);

                } catch (error) {
                    if (error && error.name === 'AbortError') {
                        return;
                    }
                    console.error('Error cargando el listado:', error);
                } finally {
                    if (fetchController === controller) {
                        fetchController = null;
                        setTableSkeletonLoading(wrapper, false);
                        setListControlsLoading(false);
                    }
                }
            };

            const updateSearchClearVisibility = () => {
                if (!searchInput || !searchClearBtn) {
                    return;
                }
                const value = String(searchInput.value || '').trim();
                searchClearBtn.style.display = value === '' ? 'none' : 'flex';
            };

            const handleSubmit = (event) => {
                event.preventDefault();
                fetchList(buildUrl());
            };

            const handleSearchInput = () => {
                updateSearchClearVisibility();
                clearTimeout(debounceTimer);
                debounceTimer = setTimeout(() => {
                    fetchList(buildUrl());
                }, 350);
            };

            const handleFilterChange = () => {
                clearTimeout(debounceTimer);
                debounceTimer = setTimeout(() => {
                    fetchList(buildUrl());
                }, 150);
            };

            const handleClear = (event) => {
                event.preventDefault();
                fetchList(event.currentTarget.href);
            };

            const handleSearchClear = (event) => {
                event.preventDefault();
                if (!form) {
                    return;
                }
                const q = form.querySelector('[name="q"]');
                if (q) {
                    q.value = '';
                }
                updateSearchClearVisibility();
                fetchList(buildUrl());
            };

            const attachPaginationLinks = () => {
                if (!wrapper) {
                    return;
                }
                wrapper.querySelectorAll('nav a[href]').forEach((link) => {
                    const href = link.getAttribute('href');
                    if (!href || href === 'javascript:;' || href.startsWith('#')) {
                        return;
                    }
                    link.addEventListener('click', (event) => {
                        event.preventDefault();
                        fetchList(event.currentTarget.href);
                    });
                });
            };

            const init = () => {
                form = getForm();
                wrapper = getWrapper();
                if (!form || !wrapper) {
                    return;
                }

                restoreIcons();
                initDropdowns();
                if (window.initLitepickers && typeof window.initLitepickers === 'function') {
                    window.initLitepickers(document);
                }
                initTomSelectFilters();
                closeLocalDropdowns();
                searchInput = getSearchInput();
                searchClearBtn = form.querySelector('[data-list-clear-search]');
                initSortHeaders();

                form.removeEventListener('submit', handleSubmit);
                form.addEventListener('submit', handleSubmit);

                if (searchInput) {
                    searchInput.removeEventListener('input', handleSearchInput);
                    searchInput.addEventListener('input', handleSearchInput);
                }

                form.querySelectorAll('select:not(.tom-select), input[type="text"]:not([name="q"]):not(.datepicker), input[type="checkbox"][name="pro_interno"]').forEach((filter) => {
                    filter.removeEventListener('change', handleFilterChange);
                    filter.addEventListener('change', handleFilterChange);
                });

                form.querySelectorAll('input.datepicker').forEach((dateInput) => {
                    dateInput.removeEventListener('change', handleFilterChange);
                    dateInput.addEventListener('change', handleFilterChange);
                    if (dateInput.__litepicker && typeof dateInput.__litepicker.on === 'function') {
                        dateInput.__litepicker.on('selected', handleFilterChange);
                    }
                });

                const clearBtn = form.querySelector('[data-list-clear]');
                if (clearBtn) {
                    clearBtn.removeEventListener('click', handleClear);
                    clearBtn.addEventListener('click', handleClear);
                }

                const clearSearchBtn = form.querySelector('[data-list-clear-search]');
                if (clearSearchBtn) {
                    clearSearchBtn.removeEventListener('click', handleSearchClear);
                    clearSearchBtn.addEventListener('click', handleSearchClear);
                }

                updateSearchClearVisibility();

                const pageSizeElement = getPageSizeElement();
                if (pageSizeElement) {
                    pageSizeElement.removeEventListener('change', handlePageSizeChange);
                    pageSizeElement.addEventListener('change', handlePageSizeChange);
                }

                attachPaginationLinks();
            };

            const handlePageSizeChange = () => {
                fetchList(buildUrl());
            };

            window.ERPListRefresh = () => {
                if (!form || !wrapper) {
                    init();
                }
                if (!form || !wrapper) {
                    return;
                }
                fetchList(buildUrl());
            };

            window.addEventListener('popstate', () => {
                if (form && wrapper) {
                    fetchList(window.location.href);
                }
            });

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', init, { once: true });
            } else {
                init();
            }
        })();
    </script>
@endsection
