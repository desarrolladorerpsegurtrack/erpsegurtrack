@extends('dashboard.overview-1')
@section('title', $title ?? 'Despacho de mercadería')
@section('header', $title ?? 'Despacho de mercadería')
@section('breadcrumb')
    <nav aria-label="breadcrumb" class="flex hidden flex-1 xl:block">
        <ol class="flex items-center text-theme-1">
            <li><a href="{{ route('home') }}">Inicio</a></li>
            <li
                class="relative ml-5 pl-0.5 before:content-[''] before:w-[14px] before:h-[14px] before:bg-chevron-black before:transform before:rotate-[-90deg] before:bg-[length:100%] before:-ml-[1.125rem] before:absolute before:my-auto before:inset-y-0 text-slate-600 cursor-text">
                <span>{{ $title ?? 'Despacho de mercadería' }}</span>
            </li>
        </ol>
    </nav>
@endsection
@section('content')
    @php $persistedUnitLookup = array_fill_keys($persistedUnits ?? [], true); @endphp
    <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
        <h1 class="inline-flex min-w-0 flex-1 items-center gap-2 rounded-sm pr-2 text-2xl font-semibold text-slate-900">
            <span class="h-5 w-1.5 shrink-0 rounded-full bg-danger" aria-hidden="true"></span>
            <span class="truncate">{{ $title ?? 'Despacho de mercadería' }}</span>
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
    <div class="box box--stacked grid w-full min-w-0 max-w-full grid-cols-12" style="overflow-x: clip; overflow-y: visible;">
        <div class="col-span-12 min-w-0">
            <!-- Bloque 1: Información de Cotizaciones -->
            @if(isset($cotizaciones) && count($cotizaciones) > 0)
                @php
                    $cotizacionesToShow = collect($cotizaciones)->take(1);
                @endphp
                <div class="box min-w-0 max-w-full p-5">
                    <h2 class="mb-3 flex items-center gap-2 border-b pb-2 text-base font-semibold text-slate-800">
                        <i data-lucide="file-text" class="h-4 w-4 shrink-0 text-slate-500" aria-hidden="true"></i>
                        Información de la Cotización
                    </h2>
                    @php
                        $cotizacionesComentarios = $cotizacionesComentarios ?? collect([]);
                    @endphp
                    <div class="mb-4 overflow-x-auto">
                        <div class="grid items-stretch gap-4" style="min-width: 640px; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);">
                            @foreach($cotizacionesToShow as $cot)
                                @php
                                    $fechaEmision = data_get($cot, 'fechaEmision') ?? data_get($cot, 'fechaHoraEmision');
                                    $clienteDocumento = preg_replace('/\D/', '', data_get($cot, 'cliente_idcliente', ''));
                                    $clienteTipo = strlen($clienteDocumento) === 8 ? 'DNI' : (strlen($clienteDocumento) > 8 ? 'RUC' : 'Documento');
                                    $grupoCliente = trim((string) data_get($cot, 'grupo_cliente_label', ''));
                                @endphp
                                <div class="min-w-0" style="padding: 18px 20px; border: 2px solid #93c5fd; border-radius: 12px; background-color: #eff6ff;">
                                    <h3 class="mb-4 flex items-center gap-3 text-lg font-bold text-slate-900">
                                        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full" style="background-color: #dbeafe; color: #2563eb;">
                                            <i data-lucide="user" class="h-5 w-5" aria-hidden="true"></i>
                                        </span>
                                        Datos del Cliente
                                    </h3>
                                    <div class="space-y-2 text-sm text-slate-800">
                                        <div class="mb-2 break-words"><strong class="font-semibold text-slate-900">Fecha Emisión:</strong> @include('vistas._copyable_value', ['value' => $fechaEmision ? \Carbon\Carbon::parse($fechaEmision)->format('d/m/Y H:i') : '-', 'label' => 'fecha de emisión'])</div>
                                        <div class="mb-2 break-words"><strong class="font-semibold text-slate-900">{{ $clienteTipo }}:</strong> @include('vistas._copyable_value', ['value' => data_get($cot, 'cliente_idcliente', '-'), 'label' => $clienteTipo])</div>
                                        <div class="mb-2 break-words"><strong class="font-semibold text-slate-900">Cliente:</strong> @include('vistas._copyable_value', ['value' => $cot->razonSocial ?? $cot->nombreComercial ?? $cot->cliente_label ?? '-', 'label' => 'cliente'])</div>
                                        <div class="mb-2 break-words"><strong class="font-semibold text-slate-900">Correo:</strong> @include('vistas._copyable_value', ['value' => $cot->correo ?? $cot->cliente_correo ?? 'No tiene correo', 'label' => 'correo'])</div>
                                        <div class="mb-2 break-words"><strong class="font-semibold text-slate-900">Teléfono:</strong> @include('vistas._copyable_value', ['value' => $cot->telefono ?? $cot->cliente_telefono ?? 'No tiene teléfono', 'label' => 'teléfono'])</div>
                                        <div class="mb-2 break-words"><strong class="font-semibold text-slate-900">Dirección:</strong> @include('vistas._copyable_value', ['value' => $cot->direccion ?? $cot->cliente_direccion ?? 'No tiene dirección', 'label' => 'dirección'])</div>
                                        <div class="mb-2 break-words"><strong class="font-semibold text-slate-900">Grupo Cliente:</strong> @include('vistas._copyable_value', ['value' => $grupoCliente !== '' ? $grupoCliente : 'No tiene grupo', 'label' => 'grupo de cliente'])</div>
                                    </div>
                                </div>

                                <div class="min-w-0" style="padding: 16px 20px; border: 2px solid #fde68a; border-radius: 12px; background-color: #fffbeb;">
                                    <h3 class="mb-4 flex items-center gap-3 text-base font-bold text-slate-900">
                                        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full" style="background-color: #fef3c7; color: #d97706;">
                                            <i data-lucide="message-circle" class="h-5 w-5" aria-hidden="true"></i>
                                        </span>
                                        Comentarios de la Cotización
                                    </h3>
                                    @if($cotizacionesComentarios->isNotEmpty())
                                        <ol class="m-0 space-y-1 pl-5 text-sm text-slate-700">
                                            @foreach($cotizacionesComentarios as $comentario)
                                                @if(!empty($comentario->comentario))
                                                    <li class="mb-3 list-decimal break-words">{{ $comentario->comentario }}</li>
                                                @endif
                                            @endforeach
                                        </ol>
                                    @else
                                        <div class="pl-5 text-sm text-slate-600">No hay comentarios</div>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    </div>
                    <h2 class="mb-3 flex items-center gap-2 border-b pb-2 text-base font-semibold text-slate-800">
                        <i data-lucide="package" class="h-4 w-4 shrink-0 text-slate-500" aria-hidden="true"></i>
                        Asignación de Equipo
                    </h2>
                    @if(($operationFlow ?? null) === 'accessory_installation' && (int) ($ticket->tipoOperacion_idtipoOperacion ?? 0) === 13)
                        <form id="imei-form" class="w-full min-w-0" method="POST" action="{{ $advanceUrl ?? '#' }}" data-options-refresh-url="{{ route('modules.tickets.assignment-options', ['ticketId' => $ticket->idticket, 'vistaId' => 9]) }}" data-lock-action="ticket.vista" data-operation-flow="accessory_installation" novalidate>
                            @csrf
                            <div id="nia-imei-validation-error" class="hidden mb-4 rounded-md border border-danger/20 bg-danger/10 px-4 py-3 text-sm text-danger" role="alert"></div>
                            @if(trim((string) ($accessoryInstallationDispatchError ?? '')) !== '')
                                <div class="mb-4 rounded-lg border border-danger/30 bg-danger/5 p-4 text-sm text-danger" role="alert">
                                    {{ $accessoryInstallationDispatchError }}
                                </div>
                            @endif
                            @php
                                $dispatchRows = collect($accessoryInstallationDispatchRows ?? []);
                                $persistedDispatchPlates = collect(data_get(
                                    $tempData ?? [],
                                    'operation_13.view_9.selected_vehicle_plates',
                                    []
                                ))
                                    ->filter(fn ($plate) => is_scalar($plate))
                                    ->map(fn ($plate) => mb_strtoupper(trim((string) $plate)))
                                    ->filter()
                                    ->unique()
                                    ->all();
                                $selectedDispatchPlates = collect(old(
                                    'operation_13_selected_plates',
                                    $persistedDispatchPlates
                                ))
                                    ->filter(fn ($plate) => is_scalar($plate))
                                    ->map(fn ($plate) => mb_strtoupper(trim((string) $plate)))
                                    ->filter()
                                    ->unique()
                                    ->all();
                                $sensorSlots = $dispatchRows->map(fn ($row) => count($row['sensors'] ?? []))->max() ?? 0;
                                $accessorySlots = $dispatchRows->map(fn ($row) => count($row['accessories'] ?? []))->max() ?? 0;
                                $dispatchTableMinWidth = 640 + (520 * ($sensorSlots + $accessorySlots));
                            @endphp
                            @if($dispatchRows->isNotEmpty())
                                <div class="w-full min-w-0 max-w-full overflow-hidden rounded-3xl border border-slate-200 bg-slate-50 shadow-sm">
                                    <div class="assignment-table-scroll w-full min-w-0 max-w-full overflow-x-auto overscroll-x-contain">
                                        <table class="min-w-full table-fixed text-left text-sm text-slate-600" style="width: 100%; min-width: {{ $dispatchTableMinWidth }}px;">
                                            <thead class="bg-slate-200 text-xs uppercase tracking-[0.16em] text-slate-700">
                                                <tr>
                                                    <th class="whitespace-nowrap px-4 py-3 text-center" style="width: 64px;">
                                                        <input type="checkbox" data-dispatch-row-toggle
                                                            class="h-7 w-7" style="width: 28px !important; height: 28px !important; min-width: 28px !important; min-height: 28px !important; color: #c71010 !important; accent-color: #c71010 !important; border: 2px solid #c71010 !important; --tw-ring-color: rgba(180, 27, 41, 0.2) !important;"
                                                            aria-label="Marcar o desmarcar todas las filas">
                                                    </th>
                                                    <th class="whitespace-nowrap px-4 py-3" style="width: 180px;">Vehículo</th>
                                                    <th class="whitespace-nowrap px-4 py-3" style="width: 180px;">Plataforma</th>
                                                    @for($sensorSlot = 1; $sensorSlot <= $sensorSlots; $sensorSlot++)
                                                        <th class="whitespace-nowrap px-4 py-3" style="width: 260px;">Sensor {{ $sensorSlot }}</th>
                                                        <th class="whitespace-nowrap px-4 py-3" style="width: 260px;">IMEI sensor {{ $sensorSlot }}</th>
                                                    @endfor
                                                    @for($accessorySlot = 1; $accessorySlot <= $accessorySlots; $accessorySlot++)
                                                        <th class="whitespace-nowrap px-4 py-3" style="width: 260px;">Accesorio {{ $accessorySlot }}</th>
                                                        <th class="whitespace-nowrap px-4 py-3" style="width: 260px;">IMEI accesorio {{ $accessorySlot }}</th>
                                                    @endfor
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach($dispatchRows as $dispatchRow)
                                                    @php
                                                        $dispatchPlateKey = mb_strtoupper(trim((string) $dispatchRow['vehicle_plate']));
                                                        $isNiaPartialLocked = in_array($dispatchPlateKey, $selectedDispatchPlates, true);
                                                        $confirmationStatus = in_array($dispatchPlateKey, $persistedDispatchPlates, true)
                                                            ? 'confirmed'
                                                            : 'pending';
                                                    @endphp
                                                    <tr class="border-t border-slate-200 {{ !empty($showRowConfirmationStatus) && in_array($dispatchPlateKey, $persistedDispatchPlates, true) ? 'confirmation-row-confirmed' : 'bg-white' }}" data-dispatch-row
                                                        data-nia-partial-locked-row="{{ $isNiaPartialLocked ? 'true' : 'false' }}">
                                                        <td class="px-4 py-4 text-center">
                                                            @if(($partialMode ?? false) && $isNiaPartialLocked)
                                                                <input type="hidden" name="operation_13_selected_plates[]" value="{{ $dispatchRow['vehicle_plate'] }}">
                                                            @endif
                                                            <input type="checkbox" name="operation_13_selected_plates[]"
                                                                value="{{ $dispatchRow['vehicle_plate'] }}"
                                                                @checked(in_array(mb_strtoupper(trim((string) $dispatchRow['vehicle_plate'])), $selectedDispatchPlates, true))
                                                                data-dispatch-row-select data-row-completion-item
                                                                @disabled(($partialMode ?? false) && $isNiaPartialLocked)
                                                                class="h-7 w-7" style="width: 28px !important; height: 28px !important; min-width: 28px !important; min-height: 28px !important; color: #c71010 !important; accent-color: #c71010 !important; border: 2px solid #c71010 !important; --tw-ring-color: rgba(180, 27, 41, 0.2) !important;"
                                                                aria-label="Marcar {{ $dispatchRow['vehicle_plate'] }} para despachar">
                                                        </td>
                                                        <td class="break-words px-4 py-4 font-semibold text-slate-900">
                                                            {{ $dispatchRow['vehicle_plate'] }}
                                                            @include('vistas._confirmation_status', ['confirmationStatus' => $confirmationStatus])
                                                        </td>
                                                        <td class="break-words px-4 py-4 text-slate-900">{{ $dispatchRow['platform'] !== '' ? $dispatchRow['platform'] : 'Sin plataforma' }}</td>
                                                        @for($sensorIndex = 0; $sensorIndex < $sensorSlots; $sensorIndex++)
                                                            @php $sensor = $dispatchRow['sensors'][$sensorIndex] ?? null; @endphp
                                                            @if($sensor)
                                                                @php
                                                                    $sensorImeis = (array) ($sensor['availableImeis'] ?? []);
                                                                    $selectedSensorImei = (string) old(
                                                                        "operation_13_imeis.{$sensor['detailId']}.{$sensor['unitIndex']}",
                                                                        $sensor['selectedImei'] ?? ''
                                                                    );
                                                                    if ($selectedSensorImei !== '' && !in_array($selectedSensorImei, $sensorImeis, true)) {
                                                                        $sensorImeis[] = $selectedSensorImei;
                                                                    }
                                                                @endphp
                                                                <td class="break-words px-4 py-4 text-slate-900">{{ $sensor['product'] }}</td>
                                                                <td class="px-4 py-3">
                                                                    <select name="operation_13_imeis[{{ $sensor['detailId'] }}][{{ $sensor['unitIndex'] }}]"
                                                                        data-valid-imeis='@json($sensorImeis)'
                                                                        data-placeholder="Selecciona IMEI"
                                                                        data-refresh-list="imeis"
                                                                        data-refresh-device-id="{{ $sensor['almacenId'] ?? '' }}"
                                                                        @disabled(($partialMode ?? false) && $isNiaPartialLocked)
                                                                        class="imei-input tom-select tom-select--compact form-control w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 focus:border-primary focus:ring-1 focus:ring-primary">
                                                                        <option value="">Selecciona IMEI</option>
                                                                        @foreach($sensorImeis as $sensorImei)
                                                                            <option value="{{ $sensorImei }}" @selected($selectedSensorImei === (string) $sensorImei)>{{ $sensorImei }}</option>
                                                                        @endforeach
                                                                    </select>
                                                                    <div data-imei-duplicate-error class="mt-1 hidden text-xs font-semibold text-danger">IMEI duplicado. Selecciona un IMEI único.</div>
                                                                </td>
                                                            @else
                                                                <td class="px-4 py-4 text-slate-400">—</td>
                                                                <td class="px-4 py-3 text-slate-400">—</td>
                                                            @endif
                                                        @endfor
                                                        @for($accessoryIndex = 0; $accessoryIndex < $accessorySlots; $accessoryIndex++)
                                                            @php $accessory = $dispatchRow['accessories'][$accessoryIndex] ?? null; @endphp
                                                            @if($accessory)
                                                                @php
                                                                    $accessoryImeis = (array) ($accessory['availableImeis'] ?? []);
                                                                    $selectedAccessoryImei = (string) old(
                                                                        "operation_13_imeis.{$accessory['detailId']}.{$accessory['unitIndex']}",
                                                                        $accessory['selectedImei'] ?? ''
                                                                    );
                                                                    if ($selectedAccessoryImei !== '' && !in_array($selectedAccessoryImei, $accessoryImeis, true)) {
                                                                        $accessoryImeis[] = $selectedAccessoryImei;
                                                                    }
                                                                @endphp
                                                                <td class="break-words px-4 py-4 text-slate-900">{{ $accessory['product'] }}</td>
                                                                <td class="px-4 py-3">
                                                                    <select name="operation_13_imeis[{{ $accessory['detailId'] }}][{{ $accessory['unitIndex'] }}]"
                                                                        data-valid-imeis='@json($accessoryImeis)'
                                                                        data-placeholder="Selecciona IMEI"
                                                                        data-refresh-list="imeis"
                                                                        data-refresh-device-id="{{ $accessory['almacenId'] ?? '' }}"
                                                                        @disabled(($partialMode ?? false) && $isNiaPartialLocked)
                                                                        class="imei-input tom-select tom-select--compact form-control w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 focus:border-primary focus:ring-1 focus:ring-primary">
                                                                        <option value="">Selecciona IMEI</option>
                                                                        @foreach($accessoryImeis as $accessoryImei)
                                                                            <option value="{{ $accessoryImei }}" @selected($selectedAccessoryImei === (string) $accessoryImei)>{{ $accessoryImei }}</option>
                                                                        @endforeach
                                                                    </select>
                                                                    <div data-imei-duplicate-error class="mt-1 hidden text-xs font-semibold text-danger">IMEI duplicado. Selecciona un IMEI único.</div>
                                                                </td>
                                                            @else
                                                                <td class="px-4 py-4 text-slate-400">—</td>
                                                                <td class="px-4 py-3 text-slate-400">—</td>
                                                            @endif
                                                        @endfor
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            @else
                                <div class="rounded-3xl border border-slate-200 bg-slate-50 p-6 text-slate-600">
                                    No hay sensores o accesorios pendientes de despacho.
                                </div>
                            @endif
                            @include('vistas._previous_comments')
                            <div class="mt-6">
                                <label for="comentario" class="mb-2 inline-block font-medium text-slate-600">Comentario / Observaciones *</label>
                                <textarea id="comentario" name="comentario" rows="3" required maxlength="300"
                                    class="form-control w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900"
                                    placeholder="Añade un comentario sobre el despacho...">{{ old('comentario', data_get($tempData ?? [], 'operation_13.view_9.comment', '')) }}</textarea>
                            </div>
                            <div class="mt-6 flex flex-wrap items-center justify-end gap-3">
                                @include('vistas._actions')
                            </div>
                        </form>
                    @else
                    <form id="imei-form" class="w-full min-w-0" method="POST" action="{{ $advanceUrl ?? '#' }}" data-options-refresh-url="{{ route('modules.tickets.assignment-options', ['ticketId' => $ticket->idticket, 'vistaId' => 2]) }}" data-lock-action="ticket.vista" @if($partialMode ?? false) novalidate @endif>
                        @csrf
                        @if(isset($equipamiento) && count($equipamiento) > 0)
                        @php
                            $productAssignments = $componentAssignments['products'] ?? [];
                            $sensorAssignments = $componentAssignments['sensors'] ?? [];
                            $accessoryAssignments = $componentAssignments['accessories'] ?? [];
                            $productSlots = collect($productAssignments)
                                ->groupBy(fn($component) => $component['equipmentDetailId'] . '_' . $component['equipmentIndex'])
                                ->map(fn($components) => $components->count())
                                ->max() ?? 0;
                            $sensorSlots = collect($sensorAssignments)
                                ->groupBy(fn($component) => $component['equipmentDetailId'] . '_' . $component['equipmentIndex'])
                                ->map(fn($components) => $components->count())
                                ->max() ?? 0;
                            $accessorySlots = collect($accessoryAssignments)
                                ->groupBy(fn($component) => $component['equipmentDetailId'] . '_' . $component['equipmentIndex'])
                                ->map(fn($components) => $components->count())
                                ->max() ?? 0;
                            $hasComponentColumns = $productSlots + $sensorSlots + $accessorySlots > 0;
                            $tableMinWidth = 1470 + (550 * ($productSlots + $sensorSlots + $accessorySlots));
                        @endphp
                            <div class="w-full min-w-0 max-w-full overflow-hidden rounded-3xl border border-slate-200 bg-slate-50 shadow-sm">
                            <div class="assignment-table-scroll w-full min-w-0 max-w-full overflow-x-auto overscroll-x-contain">
                            <table class="min-w-full table-fixed text-left text-sm text-slate-600" style="width: 100%; min-width: {{ $tableMinWidth }}px;">
                                    <thead class="bg-slate-200 text-xs uppercase tracking-[0.16em] text-slate-700">
                                        <tr>
                                            <th class="whitespace-nowrap px-2 py-3 text-center" style="width: 64px;">
                                                <input type="checkbox" data-row-completion-toggle
                                                    class="h-7 w-7" style="width: 28px !important; height: 28px !important; min-width: 28px !important; min-height: 28px !important; color: #c71010 !important; accent-color: #c71010 !important; border: 2px solid #c71010 !important; --tw-ring-color: rgba(180, 27, 41, 0.2) !important;"
                                                    aria-label="Marcar o desmarcar todas las filas">
                                            </th>
                                            <th class="whitespace-nowrap px-4 py-3" style="width: {{ $hasComponentColumns ? '300px' : '25%' }};">Producto</th>
                                            <th class="whitespace-nowrap px-4 py-3" style="width: {{ $hasComponentColumns ? '150px' : '12%' }};">Vehículo</th>
                                            <th class="whitespace-nowrap px-4 py-3" style="width: {{ $hasComponentColumns ? '200px' : '16%' }};">Operador</th>
                                            <th class="whitespace-nowrap px-4 py-3" style="width: {{ $hasComponentColumns ? '200px' : '16%' }};">Número telefónico</th>
                                            <th class="whitespace-nowrap px-4 py-3" style="width: 240px; min-width: 240px;">IMEI</th>
                                            <th class="whitespace-nowrap px-4 py-3" style="width: {{ $hasComponentColumns ? '160px' : '15%' }};">Plataforma</th>
                                        @for($productSlot = 1; $productSlot <= $productSlots; $productSlot++)
                                            <th class="whitespace-nowrap px-4 py-3" style="width: 270px;">PRODUCTO {{ $productSlot }}</th>
                                            <th class="whitespace-nowrap px-4 py-3" style="width: 280px;">IMEI PRODUCTO {{ $productSlot }}</th>
                                        @endfor
                                        @for($sensorSlot = 1; $sensorSlot <= $sensorSlots; $sensorSlot++)
                                            <th class="whitespace-nowrap px-4 py-3" style="width: 270px;">SENSOR {{ $sensorSlot }}</th>
                                            <th class="whitespace-nowrap px-4 py-3" style="width: 280px;">IMEI SENSOR {{ $sensorSlot }}</th>
                                        @endfor
                                        @for($accessorySlot = 1; $accessorySlot <= $accessorySlots; $accessorySlot++)
                                            <th class="whitespace-nowrap px-4 py-3" style="width: 270px;">ACCESORIO {{ $accessorySlot }}</th>
                                            <th class="whitespace-nowrap px-4 py-3" style="width: 280px;">IMEI ACCESORIO {{ $accessorySlot }}</th>
                                        @endfor
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($equipamiento as $item)
                                            @php
                                                $availableImeis = is_array($item->availableImeis ?? null)
                                                    ? $item->availableImeis
                                                    : [];
                                                $availableImeis = array_values(array_unique(array_filter($availableImeis, fn($value) => trim((string) $value) !== '')));
                                            @endphp
                                            @for($i = 0; $i < (int) $item->cantidad; $i++)
                                                @php
                                                    $unitKey = (string) $item->iddetalleCotizacion . ':' . $i;
                                                    $isPersistedUnit = isset($persistedUnitLookup[$unitKey]);
                                                    $returnInfo = $returnedEquipmentUnits[$unitKey] ?? [];
                                                    $isReturnedUnit = ($returnInfo['status'] ?? '') === 'returned';
                                                    $isConfirmedRow = in_array($unitKey, $rowCompletionSelected ?? [], true);
                                                    $confirmationStatus = $isReturnedUnit
                                                        ? 'returned'
                                                        : ((!empty($rowCompletionSaved) && $isConfirmedRow) ? 'confirmed' : 'pending');
                                                    $equipmentKey = (string) $item->iddetalleCotizacion . '_' . $i;
                                                    $productsForRow = collect($productAssignments)
                                                        ->filter(fn($component) => $component['equipmentDetailId'] . '_' . $component['equipmentIndex'] === $equipmentKey)
                                                        ->values();
                                                    $sensorsForRow = collect($sensorAssignments)
                                                        ->filter(fn($component) => $component['equipmentDetailId'] . '_' . $component['equipmentIndex'] === $equipmentKey)
                                                        ->values();
                                                    $accessoriesForRow = collect($accessoryAssignments)
                                                        ->filter(fn($component) => $component['equipmentDetailId'] . '_' . $component['equipmentIndex'] === $equipmentKey)
                                                        ->values();
                                                    $planIds = $item->planes_seleccionados[$i] ?? [];
                                                        $operatorOptions = $item->numeros_disponibles_por_operador ?? [];
                                                        $operatorId = (string) old(
                                                            "operadores.{$item->iddetalleCotizacion}.{$i}",
                                                            $item->operadores_seleccionados[$i] ?? ''
                                                        );
                                                    $operator = collect($operadores ?? [])->firstWhere('idoperador', $operatorId);
                                                    $operatorName = trim((string) ($operator->nombre ?? ''));
                                                    $isMultiOperator = mb_strtoupper($operatorName, 'UTF-8') === 'MULTIOPERADOR';
                                                    $currentNumero = old(
                                                        "numeros.{$item->iddetalleCotizacion}.{$i}",
                                                        $tempData['numeros'][$item->iddetalleCotizacion][$i] ?? ''
                                                    );
                                                    $availableNumeroValues = collect($operatorOptions[$operatorId] ?? [])
                                                        ->map(fn ($number) => (string) $number)
                                                        ->values()
                                                        ->all();
                                                    $currentNumeroValue = trim((string) $currentNumero);
                                                    if ($currentNumeroValue !== '' && !in_array($currentNumeroValue, $availableNumeroValues, true)) {
                                                        $availableNumeroValues[] = $currentNumeroValue;
                                                    }
                                                    $operatorOptionsForRow = $operatorOptions;
                                                    $operatorOptionsForRow[$operatorId] = $availableNumeroValues;
                                                    $availableNumeros = collect($availableNumeroValues)
                                                        ->map(fn ($number) => (object) ['numeroTelefonico' => $number])
                                                        ->all();
                                                    $validNumeroValues = collect($availableNumeros)
                                                        ->pluck('numeroTelefonico')
                                                        ->map(fn ($number) => (string) $number)
                                                        ->values()
                                                        ->all();
                                                    $platforms = collect(is_array($planIds) ? $planIds : [])
                                                        ->map(function ($planId) use ($servicios) {
                                                            [$serviceId] = array_pad(explode('_', (string) $planId, 2), 2, '');
                                                            $service = collect($servicios ?? [])->firstWhere('iddetalleCotizacion', $serviceId);
                                                            if (!$service) {
                                                                return null;
                                                            }

                                                            $serviceType = mb_strtolower((string) ($service->tipo_nombre ?? ''), 'UTF-8');
                                                            if (!str_contains($serviceType, 'plan')) {
                                                                return null;
                                                            }

                                                            return trim((string) ($service->plataforma ?? ''));
                                                        })
                                                        ->filter()
                                                        ->unique()
                                                        ->values();
                                                @endphp
                                                @continue(isset($activeEquipmentUnitKeys) && !in_array($unitKey, $activeEquipmentUnitKeys, true) && empty($showCompletedViewHistory))
                                                <tr data-returned-row="{{ $isReturnedUnit ? 'true' : 'false' }}"
                                                    data-persisted-unit="{{ $isPersistedUnit ? 'true' : 'false' }}"
                                                    class="border-t border-slate-300 {{ !empty($showRowConfirmationStatus) && !empty($rowCompletionSaved) && $isConfirmedRow && !$isReturnedUnit ? 'confirmation-row-confirmed' : 'bg-white' }} {{ !empty($showRowConfirmationStatus) && !empty($rowCompletionSaved) && $isConfirmedRow && !$isReturnedUnit && $isPersistedUnit ? 'opacity-75' : '' }}">
                                                    <td class="px-2 py-4 text-center">
                                                        @if(($partialMode ?? false) && in_array($unitKey, $rowCompletionSelected ?? [], true))
                                                            <input type="hidden" name="row_completion[{{ $vista->idvista }}][]" value="{{ $unitKey }}">
                                                        @endif
                                                        <input type="checkbox" data-row-completion-item name="row_completion[{{ $vista->idvista }}][]" value="{{ $unitKey }}"
                                                            class="h-7 w-7" style="width: 28px !important; height: 28px !important; min-width: 28px !important; min-height: 28px !important; color: #c71010 !important; accent-color: #c71010 !important; border: 2px solid #c71010 !important; --tw-ring-color: rgba(180, 27, 41, 0.2) !important;"
                                                            aria-label="Marcar fila {{ $i + 1 }} como completada"
                                                            @checked($isPersistedUnit || in_array($unitKey, $rowCompletionSelected ?? [], true))
                                                            @disabled($isPersistedUnit || (($partialMode ?? false) && in_array($unitKey, $rowCompletionSelected ?? [], true)))>
                                                    </td>
                                                    <td class="break-words px-4 py-4 text-slate-900">
                                                        <div class="flex min-w-0 items-start gap-2">
                                                            <span class="min-w-0 break-words">{{ $item->producto }}</span>
                                                            @include('vistas._confirmation_status', ['confirmationStatus' => $confirmationStatus])
                                                        </div>
                                                    </td>
                                                    <td class="px-4 py-3 text-slate-900">
                                                        @php
                                                            $placaAsignada = old(
                                                                "placas.{$item->iddetalleCotizacion}.{$i}",
                                                                $tempData['placas'][$item->iddetalleCotizacion][$i] ?? ''
                                                            );
                                                        @endphp
                                                        {{ trim((string) $placaAsignada) !== '' ? $placaAsignada : 'Sin vehículo asignado' }}
                                                    </td>
                                                    <td class="px-4 py-3">
                                                        <select name="operadores[{{ $item->iddetalleCotizacion }}][{{ $i }}]"
                                                            class="operator-select tom-select tom-select--compact form-control w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 focus:border-primary focus:ring-1 focus:ring-primary"
                                                            data-refresh-list="operators"
                                                            data-placeholder="Selecciona operador"
                                                            data-phone-options='@json($operatorOptionsForRow)'
                                                            data-operator-label="operator-label-{{ $item->iddetalleCotizacion }}-{{ $i }}" @if($isPersistedUnit || (($partialMode ?? false) && !$isReturnedUnit && $operatorId !== '' && empty($canCorrectVista2Assignments))) disabled @endif>
                                                            <option value="">Selecciona operador</option>
                                                            @foreach($operadores ?? [] as $operador)
                                                                <option value="{{ $operador->idoperador }}" @selected($operatorId === (string) $operador->idoperador)>
                                                                    {{ $operador->nombre }}
                                                                </option>
                                                            @endforeach
                                                        </select>
                                                        <div id="operator-label-{{ $item->iddetalleCotizacion }}-{{ $i }}"
                                                            class="operator-assignment-error mt-1 hidden text-xs font-semibold text-danger"
                                                            data-multi-message="MULTIOPERADOR no es válido para números telefónicos."
                                                            data-multi="{{ $isMultiOperator }}">
                                                        </div>
                                                    </td>
                                                    <td class="px-4 py-3">
                                                        <select name="numeros[{{ $item->iddetalleCotizacion }}][{{ $i }}]"
                                                            data-valid-numeros='@json($validNumeroValues)'
                                                            class="numero-input numero-select tom-select tom-select--compact form-control w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 focus:border-primary focus:ring-1 focus:ring-primary"
                                                            data-refresh-list="numbers"
                                                            data-placeholder="Selecciona número"
                                                            {{ $isMultiOperator || $operatorName === '' || $isPersistedUnit || (($partialMode ?? false) && !$isReturnedUnit && trim((string) $currentNumero) !== '' && empty($canCorrectVista2Assignments)) ? 'disabled' : '' }}>
                                                            <option value="">Selecciona número telefónico</option>
                                                            @foreach($availableNumeros as $num)
                                                                <option value="{{ $num->numeroTelefonico }}" @selected((string) $currentNumero === (string) $num->numeroTelefonico)>
                                                                    {{ $num->numeroTelefonico }}
                                                                </option>
                                                            @endforeach
                                                        </select>
                                                        @if(!$isMultiOperator && $operatorName !== '' && empty($availableNumeros))
                                                            <div class="numero-error mt-1 text-xs text-danger">No hay números disponibles para este operador.</div>
                                                        @else
                                                            <div class="numero-error mt-1 hidden text-xs text-danger">Selecciona un número disponible de este operador.</div>
                                                        @endif
                                                    </td>
                                                    <td class="px-4 py-3">
                                                        @php
                                                            $currentImei = old("imeis.{$item->iddetalleCotizacion}.{$i}", $tempData['imeis'][$item->iddetalleCotizacion][$i] ?? '');
                                                            $isInvalid = in_array($currentImei, session('invalidImeis', [])) && trim($currentImei) !== '';
                                                            $rowAvailableImeis = $availableImeis;
                                                            if (trim((string) $currentImei) !== '' && !in_array($currentImei, $rowAvailableImeis, true)) {
                                                                $rowAvailableImeis[] = $currentImei;
                                                            }
                                                        @endphp
                                                        <select name="imeis[{{ $item->iddetalleCotizacion }}][{{ $i }}]"
                                                            data-valid-imeis='@json($rowAvailableImeis)'
                                                            data-refresh-list="imeis"
                                                            data-refresh-device-id="{{ $item->almacen_idalmacen ?? '' }}"
                                                            class="imei-input tom-select tom-select--compact form-control w-full rounded-lg border {{ $isInvalid ? 'border-danger  text-danger' : 'border-slate-300' }} px-3 py-2 text-sm text-slate-900 transition duration-200 ease-in-out focus:border-primary focus:ring-1 focus:ring-primary" @if($isPersistedUnit || (($partialMode ?? false) && !$isReturnedUnit && trim((string) $currentImei) !== '' && empty($canCorrectVista2Assignments))) disabled @endif>
                                                            <option value="">{{ 'Selecciona IMEI ' . ($i + 1) }}</option>
                                                            @foreach($rowAvailableImeis as $avImei)
                                                                <option value="{{ $avImei }}" {{ $currentImei == $avImei ? 'selected' : '' }}>{{ $avImei }}</option>
                                                            @endforeach
                                                        </select>
                                                        @if($isInvalid)
                                                            <div class="text-danger text-xs mt-1 font-semibold">IMEI incorrecto escribe otro IMEI</div>
                                                        @endif
                                                        <div class="imei-error text-danger text-xs mt-1 hidden">El IMEI ingresado no existe
                                                            o no corresponde a este producto.</div>
                                                    </td>
                                                    <td class="px-4 py-4 align-top text-slate-900">
                                                        @if($platforms->isEmpty())
                                                            <span class="text-slate-500">Sin plataforma</span>
                                                        @else
                                                            <ul class="m-0 list-none space-y-1 p-0">
                                                                @foreach($platforms as $platform)
                                                                    <li class="break-words font-bold mb-1">{{ $platform }}</li>
                                                                @endforeach
                                                            </ul>
                                                        @endif
                                                    </td>
                                                    @for($productIndex = 0; $productIndex < $productSlots; $productIndex++)
                                                        @php $product = $productsForRow[$productIndex] ?? null; @endphp
                                                        @if($product)
                                                            @php
                                                                $componentImei = old(
                                                                    "component_imeis.{$product['detailId']}.{$product['unitIndex']}",
                                                                    $product['selectedImei'] ?? ''
                                                                );
                                                                $componentInvalid = in_array($componentImei, session('invalidImeis', [])) && trim((string) $componentImei) !== '';
                                                                $productImeis = is_array($product['availableImeis'] ?? null) ? $product['availableImeis'] : [];
                                                                if (trim((string) $componentImei) !== '' && !in_array($componentImei, $productImeis, true)) {
                                                                    $productImeis[] = $componentImei;
                                                                }
                                                            @endphp
                                                            <td class="break-words px-4 py-4 text-slate-900">{{ $product['producto'] }}</td>
                                                            <td class="px-4 py-3">
                                                                <select name="component_imeis[{{ $product['detailId'] }}][{{ $product['unitIndex'] }}]"
                                                                    data-valid-imeis='@json($productImeis)'
                                                                    data-component-category="Producto"
                                                                    data-refresh-list="imeis"
                                                                    data-refresh-device-id="{{ $product['almacen_idalmacen'] ?? '' }}"
                                                                    class="imei-input component-imei-input tom-select tom-select--compact form-control w-full rounded-lg border {{ $componentInvalid ? 'border-danger text-danger' : 'border-slate-300' }} px-3 py-2 text-sm text-slate-900 transition duration-200 ease-in-out focus:border-primary focus:ring-1 focus:ring-primary"
                                                                    style="min-width: 240px; width: 100%;" @if($isPersistedUnit || (($partialMode ?? false) && !$isReturnedUnit && trim((string) $componentImei) !== '' && empty($canCorrectVista2Assignments))) disabled @endif>
                                                                    <option value="">Selecciona IMEI</option>
                                                                    @foreach($productImeis as $availableImei)
                                                                        <option value="{{ $availableImei }}" {{ $componentImei === $availableImei ? 'selected' : '' }}>{{ $availableImei }}</option>
                                                                    @endforeach
                                                                </select>
                                                                <div class="imei-error text-danger text-xs mt-1 hidden">El IMEI no existe o no corresponde a este producto.</div>
                                                            </td>
                                                        @else
                                                            <td class="px-4 py-4 text-slate-500">Sin productos</td>
                                                            <td class="px-4 py-3 text-slate-400">—</td>
                                                        @endif
                                                    @endfor
                                                    @for($sensorIndex = 0; $sensorIndex < $sensorSlots; $sensorIndex++)
                                                        @php $sensor = $sensorsForRow[$sensorIndex] ?? null; @endphp
                                                        @if($sensor)
                                                            @php
                                                                $componentImei = old(
                                                                    "component_imeis.{$sensor['detailId']}.{$sensor['unitIndex']}",
                                                                    $sensor['selectedImei'] ?? ''
                                                                );
                                                                $componentInvalid = in_array($componentImei, session('invalidImeis', [])) && trim((string) $componentImei) !== '';
                                                                $sensorImeis = is_array($sensor['availableImeis'] ?? null) ? $sensor['availableImeis'] : [];
                                                                if (trim((string) $componentImei) !== '' && !in_array($componentImei, $sensorImeis, true)) {
                                                                    $sensorImeis[] = $componentImei;
                                                                }
                                                            @endphp
                                                            <td class="break-words px-4 py-4 text-slate-900">{{ $sensor['producto'] }}</td>
                                                            <td class="px-4 py-3">
                                                                <select name="component_imeis[{{ $sensor['detailId'] }}][{{ $sensor['unitIndex'] }}]"
                                                                    data-valid-imeis='@json($sensorImeis)'
                                                                    data-component-category="Sensor"
                                                                    data-refresh-list="imeis"
                                                                    data-refresh-device-id="{{ $sensor['almacen_idalmacen'] ?? '' }}"
                                                                    class="imei-input component-imei-input tom-select tom-select--compact form-control w-full rounded-lg border {{ $componentInvalid ? 'border-danger text-danger' : 'border-slate-300' }} px-3 py-2 text-sm text-slate-900 transition duration-200 ease-in-out focus:border-primary focus:ring-1 focus:ring-primary"
                                                                    style="min-width: 240px; width: 100%;" @if($isPersistedUnit || (($partialMode ?? false) && !$isReturnedUnit && trim((string) $componentImei) !== '' && empty($canCorrectVista2Assignments))) disabled @endif>
                                                                    <option value="">Selecciona IMEI</option>
                                                                    @foreach($sensorImeis as $availableImei)
                                                                        <option value="{{ $availableImei }}" {{ $componentImei === $availableImei ? 'selected' : '' }}>{{ $availableImei }}</option>
                                                                    @endforeach
                                                                </select>
                                                                <div class="imei-error text-danger text-xs mt-1 hidden">El IMEI no existe o no corresponde a este sensor.</div>
                                                            </td>
                                                        @else
                                                            <td class="px-4 py-4 text-slate-500">Sin sensores</td>
                                                            <td class="px-4 py-3 text-slate-400">—</td>
                                                        @endif
                                                    @endfor
                                                    @for($accessoryIndex = 0; $accessoryIndex < $accessorySlots; $accessoryIndex++)
                                                        @php $accessory = $accessoriesForRow[$accessoryIndex] ?? null; @endphp
                                                        @if($accessory)
                                                            @php
                                                                $componentImei = old(
                                                                    "component_imeis.{$accessory['detailId']}.{$accessory['unitIndex']}",
                                                                    $accessory['selectedImei'] ?? ''
                                                                );
                                                                $componentInvalid = in_array($componentImei, session('invalidImeis', [])) && trim((string) $componentImei) !== '';
                                                                $accessoryImeis = is_array($accessory['availableImeis'] ?? null) ? $accessory['availableImeis'] : [];
                                                                if (trim((string) $componentImei) !== '' && !in_array($componentImei, $accessoryImeis, true)) {
                                                                    $accessoryImeis[] = $componentImei;
                                                                }
                                                            @endphp
                                                            <td class="break-words px-4 py-4 text-slate-900">{{ $accessory['producto'] }}</td>
                                                            <td class="px-4 py-3">
                                                                <select name="component_imeis[{{ $accessory['detailId'] }}][{{ $accessory['unitIndex'] }}]"
                                                                    data-valid-imeis='@json($accessoryImeis)'
                                                                    data-component-category="Accesorio"
                                                                    data-refresh-list="imeis"
                                                                    data-refresh-device-id="{{ $accessory['almacen_idalmacen'] ?? '' }}"
                                                                    class="imei-input component-imei-input tom-select tom-select--compact form-control w-full rounded-lg border {{ $componentInvalid ? 'border-danger text-danger' : 'border-slate-300' }} px-3 py-2 text-sm text-slate-900 transition duration-200 ease-in-out focus:border-primary focus:ring-1 focus:ring-primary"
                                                                    style="min-width: 240px; width: 100%;" @if($isPersistedUnit || (($partialMode ?? false) && !$isReturnedUnit && trim((string) $componentImei) !== '' && empty($canCorrectVista2Assignments))) disabled @endif>
                                                                    <option value="">Selecciona IMEI</option>
                                                                    @foreach($accessoryImeis as $availableImei)
                                                                        <option value="{{ $availableImei }}" {{ $componentImei === $availableImei ? 'selected' : '' }}>{{ $availableImei }}</option>
                                                                    @endforeach
                                                                </select>
                                                                <div class="imei-error text-danger text-xs mt-1 hidden">El IMEI no existe o no corresponde a este accesorio.</div>
                                                            </td>
                                                        @else
                                                            <td class="px-4 py-4 text-slate-500">Sin accesorios</td>
                                                            <td class="px-4 py-3 text-slate-400">—</td>
                                                        @endif
                                                    @endfor
                                                </tr>
                                            @endfor
                                        @endforeach
                                    </tbody>
                                </table>
                                </div>
                            </div>
                        @else
                            <div class="rounded-3xl border border-slate-200 bg-slate-50 p-6 text-slate-600">
                                No hay equipo para despachar en esta gestión.
                            </div>
                        @endif

                        @include('vistas._previous_comments')

                        <div class="mt-6">
                            <label for="comentario" class="inline-block mb-2 text-slate-600 font-medium">Comentario / Observaciones *</label>
                            <textarea id="comentario" name="comentario" rows="3" required @if(($partialMode ?? false) && trim((string) data_get($tempData, 'comentarios.1', data_get($tempData, 'comentario', ''))) !== '' && empty($canEditPartialCurrentData)) disabled @endif
                                class="form-control w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 focus:border-primary focus:ring-1 focus:ring-primary"
                                placeholder="Añade un comentario sobre este pedido...">{{ old('comentario', $tempData['comentario'] ?? '') }}</textarea>
                            @if(isset($errors) && $errors->has('comentario'))
                                <p class="mt-1 text-xs text-danger">{{ $errors->first('comentario') }}</p>
                            @endif
                        </div>

                        @if(trim((string) ($tempData['comentario_devolucion'] ?? '')) !== '')
                            <div class="mt-4 rounded-lg border bg-white p-3" style="border-color: #000000;" role="note" aria-label="Observación de devolución">
                                <p class="mb-1 text-sm font-semibold text-amber-900">Observación de devolución:</p>
                                <p class="whitespace-pre-line break-words text-sm text-amber-800">{{ $tempData['comentario_devolucion'] }}</p>
                            </div>
                        @endif

                        <div class="mt-6 flex flex-wrap items-center justify-end gap-3">
                            @include('vistas._actions')
                        </div>
                    </form>
                    @endif
                </div>
            @endif
        </div>
    </div>
    @if($readerMode ?? false)
        </fieldset>
    @endif
