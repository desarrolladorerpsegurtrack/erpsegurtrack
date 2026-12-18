@extends('dashboard.overview-1')

@section('title', $title ?? 'Instalación de nuevo accesorio en unidad existente')
@section('header', $title ?? 'Instalación de nuevo accesorio en unidad existente')

@section('breadcrumb')
    <nav aria-label="breadcrumb" class="flex hidden flex-1 xl:block">
        <ol class="flex items-center text-theme-1">
            <li><a href="{{ route('home') }}">Inicio</a></li>
            <li class="relative ml-5 pl-0.5 before:content-[''] before:w-[14px] before:h-[14px] before:bg-chevron-black before:transform before:rotate-[-90deg] before:bg-[length:100%] before:-ml-[1.125rem] before:absolute before:my-auto before:inset-y-0 text-slate-600 cursor-text">
                <span>{{ $title ?? 'Instalación de nuevo accesorio en unidad existente' }}</span>
            </li>
        </ol>
    </nav>
@endsection

@section('content')
    @php
        $operationData = $operationData ?? [];
        $location = is_array($operationData['location'] ?? null) ? $operationData['location'] : [];
        $legacyVehicleProgramming = is_array($operationData['vehicle_programming'] ?? null)
            ? $operationData['vehicle_programming']
            : [];
        $legacySelectedItems = collect(old('selected_items', $selectedItems ?? []))
            ->map(fn ($id) => (string) $id)
            ->all();
        $assignmentRows = old('assignments', $assignmentRows ?? []);
        $assignmentRows = collect(is_array($assignmentRows) ? $assignmentRows : [])
            ->filter(fn ($assignment) => is_array($assignment))
            ->map(fn ($assignment) => [
                'vehicle_plate' => (string) ($assignment['vehicle_plate'] ?? ''),
                'ready' => is_scalar($assignment['ready'] ?? null)
                    && filter_var($assignment['ready'], FILTER_VALIDATE_BOOLEAN),
                'selected_items' => collect(is_array($assignment['selected_items'] ?? null) ? $assignment['selected_items'] : [])
                    ->map(fn ($id) => (string) $id)
                    ->all(),
                'vehicle_programming' => is_array($assignment['vehicle_programming'] ?? null)
                    ? $assignment['vehicle_programming']
                    : [],
            ])
            ->values()
            ->all();
        if ($assignmentRows === []) {
            $assignmentRows = [[
                'vehicle_plate' => (string) old('vehicle_plate', $operationData['vehicle_plate'] ?? ''),
                'ready' => is_scalar(old('ready', $operationData['ready'] ?? false))
                    && filter_var(old('ready', $operationData['ready'] ?? false), FILTER_VALIDATE_BOOLEAN),
                'selected_items' => $legacySelectedItems,
                'vehicle_programming' => $legacyVehicleProgramming,
            ]];
        }
        $firstAssignment = $assignmentRows[0];
        $vehicleProgramming = $firstAssignment['vehicle_programming'];
        $selectedContactId = (string) old(
            'referencia_cliente.contacto_idcontacto',
            $location['contacto_idcontacto'] ?? ($ticketContactId ?? '')
        );
        $selectedContact = collect($contactosCliente ?? [])
            ->first(fn ($contact) => (string) data_get($contact, 'id', '') === $selectedContactId);
        $selectedContactLabel = data_get(
            $selectedContact,
            'label',
            $selectedContactId !== '' ? 'Contacto seleccionado' : 'Sin contacto seleccionado'
        );
        $selectedItems = collect($assignmentRows)
            ->flatMap(fn ($assignment) => $assignment['selected_items'])
            ->unique()
            ->values()
            ->all();
        $customer = $customer ?? null;
        $itemGroups = [
            'plan' => ['label' => 'Planes', 'items' => collect($plans ?? [])],
            'servicio' => ['label' => 'Servicios', 'items' => collect($services ?? [])],
            'sensor' => ['label' => 'Sensores', 'items' => collect($sensors ?? [])],
            'accesorio' => ['label' => 'Accesorios', 'items' => collect($accessories ?? [])],
        ];
        $availableItems = collect($itemGroups)->flatMap(fn ($group) => $group['items'])
            ->unique('iddetalleCotizacion');
        $categoryCount = collect($itemGroups)->filter(fn ($group) => $group['items']->isNotEmpty())->count();
        $tableMinWidth = 688 + ($categoryCount * 320);
        $canAddAssignmentRow = collect(['servicio', 'sensor', 'accesorio'])
            ->contains(fn ($category) => $itemGroups[$category]['items']->isNotEmpty());
        $firstVehiclePlatform = collect($existingVehicles ?? [])
            ->first(fn ($vehicle) => (string) $vehicle->placa === (string) $firstAssignment['vehicle_plate'])
            ->plataforma ?? '';
        $fechaInicioPorDefecto = \Carbon\Carbon::tomorrow()->setTime(8, 0)->format('Y-m-d\TH:i');
        $fechaFinPorDefecto = \Carbon\Carbon::tomorrow()->setTime(23, 59)->format('Y-m-d\TH:i');
        $quoteDate = data_get($customer, 'fechaEmision') ?? data_get($customer, 'fechaHoraEmision');
        $mapConfigured = collect([
            'fecha_inicio',
            'fecha_fin',
            'ubicacion',
            'latitud',
            'longitud',
            'contacto_idcontacto',
        ])->contains(fn ($field) => trim((string) ($vehicleProgramming[$field] ?? '')) !== '');
        $availableItemsForJs = collect($itemGroups)->map(fn ($group) => $group['items']->map(fn ($item) => [
            'id' => (string) $item->assignment_key,
            'label' => (string) $item->producto,
            'quantity' => 1,
            'period' => $group['label'] === 'Planes'
                ? \App\Support\ServicePeriod::label($item->periodo ?? null)
                : '',
            'platform' => trim((string) ($item->plataforma ?? '')),
        ])->values())->all();
    @endphp

    <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
        <h1 class="inline-flex min-w-0 flex-1 items-center gap-2 rounded-sm pr-2 text-2xl font-semibold text-slate-900">
            <span class="h-5 w-1.5 shrink-0 rounded-full bg-danger" aria-hidden="true"></span>
            <span class="truncate">{{ $title ?? 'Instalación de nuevo accesorio en unidad existente' }}</span>
        </h1>
        <span class="inline-flex shrink-0 items-center rounded-full border border-danger bg-danger px-2.5 py-1 text-xs font-medium text-white"
            aria-label="Paso {{ $currentStep }} de {{ $totalSteps }}">
            Fase {{ $currentStep }} de {{ $totalSteps }}
        </span>
        @include('vistas._reader_mode_action')
    </div>

    @if($readerMode ?? false)
        <fieldset disabled class="contents">
    @endif

    @if(session('error'))
        <div class="mb-4 rounded-md border border-danger/20 bg-danger/10 px-4 py-3 text-sm text-danger" role="alert">
            {{ session('error') }}
        </div>
    @endif

    <div class="box box--stacked grid grid-cols-12">
        <div class="col-span-12 box min-w-0 max-w-full p-5">
    @if(($accessoryInstallationPendingCount ?? 0) > 0 && count($allAssignmentRows ?? []) > count($assignmentRows ?? []))
        <div class="mb-4 rounded-lg border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-800" role="status">
            Los vehículos ya finalizados quedan guardados. Completa las filas pendientes de este lote para continuar.
        </div>
    @endif
            <h2 class="mb-3 flex items-center gap-2 border-b pb-2 text-base font-semibold text-slate-800">
                <i data-lucide="file-text" class="h-4 w-4 shrink-0 text-slate-500" aria-hidden="true"></i>
                Información de la Cotización
            </h2>
            @if(collect($cotizaciones ?? [])->isNotEmpty())
                @php
                    $clienteDocumento = preg_replace('/\D/', '', (string) data_get($customer, 'cliente_idcliente', ''));
                    $clienteTipo = strlen((string) $clienteDocumento) === 8
                        ? 'DNI'
                        : (strlen((string) $clienteDocumento) > 8 ? 'RUC' : 'Documento');
                @endphp
                <div class="mb-4 overflow-x-auto">
                    <div class="grid items-stretch gap-4" style="min-width: 640px; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);">
                        <section class="min-w-0" style="padding: 18px 20px; border: 2px solid #93c5fd; border-radius: 12px; background-color: #eff6ff;">
                            <h3 class="mb-4 flex items-center gap-3 text-lg font-bold text-slate-900">
                                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full" style="background-color: #dbeafe; color: #2563eb;">
                                    <i data-lucide="user" class="h-5 w-5" aria-hidden="true"></i>
                                </span>
                                Datos del Cliente
                            </h3>
                            <div class="space-y-2 text-sm text-slate-800">
                                <div class="mb-2 break-words"><strong class="font-semibold text-slate-900">Fecha Emisión:</strong> @include('vistas._copyable_value', ['value' => $quoteDate ? \Carbon\Carbon::parse($quoteDate)->format('d/m/Y H:i') : '-', 'label' => 'fecha de emisión'])</div>
                                <div class="mb-2 break-words"><strong class="font-semibold text-slate-900">{{ $clienteTipo }}:</strong> @include('vistas._copyable_value', ['value' => data_get($customer, 'cliente_idcliente', '-'), 'label' => $clienteTipo])</div>
                                <div class="mb-2 break-words"><strong class="font-semibold text-slate-900">Cliente:</strong> @include('vistas._copyable_value', ['value' => $customer->razonSocial ?? $customer->nombreComercial ?? $customer->cliente_label ?? '-', 'label' => 'cliente'])</div>
                                <div class="mb-2 break-words"><strong class="font-semibold text-slate-900">Correo:</strong> @include('vistas._copyable_value', ['value' => $customer->correo ?? $customer->cliente_correo ?? 'No tiene correo', 'label' => 'correo'])</div>
                                <div class="mb-2 break-words"><strong class="font-semibold text-slate-900">Teléfono:</strong> @include('vistas._copyable_value', ['value' => $customer->telefono ?? $customer->cliente_telefono ?? 'No tiene teléfono', 'label' => 'teléfono'])</div>
                                <div class="mb-2 break-words"><strong class="font-semibold text-slate-900">Dirección:</strong> @include('vistas._copyable_value', ['value' => $customer->direccion ?? $customer->cliente_direccion ?? 'No tiene dirección', 'label' => 'dirección'])</div>
                                <div class="mb-2 break-words"><strong class="font-semibold text-slate-900">Grupo Cliente:</strong> @include('vistas._copyable_value', ['value' => $customer->grupo_cliente_label ?? 'No tiene grupo', 'label' => 'grupo de cliente'])</div>
                            </div>
                        </section>

                        <section class="min-w-0" style="padding: 16px 20px; border: 2px solid #fde68a; border-radius: 12px; background-color: #fffbeb;">
                            <h3 class="mb-4 flex items-center gap-3 text-base font-bold text-slate-900">
                                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full" style="background-color: #fef3c7; color: #d97706;">
                                    <i data-lucide="message-circle" class="h-5 w-5" aria-hidden="true"></i>
                                </span>
                                Comentarios de la Cotización
                            </h3>
                            @if(trim((string) ($customer->comentario ?? '')) !== '')
                                <p class="m-0 whitespace-pre-line text-sm text-slate-700">{{ $customer->comentario }}</p>
                            @else
                                <p class="m-0 text-sm text-slate-600">No hay comentarios.</p>
                            @endif
                        </section>

                        <section class="min-w-0" style="padding: 16px 20px; border: 2px solid #fca5a5; border-radius: 12px; background-color: #fef2f2;">
                            <h3 class="mb-3 flex items-center gap-3 text-base font-bold text-slate-900">
                                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full" style="background-color: #fee2e2; color: #dc2626;">
                                    <i data-lucide="package" class="h-5 w-5" aria-hidden="true"></i>
                                </span>
                                Planes, Servicios, Sensores y Accesorios Disponibles
                            </h3>
                            @if($availableItems->isNotEmpty())
                                <ul class="space-y-1 pl-8 text-sm text-slate-700">
                                    @foreach($itemGroups as $group)
                                        @foreach($group['items']->unique('iddetalleCotizacion') as $item)
                                            <li class="mb-2 list-disc marker:text-red-600 break-words">
                                                <strong>{{ (int) $item->cantidad }}x</strong> {{ $item->producto }} ({{ $group['label'] }})
                                            </li>
                                        @endforeach
                                    @endforeach
                                </ul>
                                <p class="mt-3 text-sm font-medium text-danger">Selecciona los elementos que se instalarán en la unidad.</p>
                            @else
                                <p class="m-0 text-sm text-slate-600">No hay elementos disponibles para instalar.</p>
                            @endif
                        </section>

                        <section class="min-w-0" style="padding: 2px;">
                            <h3 class="mb-2 flex items-center gap-3 text-base font-bold text-slate-900">
                                <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full" style="background-color: #334155; color: #ffffff;">
                                    <i data-lucide="bookmark" class="h-4 w-4" aria-hidden="true"></i>
                                </span>
                                Referencia del cliente
                            </h3>
                            <p class="mb-2 text-xs text-slate-500">El contacto general es obligatorio y se usa como referencia para la gestión.</p>
                            <div data-ticket-reference class="space-y-2">
                                <div class="mb-2 grid grid-cols-2 gap-2">
                                    <label class="block text-xs font-medium text-slate-600">
                                        Fecha y hora de inicio (general)
                                        <input form="asignacion-form" type="datetime-local" name="referencia_cliente[fecha_inicio]"
                                            value="{{ old('referencia_cliente.fecha_inicio', $location['fecha_inicio'] ?? $fechaInicioPorDefecto) }}"
                                            class="form-control mt-1 w-full rounded-lg border border-slate-300 px-2 py-2 text-xs text-slate-900">
                                    </label>
                                    <label class="block text-xs font-medium text-slate-600">
                                        Fecha y hora de fin (general)
                                        <input form="asignacion-form" type="datetime-local" name="referencia_cliente[fecha_fin]"
                                            value="{{ old('referencia_cliente.fecha_fin', $location['fecha_fin'] ?? $fechaFinPorDefecto) }}"
                                            class="form-control mt-1 w-full rounded-lg border border-slate-300 px-2 py-2 text-xs text-slate-900">
                                    </label>
                                </div>
                                <label class="block text-xs font-medium text-slate-600">
                                    Ubicación general
                                    <span class="ticket-reference-location-search mt-1">
                                        <input form="asignacion-form" type="search" maxlength="200" name="referencia_cliente[ubicacion]"
                                            value="{{ old('referencia_cliente.ubicacion', $location['ubicacion'] ?? '') }}"
                                            placeholder="Busca una dirección" autocomplete="off"
                                            data-reference-location-search
                                            class="form-control min-w-0 flex-1 rounded-lg border border-slate-300 px-2 py-2 text-xs text-slate-900">
                                        <button type="button" data-reference-location-search-button
                                            class="shrink-0 rounded-lg bg-danger px-3 py-2 text-xs font-semibold text-white">
                                            Buscar
                                        </button>
                                        <input form="asignacion-form" type="hidden" name="referencia_cliente[latitud]"
                                            value="{{ old('referencia_cliente.latitud', $location['latitud'] ?? '') }}"
                                            data-reference-latitude>
                                        <input form="asignacion-form" type="hidden" name="referencia_cliente[longitud]"
                                            value="{{ old('referencia_cliente.longitud', $location['longitud'] ?? '') }}"
                                            data-reference-longitude>
                                        <input form="asignacion-form" type="hidden" id="contacto_idcontacto"
                                            name="referencia_cliente[contacto_idcontacto]"
                                            value="{{ $selectedContactId }}">
                                    </span>
                                    <span class="ticket-reference-search-results" data-reference-location-results hidden></span>
                                    <span class="mt-1 block text-[11px] font-normal text-slate-500" data-reference-location-message>
                                        Escribe una dirección para ver sugerencias o selecciona un punto del mapa.
                                    </span>
                                </label>
                                <div class="ticket-reference-map" data-reference-map aria-label="Mapa para seleccionar ubicación"></div>
                            </div>
                        </section>
                    </div>
                </div>
            @endif

            <div class="mb-4 flex flex-col gap-2 border-b pb-2 md:flex-row md:items-center md:justify-between">
                <div class="flex flex-wrap items-center gap-3">
                    <h2 class="flex items-center gap-2 text-base font-semibold text-slate-800">
                        <i data-lucide="car-front" class="h-4 w-4 shrink-0 text-slate-500" aria-hidden="true"></i>
                        Asignación por Equipo
                    </h2>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" id="abrir-modal-contacto"
                        class="inline-flex items-center justify-center rounded-md border px-4 py-2 text-sm font-semibold text-white transition"
                        style="background-color: #334155;"
                        @disabled(empty($clienteId ?? null) || ($readerMode ?? false))>
                        <i data-lucide="contact" class="mr-1 h-4 w-4" aria-hidden="true"></i>
                        <span>Contacto general *</span>
                    </button>
                    <span id="contacto-seleccionado-label" class="text-sm font-semibold text-slate-900">{{ $selectedContactLabel }}</span>
                </div>
                <button type="button" data-add-assignment-row
                    @disabled(!$canAddAssignmentRow || ($readerMode ?? false))
                    class="inline-flex items-center justify-center rounded-md border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 transition hover:bg-slate-100 md:ml-auto disabled:cursor-not-allowed disabled:opacity-50 md:ml-auto">
                    <i data-lucide="plus" class="mr-1 h-3.5 w-3.5" aria-hidden="true"></i>
                    Agregar
                </button>
            </div>

            <form id="asignacion-form" method="POST" action="{{ $advanceUrl ?? '#' }}">
                @csrf
                <div id="form-validation-error" class="hidden mb-4 rounded-md border border-danger/20 bg-danger/10 px-4 py-3 text-sm text-danger"></div>
                <div class="mb-6 w-full min-w-0 max-w-full overflow-hidden rounded-3xl border border-slate-300 bg-slate-50 shadow-sm">
                    <div class="assignment-table-scroll w-full min-w-0 max-w-full overflow-x-auto overscroll-x-contain">
                        <table class="min-w-full table-fixed text-left text-sm text-slate-600" style="width: 100%; min-width: {{ $tableMinWidth }}px;">
                            <thead class="bg-slate-200 text-xs uppercase tracking-[0.16em] text-slate-700">
                                <tr>
                                    <th class="whitespace-nowrap px-2 py-3 text-center" style="width: 64px;">
                                        <input type="checkbox" data-assignment-ready-toggle
                                            class="h-7 w-7" style="width: 28px !important; height: 28px !important; min-width: 28px !important; min-height: 28px !important; color: #c71010 !important; accent-color: #c71010 !important; border: 2px solid #c71010 !important;"
                                            aria-label="Marcar o desmarcar todas las filas como listas"
                                            @disabled($readerMode ?? false)>
                                    </th>
                                    <th class="whitespace-nowrap px-4 py-3 text-center" style="width: 72px;">Mapa</th>
                                    <th class="whitespace-nowrap px-4 py-3" style="width: 220px;">Placa / Vehículo</th>
                                    <th class="whitespace-nowrap px-4 py-3" style="width: 220px;">Plataforma</th>
                                    @foreach($itemGroups as $group)
                                        @if($group['items']->isNotEmpty())
                                            <th class="whitespace-nowrap px-4 py-3" style="width: 320px;">{{ $group['label'] }}</th>
                                        @endif
                                    @endforeach
                                    <th class="whitespace-nowrap px-3 py-3 text-center" style="width: 112px;">Quitar</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr class="border-t border-slate-300 bg-white" data-assignment-row data-row-index="0">
                                    <td class="px-2 py-4 text-center">
                                        <input type="checkbox" name="assignments[0][ready]" value="1" data-assignment-ready
                                            @checked($firstAssignment['ready'])
                                            class="h-7 w-7" style="width: 28px !important; height: 28px !important; min-width: 28px !important; min-height: 28px !important; color: #c71010 !important; accent-color: #c71010 !important; border: 2px solid #c71010 !important;"
                                            aria-label="Marcar esta fila como lista para continuar"
                                            @disabled($readerMode ?? false)>
                                    </td>
                                    <td class="px-4 py-4 text-center align-middle">
                                        <button type="button" data-accessory-map-open
                                            class="inline-flex flex-col items-center justify-center gap-1 rounded-md border border-slate-300 p-2 text-slate-600 transition hover:bg-slate-100 {{ $mapConfigured ? 'is-configured' : '' }}"
                                            title="Configurar ubicación de instalación" aria-label="Configurar ubicación de instalación">
                                            <i data-lucide="map-pin" class="h-4 w-4" aria-hidden="true"></i>
                                            <span class="text-[10px] leading-none" data-accessory-map-status>{{ $mapConfigured ? 'Configurado' : 'Configurar' }}</span>
                                        </button>
                                        @foreach(['fecha_inicio', 'fecha_fin', 'ubicacion', 'latitud', 'longitud', 'contacto_idcontacto'] as $programmingField)
                                            <input form="asignacion-form" type="hidden"
                                                name="assignments[0][vehicle_programming][{{ $programmingField }}]"
                                                value="{{ old('assignments.0.vehicle_programming.' . $programmingField, $vehicleProgramming[$programmingField] ?? '') }}"
                                                data-vehicle-programming-field="{{ $programmingField }}">
                                        @endforeach
                                        <input form="asignacion-form" type="hidden"
                                            name="assignments[0][vehicle_programming][contacto_especifico]"
                                            value="{{ old('assignments.0.vehicle_programming.contacto_especifico', $vehicleProgramming['contacto_especifico'] ?? '0') }}"
                                            data-vehicle-programming-field="contacto_especifico">
                                        @foreach($firstAssignment['selected_items'] as $selectedItemId)
                                            <input type="hidden" name="assignments[0][selected_items][]"
                                                value="{{ $selectedItemId }}" data-selected-item>
                                        @endforeach
                                    </td>
                                    <td class="px-4 py-4 align-middle">
                                        <select name="assignments[0][vehicle_plate]" required data-vehicle-plate
                                            class="placa-select w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-primary focus:ring-1 focus:ring-primary">
                                            <option value="">Selecciona placa</option>
                                            @foreach($existingVehicles as $vehicle)
                                                <option value="{{ $vehicle->placa }}"
                                                    data-platform="{{ $vehicle->plataforma ?? '' }}"
                                                    @selected((string) old('assignments.0.vehicle_plate', $firstAssignment['vehicle_plate']) === (string) $vehicle->placa)>
                                                    {{ $vehicle->placa }}
                                                </option>
                                            @endforeach
                                        </select>
                                        @if($existingVehicles->isEmpty())
                                            <p class="mt-2 text-xs text-danger">No hay vehículos existentes asociados al cliente de esta cotización.</p>
                                        @endif
                                    </td>
                                    <td class="px-4 py-4 align-top">
                                        <ul class="platform-summary m-0 w-full list-none space-y-1 p-0 text-xs text-slate-700"
                                            aria-live="polite" data-accessory-platform-summary>
                                            <li class="{{ $firstVehiclePlatform !== '' ? 'font-bold' : 'text-slate-500' }}">
                                                {{ $firstVehiclePlatform !== '' ? $firstVehiclePlatform : 'Sin plataforma' }}
                                            </li>
                                        </ul>
                                    </td>
                                    @foreach($itemGroups as $category => $group)
                                        @if($group['items']->isNotEmpty())
                                            <td class="px-4 py-4 align-top">
                                                <ul class="m-0 flex w-full list-none flex-col gap-2 p-0 text-xs text-slate-700" aria-live="polite" data-accessory-summary="{{ $category }}">
                                                    <li class="text-slate-500">Sin elementos seleccionados</li>
                                                </ul>
                                                <button type="button"
                                                    class="mt-2 inline-flex items-center justify-center rounded-md border border-slate-300 bg-slate-100 px-3 py-1.5 text-xs font-medium text-slate-600 shadow-sm transition hover:bg-slate-200"
                                                    data-accessory-add="{{ $category }}" data-category-label="{{ $group['label'] }}">
                                                    <i data-lucide="plus" class="mr-1 h-3.5 w-3.5 text-slate-500"></i>
                                                    Agregar
                                                </button>
                                            </td>
                                        @endif
                                    @endforeach
                                    <td class="px-3 py-4 text-center align-middle">
                                        <button type="button" data-remove-assignment-row disabled
                                            class="inline-flex items-center justify-center gap-1 rounded-md border border-red-200 bg-white px-2.5 py-1.5 text-xs font-medium text-red-700 transition hover:bg-red-50 disabled:cursor-not-allowed disabled:opacity-40"
                                            aria-label="Quitar esta fila">
                                            <i data-lucide="trash-2" class="h-3.5 w-3.5" aria-hidden="true"></i>
                                            Quitar
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="mb-6">
                    <label for="comentario" class="mb-2 inline-block font-medium text-slate-600">Comentario / Observaciones *</label>
                    <textarea id="comentario" required maxlength="300" name="comentario" rows="3"
                        class="form-control w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900"
                        placeholder="Añade un comentario sobre esta gestión...">{{ old('comentario', $operationData['comment'] ?? '') }}</textarea>
                    @error('comentario')
                        <span class="mt-1 block text-xs text-danger">{{ $message }}</span>
                    @enderror
                </div>
                <div class="flex flex-wrap items-center justify-end gap-3">
                    @include('vistas._actions')
                </div>
            </form>
        </div>
    </div>

    <div id="modalAccessoryItems" class="fixed inset-0 hidden items-center justify-center px-4 py-6 backdrop-blur-sm"
        role="dialog" aria-modal="true" aria-labelledby="modalAccessoryItemsTitle"
        style="position: fixed !important; inset: 0 !important; width: 100vw !important; height: 100vh !important; z-index: 2147483647 !important; background-color: rgba(0, 0, 0, 0.82) !important;">
        <div class="w-full overflow-hidden rounded-lg border-t-4 border-red-600 bg-white shadow-2xl ring-1 ring-slate-900/10"
            style="max-width: 500px; max-height: calc(100vh - 3rem); position: relative; z-index: 2147483647 !important;">
            <div class="flex items-start justify-between border-b border-slate-200 bg-gradient-to-r from-slate-50 to-white px-6 py-4">
                <div>
                    <h2 id="modalAccessoryItemsTitle" class="text-lg font-semibold text-slate-900">Agregar elemento</h2>
                    <p id="modalAccessoryItemsDescription" class="mt-1 text-xs text-slate-600">Selecciona elementos para este vehículo.</p>
                </div>
                <button type="button" data-accessory-modal-close
                    class="ml-auto flex-shrink-0 rounded-lg border-0 bg-white px-3 py-1.5 text-sm font-semibold text-slate-700 shadow-sm transition duration-200 hover:bg-slate-100 hover:text-red-600">
                    <i data-lucide="x" class="h-4 w-4"></i>
                </button>
            </div>
            <div class="bg-white p-5">
                <div class="flex max-h-64 flex-col gap-3 overflow-y-auto pr-2" id="accessoryItemsList"></div>
            </div>
            <div class="flex items-center justify-end gap-3 border-t border-slate-200 bg-slate-50 px-6 py-4">
                <button type="button" data-accessory-modal-close
                    class="rounded-md border border-slate-300 bg-white px-4 py-2 text-xs font-medium text-slate-700 shadow-sm transition duration-200 hover:bg-slate-100">
                    Cancelar
                </button>
                <button type="button" data-accessory-modal-save
                    class="rounded-md border-0 bg-danger px-4 py-2 text-xs font-semibold text-white shadow-sm transition duration-200">
                    Confirmar Selección
                </button>
            </div>
        </div>
    </div>

    <div id="modal-contacto-vista1" class="contacto-overlay"
        role="dialog" aria-modal="true" aria-labelledby="modal-contacto-title" aria-hidden="true">
        <div class="contacto-modal">
            <header class="contacto-header">
                <div>
                    <h2 id="modal-contacto-title">Seleccionar o crear contacto</h2>
                    <p id="modal-contacto-description">Elige un contacto existente o créalo sin salir del formulario.</p>
                </div>
                <button type="button" id="cerrar-modal-contacto" aria-label="Cerrar" class="contacto-close">&times;</button>
            </header>
            <div class="contacto-body">
                <section class="contacto-section contacto-left" aria-label="Contactos existentes">
                    <div class="contacto-section-heading">
                        <h3>Contactos <span id="contacto-count" class="contacto-count">0</span></h3>
                        <button type="button" id="contacto-quitar-seleccion" class="contacto-clear">Quitar selección</button>
                    </div>
                    <div class="contacto-search">
                        <i data-lucide="search" aria-hidden="true"></i>
                        <input id="contacto-buscar" type="search" placeholder="Buscar por nombre o número"
                            aria-label="Buscar contacto" class="contacto-input">
                    </div>
                    <div id="contacto-lista" class="contacto-list"></div>
                </section>
                <section class="contacto-section contacto-right" aria-label="Crear contacto rápido">
                    <div class="contacto-section-heading">
                        <h3>Datos del contacto</h3>
                        <span class="contacto-hint"><span class="contacto-required">*</span> Obligatorio</span>
                    </div>
                    <form id="contacto-crear-form" class="contacto-form">
                        <div class="contacto-fields">
                            <fieldset>
                                <legend>Datos del contacto</legend>
                                <div class="contacto-grid">
                                    <div class="contacto-field contacto-full">
                                        <label for="contacto-tipo">Tipo de contacto <span class="contacto-required">*</span></label>
                                        <div id="contacto-type-picker" class="contacto-type-picker">
                                            <button type="button" id="contacto-type-trigger" class="contacto-input contacto-type-trigger"
                                                aria-haspopup="listbox" aria-expanded="false" aria-controls="contacto-type-options">
                                                <span id="contacto-type-value">Selecciona tipo</span>
                                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                                    <path d="m6 9 6 6 6-6"></path>
                                                </svg>
                                            </button>
                                            <select id="contacto-tipo" name="tipoContacto_idtipoContacto" class="contacto-type-native" tabindex="-1" aria-hidden="true">
                                                <option value="">Selecciona tipo</option>
                                                @foreach($contactoTipos ?? [] as $tipo)
                                                    <option value="{{ $tipo['id'] }}">{{ $tipo['label'] }}</option>
                                                @endforeach
                                            </select>
                                            <div id="contacto-type-options" class="contacto-type-options" role="listbox" aria-label="Tipo de contacto"></div>
                                        </div>
                                    </div>
                                    <div class="contacto-field">
                                        <label for="contacto-nombre">Nombre y apellido <span class="contacto-required">*</span><span class="contacto-hint">mín. 5 caracteres</span></label>
                                        <input id="contacto-nombre" name="nombreApellido" type="text" minlength="5" maxlength="100" required class="contacto-input">
                                    </div>
                                    <div class="contacto-field">
                                        <label for="contacto-cargo">Cargo</label>
                                        <input id="contacto-cargo" name="cargo" type="text" minlength="2" maxlength="50" class="contacto-input">
                                    </div>
                                </div>
                            </fieldset>
                            <fieldset>
                                <legend>Correo electrónico</legend>
                                <div class="contacto-grid">
                                    <div class="contacto-field">
                                        <label for="contacto-correo">Correo <span class="contacto-required">*</span></label>
                                        <input id="contacto-correo" name="correo" type="email" maxlength="100" required placeholder="nombre@empresa.com" class="contacto-input">
                                    </div>
                                    <div class="contacto-field">
                                        <label for="contacto-correo2">Correo alterno</label>
                                        <input id="contacto-correo2" name="correo2" type="email" maxlength="100" class="contacto-input">
                                    </div>
                                </div>
                            </fieldset>
                            <fieldset>
                                <legend>Teléfono</legend>
                                <div class="contacto-grid">
                                    <div class="contacto-field">
                                        <label for="contacto-numero">Número <span class="contacto-required">*</span><span class="contacto-hint">9 dígitos</span></label>
                                        <input id="contacto-numero" name="numero" type="tel" inputmode="numeric" pattern="[0-9]{9}" minlength="9" maxlength="9" required placeholder="999 999 999" class="contacto-input">
                                    </div>
                                    <div class="contacto-field">
                                        <label for="contacto-numero2">Número alterno</label>
                                        <input id="contacto-numero2" name="numero2" type="tel" inputmode="numeric" pattern="[0-9]{9}" minlength="9" maxlength="9" class="contacto-input">
                                    </div>
                                </div>
                            </fieldset>
                        </div>
                        <p id="contacto-feedback" class="contacto-feedback" role="status" aria-live="polite"></p>
                        <footer class="contacto-footer">
                            <button type="button" id="cancelar-modal-contacto" class="contacto-btn">Cancelar</button>
                            <button type="submit" id="guardar-contacto-vista1" class="contacto-btn contacto-btn-primary">Guardar contacto</button>
                        </footer>
                    </form>
                </section>
            </div>
        </div>
    </div>

    <div id="modal-programacion-vehiculo" class="vehicle-programming-modal"
        data-default-start="{{ $fechaInicioPorDefecto }}" data-default-end="{{ $fechaFinPorDefecto }}"
        role="dialog" aria-modal="true" aria-labelledby="modal-programacion-vehiculo-title" aria-hidden="true">
        <section class="vehicle-programming-card">
            <header class="vehicle-programming-header">
                <div>
                    <h2 id="modal-programacion-vehiculo-title">Programación del vehículo</h2>
                    <p data-vehicle-programming-description></p>
                </div>
                <button type="button" aria-label="Cerrar" data-vehicle-programming-close>&times;</button>
            </header>
            <div class="vehicle-programming-body">
                <div class="vehicle-programming-columns">
                    <div class="vehicle-programming-contact">
                        <section class="vehicle-programming-section" aria-labelledby="vehicle-programming-contact-title">
                            <div class="vehicle-contact-toolbar">
                                <h3 id="vehicle-programming-contact-title">
                                    <i data-lucide="contact" aria-hidden="true"></i>
                                    Contacto
                                </h3>
                                <button type="button" data-vehicle-contact-create>+ Crear contacto</button>
                            </div>
                            <label class="vehicle-contact-search" aria-label="Buscar contacto">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                    <circle cx="11" cy="11" r="7"></circle>
                                    <path d="m20 20-4-4"></path>
                                </svg>
                                <input type="search" data-vehicle-contact-search placeholder="Buscar por nombre o número..." autocomplete="off">
                            </label>
                            <div class="vehicle-contact-count">
                                <span>Contactos <span class="vehicle-contact-count-badge" data-vehicle-contact-count>0</span></span>
                                <button type="button" class="vehicle-contact-clear" data-vehicle-contact-clear>Quitar selección</button>
                            </div>
                            <input type="hidden" data-vehicle-programming-value="contacto_idcontacto">
                            <div class="vehicle-contact-list" data-vehicle-contact-list></div>
                        </section>
                    </div>
                    <div class="vehicle-programming-schedule">
                        <section class="vehicle-programming-section" aria-labelledby="vehicle-programming-dates-title">
                            <h3 id="vehicle-programming-dates-title">
                                <i data-lucide="calendar-clock" aria-hidden="true"></i>
                                Fechas y horario
                            </h3>
                            <div class="vehicle-programming-dates-grid">
                                <label>
                                    Fecha y hora de Inicio
                                    <input type="datetime-local" data-vehicle-programming-value="fecha_inicio" class="form-control">
                                </label>
                                <label>
                                    Fecha y hora de fin
                                    <input type="datetime-local" data-vehicle-programming-value="fecha_fin" class="form-control">
                                </label>
                            </div>
                        </section>
                        <section class="vehicle-programming-section" aria-labelledby="vehicle-programming-location-title">
                            <h3 id="vehicle-programming-location-title">
                                <i data-lucide="map-pin" aria-hidden="true"></i>
                                Ubicación del vehículo
                            </h3>
                            <div data-ticket-reference class="space-y-2">
                                <label class="vehicle-location-label">
                                    Dirección o punto en el mapa
                                    <span class="ticket-reference-location-search mt-1">
                                        <input type="search" maxlength="200" placeholder="Busca una dirección" autocomplete="off"
                                            data-reference-location-search class="form-control">
                                        <button type="button" data-reference-location-search-button>Buscar</button>
                                        <input type="hidden" data-reference-latitude>
                                        <input type="hidden" data-reference-longitude>
                                    </span>
                                </label>
                                <span class="ticket-reference-search-results" data-reference-location-results hidden></span>
                                <span class="vehicle-location-message" data-reference-location-message>Selecciona una dirección sugerida o un punto del mapa.</span>
                                <div class="ticket-reference-map" data-reference-map aria-label="Mapa para seleccionar ubicación del vehículo"></div>
                            </div>
                        </section>
                    </div>
                </div>
            </div>
            <p class="vehicle-programming-error" data-vehicle-programming-error role="alert" hidden></p>
            <footer class="vehicle-programming-footer">
                <div class="vehicle-programming-footer-actions">
                    <button type="button" data-vehicle-programming-close>Cancelar</button>
                    <button type="button" data-vehicle-programming-save>Guardar</button>
                </div>
            </footer>
        </section>
    </div>

    @if($readerMode ?? false)
        </fieldset>
    @endif