@endsection

@push('scripts')
    <script>
        let assignmentOptionsRequest = null;

        function reopenDropdownAfterRefresh(select, instance, wasOpen) {
            if (!wasOpen || instance.isOpen) return;
            select._skipAssignmentOptionsRefresh = true;
            instance.open();
            select._skipAssignmentOptionsRefresh = false;
        }

        function replaceSelectOptions(select, values, placeholder, validValues = values) {
            const instance = select.tomselect;
            const wasOpen = Boolean(instance?.isOpen);
            const currentValue = String(instance ? instance.getValue() : select.value);
            const currentOption = instance?.options[currentValue];
            const currentText = currentOption?.text || select.selectedOptions[0]?.textContent || currentValue;
            const normalizedValues = values.map(option => typeof option === 'object'
                ? { value: String(option.value), text: String(option.text) }
                : { value: String(option), text: String(option) });

            if (currentValue && !normalizedValues.some(option => option.value === currentValue)) {
                normalizedValues.push({ value: currentValue, text: currentText });
            }

            if (instance) {
                instance.clearOptions();
                instance.addOption({ value: '', text: placeholder });
                normalizedValues.forEach(option => instance.addOption(option));
                instance.refreshOptions(false);
                instance.setValue(currentValue, true);
                reopenDropdownAfterRefresh(select, instance, wasOpen);
            } else {
                select.replaceChildren(new Option(placeholder, ''));
                normalizedValues.forEach(option => select.add(new Option(option.text, option.value)));
                select.value = currentValue;
            }

            if (select.matches('.imei-input')) {
                const validImeis = validValues.map(value => String(value));
                if (currentValue && !validImeis.includes(currentValue)) validImeis.push(currentValue);
                select.dataset.validImeis = JSON.stringify(validImeis);
            }
        }

        function showOptionsRefreshError(select, error) {
            console.error('No se pudieron actualizar las opciones de asignación.', error);
            const container = select.closest('td') || select.parentElement;
            if (!container) return;

            let message = container.querySelector('.list-refresh-error');
            if (!message) {
                message = document.createElement('div');
                message.className = 'list-refresh-error mt-1 text-xs text-danger';
                message.setAttribute('role', 'status');
                container.appendChild(message);
            }
            message.textContent = 'No se pudo actualizar este listado. Intenta abrirlo nuevamente.';
        }

        function refreshAssignmentOptions(select) {
            const form = document.getElementById('imei-form');
            const url = form?.dataset.optionsRefreshUrl;
            if (!url) return;
            if (assignmentOptionsRequest) return assignmentOptionsRequest;

            assignmentOptionsRequest = fetch(url, {
                cache: 'no-store',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            }).then(response => {
                if (!response.ok) throw new Error(`HTTP ${response.status}`);
                return response.json();
            }).then(data => {
                if (
                    !data.imeisByDevice ||
                    typeof data.imeisByDevice !== 'object' ||
                    !data.phoneOptionsByOperator ||
                    typeof data.phoneOptionsByOperator !== 'object' ||
                    !Array.isArray(data.operators)
                ) {
                    throw new Error('La respuesta de opciones de asignación no tiene el formato esperado.');
                }

                document.querySelectorAll('select[data-refresh-list="operators"]').forEach(operatorSelect => {
                    replaceSelectOptions(
                        operatorSelect,
                        data.operators.map(operator => ({ value: operator.id, text: operator.name })),
                        operatorSelect.dataset.placeholder || 'Selecciona operador'
                    );
                    operatorSelect.dataset.phoneOptions = JSON.stringify(data.phoneOptionsByOperator);
                });

                document.querySelectorAll('select[data-refresh-list="imeis"]').forEach(imeiSelect => {
                    const deviceId = String(imeiSelect.dataset.refreshDeviceId || '');
                    if (!deviceId) return;
                    if (!Object.prototype.hasOwnProperty.call(data.imeisByDevice, deviceId)) {
                        throw new Error(`No se recibieron los IMEI para el equipo ${deviceId}.`);
                    }
                    const imeis = data.imeisByDevice[deviceId];
                    if (!Array.isArray(imeis)) {
                        throw new Error(`El listado de IMEI del equipo ${deviceId} no es válido.`);
                    }
                    const placeholder = imeiSelect.options[0]?.textContent || 'Selecciona IMEI';
                    replaceSelectOptions(imeiSelect, imeis, placeholder, imeis);
                });
                if (select.matches('.operator-select, .numero-select')) {
                    const rowOperatorSelect = select.closest('tr')?.querySelector('.operator-select');
                    if (rowOperatorSelect) updateOperatorPhoneOptions(rowOperatorSelect, false);
                }
                document.querySelectorAll('.list-refresh-error').forEach(message => message.remove());
            }).catch(error => {
                showOptionsRefreshError(select, error);
            }).finally(() => {
                assignmentOptionsRequest = null;
            });

            return assignmentOptionsRequest;
        }

        function initTomSelects() {
            if (typeof window.TomSelect !== 'function') {
                document.querySelectorAll('select[data-refresh-list]').forEach(select => {
                    select.addEventListener('focus', () => refreshAssignmentOptions(select));
                });
                return;
            }

            document.querySelectorAll('select.tom-select').forEach(select => {
                const isAssignmentTableSelect = Boolean(select.closest('.assignment-table-scroll'));
                const existingInstance = select.tomselect || select.tomSelect || select._tomselect;

                if (isAssignmentTableSelect && select.tomselect) {
                    const previousCloseHandler = select._assignmentTableDropdownCloseHandler;
                    if (previousCloseHandler) {
                        window.removeEventListener('scroll', previousCloseHandler, true);
                        window.removeEventListener('resize', previousCloseHandler);
                    }

                    select.tomselect.destroy();
                    delete select._assignmentTableDropdownCloseHandler;
                } else if (existingInstance) {
                    return;
                }

                try {
                    const isMultiple = select.hasAttribute('multiple');
                    const plugins = [];
                    if (isAssignmentTableSelect) plugins.push('dropdown_input');
                    if (isMultiple) plugins.push('remove_button');

                    const settings = {
                        allowEmptyOption: true,
                        maxItems: isMultiple ? null : 1,
                        placeholder: select.dataset.placeholder || '',
                        hidePlaceholder: isAssignmentTableSelect,
                        plugins,
                        create: false,
                        closeAfterSelect: !isMultiple
                    };

                    if (isAssignmentTableSelect) settings.dropdownParent = 'body';

                    const instance = new TomSelect(select, settings);
                    if (select.matches(':disabled')) instance.disable();
                    if (select.dataset.refreshList) {
                        instance.on('dropdown_open', () => {
                            if (!select._skipAssignmentOptionsRefresh) refreshAssignmentOptions(select);
                        });
                    }

                    if (isAssignmentTableSelect) {
                        instance.dropdown.classList.add('assignment-table-dropdown');

                        const positionDropdown = () => {
                            const rect = instance.control.getBoundingClientRect();
                            const dropdownHeight = instance.dropdown.getBoundingClientRect().height;
                            const spaceBelow = window.innerHeight - rect.bottom;
                            const spaceAbove = rect.top;
                            const openAbove = dropdownHeight > spaceBelow && spaceAbove > spaceBelow;
                            const top = openAbove
                                ? rect.top - dropdownHeight
                                : rect.bottom;

                            instance.dropdown.style.setProperty('position', 'fixed', 'important');
                            instance.dropdown.style.top = `${Math.max(top, 0)}px`;
                            instance.dropdown.style.left = `${rect.left}px`;
                            instance.dropdown.style.width = `${rect.width}px`;
                            instance.dropdown.style.setProperty('z-index', '2147483647', 'important');
                        };

                        // TomSelect uses document coordinates for body portals, but this dropdown is fixed.
                        instance.positionDropdown = positionDropdown;
                        instance.on('dropdown_open', positionDropdown);

                        const closeDropdown = event => {
                            if (
                                event.type === 'scroll' &&
                                event.target instanceof Node &&
                                instance.dropdown.contains(event.target)
                            ) return;
                            instance.close();
                        };
                        window.addEventListener('scroll', closeDropdown, true);
                        window.addEventListener('resize', closeDropdown);
                        select._assignmentTableDropdownCloseHandler = closeDropdown;
                    }

                    if (select.id && instance.control_input) {
                        instance.control_input.id = `${select.id}-ts-control`;
                    }

                    if (instance.wrapper) instance.wrapper.style.width = '100%';
                } catch (error) {
                    console.warn('TomSelect initialization failed:', error);
                }
            });
        }

        function updateOperatorPhoneOptions(operatorSelect, clearSelection = true) {
            const row = operatorSelect.closest('tr');
            const phoneSelect = row?.querySelector('.numero-select');
            const phoneError = row?.querySelector('.numero-error');
            const status = document.getElementById(operatorSelect.dataset.operatorLabel || '');
            if (!phoneSelect) return;

            const selectedOption = operatorSelect.options[operatorSelect.selectedIndex];
            const operatorName = (selectedOption?.textContent || '').trim();
            const isMultiOperator = operatorName.toUpperCase() === 'MULTIOPERADOR';
            const operatorId = operatorSelect.value || '';
            const phoneOptionsByOperator = JSON.parse(operatorSelect.dataset.phoneOptions || '{}');
            const phoneOptions = phoneOptionsByOperator[operatorId] || [];
            const phoneInstance = phoneSelect.tomselect;
            const previousValue = clearSelection ? '' : phoneSelect.value;
            const validPhones = new Set(phoneOptions.map(phone => String(phone)));

            if (phoneInstance) {
                const phoneDropdownWasOpen = Boolean(phoneInstance.isOpen);
                phoneInstance.clear(true);
                phoneInstance.clearOptions();
                phoneInstance.addOption({ value: '', text: 'Selecciona número telefónico' });
                phoneOptions.forEach(phone => {
                    phoneInstance.addOption({ value: String(phone), text: String(phone) });
                });
                phoneInstance.refreshOptions(false);
                phoneSelect.dataset.validNumeros = JSON.stringify(phoneOptions.map(String));
                phoneInstance.setValue(validPhones.has(previousValue) ? previousValue : '', true);
                if (isMultiOperator || operatorId === '' || phoneOptions.length === 0) phoneInstance.disable();
                else phoneInstance.enable();
                reopenDropdownAfterRefresh(phoneSelect, phoneInstance, phoneDropdownWasOpen);
            } else {
                phoneSelect.replaceChildren(new Option('Selecciona número telefónico', ''));
                phoneOptions.forEach(phone => phoneSelect.add(new Option(String(phone), String(phone))));
                phoneSelect.dataset.validNumeros = JSON.stringify(phoneOptions.map(String));
                phoneSelect.value = validPhones.has(previousValue) ? previousValue : '';
                phoneSelect.disabled = isMultiOperator || operatorId === '' || phoneOptions.length === 0;
            }
            if (isMultiOperator) {
                phoneSelect.value = '';
            }

            if (phoneError) {
                phoneError.textContent = phoneOptions.length === 0
                    ? 'No hay números disponibles para este operador.'
                    : 'Selecciona un número disponible de este operador.';
                phoneError.classList.toggle('hidden', isMultiOperator || operatorId === '' || phoneOptions.length > 0);
            }

            if (status) {
                status.dataset.multi = isMultiOperator ? '1' : '0';
                status.textContent = isMultiOperator ? status.dataset.multiMessage : '';
                status.classList.add('hidden');
            }
            operatorSelect.classList.remove('border-danger');
        }

        document.addEventListener('DOMContentLoaded', function () {
            initTomSelects();
            document.querySelectorAll('select.operator-select').forEach(select => {
                select.addEventListener('change', () => updateOperatorPhoneOptions(select));
                updateOperatorPhoneOptions(select, false);
            });

            const form = document.getElementById('imei-form');
            if (!form) return;

            if (form.dataset.operationFlow === 'accessory_installation') {
                const master = form.querySelector('[data-dispatch-row-toggle]');
                const rowCheckboxes = Array.from(form.querySelectorAll('[data-dispatch-row-select]'));
                const syncMaster = () => {
                    if (!master) return;
                    const checked = rowCheckboxes.filter(checkbox => checkbox.checked).length;
                    master.checked = checked === rowCheckboxes.length && rowCheckboxes.length > 0;
                    master.indeterminate = checked > 0 && checked < rowCheckboxes.length;
                };
                master?.addEventListener('change', () => {
                    rowCheckboxes.forEach(checkbox => {
                        checkbox.checked = master.checked;
                    });
                    syncMaster();
                });
                rowCheckboxes.forEach(checkbox => checkbox.addEventListener('change', syncMaster));
                syncMaster();

                const clearDuplicateImeiErrors = () => {
                    form.querySelectorAll('select[name^="operation_13_imeis"]').forEach(select => {
                        select.closest('td')?.querySelector('[data-imei-duplicate-error]')?.classList.add('hidden');
                        (select.tomselect?.control || select).classList.remove('border-danger');
                    });
                };
                form.querySelectorAll('select[name^="operation_13_imeis"]').forEach(select => {
                    select.addEventListener('change', clearDuplicateImeiErrors);
                });
            }

            form.addEventListener('submit', function (e) {
                if (form.dataset.operationFlow === 'accessory_installation') {
                    if (e.submitter?.matches('[data-ticket-cancel]')) return;

                    const rows = Array.from(form.querySelectorAll('[data-dispatch-row]'));
                    const selectedRows = rows.filter(row =>
                        row.querySelector('[data-dispatch-row-select]')?.checked
                    );
                    const validationError = document.getElementById('nia-imei-validation-error');
                    if (selectedRows.length === 0) {
                        e.preventDefault();
                        e.stopImmediatePropagation();
                        if (validationError) {
                            validationError.textContent = 'Selecciona al menos una fila antes de continuar.';
                            validationError.classList.remove('hidden');
                            validationError.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        }
                        return;
                    }

                    const missingImei = selectedRows.find(row =>
                        Array.from(row.querySelectorAll('select[name^="operation_13_imeis"]'))
                            .some(select => !(select.value || '').trim())
                    );
                    if (missingImei) {
                        e.preventDefault();
                        e.stopImmediatePropagation();
                        if (validationError) {
                            validationError.textContent = 'Selecciona el IMEI de cada sensor y accesorio de las filas marcadas.';
                            validationError.classList.remove('hidden');
                            validationError.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        }
                        return;
                    }

                    const selectedImeis = selectedRows.flatMap(row =>
                        Array.from(row.querySelectorAll('select[name^="operation_13_imeis"]'))
                            .map(select => ({
                                select,
                                value: (select.value || '').trim().toUpperCase(),
                            }))
                    );
                    const imeiCounts = selectedImeis.reduce((counts, item) => {
                        counts.set(item.value, (counts.get(item.value) || 0) + 1);
                        return counts;
                    }, new Map());
                    const duplicatedImeis = selectedImeis.filter(item =>
                        item.value && imeiCounts.get(item.value) > 1
                    );
                    selectedImeis.forEach(({ select }) => {
                        const error = select.closest('td')?.querySelector('[data-imei-duplicate-error]');
                        error?.classList.add('hidden');
                        (select.tomselect?.control || select).classList.remove('border-danger');
                    });
                    if (duplicatedImeis.length > 0) {
                        e.preventDefault();
                        e.stopImmediatePropagation();
                        duplicatedImeis.forEach(({ select }) => {
                            select.closest('td')?.querySelector('[data-imei-duplicate-error]')?.classList.remove('hidden');
                            (select.tomselect?.control || select).classList.add('border-danger');
                        });
                        if (validationError) {
                            validationError.textContent = 'IMEI duplicado. Selecciona un IMEI único.';
                            validationError.classList.remove('hidden');
                            validationError.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        }
                        return;
                    }

                    const comment = form.querySelector('[name="comentario"]');
                    if (!comment?.value.trim()) {
                        e.preventDefault();
                        e.stopImmediatePropagation();
                        if (validationError) {
                            validationError.textContent = 'El comentario / observación es obligatorio para continuar.';
                            validationError.classList.remove('hidden');
                            validationError.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        }
                        return;
                    }

                    if (validationError) validationError.classList.add('hidden');
                }

                const actionInput = document.getElementById('form-action-input');
                if (actionInput && actionInput.value === 'partial_save') {
                    return;
                }
                const isActionAdvance = (actionInput && actionInput.name !== '');

                // Si no es avanzar (es cancelar), dejamos que se envíe sin validaciones ni modales
                if (!isActionAdvance) {
                    return;
                }

                // Si ya fue confirmado, permitimos el envío real
                if (form.dataset.confirmed === 'true') {
                    return;
                }

                const multiOperatorMessages = Array.from(form.querySelectorAll('.operator-assignment-error'))
                    .filter(message => message.dataset.multi === '1');
                if (multiOperatorMessages.length > 0) {
                    e.preventDefault();
                    multiOperatorMessages.forEach(message => {
                        message.textContent = message.dataset.multiMessage;
                        message.classList.remove('hidden');
                        message.closest('tr')?.querySelector('.operator-select')?.classList.add('border-danger');
                    });

                    return;
                }

                let hasErrors = false;
                let isComplete = true;
                const selectedRowKeys = new Set(
                    Array.from(form.querySelectorAll('[data-row-completion-item]:checked'))
                        .map(input => input.value)
                        .filter(value => value !== '')
                );
                const selectedRows = Array.from(form.querySelectorAll('tr'))
                    .filter(row => {
                        const checkbox = row.querySelector('[data-row-completion-item]');
                        return checkbox && checkbox.checked;
                    });
                const missingSelectedMessages = [];
                const imeiInputs = Array.from(document.querySelectorAll('select.imei-input')).filter(input => {
                    const row = input.closest('tr');
                    const checkbox = row?.querySelector('[data-row-completion-item]');
                    return checkbox && checkbox.checked && !input.disabled;
                });
                const imeiValues = [];
                const numeroInputs = Array.from(document.querySelectorAll('select.numero-select')).filter(input => {
                    const row = input.closest('tr');
                    const checkbox = row?.querySelector('[data-row-completion-item]');
                    return checkbox && checkbox.checked && !input.disabled;
                });
                const numeroValues = [];

                imeiInputs.forEach(input => {
                    const val = (input.value || '').trim();
                    const errorDiv = input.closest('td')?.querySelector('.imei-error') || input.nextElementSibling;
                    if (errorDiv) {
                        errorDiv.classList.add('hidden');
                        errorDiv.textContent = 'El IMEI ingresado no existe o no corresponde a este producto.';
                    }

                    if (val !== '') {
                        imeiValues.push(val);
                        try {
                            const validImeis = JSON.parse(input.dataset.validImeis || '[]');
                            if (!validImeis.includes(val)) {
                                hasErrors = true;
                                if (errorDiv) {
                                    errorDiv.classList.remove('hidden');
                                }
                                input.classList.add('border-danger');
                            } else {
                                input.classList.remove('border-danger');
                            }
                        } catch (err) {
                            console.error("Error parseando IMEIs", err);
                        }
                    } else {
                        // Si el campo está vacío, entonces está incompleto
                        isComplete = false;
                        const category = input.dataset.componentCategory;
                        if (category) {
                            missingSelectedMessages.push(`Falta completar el IMEI del ${category.toLowerCase()}.`);
                        } else {
                            missingSelectedMessages.push('Falta completar el IMEI del vehículo.');
                        }
                        input.classList.add('border-danger');
                    }
                });

                numeroInputs.forEach(input => {
                    const errorDiv = input.closest('td')?.querySelector('.numero-error');
                    if (errorDiv) errorDiv.classList.add('hidden');
                    const val = (input.value || '').trim();

                    if (val === '') {
                        isComplete = false;
                        if (errorDiv) errorDiv.classList.remove('hidden');
                        missingSelectedMessages.push('Falta seleccionar el número telefónico.');
                        return;
                    }

                    numeroValues.push(val);
                    try {
                        const validNumeros = JSON.parse(input.dataset.validNumeros || '[]');
                        if (!validNumeros.includes(val)) {
                            hasErrors = true;
                            if (errorDiv) {
                                errorDiv.textContent = 'El número no corresponde al operador de la SIM.';
                                errorDiv.classList.remove('hidden');
                            }
                            input.classList.add('border-danger');
                        } else {
                            input.classList.remove('border-danger');
                        }
                    } catch (error) {
                        console.error('Error validando números telefónicos', error);
                    }
                });

                const duplicateImeis = imeiValues.filter((value, index, array) => value !== '' && array.indexOf(value) !== index);
                const uniqueDuplicateImeis = [...new Set(duplicateImeis)];
                if (uniqueDuplicateImeis.length > 0) {
                    hasErrors = true;
                    imeiInputs.forEach(input => {
                        const val = (input.value || '').trim();
                        if (uniqueDuplicateImeis.includes(val)) {
                            const errorDiv = input.closest('td')?.querySelector('.imei-error') || input.nextElementSibling;
                            if (errorDiv) {
                                errorDiv.textContent = 'IMEI duplicado. Selecciona un IMEI único.';
                                errorDiv.classList.remove('hidden');
                            }
                            input.classList.add('border-danger');
                        }
                    });
                }

                const duplicateNumeros = numeroValues.filter((value, index, array) => value !== '' && array.indexOf(value) !== index);
                const uniqueDuplicateNumeros = [...new Set(duplicateNumeros)];
                if (uniqueDuplicateNumeros.length > 0) {
                    hasErrors = true;
                    numeroInputs.forEach(input => {
                        const val = (input.value || '').trim();
                        if (uniqueDuplicateNumeros.includes(val)) {
                            const errorDiv = input.closest('td')?.querySelector('.numero-error');
                            if (errorDiv) {
                                errorDiv.textContent = 'Número duplicado. Selecciona un número único.';
                                errorDiv.classList.remove('hidden');
                            }
                            input.classList.add('border-danger');
                        }
                    });
                }

                // 1. VALIDACION ESTRICTA: Si hay errores, se bloquea todo inmediatamente
                if (hasErrors) {
                    e.preventDefault();
                    return;
                }

                if (missingSelectedMessages.length > 0) {
                    e.preventDefault();
                    const uniqueMessages = [...new Set(missingSelectedMessages)];
                    showConfirmModal(
                        'IMEI o asignación incompleta',
                        uniqueMessages.join(' '),
                        'Entendido',
                        () => {},
                        false
                    );
                    return;
                }

                // 2. MOSTRAR MODAL SEGÚN ESTADO (Completo o Incompleto)
                e.preventDefault(); // Detenemos el submit real para mostrar modal

                const submitter = e.submitter; // Botón que disparó el evento
                const actionUrl = submitter ? submitter.getAttribute('formaction') : '';

                function onModalConfirm() {
                    form.dataset.confirmed = 'true';
                    if (actionUrl) form.action = actionUrl;
                    form.submit();
                }

                const actionLabel = submitter ? submitter.textContent.trim() : 'Confirmar';

                if (!isComplete) {
                    // Modal Tipo 1 (Incompleto)
                    showConfirmModal(
                        'Advertencia: IMEIs Incompletos',
                        'Faltan IMEIs, números telefónicos u otras asignaciones. ¿Estás seguro que deseas continuar?',
                        actionLabel,
                        onModalConfirm
                    );
                } else {
                    // Modal Tipo 2 (Completo)
                    showConfirmModal(
                        'Confirmación',
                        '¿Estás seguro que deseas guardar y continuar con el proceso?',
                        actionLabel,
                        onModalConfirm
                    );
                }
            });
        });
            
        // Función utilitaria para crear el modal dinámico
        function showConfirmModal(title, text, confirmText, onConfirm, allowConfirm = true) {
            const isWarning = title.toLowerCase().includes('advertencia') || title.toLowerCase().includes('incompleto');
            const iconColor = isWarning ? '#f59e0b' : '#3b82f6';
            const iconBg = isWarning ? '#fffbeb' : '#eff6ff';
            const iconSvg = isWarning
                ? `<svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>`
                : `<svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><path d="M12 17h.01"/></svg>`;

            const modalHtml = `
                <div id="custom-confirm-modal" style="display:flex;position:fixed;top:0;left:0;width:100vw;height:100vh;z-index:9999;background:rgba(0,0,0,0.8);align-items:center;justify-content:center;" role="dialog" aria-modal="true">
                    <div style="width:720px;max-width:92%;margin:0 auto;position:relative;border-radius:10px;background:#ffffff;box-shadow:0 20px 40px rgba(2,6,23,0.12);overflow:hidden;">
                        <button type="button" id="btn-close-icon-modal" style="position:absolute;right:16px;top:16px;height:44px;width:44px;border-radius:9999px;border:1px solid #e6e9ee;background:#fff;color:#6b7280;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
                        </button>
                        <div style="padding:40px 48px;text-align:center;">
                            <div style="margin:0 auto 24px;display:flex;height:64px;width:64px;align-items:center;justify-content:center;border-radius:9999px;border:1px solid ${iconColor};background:${iconBg};color:${iconColor};">
                                ${iconSvg}
                            </div>
                            <h2 style="font-size:22px;font-weight:600;margin:0;color:#111827;">${title}</h2>
                            <p style="margin-top:12px;color:#6b7280;font-size:15px;line-height:1.6;">${text}</p>
                            <div style="margin-top:32px;display:flex;gap:12px;justify-content:center;flex-wrap:wrap;align-items:center;">
                                <button type="button" id="btn-cancel-modal" style="min-width:120px;padding:10px 18px;border-radius:10px;border:1px solid #000000;background:#ffffff;color:#374151;font-weight:600;cursor:pointer;">Cancelar</button>
                                <button type="button" id="btn-confirm-modal" style="${allowConfirm ? '' : 'display:none;'}min-width:120px;padding:10px 18px;border-radius:10px;background:#c71010;color:#ffffff;font-weight:600;border:none;cursor:pointer;">${confirmText}</button>
                            </div>
                        </div>
                    </div>
                </div>
            `;
            document.body.insertAdjacentHTML('beforeend', modalHtml);
            const modal = document.getElementById('custom-confirm-modal');
            const removeModal = () => modal.remove();
            document.getElementById('btn-close-icon-modal').addEventListener('click', removeModal);
            document.getElementById('btn-cancel-modal').addEventListener('click', removeModal);
            document.getElementById('btn-confirm-modal').addEventListener('click', () => {
                const confirmButton = document.getElementById('btn-confirm-modal');
                const cancelButton = document.getElementById('btn-cancel-modal');

                if (confirmButton) {
                    const text = confirmButton.textContent.trim().toLowerCase();
                    if (text.includes('rechazar')) {
                        confirmButton.textContent = 'Rechazando...';
                    } else if (text.includes('guardar')) {
                        confirmButton.textContent = 'Guardando...';
                    } else if (text.includes('siguiente')) {
                        confirmButton.textContent = 'Siguiente...';
                    } else {
                        confirmButton.textContent = confirmButton.textContent.trim() + '...';
                    }
                    confirmButton.disabled = true;
                }
                if (cancelButton) {
                    cancelButton.disabled = true;
                }

                onConfirm();
            });
        }
        // Función para abrir el modal de Rechazar usando el mismo estilo del modal de confirmación general
        function abrirModalRechazar() {
            const form = document.getElementById('rechazar-form');
            showConfirmModal(
                'Confirmación',
                '¿Estás seguro que deseas rechazar y regresar a la vista anterior?',
                'Rechazar',
                () => {
                    if (form) {
                        form.submit();
                    } else if (window.history && typeof window.history.back === 'function') {
                        window.history.back();
                    } else {
                        window.location.href = document.referrer || '/';
                    }
                }
            );
        }
    </script>
@endpush
@push('styles')
    <style>
        .assignment-table-scroll {
            overflow-x: auto !important;
            overflow-y: hidden !important;
            -webkit-overflow-scrolling: touch;
        }

        .tom-select.tom-select--compact.ts-wrapper {
            min-height: 2.2rem !important;
            height: 2.2rem !important;
        }

        .assignment-table-scroll .imei-input.tom-select--compact.ts-wrapper {
            width: 100% !important;
            min-width: 200px !important;
        }

        .tom-select.tom-select--compact.ts-wrapper .ts-control {
            min-height: 2.2rem !important;
            height: 2.2rem !important;
            padding: 1px 10px 0  !important;
            line-height: 1.2rem !important;
            align-items: flex-start !important;
        }

        .tom-select.tom-select--compact.ts-wrapper .ts-control .items,
        .tom-select.tom-select--compact.ts-wrapper .ts-control .item {
            min-height: 2rem !important;
            height: auto !important;
            line-height: 1.2rem !important;
            margin: 0 !important;
        }

        .tom-select.tom-select--compact.ts-wrapper .ts-control .item {
            padding: 0 .35rem !important;
        }

        .tom-select.tom-select--compact.ts-wrapper .ts-control,
        .tom-select.tom-select--compact.ts-wrapper .ts-control .items,
        .tom-select.tom-select--compact.ts-wrapper .ts-control .item {
            overflow: hidden !important;
            text-overflow: ellipsis !important;
            white-space: nowrap !important;
            max-width: 100%;
        }

        .assignment-table-dropdown {
            position: fixed !important;
            z-index: 2147483647 !important;
            max-height: none !important;
            overflow: visible !important;
            margin: 0 !important;
            border-radius: 0.35rem;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
        }

        .assignment-table-dropdown .ts-dropdown-content {
            max-height: 145px !important;
            overflow-y: auto !important;
        }

        .assignment-table-dropdown .option:hover {
            background-color: #f1f5f9 !important;
        }

        .assignment-table-dropdown .dropdown-input-wrap {
            padding: 0.5rem;
        }

        .assignment-table-dropdown .dropdown-input {
            display: block;
            width: 100%;
            padding: 0.5rem;
            border: 1px solid #e2e8f0;
            border-radius: 0.25rem;
            background: #ffffff;
            outline: none;
        }

        .assignment-table-dropdown .dropdown-input:focus {
            border-color: #b91c1c !important;
            box-shadow: 0 0 0 1px #b91c1c !important;
        }

        .assignment-table-dropdown .option.active {
            background-color: #b91c1c !important;
            color: #ffffff !important;
        }

    </style>
@endpush