@endsection

@push('styles')
    <style>
        button[data-accessory-map-open].is-configured {
            border-color: #86d7bd !important;
            background: #ecfdf5 !important;
            color: #067a55 !important;
        }
        button[data-accessory-map-open].is-configured:hover {
            border-color: #5fc6a5 !important;
            background: #d9f8ec !important;
        }
        .ticket-reference-location-search { display: flex; gap: 8px; }
        .ticket-reference-search-results {
            display: flex; max-height: 9rem; flex-direction: column; overflow-y: auto;
            border: 1px solid #cbd5e1; border-radius: .5rem; background: #fff;
        }
        .ticket-reference-search-results[hidden] { display: none; }
        .ticket-reference-search-result {
            padding: .5rem .6rem; border: 0; border-bottom: 1px solid #e2e8f0;
            background: #fff; text-align: left; font-size: .7rem;
        }
        .ticket-reference-search-result:hover { background: #f1f5f9; }
        .ticket-reference-map {
            height: 110px; overflow: hidden; border: 1px solid #cbd5e1;
            border-radius: .5rem; background: #f8fafc;
        }
        .assignment-table-scroll {
            overflow-x: auto !important; overflow-y: hidden; scrollbar-width: thin;
            -webkit-overflow-scrolling: touch;
        }
        .assignment-table-scroll::-webkit-scrollbar { height: 8px; }
        .assignment-table-scroll::-webkit-scrollbar-thumb {
            background: rgba(15, 23, 42, .3); border-radius: 9999px;
        }
        .assignment-table-scroll .tom-select.ts-wrapper {
            min-height: 38px !important;
            height: 38px !important;
        }
        .assignment-table-scroll .tom-select.ts-wrapper .ts-control {
            box-sizing: border-box !important;
            display: flex !important;
            min-width: 0 !important;
            min-height: 38px !important;
            height: 38px !important;
            padding: 1px 10px 0 !important;
            line-height: 1.2rem !important;
            align-items: flex-start !important;
            overflow: hidden !important;
        }
        .assignment-table-scroll .tom-select.ts-wrapper .ts-control .items,
        .assignment-table-scroll .tom-select.ts-wrapper .ts-control .item {
            box-sizing: border-box !important;
            display: flex !important;
            min-width: 0 !important;
            max-width: 100% !important;
            align-items: flex-start !important;
            line-height: 1.2rem !important;
            margin: 0 !important;
            padding: 0 !important;
            overflow: hidden !important;
            text-overflow: ellipsis !important;
            white-space: nowrap !important;
        }
        .tom-select.ts-wrapper .ts-dropdown,
        .assignment-table-dropdown {
            z-index: 99999 !important;
            max-height: none !important;
            overflow-y: visible !important;
            border-radius: .35rem;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, .1), 0 2px 4px -1px rgba(0, 0, 0, .06);
        }
        .tom-select.ts-wrapper .ts-dropdown .ts-dropdown-content { max-height: 145px !important; overflow-y: auto !important; }
        .tom-select.ts-wrapper .ts-dropdown .option:hover { background-color: #f1f5f9 !important; }
        .tom-select.ts-wrapper .ts-dropdown .option.active { background-color: #b91c1c !important; color: #fff !important; }
        #modalAccessoryItems {
            position: fixed !important;
            inset: 0 !important;
            z-index: 2147483647 !important;
            width: 100vw !important;
            height: 100vh !important;
            background-color: rgb(0 0 0 / 82%) !important;
        }
        #modalAccessoryItems.flex { display: flex !important; }
        #modalAccessoryItems.hidden { display: none !important; }
        #accessoryItemsList label {
            display: flex;
            align-items: center;
            gap: 1rem;
            padding: .75rem;
            border: 1px solid #e2e8f0;
            border-radius: .5rem;
            cursor: pointer;
            transition: background-color .2s;
        }
        #accessoryItemsList label:hover { background: #f8fafc; }
        #accessoryItemsList input[type="checkbox"] {
            width: 1rem;
            height: 1rem;
            flex: 0 0 auto;
            accent-color: #c71010;
        }
        .vehicle-programming-modal {
            position: fixed;
            inset: 0;
            z-index: 2147483647;
            display: none;
            align-items: center;
            justify-content: center;
            padding: 1.5rem;
            background: rgb(0 0 0 / 71%);
        }
        .vehicle-programming-modal.is-open { display: flex; }
        #modal-contacto-vista1 {
            position: fixed !important;
            inset: 0 !important;
            z-index: 2147483647 !important;
            display: none !important;
            align-items: center;
            justify-content: center;
            padding: 16px;
            background: rgb(0 0 0 / 71%);
            font: 14px/1.45 "Inter", "Segoe UI", system-ui, sans-serif;
            color: #172033;
        }
        #modal-contacto-vista1.is-open { display: flex !important; }
        #modal-contacto-vista1,
        #modal-contacto-vista1 *,
        #modal-contacto-vista1 *::before,
        #modal-contacto-vista1 *::after { box-sizing: border-box; }
        #modal-contacto-vista1 button,
        #modal-contacto-vista1 input,
        #modal-contacto-vista1 select { font: inherit; color: inherit; }
        #modal-contacto-vista1 .contacto-modal {
            display: flex;
            width: min(960px, 100%);
            max-height: min(720px, 100%);
            flex-direction: column;
            overflow: hidden;
            border: 1px solid #e1e5ea;
            border-radius: 16px;
            background: #fff;
            box-shadow: 0 24px 60px rgba(20, 28, 45, .18);
        }
        #modal-contacto-vista1.is-create-only .contacto-modal { width: min(620px, 100%); }
        #modal-contacto-vista1.is-create-only .contacto-body { display: block; overflow: auto; }
        #modal-contacto-vista1.is-create-only .contacto-left { display: none; }
        #modal-contacto-vista1.is-create-only .contacto-right { min-height: 0; }
        #modal-contacto-vista1 .contacto-header {
            display: flex;
            flex: none;
            align-items: flex-start;
            justify-content: space-between;
            gap: 16px;
            padding: 22px 26px 18px;
            border-bottom: 1px solid #dfe3e8;
        }
        #modal-contacto-vista1 .contacto-header h2 { margin: 0 0 4px; color: #172033; font-size: 19px; font-weight: 700; line-height: 1.25; }
        #modal-contacto-vista1 .contacto-header p { margin: 0; color: #667085; font-size: 13.5px; }
        #modal-contacto-vista1 .contacto-close { display: grid; width: 36px; height: 36px; flex: none; place-items: center; border: 1px solid #dfe3e8; border-radius: 9px; background: #fff; color: #64748b; cursor: pointer; font-size: 19px; }
        #modal-contacto-vista1 .contacto-body { display: grid; grid-template-columns: minmax(0, 5fr) minmax(0, 6fr); flex: 1; min-height: 0; }
        #modal-contacto-vista1 .contacto-section { display: flex; min-width: 0; min-height: 0; flex-direction: column; padding: 22px 26px; }
        #modal-contacto-vista1 .contacto-left { border-right: 1px solid #dfe3e8; background: #f7f8fa; }
        #modal-contacto-vista1 .contacto-section-heading { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-bottom: 14px; }
        #modal-contacto-vista1 .contacto-section-heading h3 { display: flex; align-items: center; gap: 8px; margin: 0; color: #172033; font-size: 14px; font-weight: 700; }
        #modal-contacto-vista1 .contacto-count { padding: 2px 8px; border-radius: 999px; background: #e9edf2; color: #64748b; font-size: 12px; }
        #modal-contacto-vista1 .contacto-clear { padding: 0; border: 0; background: none; color: #e31e2f; cursor: pointer; font-size: 12.5px; text-decoration: underline; }
        #modal-contacto-vista1 .contacto-clear:disabled { color: #98a2b3; cursor: not-allowed; }
        #modal-contacto-vista1 .contacto-search { position: relative; margin-bottom: 14px; }
        #modal-contacto-vista1 .contacto-search svg { position: absolute; top: 50%; left: 13px; width: 16px; height: 16px; transform: translateY(-50%); color: #7a8798; }
        #modal-contacto-vista1 .contacto-input { display: block; width: 100%; height: 42px; padding: 0 13px; border: 1px solid #d8dee6; border-radius: 9px; outline: none; background: #fff; color: #172033; font-size: 13px; }
        #modal-contacto-vista1 .contacto-search .contacto-input { padding-left: 40px; }
        #modal-contacto-vista1 .contacto-input:focus,
        #modal-contacto-vista1 .contacto-pick:focus-visible,
        #modal-contacto-vista1 .contacto-btn:focus-visible { border-color: #e31e2f; outline: none; box-shadow: 0 0 0 3px rgba(227, 30, 47, .1); }
        #modal-contacto-vista1 .contacto-input::placeholder { color: #8a94a6; opacity: 1; }
        #modal-contacto-vista1 .contacto-list { display: flex; min-height: 0; flex: 1; flex-direction: column; gap: 9px; overflow: auto; }
        #modal-contacto-vista1 .contacto-card { display: flex; align-items: center; gap: 12px; padding: 11px 12px; border: 1px solid #dfe4ea; border-radius: 10px; background: #fff; transition: border-color .15s ease, box-shadow .15s ease, background .15s ease; }
        #modal-contacto-vista1 .contacto-card:hover { border-color: #cbd3dd; box-shadow: 0 3px 10px rgba(15, 23, 42, .05); }
        #modal-contacto-vista1 .contacto-card.is-selected { border-color: #e31e2f; background: #fff1f2; box-shadow: 0 0 0 1px rgba(227, 30, 47, .05); }
        #modal-contacto-vista1 .contacto-avatar { display: grid; width: 39px; height: 39px; flex: none; place-items: center; border: 1px solid #dfe4ea; border-radius: 50%; background: #f0f2f5; color: #475467; font-size: 13px; font-weight: 700; }
        #modal-contacto-vista1 .is-selected .contacto-avatar { border-color: #e31e2f; background: #e31e2f; color: #fff; }
        #modal-contacto-vista1 .contacto-info { min-width: 0; flex: 1; }
        #modal-contacto-vista1 .contacto-name { overflow: hidden; color: #172033; font-size: 13px; font-weight: 700; text-overflow: ellipsis; white-space: nowrap; }
        #modal-contacto-vista1 .contacto-meta { display: flex; align-items: center; gap: 8px; margin-top: 3px; color: #667085; font-size: 12.5px; }
        #modal-contacto-vista1 .contacto-tag { padding: 2px 8px; border: 1px solid #e0e5eb; border-radius: 999px; background: #eef1f5; color: #667085; font-size: 11.5px; font-weight: 600; }
        #modal-contacto-vista1 .contacto-pick { height: 34px; flex: none; padding: 0 14px; border: 1px solid #d7dde5; border-radius: 8px; background: #fff; color: #334155; cursor: pointer; font-size: 12.5px; font-weight: 700; }
        #modal-contacto-vista1 .is-selected .contacto-pick { border-color: #e31e2f; background: #e31e2f; color: #fff; }
        #modal-contacto-vista1 .contacto-empty { padding: 28px 8px; color: #667085; text-align: center; }
        #modal-contacto-vista1 .contacto-right { background: #fff; }
        #modal-contacto-vista1 .contacto-form { display: flex; min-height: 0; flex: 1; flex-direction: column; }
        #modal-contacto-vista1 .contacto-fields { min-height: 0; flex: 1; overflow: auto; padding: 2px 4px 4px 2px; margin: 0 -4px 0 -2px; }
        #modal-contacto-vista1 fieldset { padding: 0; margin: 0 0 21px; border: 0; }
        #modal-contacto-vista1 legend { display: flex; width: 100%; align-items: center; gap: 10px; padding: 0; margin-bottom: 11px; color: #667085; font-size: 12.5px; font-weight: 700; }
        #modal-contacto-vista1 legend::after { height: 1px; flex: 1; background: #dfe3e8; content: ""; }
        #modal-contacto-vista1 .contacto-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
        #modal-contacto-vista1 .contacto-full { grid-column: 1 / -1; }
        #modal-contacto-vista1 .contacto-field label { display: block; margin-bottom: 6px; color: #172033; font-size: 12.8px; font-weight: 650; }
        #modal-contacto-vista1 .contacto-required { color: #e31e2f; }
        #modal-contacto-vista1 .contacto-hint { margin-left: 4px; color: #7a8798; font-size: 11.5px; font-weight: 400; }
        #modal-contacto-vista1 .contacto-type-picker { position: relative; }
        #modal-contacto-vista1 .contacto-type-native { position: absolute; width: 1px; height: 1px; padding: 0; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }
        #modal-contacto-vista1 .contacto-type-trigger { display: flex; align-items: center; justify-content: space-between; text-align: left; cursor: pointer; }
        #modal-contacto-vista1 .contacto-type-trigger svg { width: 16px; height: 16px; flex: none; color: #667085; transition: transform .15s ease; }
        #modal-contacto-vista1 .contacto-type-picker.is-open .contacto-type-trigger svg { transform: rotate(180deg); }
        #modal-contacto-vista1 .contacto-type-options { position: absolute; z-index: 20; top: calc(100% + 4px); right: 0; left: 0; display: none; max-height: 232px; overflow-y: auto; padding: 4px; border: 1px solid #d8dee6; border-radius: 9px; background: #fff; box-shadow: 0 8px 20px rgba(20, 28, 45, .14); overscroll-behavior: contain; }
        #modal-contacto-vista1 .contacto-type-picker.is-open .contacto-type-options { display: block; }
        #modal-contacto-vista1 .contacto-type-option { display: block; width: 100%; min-height: 32px; padding: 7px 10px; border: 0; border-radius: 6px; background: #fff; color: #172033; cursor: pointer; text-align: left; font-size: 13px; }
        #modal-contacto-vista1 .contacto-type-option:hover,
        #modal-contacto-vista1 .contacto-type-option:focus-visible { outline: none; background: #f1f5f9; }
        #modal-contacto-vista1 .contacto-type-option.is-selected { background: #e31e2f; color: #fff; }
        #modal-contacto-vista1 .contacto-feedback { padding: 8px 10px; margin: 0 0 10px; border-radius: 6px; font-size: 12px; }
        #modal-contacto-vista1 .contacto-feedback:empty { display: none; }
        #modal-contacto-vista1 .contacto-feedback.success { background: #ecfdf3; color: #117a4d; }
        #modal-contacto-vista1 .contacto-feedback.error { background: #fef3f2; color: #c0262d; }
        #modal-contacto-vista1 .contacto-footer { display: flex; align-items: center; justify-content: flex-end; gap: 12px; padding-top: 15px; margin-top: auto; border-top: 1px solid #dfe3e8; }
        #modal-contacto-vista1 .contacto-btn { height: 40px; padding: 0 18px; border: 1px solid #d7dde5; border-radius: 9px; background: #fff; cursor: pointer; font-size: 13px; font-weight: 700; }
        #modal-contacto-vista1 .contacto-btn-primary { min-width: 150px; border-color: #e31e2f; background: #e31e2f; color: #fff; }
        #modal-contacto-vista1 .contacto-btn-primary:hover { border-color: #c91828; background: #c91828; }
        @media (max-width: 760px) {
            #modal-contacto-vista1 { align-items: stretch; padding: 0; }
            #modal-contacto-vista1 .contacto-modal { width: 100%; max-height: 100vh; border: 0; border-radius: 0; }
            #modal-contacto-vista1 .contacto-body { display: block; overflow: auto; }
            #modal-contacto-vista1 .contacto-section { overflow: visible; padding: 18px; }
            #modal-contacto-vista1 .contacto-left { border-right: 0; border-bottom: 1px solid #dfe3e8; }
            #modal-contacto-vista1 .contacto-list,
            #modal-contacto-vista1 .contacto-fields { overflow: visible; }
            #modal-contacto-vista1 .contacto-grid { grid-template-columns: 1fr; }
            #modal-contacto-vista1 .contacto-full { grid-column: auto; }
            #modal-contacto-vista1 .contacto-footer { flex-direction: column; align-items: stretch; }
        }
        .vehicle-programming-card {
            display: flex;
            width: min(1040px, 100%);
            max-height: min(860px, calc(100vh - 40px));
            flex-direction: column;
            overflow: hidden;
            border: 1px solid #e1e5ea;
            border-radius: 16px;
            background: #fff;
            box-shadow: 0 24px 70px rgba(0, 0, 0, .35);
        }
        .vehicle-programming-header {
            display: flex;
            flex: none;
            align-items: flex-start;
            justify-content: space-between;
            gap: 16px;
            padding: 18px 22px;
            border-bottom: 1px solid #e2e8f0;
            background: #fff;
        }
        .vehicle-programming-header h2 { margin: 0; color: #172033; font-size: 17px; font-weight: 700; }
        .vehicle-programming-header p { margin: 4px 0 0; color: #64748b; font-size: 12px; }
        .vehicle-programming-header > button {
            display: grid;
            width: 34px;
            height: 34px;
            flex: none;
            place-items: center;
            border: 1px solid #dbe1e8;
            border-radius: 8px;
            background: #fff;
            color: #64748b;
            cursor: pointer;
            font-size: 1.25rem;
        }
        .vehicle-programming-header > button:hover { background: #f1f5f9; }
        .vehicle-programming-body {
            min-height: 0;
            flex: 1;
            overflow-y: auto;
            padding: 15px;
        }
        .vehicle-programming-columns {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 22px;
        }
        .vehicle-programming-contact,
        .vehicle-programming-schedule {
            min-width: 0;
        }
        .vehicle-programming-contact {
            padding-right: 20px;
            border-right: 1px solid #e8ebef;
        }
        .vehicle-programming-schedule { display: grid; align-content: start; gap: 0; }
        .vehicle-programming-section {
            min-width: 0;
            padding: 0 0 5px;
            margin: 0 0 5px;
            border-bottom: 1px solid #e8ebef;
        }
        .vehicle-programming-contact .vehicle-programming-section {
            padding-bottom: 0;
            margin-bottom: 0;
            border-bottom: 0;
        }
        .vehicle-programming-schedule .vehicle-programming-section:last-child {
            padding-bottom: 0;
            margin-bottom: 0;
            border-bottom: 0;
        }
        .vehicle-programming-section h3 {
            display: flex;
            align-items: center;
            gap: 8px;
            margin: 0 0 11px;
            color: #334155;
            font-size: 13px;
            font-weight: 700;
        }
        .vehicle-programming-section h3 i,
        .vehicle-programming-section h3 svg { width: 14px; height: 14px; color: #64748b; }
        .vehicle-contact-toolbar { display: flex; align-items: center; justify-content: space-between; gap: 8px; }
        .vehicle-contact-toolbar h3 { margin: 0; }
        .vehicle-contact-toolbar button {
            min-height: 34px;
            flex: none;
            padding: 0 10px;
            border: 1px solid #d5dbe3;
            border-radius: 7px;
            background: #fff;
            color: #8f1722;
            cursor: pointer;
            font-size: 11px;
            font-weight: 650;
        }
        .vehicle-programming-dates-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
        .vehicle-programming-dates-grid label,
        .vehicle-location-label { display: block; color: #475569; font-size: 12px; font-weight: 600; }
        .vehicle-programming-dates-grid input,
        .vehicle-location-label input {
            box-sizing: border-box;
            width: 100%;
            min-width: 0;
            min-height: 38px;
            margin-top: 5px;
            padding: 8px 10px;
            border: 1px solid #cbd5e1;
            border-radius: 7px;
            background: #fff;
            color: #172033;
            font-size: 13px;
        }
        .vehicle-programming-dates-grid input:focus,
        .vehicle-location-label input:focus { border-color: #c71010; outline: 2px solid rgba(199, 16, 16, .12); }
        .vehicle-programming-hint,
        .vehicle-location-message { display: block; margin-top: 7px; color: #64748b; font-size: 11px; font-weight: 400; }
        .vehicle-contact-search { position: relative; display: flex; align-items: center; justify-content: space-between; gap: 8px; margin: 15px 0 12px; }
        .vehicle-contact-search svg { position: absolute; left: 11px; width: 15px; height: 15px; color: #94a3b8; pointer-events: none; }
        .vehicle-contact-search input { width: 100%; min-height: 38px; padding: 8px 10px 8px 34px; border: 1px solid #cbd5e1; border-radius: 7px; background: #fff; color: #172033; font-size: 13px; }
        .vehicle-contact-search input:focus { border-color: #c71010; outline: 2px solid rgba(199, 16, 16, .12); }
        .vehicle-contact-count { display: flex; align-items: center; justify-content: space-between; margin-bottom: 8px; color: #64748b; font-size: 11px; }
        .vehicle-contact-count-badge { margin-left: 4px; padding: 2px 6px; border-radius: 999px; background: #f1f5f9; color: #475569; }
        .vehicle-contact-count button { margin-left: auto; border: 0; background: none; color: #64748b; cursor: pointer; font-size: 11px; text-align: right; text-decoration: underline; }
        .vehicle-contact-count button:disabled { opacity: .5; cursor: default; text-decoration: none; }
        .vehicle-contact-list { display: flex; max-height: 310px; flex-direction: column; gap: 8px; overflow-y: auto; padding: 1px 3px 1px 1px; }
        .vehicle-contact-card { display: flex; min-width: 0; align-items: center; gap: 9px; padding: 10px; border: 1px solid #e0e5eb; border-radius: 9px; background: #fff; transition: border-color .15s ease, background .15s ease; }
        .vehicle-contact-card.is-selected { border-color: #c71010; background: #fff8f8; }
        .vehicle-contact-avatar { display: grid; width: 36px; height: 36px; flex: none; place-items: center; border: 1px solid #e2e8f0; border-radius: 50%; background: #f1f5f9; color: #475569; font-size: 11px; font-weight: 700; }
        .vehicle-contact-info { min-width: 0; flex: 1; }
        .vehicle-contact-name { overflow: hidden; margin: 0; color: #1e293b; font-size: 11px; font-weight: 700; text-overflow: ellipsis; white-space: nowrap; }
        .vehicle-contact-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 5px; margin-top: 3px; color: #64748b; font-size: 10px; }
        .vehicle-contact-tag { padding: 2px 6px; border-radius: 999px; background: #f1f5f9; }
        .vehicle-contact-select { min-height: 31px; flex: none; padding: 0 8px; border: 1px solid #d5dbe3; border-radius: 6px; background: #fff; color: #334155; cursor: pointer; font-size: 10px; font-weight: 650; }
        .vehicle-contact-card.is-selected .vehicle-contact-select { border-color: #c71010; background: #c71010; color: #fff; }
        .vehicle-contact-empty { padding: 22px 10px; color: #64748b; text-align: center; font-size: 12px; }
        .vehicle-programming-error { margin: 0 22px 12px; padding: 9px 11px; border-radius: 7px; background: #fef2f2; color: #b91c1c; font-size: 12px; }
        .vehicle-programming-footer { display: flex; flex: none; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: 8px; padding: 10px 22px; border-top: 1px solid #e5e7eb; background: #fff; }
        .vehicle-programming-footer-actions { display: flex; gap: 8px; }
        .vehicle-programming-footer button { min-height: 38px; padding: 0 14px; border: 1px solid #cbd5e1; border-radius: 7px; background: #fff; color: #334155; cursor: pointer; font-size: 12px; font-weight: 650; }
        .vehicle-programming-footer [data-vehicle-programming-save] { border-color: #c71010; background: #c71010; color: #fff; }
        .vehicle-programming-modal .ticket-reference-map { height: 200px; margin-top: 8px; }
        .vehicle-programming-modal .ticket-reference-location-search button {
            flex: 0 0 auto;
            min-height: 38px;
            padding: 0 15px;
            border: 0;
            border-radius: 7px;
            background: #c71010;
            color: #fff;
            cursor: pointer;
            font-size: 12px;
            font-weight: 700;
        }
        @media (max-width: 640px) {
            .vehicle-programming-modal { padding: 10px; }
            .vehicle-programming-body { padding: 15px; }
            .vehicle-programming-columns { grid-template-columns: minmax(0, 1fr); }
            .vehicle-programming-contact { padding: 0 0 15px; border-right: 0; border-bottom: 1px solid #e8ebef; }
            .vehicle-contact-list { max-height: 220px; }
            .vehicle-programming-footer { padding-right: 15px; padding-left: 15px; }
        }
        @media (max-width: 480px) {
            .vehicle-programming-dates-grid { grid-template-columns: 1fr; }
        }
    </style>
@endpush

@push('scripts')
    <script>
        window.ticketReferenceLocationConfig = {
            searchUrl: @json(route('modules.tickets.reference.location.search')),
            reverseUrl: @json(route('modules.tickets.reference.location.reverse')),
        };
        window.accessoryInstallationItems = @json($availableItemsForJs);
        window.accessoryInstallationRows = @json($assignmentRows);
    </script>
    @vite('resources/js/ticket-reference.js')
    <script>
        (() => {
            const form = document.getElementById('asignacion-form');
            const modal = document.getElementById('modalAccessoryItems');
            const list = document.getElementById('accessoryItemsList');
            const programmingModal = document.getElementById('modal-programacion-vehiculo');
            const contactModal = document.getElementById('modal-contacto-vista1');
            const readerMode = @json((bool) ($readerMode ?? false));
            const itemsByCategory = window.accessoryInstallationItems || {};
            const tbody = form?.querySelector('tbody');
            const initialRow = tbody?.querySelector('[data-assignment-row]');
            const rowTemplate = initialRow?.cloneNode(true);
            let activeRow = initialRow;
            let nextRowIndex = 0;
            const selectedIdsByRow = new Map();
            const itemDetails = new Map();
            Object.values(itemsByCategory).flat().forEach(item => itemDetails.set(String(item.id), item));
            if (!form || !modal || !list || !tbody || !initialRow || !rowTemplate) return;
            if (modal.parentElement !== document.body) {
                document.body.appendChild(modal);
            }
            if (readerMode) {
                modal.style.pointerEvents = 'none';
                modal.querySelectorAll('input, button').forEach(control => {
                    control.disabled = true;
                });
            }
            if (programmingModal && programmingModal.parentElement !== document.body) {
                document.body.appendChild(programmingModal);
            }
            if (contactModal && contactModal.parentElement !== document.body) {
                document.body.appendChild(contactModal);
            }
            if (readerMode && programmingModal) {
                programmingModal.style.pointerEvents = 'none';
                programmingModal.querySelectorAll('input, button').forEach(control => {
                    control.disabled = true;
                });
            }
            if (readerMode && contactModal) {
                contactModal.style.pointerEvents = 'none';
                contactModal.querySelectorAll('input, button').forEach(control => {
                    control.disabled = true;
                });
            }

            let activeCategory = '';
            const rowSelections = row => selectedIdsByRow.get(row) || new Set();
            const rows = () => Array.from(tbody.querySelectorAll('[data-assignment-row]'));
            const assignedToOtherRow = (itemId, row) => rows().some(otherRow =>
                otherRow !== row && rowSelections(otherRow).has(String(itemId))
            );
            const selectedItemsForRow = row => rowSelections(row);
            const renderSummary = (row, category) => {
                const summary = row.querySelector(`[data-accessory-summary="${category}"]`);
                if (!summary) return;
                summary.replaceChildren();
                const chosen = (itemsByCategory[category] || []).filter(item =>
                    selectedItemsForRow(row).has(String(item.id))
                );
                if (!chosen.length) {
                    const empty = document.createElement('li');
                    empty.className = 'text-slate-500';
                    empty.textContent = 'Sin elementos seleccionados';
                    summary.appendChild(empty);
                    return;
                }
                chosen.forEach(item => {
                    const line = document.createElement('li');
                    line.className = 'break-words font-normal';
                    const title = document.createElement('span');
                    title.className = ['servicio', 'sensor', 'accesorio'].includes(category)
                        ? 'font-normal'
                        : 'font-semibold';
                    title.textContent = item.label;
                    line.appendChild(title);
                    if (item.period) {
                        const period = document.createElement('span');
                        period.textContent = ` - ${item.period}`;
                        line.appendChild(period);
                    }
                    summary.appendChild(line);
                });
            };
            const renderPlatformSummary = row => {
                const summary = row.querySelector('[data-accessory-platform-summary]');
                const plateSelect = row.querySelector('[data-vehicle-plate]');
                if (!summary || !plateSelect) return;
                summary.replaceChildren();
                const platform = String(plateSelect.selectedOptions[0]?.dataset.platform || '').trim();
                const line = document.createElement('li');
                line.className = platform ? 'mb-1 break-words text-sm font-bold' : 'text-slate-500';
                line.textContent = platform || 'Sin plataforma';
                summary.appendChild(line);
            };
            const updateAddRowButton = () => {
                const addButton = document.querySelector('[data-add-assignment-row]');
                if (!addButton) return;
                const assignableItems = ['servicio', 'sensor', 'accesorio']
                    .flatMap(category => itemsByCategory[category] || []);
                const hasUnassignedItems = assignableItems.some(item => !rows().some(row =>
                    selectedItemsForRow(row).has(String(item.id))
                ));
                const assignmentRows = rows();
                const lastRow = assignmentRows[assignmentRows.length - 1];
                const lastRowHasSelection = assignmentRows.length === 1
                    || selectedItemsForRow(lastRow).size > 0;
                addButton.disabled = readerMode || !hasUnassignedItems || !lastRowHasSelection;
            };
            const syncHiddenInputs = () => {
                rows().forEach(row => {
                    const rowIndex = row.dataset.rowIndex;
                    row.querySelectorAll('[data-selected-item]').forEach(input => input.remove());
                    selectedItemsForRow(row).forEach(id => {
                        const input = document.createElement('input');
                        input.type = 'hidden';
                        input.name = `assignments[${rowIndex}][selected_items][]`;
                        input.value = id;
                        input.dataset.selectedItem = '';
                        row.cells[0]?.appendChild(input);
                    });
                });
                updateAddRowButton();
                syncReadyToggle();
            };
            const syncReadyToggle = () => {
                const master = form.querySelector('[data-assignment-ready-toggle]');
                if (!master) return;
                const checkboxes = rows().map(row => row.querySelector('[data-assignment-ready]')).filter(Boolean);
                const checkedCount = checkboxes.filter(checkbox => checkbox.checked).length;
                master.checked = checkboxes.length > 0 && checkedCount === checkboxes.length;
                master.indeterminate = checkedCount > 0 && checkedCount < checkboxes.length;
            };
            const configureRow = (row, assignment, rowIndex) => {
                row.dataset.assignmentRow = '';
                row.dataset.rowIndex = String(rowIndex);
                const readyCheckbox = row.querySelector('[data-assignment-ready]');
                if (readyCheckbox) {
                    readyCheckbox.name = `assignments[${rowIndex}][ready]`;
                    readyCheckbox.checked = assignment.ready === true
                        || assignment.ready === 1
                        || assignment.ready === '1';
                    readyCheckbox.disabled = readerMode;
                }
                const removeButton = row.querySelector('[data-remove-assignment-row]');
                if (removeButton) removeButton.disabled = readerMode || rowIndex === 0;
                const vehicleSelect = row.querySelector('[data-vehicle-plate]');
                if (vehicleSelect) {
                    vehicleSelect.name = `assignments[${rowIndex}][vehicle_plate]`;
                    vehicleSelect.value = String(assignment.vehicle_plate || '');
                }
                const programming = assignment.vehicle_programming || {};
                row.querySelectorAll('[data-vehicle-programming-field]').forEach(input => {
                    const field = input.dataset.vehicleProgrammingField;
                    input.name = `assignments[${rowIndex}][vehicle_programming][${field}]`;
                    input.value = String(programming[field] || '');
                    input.removeAttribute('id');
                });
                const selected = new Set((assignment.selected_items || []).map(String));
                selectedIdsByRow.set(row, selected);
                row.querySelectorAll('[data-selected-item]').forEach(input => input.remove());
                selected.forEach(id => {
                    const input = document.createElement('input');
                    input.type = 'hidden';
                    input.name = `assignments[${rowIndex}][selected_items][]`;
                    input.value = id;
                    input.dataset.selectedItem = '';
                    row.cells[0]?.appendChild(input);
                });
                renderPlatformSummary(row);
                Object.keys(itemsByCategory).forEach(category => renderSummary(row, category));
            };
            const addAssignmentRow = assignment => {
                const row = rowTemplate.cloneNode(true);
                const rowIndex = ++nextRowIndex;
                configureRow(row, assignment || {}, rowIndex);
                tbody.appendChild(row);
                initializePlateSelectForRow(row);
                if (typeof window.createIcons === 'function' && window.icons) {
                    window.createIcons({
                        icons: window.icons,
                        attrs: { 'stroke-width': 1.5 },
                        nameAttr: 'data-lucide',
                    });
                }
                syncHiddenInputs();
                return row;
            };
            const initPlateSelect = select => {
                if (!select || typeof window.TomSelect !== 'function') return null;
                const existing = select.tomselect || select.tomSelect || select._tomselect;
                if (existing) existing.destroy();
                const instance = new window.TomSelect(select, {
                    wrapperClass: 'tom-select ts-wrapper',
                    allowEmptyOption: true,
                    maxItems: 1,
                    placeholder: '',
                    hidePlaceholder: true,
                    plugins: ['dropdown_input'],
                    create: false,
                    closeAfterSelect: true,
                    dropdownParent: 'body',
                });
                instance.dropdown.classList.add('assignment-table-dropdown');
                const positionDropdown = () => {
                    const rect = instance.control.getBoundingClientRect();
                    const dropdownHeight = instance.dropdown.getBoundingClientRect().height;
                    const spaceBelow = window.innerHeight - rect.bottom;
                    const spaceAbove = rect.top;
                    const top = dropdownHeight > spaceBelow && spaceAbove > spaceBelow
                        ? rect.top - dropdownHeight
                        : rect.bottom;
                    instance.dropdown.style.setProperty('position', 'fixed', 'important');
                    instance.dropdown.style.top = `${Math.max(top, 0)}px`;
                    instance.dropdown.style.left = `${rect.left}px`;
                    instance.dropdown.style.width = `${rect.width}px`;
                    instance.dropdown.style.setProperty('z-index', '2147483647', 'important');
                };
                instance.on('dropdown_open', positionDropdown);
                const closeDropdown = event => {
                    if (event.type === 'scroll' && event.target instanceof Node && instance.dropdown.contains(event.target)) return;
                    instance.close();
                };
                window.addEventListener('scroll', closeDropdown, true);
                window.addEventListener('resize', closeDropdown);
                return () => {
                    window.removeEventListener('scroll', closeDropdown, true);
                    window.removeEventListener('resize', closeDropdown);
                    instance.destroy();
                };
            };
            const initializePlateSelectForRow = row => {
                const initialize = () => {
                    if (row.isConnected) {
                        row.__cleanupAssignmentPlateSelect = initPlateSelect(row.querySelector('[data-vehicle-plate]'));
                    }
                };
                if (typeof window.TomSelect === 'function') {
                    initialize();
                } else if (document.readyState === 'loading') {
                    document.addEventListener('DOMContentLoaded', initialize, { once: true });
                } else {
                    window.addEventListener('load', initialize, { once: true });
                }
            };

            configureRow(initialRow, (window.accessoryInstallationRows || [])[0] || {}, 0);
            nextRowIndex = 0;
            (window.accessoryInstallationRows || []).slice(1).forEach(assignment => addAssignmentRow(assignment));
            initializePlateSelectForRow(initialRow);

            const closeModal = () => {
                modal.classList.add('hidden');
                modal.classList.remove('flex');
                activeCategory = '';
                document.body.style.overflow = '';
            };
            const openModal = (category, label, row) => {
                activeRow = row;
                activeCategory = category;
                document.getElementById('modalAccessoryItemsTitle').textContent = `Agregar ${label.toLowerCase()}`;
                document.getElementById('modalAccessoryItemsDescription').textContent =
                    `Selecciona ${label.toLowerCase()} que deseas agregar a este vehículo.`;
                list.replaceChildren();
                (itemsByCategory[category] || []).forEach(item => {
                    const id = String(item.id);
                    const alreadyAssigned = assignedToOtherRow(id, row);
                    const labelElement = document.createElement('label');
                    labelElement.className = `flex items-center gap-4 rounded-lg border border-slate-200 p-3 transition duration-200 ${
                        alreadyAssigned ? 'cursor-not-allowed opacity-50' : 'cursor-pointer hover:bg-slate-50'
                    }`;
                    const checkbox = document.createElement('input');
                    checkbox.type = 'checkbox';
                    checkbox.value = id;
                    checkbox.checked = selectedItemsForRow(row).has(id);
                    checkbox.disabled = alreadyAssigned;
                    checkbox.className = 'plan-checkbox h-4 w-4 rounded border-slate-300 text-primary focus:ring-primary';
                    checkbox.dataset.accessoryModalItem = '';
                    const text = document.createElement('span');
                    text.className = 'select-none text-sm font-medium text-slate-700';
                    text.textContent = `${item.period ? `${item.label} - ${item.period}` : item.label}${
                        alreadyAssigned ? ' (Asignado a otra fila)' : ''
                    }`;
                    labelElement.append(checkbox, text);
                    list.appendChild(labelElement);
                });
                if (!(itemsByCategory[category] || []).length) {
                    const empty = document.createElement('p');
                    empty.className = 'text-sm text-slate-600';
                    empty.textContent = 'No hay elementos disponibles en esta categoría.';
                    list.appendChild(empty);
                }
                modal.classList.remove('hidden');
                modal.classList.add('flex');
                document.body.style.overflow = 'hidden';
            };

            form.addEventListener('click', event => {
                const removeButton = event.target.closest('[data-remove-assignment-row]');
                if (removeButton) {
                    const row = removeButton.closest('[data-assignment-row]');
                    if (row && row !== initialRow) {
                        row.__cleanupAssignmentPlateSelect?.();
                        selectedIdsByRow.delete(row);
                        row.remove();
                        if (activeRow === row) activeRow = initialRow;
                        syncHiddenInputs();
                        updateMapStatus();
                    }
                    return;
                }
                const addButton = event.target.closest('[data-accessory-add]');
                if (addButton) {
                    const targetRow = addButton.closest('[data-assignment-row]');
                    openModal(addButton.dataset.accessoryAdd, addButton.dataset.categoryLabel, targetRow);
                }
                const mapButton = event.target.closest('[data-accessory-map-open]');
                if (mapButton) openProgrammingModal(mapButton.closest('[data-assignment-row]'));
            });
            document.querySelector('[data-add-assignment-row]')?.addEventListener('click', () => {
                addAssignmentRow({});
                updateMapStatus();
            });
            modal.querySelectorAll('[data-accessory-modal-close]').forEach(button => button.addEventListener('click', closeModal));
            modal.querySelector('[data-accessory-modal-save]').addEventListener('click', () => {
                if (!activeRow) return;
                const chosen = new Set(Array.from(list.querySelectorAll('[data-accessory-modal-item]:checked'))
                    .map(checkbox => String(checkbox.value)));
                const selected = selectedItemsForRow(activeRow);
                (itemsByCategory[activeCategory] || []).forEach(item => {
                    const id = String(item.id);
                    if (chosen.has(id)) selected.add(id);
                    else selected.delete(id);
                });
                renderSummary(activeRow, activeCategory);
                syncHiddenInputs();
                closeModal();
            });

            form.addEventListener('change', event => {
                if (event.target.matches('[data-assignment-ready-toggle]')) {
                    rows().forEach(row => {
                        const checkbox = row.querySelector('[data-assignment-ready]');
                        if (checkbox) checkbox.checked = event.target.checked;
                    });
                    syncReadyToggle();
                } else if (event.target.matches('[data-assignment-ready]')) {
                    syncReadyToggle();
                } else if (event.target.matches('[data-vehicle-plate]')) {
                    renderPlatformSummary(event.target.closest('[data-assignment-row]'));
                }
            });
            const validationError = document.getElementById('form-validation-error');
            form.addEventListener('submit', event => {
                if (event.submitter?.matches('[data-ticket-cancel]')) return;
                const assignmentRows = rows();
                const plateKeys = assignmentRows.map(row =>
                    String(row.querySelector('[data-vehicle-plate]')?.value || '').trim().toLocaleUpperCase('es')
                );
                const duplicatedPlate = plateKeys.some((plate, index) =>
                    plate !== '' && plateKeys.indexOf(plate) !== index
                );
                const selectedIds = assignmentRows.flatMap(row =>
                    Array.from(selectedItemsForRow(row))
                );
                const allItemIds = Array.from(itemDetails.keys());
                const hasUnassignedItems = allItemIds.some(id => !selectedIds.includes(id));
                const hasInvalidOrRepeatedItems = selectedIds.length !== new Set(selectedIds).size
                    || selectedIds.some(id => !itemDetails.has(id));
                const generalReference = {
                    start: document.querySelector('[name="referencia_cliente[fecha_inicio]"]')?.value || '',
                    end: document.querySelector('[name="referencia_cliente[fecha_fin]"]')?.value || '',
                    location: document.querySelector('[name="referencia_cliente[ubicacion]"]')?.value?.trim() || '',
                    latitude: document.querySelector('[name="referencia_cliente[latitud]"]')?.value || '',
                    longitude: document.querySelector('[name="referencia_cliente[longitud]"]')?.value || '',
                };
                const generalContactId = String(
                    document.querySelector('[name="referencia_cliente[contacto_idcontacto]"]')?.value || ''
                );
                const comment = String(document.getElementById('comentario')?.value || '').trim();
                const generalStartTime = Date.parse(generalReference.start);
                const generalEndTime = Date.parse(generalReference.end);
                const missingReferenceFields = [];
                if (!generalReference.start || !generalReference.end
                    || !Number.isFinite(generalStartTime)
                    || !Number.isFinite(generalEndTime)
                    || generalEndTime <= generalStartTime) {
                    missingReferenceFields.push('fechas generales válidas');
                }
                if (!generalReference.location) {
                    missingReferenceFields.push('ubicación general');
                }
                if (!generalReference.latitude || !generalReference.longitude) {
                    missingReferenceFields.push('coordenadas generales del mapa');
                }
                if (!generalContactId) {
                    missingReferenceFields.push('contacto general');
                }
                let message = '';
                if (!comment) {
                    message = 'El comentario / observación es obligatorio.';
                } else if (duplicatedPlate) {
                    message = 'Cada fila debe tener una placa distinta.';
                } else if (!assignmentRows.some(row => row.querySelector('[data-assignment-ready]')?.checked)) {
                    message = 'Marca como Listo al menos un vehículo antes de continuar.';
                } else if (hasInvalidOrRepeatedItems) {
                    message = 'Hay elementos inválidos o asignados más de una vez.';
                } else if (hasUnassignedItems) {
                    message = 'Faltan elementos de la cotización por asignar a un vehículo.';
                } else if (assignmentRows.some(row => selectedItemsForRow(row).size === 0)) {
                    message = 'Cada vehículo debe tener al menos un elemento asignado.';
                } else if (missingReferenceFields.length > 0) {
                    message = 'Falta completar en la referencia del cliente: ' + missingReferenceFields.join(', ') + '.';
                }
                if (message) {
                    event.preventDefault();
                    validationError.textContent = message;
                    validationError.classList.remove('hidden');
                    validationError.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    return;
                }
                validationError.classList.add('hidden');
                validationError.textContent = '';
            });

            const mapPanel = programmingModal?.querySelector('[data-ticket-reference]');
            const generalStart = document.querySelector('[name="referencia_cliente[fecha_inicio]"]');
            const generalEnd = document.querySelector('[name="referencia_cliente[fecha_fin]"]');
            const generalLocation = document.querySelector('[name="referencia_cliente[ubicacion]"]');
            const inputFor = field => programmingModal?.querySelector(`[data-vehicle-programming-value="${field}"]`);
            const rowField = field => activeRow?.querySelector(`[data-vehicle-programming-field="${field}"]`);
            const contactSearch = programmingModal?.querySelector('[data-vehicle-contact-search]');
            const contactList = programmingModal?.querySelector('[data-vehicle-contact-list]');
            const contactCount = programmingModal?.querySelector('[data-vehicle-contact-count]');
            const contactClear = programmingModal?.querySelector('[data-vehicle-contact-clear]');
            const selectedContactInput = targetRow =>
                targetRow?.querySelector('[data-vehicle-programming-field="contacto_idcontacto"]');
            const specificContactInput = targetRow =>
                targetRow?.querySelector('[data-vehicle-programming-field="contacto_especifico"]');
            let programmingSnapshot = null;
            let vehicleContacts = @json($contactosCliente ?? []);

            const updateContactLabel = contactId => {
                // El modal individual no modifica la etiqueta del contacto general.
                void contactId;
            };

            const renderVehicleContacts = () => {
                if (!contactList || !contactSearch || !contactCount || !contactClear) return;
                const selectedId = String(inputFor('contacto_idcontacto')?.value || '');
                const term = String(contactSearch.value || '').trim().toLocaleLowerCase('es');
                const filtered = vehicleContacts.filter(contact =>
                    [contact.nombreApellido, contact.numero, contact.tipoDetalle, contact.label]
                        .some(value => String(value || '').toLocaleLowerCase('es').includes(term))
                );
                contactCount.textContent = String(vehicleContacts.length);
                contactClear.disabled = !selectedId;
                contactList.replaceChildren();
                if (!filtered.length) {
                    const empty = document.createElement('p');
                    empty.className = 'vehicle-contact-empty';
                    empty.textContent = vehicleContacts.length ? 'No se encontraron contactos.' : 'No hay contactos registrados.';
                    contactList.appendChild(empty);
                    return;
                }
                filtered.forEach(contact => {
                    const contactId = String(contact.id);
                    const isSelected = contactId === selectedId;
                    const card = document.createElement('div');
                    card.className = `vehicle-contact-card${isSelected ? ' is-selected' : ''}`;
                    const avatar = document.createElement('span');
                    avatar.className = 'vehicle-contact-avatar';
                    avatar.textContent = String(contact.nombreApellido || contact.label || '?')
                        .trim().split(/\s+/).slice(0, 2).map(part => part.charAt(0).toLocaleUpperCase('es')).join('') || '?';
                    const info = document.createElement('div');
                    info.className = 'vehicle-contact-info';
                    const name = document.createElement('p');
                    name.className = 'vehicle-contact-name';
                    name.textContent = contact.nombreApellido || contact.label || '';
                    const meta = document.createElement('div');
                    meta.className = 'vehicle-contact-meta';
                    if (contact.tipoDetalle) {
                        const type = document.createElement('span');
                        type.className = 'vehicle-contact-tag';
                        type.textContent = contact.tipoDetalle;
                        meta.appendChild(type);
                    }
                    if (contact.numero) {
                        const number = document.createElement('span');
                        number.textContent = contact.numero;
                        meta.appendChild(number);
                    }
                    info.append(name, meta);
                    const select = document.createElement('button');
                    select.type = 'button';
                    select.className = 'vehicle-contact-select';
                    select.textContent = isSelected ? 'Seleccionado' : 'Seleccionar';
                    select.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
                    select.addEventListener('click', () => {
                        inputFor('contacto_idcontacto').value = contactId;
                        if (specificContactInput(activeRow)) specificContactInput(activeRow).value = '1';
                        updateContactLabel(contactId);
                        renderVehicleContacts();
                    });
                    card.append(avatar, info, select);
                    contactList.appendChild(card);
                });
            };

            const closeProgrammingModal = (restoreChanges = true) => {
                if (restoreChanges && programmingSnapshot) {
                    [
                        'fecha_inicio',
                        'fecha_fin',
                        'ubicacion',
                        'latitud',
                        'longitud',
                        'contacto_idcontacto',
                        'contacto_especifico',
                    ].forEach(field => {
                        const hidden = rowField(field);
                        if (hidden) hidden.value = programmingSnapshot[field] || '';
                        if (inputFor(field)) inputFor(field).value = programmingSnapshot[field] || '';
                    });
                    mapPanel?.__setReferenceLocation?.(
                        programmingSnapshot.ubicacion,
                        programmingSnapshot.latitud,
                        programmingSnapshot.longitud
                    );
                    updateContactLabel(programmingSnapshot.contacto_idcontacto);
                    renderVehicleContacts();
                    updateMapStatus();
                }
                programmingSnapshot = null;
                programmingModal?.classList.remove('is-open');
                programmingModal?.setAttribute('aria-hidden', 'true');
                document.body.style.overflow = '';
            };
            const openProgrammingModal = targetRow => {
                if (!programmingModal || !targetRow) return;
                activeRow = targetRow;
                programmingSnapshot = {
                    fecha_inicio: rowField('fecha_inicio')?.value || '',
                    fecha_fin: rowField('fecha_fin')?.value || '',
                    ubicacion: rowField('ubicacion')?.value || '',
                    latitud: rowField('latitud')?.value || '',
                    longitud: rowField('longitud')?.value || '',
                    contacto_idcontacto: rowField('contacto_idcontacto')?.value || '',
                    contacto_especifico: rowField('contacto_especifico')?.value || '0',
                };
                const plate = targetRow.querySelector('.placa-select')?.selectedOptions[0]?.textContent?.trim();
                programmingModal.querySelector('[data-vehicle-programming-description]').textContent =
                    plate && plate !== 'Selecciona placa' ? plate : 'Vehículo aún no seleccionado';
                inputFor('fecha_inicio').value = rowField('fecha_inicio')?.value || generalStart?.value || programmingModal.dataset.defaultStart;
                inputFor('fecha_fin').value = rowField('fecha_fin')?.value || generalEnd?.value || programmingModal.dataset.defaultEnd;
                inputFor('contacto_idcontacto').value = rowField('contacto_idcontacto')?.value || '';
                contactSearch.value = '';
                renderVehicleContacts();
                mapPanel?.__setReferenceLocation?.(
                    rowField('ubicacion')?.value || '',
                    rowField('latitud')?.value || '',
                    rowField('longitud')?.value || ''
                );
                programmingModal.querySelector('[data-vehicle-programming-error]').hidden = true;
                programmingModal.classList.add('is-open');
                programmingModal.setAttribute('aria-hidden', 'false');
                document.body.style.overflow = 'hidden';
                window.requestAnimationFrame(() => window.requestAnimationFrame(() => {
                    mapPanel?.querySelector('[data-reference-map]')?.__ticketReferenceMap?.invalidateSize({ pan: false });
                }));
                inputFor('fecha_inicio').focus();
            };
            const updateMapStatus = () => {
                rows().forEach(row => {
                    const configured = ['fecha_inicio', 'fecha_fin', 'ubicacion', 'latitud', 'longitud', 'contacto_idcontacto']
                        .some(field => (row.querySelector(`[data-vehicle-programming-field="${field}"]`)?.value || '').trim() !== '');
                    const status = row.querySelector('[data-accessory-map-status]');
                    if (status) status.textContent = configured ? 'Configurado' : 'Configurar';
                    row.querySelector('[data-accessory-map-open]')?.classList.toggle('is-configured', configured);
                });
            };

            programmingModal?.querySelectorAll('[data-vehicle-programming-close]').forEach(button =>
                button.addEventListener('click', () => closeProgrammingModal(true))
            );
            contactSearch?.addEventListener('input', renderVehicleContacts);
            programmingModal?.querySelector('[data-vehicle-contact-create]')?.addEventListener('click', () => {
                window.dispatchEvent(new CustomEvent('ticket-contact-create-requested'));
            });
            contactClear?.addEventListener('click', () => {
                inputFor('contacto_idcontacto').value = '';
                if (specificContactInput(activeRow)) specificContactInput(activeRow).value = '0';
                updateContactLabel('');
                renderVehicleContacts();
                updateMapStatus();
            });
            window.addEventListener('ticket-contact-created', event => {
                const contact = event.detail;
                if (!contact?.id) return;
                vehicleContacts = vehicleContacts.filter(item => String(item.id) !== String(contact.id));
                vehicleContacts.unshift(contact);
                renderVehicleContacts();
            });
            programmingModal?.querySelector('[data-vehicle-programming-save]')?.addEventListener('click', () => {
                const error = programmingModal.querySelector('[data-vehicle-programming-error]');
                const start = inputFor('fecha_inicio').value;
                const end = inputFor('fecha_fin').value;
                const location = mapPanel.querySelector('[data-reference-location-search]').value.trim();
                const latitude = mapPanel.querySelector('[data-reference-latitude]').value;
                const longitude = mapPanel.querySelector('[data-reference-longitude]').value;
                if (Boolean(start) !== Boolean(end)) {
                    error.textContent = 'Completa ambas fechas para definir el horario propio del vehículo.';
                    error.hidden = false;
                    return;
                }
                if (start && end <= start) {
                    error.textContent = 'La fecha y hora de fin debe ser posterior al inicio.';
                    error.hidden = false;
                    return;
                }
                if ((location || latitude || longitude) && (!location || !latitude || !longitude)) {
                    error.textContent = 'Selecciona la ubicación en el mapa o en las sugerencias para guardar sus coordenadas.';
                    error.hidden = false;
                    return;
                }
                if (!inputFor('contacto_idcontacto').value && (!location || !latitude || !longitude)) {
                    error.textContent = 'Selecciona un contacto o marca una ubicación en el mapa para guardar.';
                    error.hidden = false;
                    return;
                }
                [
                    ['fecha_inicio', start],
                    ['fecha_fin', end],
                    ['ubicacion', location],
                    ['latitud', latitude],
                    ['longitud', longitude],
                    ['contacto_idcontacto', inputFor('contacto_idcontacto').value],
                ].forEach(([field, value]) => {
                    const hidden = rowField(field);
                    if (hidden) hidden.value = value;
                });
                if (specificContactInput(activeRow)) {
                    specificContactInput(activeRow).value = inputFor('contacto_idcontacto').value ? '1' : '0';
                }
                const hidden = selectedContactInput(activeRow);
                if (hidden) hidden.value = inputFor('contacto_idcontacto').value;
                updateContactLabel(inputFor('contacto_idcontacto').value);
                updateMapStatus();
                closeProgrammingModal(false);
            });
            document.getElementById('abrir-modal-contacto')?.addEventListener('click', () => {
                activeRow = initialRow;
            }, { capture: true });
            updateMapStatus();
            updateContactLabel(rowField('contacto_idcontacto')?.value || '');
            syncHiddenInputs();
            syncReadyToggle();
        })();
    </script>
    <script>
        (() => {
            const modal = document.getElementById('modal-contacto-vista1');
            const openButton = document.getElementById('abrir-modal-contacto');
            const programmingModal = document.getElementById('modal-programacion-vehiculo');
            const selectedInput = document.getElementById('contacto_idcontacto');
            const selectedLabel = document.getElementById('contacto-seleccionado-label');
            if (!modal || !openButton || !selectedInput || !selectedLabel) return;
            if (modal.parentElement !== document.body) document.body.appendChild(modal);

            const readerMode = @json((bool) ($readerMode ?? false));
            if (readerMode) {
                modal.style.pointerEvents = 'none';
                modal.querySelectorAll('input, button').forEach(control => {
                    control.disabled = true;
                });
            }

            const list = modal.querySelector('#contacto-lista');
            const count = modal.querySelector('#contacto-count');
            const search = modal.querySelector('#contacto-buscar');
            const form = modal.querySelector('#contacto-crear-form');
            const feedback = modal.querySelector('#contacto-feedback');
            const submitButton = modal.querySelector('#guardar-contacto-vista1');
            const modalTitle = modal.querySelector('#modal-contacto-title');
            const modalDescription = modal.querySelector('#modal-contacto-description');
            const clearSelectionButton = modal.querySelector('#contacto-quitar-seleccion');
            const typePicker = modal.querySelector('#contacto-type-picker');
            const typeSelect = modal.querySelector('#contacto-tipo');
            const typeTrigger = modal.querySelector('#contacto-type-trigger');
            const typeValue = modal.querySelector('#contacto-type-value');
            const typeOptions = modal.querySelector('#contacto-type-options');
            let contacts = @json($contactosCliente ?? []);
            let createOnlyMode = false;

            const closeTypeOptions = () => {
                typePicker.classList.remove('is-open');
                typeTrigger.setAttribute('aria-expanded', 'false');
            };
            const renderTypeOptions = () => {
                typeOptions.replaceChildren();
                Array.from(typeSelect.options).forEach(option => {
                    if (!option.value) return;
                    const item = document.createElement('button');
                    item.type = 'button';
                    item.className = 'contacto-type-option' + (option.value === typeSelect.value ? ' is-selected' : '');
                    item.textContent = option.textContent;
                    item.setAttribute('role', 'option');
                    item.setAttribute('aria-selected', option.value === typeSelect.value ? 'true' : 'false');
                    item.addEventListener('click', () => {
                        typeSelect.value = option.value;
                        typeValue.textContent = option.textContent;
                        feedback.textContent = '';
                        feedback.className = 'contacto-feedback';
                        closeTypeOptions();
                        renderTypeOptions();
                    });
                    typeOptions.appendChild(item);
                });
            };
            typeTrigger.addEventListener('click', () => {
                if (typePicker.classList.contains('is-open')) {
                    closeTypeOptions();
                    return;
                }
                renderTypeOptions();
                typePicker.classList.add('is-open');
                typeTrigger.setAttribute('aria-expanded', 'true');
            });
            document.addEventListener('click', event => {
                if (!typePicker.contains(event.target)) closeTypeOptions();
            });

            const renderContacts = () => {
                clearSelectionButton.disabled = !selectedInput.value;
                const term = String(search.value || '').trim().toLocaleLowerCase('es');
                const filtered = contacts.filter(contact =>
                    [contact.nombreApellido, contact.numero, contact.tipoDetalle, contact.label]
                        .some(value => String(value || '').toLocaleLowerCase('es').includes(term))
                );
                count.textContent = String(contacts.length);
                list.replaceChildren();
                if (!filtered.length) {
                    const empty = document.createElement('p');
                    empty.className = 'contacto-empty';
                    empty.textContent = contacts.length ? 'No se encontraron contactos.' : 'No hay contactos registrados.';
                    list.appendChild(empty);
                    return;
                }
                filtered.forEach(contact => {
                    const isSelected = String(selectedInput.value) === String(contact.id);
                    const card = document.createElement('div');
                    card.className = 'contacto-card' + (isSelected ? ' is-selected' : '');
                    const avatar = document.createElement('span');
                    avatar.className = 'contacto-avatar';
                    avatar.textContent = String(contact.nombreApellido || contact.label || '?')
                        .trim().split(/\s+/).slice(0, 2)
                        .map(part => part.charAt(0).toLocaleUpperCase('es')).join('') || '?';
                    const details = document.createElement('div');
                    details.className = 'contacto-info';
                    const name = document.createElement('p');
                    name.className = 'contacto-name';
                    name.textContent = String(contact.nombreApellido || contact.label || '');
                    const meta = document.createElement('div');
                    meta.className = 'contacto-meta';
                    if (contact.tipoDetalle) {
                        const type = document.createElement('span');
                        type.className = 'contacto-tag';
                        type.textContent = String(contact.tipoDetalle);
                        meta.appendChild(type);
                    }
                    if (contact.numero) {
                        const number = document.createElement('span');
                        number.textContent = String(contact.numero);
                        meta.appendChild(number);
                    }
                    details.append(name, meta);
                    const select = document.createElement('button');
                    select.type = 'button';
                    select.className = 'contacto-pick';
                    select.textContent = isSelected ? 'Seleccionado' : 'Seleccionar';
                    select.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
                    select.addEventListener('click', () => {
                        selectedInput.value = String(contact.id);
                        selectedLabel.textContent = String(contact.label || '');
                        renderContacts();
                        window.dispatchEvent(new CustomEvent('ticket-contact-selection-changed', { detail: contact }));
                        closeModal();
                    });
                    card.append(avatar, details, select);
                    list.appendChild(card);
                });
            };
            const closeModal = () => {
                modal.classList.remove('is-open', 'is-create-only');
                modal.setAttribute('aria-hidden', 'true');
                modalTitle.textContent = 'Seleccionar o crear contacto';
                modalDescription.textContent = 'Elige un contacto existente o créalo sin salir del formulario.';
                createOnlyMode = false;
                document.body.style.overflow = programmingModal?.classList.contains('is-open') ? 'hidden' : '';
            };
            const openModal = createOnly => {
                if (openButton.disabled) return;
                createOnlyMode = createOnly;
                modal.classList.toggle('is-create-only', createOnly);
                modalTitle.textContent = createOnly ? 'Crear contacto' : 'Seleccionar o crear contacto';
                modalDescription.textContent = createOnly
                    ? 'Completa los datos para agregar un contacto al cliente.'
                    : 'Elige un contacto existente o créalo sin salir del formulario.';
                search.value = '';
                feedback.textContent = '';
                feedback.className = 'contacto-feedback';
                if (createOnly) {
                    form.reset();
                    typeSelect.value = '';
                    typeValue.textContent = 'Selecciona tipo';
                    closeTypeOptions();
                    renderTypeOptions();
                } else {
                    renderContacts();
                }
                modal.classList.add('is-open');
                modal.setAttribute('aria-hidden', 'false');
                document.body.style.overflow = 'hidden';
            };
            const closeButtons = [
                modal.querySelector('#cerrar-modal-contacto'),
                modal.querySelector('#cancelar-modal-contacto'),
            ];
            openButton.addEventListener('click', () => openModal(false));
            closeButtons.forEach(button => button.addEventListener('click', closeModal));
            search.addEventListener('input', renderContacts);
            clearSelectionButton.addEventListener('click', () => {
                selectedInput.value = '';
                selectedLabel.textContent = 'Sin contacto seleccionado';
                renderContacts();
                window.dispatchEvent(new CustomEvent('ticket-contact-selection-changed', { detail: null }));
            });
            window.addEventListener('ticket-contact-create-requested', () => {
                if (openButton.disabled) {
                    const error = programmingModal?.querySelector('[data-vehicle-programming-error]');
                    if (error) {
                        error.textContent = 'No es posible crear contactos para esta gestión.';
                        error.hidden = false;
                    }
                    return;
                }
                openModal(true);
            });
            window.addEventListener('ticket-contact-created', event => {
                const contact = event.detail;
                if (!contact?.id) return;
                contacts = contacts.filter(item => String(item.id) !== String(contact.id));
                contacts.unshift(contact);
                renderContacts();
            });
            form.addEventListener('submit', async event => {
                event.preventDefault();
                if (!typeSelect.value) {
                    feedback.textContent = 'Selecciona un tipo de contacto.';
                    feedback.className = 'contacto-feedback error';
                    typeTrigger.focus();
                    return;
                }
                if (!form.reportValidity()) return;

                feedback.textContent = 'Guardando contacto...';
                feedback.className = 'contacto-feedback';
                submitButton.disabled = true;
                try {
                    const response = await fetch(@json(route('modules.tickets.contactos.store', ['ticketId' => $ticket->idticket])), {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': @json(csrf_token()),
                        },
                        body: JSON.stringify(Object.fromEntries(new FormData(form).entries())),
                    });
                    const payload = await response.json();
                    if (!response.ok || !payload.ok || !payload.data) {
                        const errors = payload.errors ? Object.values(payload.errors).flat().join(' ') : '';
                        throw new Error(errors || payload.message || 'No se pudo guardar el contacto.');
                    }
                    contacts = contacts.filter(contact => String(contact.id) !== String(payload.data.id));
                    contacts.unshift(payload.data);
                    window.dispatchEvent(new CustomEvent('ticket-contact-created', { detail: payload.data }));
                    form.reset();
                    typeSelect.value = '';
                    typeValue.textContent = 'Selecciona tipo';
                    closeTypeOptions();
                    renderTypeOptions();
                    renderContacts();
                    if (createOnlyMode) {
                        closeModal();
                        return;
                    }
                    feedback.textContent = payload.message || 'Contacto guardado temporalmente en la gestión. Se registrará al confirmar el avance correspondiente.';
                    feedback.className = 'contacto-feedback success';
                } catch (error) {
                    feedback.textContent = error.message || 'No se pudo guardar el contacto.';
                    feedback.className = 'contacto-feedback error';
                } finally {
                    submitButton.disabled = false;
                }
            });
        })();
    </script>
    <script>
        (() => {
            const form = document.getElementById('asignacion-form');
            if (!form) return;

            function showConfirmModal() {
                const submitAction = form.dataset.confirmSubmitAction || '';
                const actionLabel = form.dataset.confirmActionLabel || 'Continuar';
                const modalHtml = `
                    <div id="custom-confirm-modal" style="display:flex;position:fixed;top:0;left:0;width:100vw;height:100vh;z-index:9999;background:rgba(0,0,0,0.8);align-items:center;justify-content:center;" role="dialog" aria-modal="true">
                        <div style="width:720px;max-width:92%;margin:0 auto;position:relative;border-radius:10px;background:#ffffff;box-shadow:0 20px 40px rgba(2,6,23,0.12);overflow:hidden;">
                            <button type="button" id="btn-close-icon-modal" style="position:absolute;right:16px;top:16px;height:44px;width:44px;border-radius:9999px;border:1px solid #e6e9ee;background:#fff;color:#6b7280;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;">
                                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
                            </button>
                            <div style="padding:40px 48px;text-align:center;">
                                <div style="margin:0 auto 24px;display:flex;height:64px;width:64px;align-items:center;justify-content:center;border-radius:9999px;border:1px solid #3b82f6;background:#eff6ff;color:#3b82f6;">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><path d="M12 17h.01"/></svg>
                                </div>
                                <h2 style="font-size:22px;font-weight:600;margin:0;color:#111827;">Confirmación</h2>
                                <p style="margin-top:12px;color:#6b7280;font-size:15px;line-height:1.6;">¿Estás seguro que deseas guardar y continuar con el proceso?</p>
                                <div style="margin-top:32px;display:flex;gap:12px;justify-content:center;flex-wrap:wrap;align-items:center;">
                                    <button type="button" id="btn-cancel-modal" style="min-width:120px;padding:10px 18px;border-radius:10px;border:1px solid #000000;background:#ffffff;color:#374151;font-weight:600;cursor:pointer;">Cancelar</button>
                                    <button type="button" id="btn-confirm-modal" style="min-width:120px;padding:10px 18px;border-radius:10px;background:#c71010;color:#ffffff;font-weight:600;border:none;cursor:pointer;">${actionLabel}</button>
                                </div>
                            </div>
                        </div>
                    </div>
                `;
                document.body.insertAdjacentHTML('beforeend', modalHtml);
                const modal = document.getElementById('custom-confirm-modal');
                const removeModal = () => modal?.remove();

                document.getElementById('btn-close-icon-modal')?.addEventListener('click', removeModal);
                document.getElementById('btn-cancel-modal')?.addEventListener('click', removeModal);
                document.getElementById('btn-confirm-modal')?.addEventListener('click', () => {
                    const confirmButton = document.getElementById('btn-confirm-modal');
                    const cancelButton = document.getElementById('btn-cancel-modal');
                    const closeButton = document.getElementById('btn-close-icon-modal');
                    if (confirmButton?.disabled) return;
                    if (confirmButton) {
                        confirmButton.disabled = true;
                        confirmButton.textContent = 'Guardando...';
                        confirmButton.style.opacity = '0.75';
                        confirmButton.style.cursor = 'wait';
                    }
                    if (cancelButton) cancelButton.disabled = true;
                    if (closeButton) closeButton.disabled = true;
                    form.dataset.confirmed = 'true';
                    if (submitAction) form.action = submitAction;
                    form.submit();
                });
            }

            form.addEventListener('submit', (event) => {
                if (event.defaultPrevented) return;
                if (event.submitter?.matches('[data-ticket-cancel]')) return;
                const actionInput = document.getElementById('form-action-input');
                if (actionInput && actionInput.name === '') return;
                if (form.dataset.confirmed === 'true') return;

                event.preventDefault();
                event.stopImmediatePropagation();

                const submitter = event.submitter;
                form.dataset.confirmSubmitAction = submitter?.getAttribute('formaction') || form.action;
                form.dataset.confirmActionLabel = submitter?.textContent.trim() || 'Continuar';
                showConfirmModal();
            });
        })();
    </script>
@endpush
