@extends('dashboard.overview-1')
@section('title', $title ?? 'Confirmacion de carga en sistema')
@section('header', $title ?? 'Confirmacion de carga en sistema')
@section('breadcrumb')
    <nav aria-label="breadcrumb" class="flex hidden flex-1 xl:block">
        <ol class="flex items-center text-theme-1">
            <li><a href="{{ route('home') }}">Inicio</a></li>
            <li
                class="relative ml-5 pl-0.5 before:content-[''] before:w-[14px] before:h-[14px] before:bg-chevron-black before:transform before:rotate-[-90deg] before:bg-[length:100%] before:-ml-[1.125rem] before:absolute before:my-auto before:inset-y-0 text-slate-600 cursor-text">
                <span>{{ $title ?? 'Confirmacion de carga en sistema' }}</span>
            </li>
        </ol>
    </nav>
@endsection
@section('content')
    @php
        $persistedUnitLookup = array_fill_keys($persistedUnits ?? [], true);
        $pendingFuelCsvSelectionLookup = array_fill_keys(array_map(
            'strval',
            (array) data_get($tempData ?? [], 'row_completion_pending.5', [])
        ), true);
    @endphp
    <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
        <h1 class="inline-flex min-w-0 flex-1 items-center gap-2 rounded-sm pr-2 text-2xl font-semibold text-slate-900">
            <span class="h-5 w-1.5 shrink-0 rounded-full bg-danger" aria-hidden="true"></span>
            <span class="truncate">{{ $title ?? 'Confirmacion de carga en sistema' }}</span>
        </h1>
        <span class="inline-flex shrink-0 items-center rounded-full border border-danger bg-danger px-2.5 py-1 text-xs font-medium text-white"
            aria-label="Paso {{ $currentStep }} de {{ $totalSteps }}">
            Fase {{ $currentStep }} de {{ $totalSteps }}
        </span>
        @include('vistas._reader_mode_action')
    </div>
    @if(session('error'))
        <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">
            {{ session('error') }}
        </div>
    @endif
    @if(session('warning'))
        <div class="mb-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="status">
            {{ session('warning') }}
        </div>
    @endif
    @if($readerMode ?? false)
        <fieldset disabled class="contents">
    @endif
    <div class="box box--stacked grid grid-cols-12 gap-6">
        <div class="col-span-12 min-w-0">
            <div class="box min-w-0 max-w-full p-5">
            @if(isset($cotizaciones) && count($cotizaciones) > 0)
                @php
                    $cotizacionesToShow = collect($cotizaciones)->take(1);
                @endphp
                    <h2 class="mb-3 flex items-center gap-2 border-b pb-2 text-base font-semibold text-slate-800">
                        <i data-lucide="file-text" class="h-4 w-4 shrink-0 text-slate-500" aria-hidden="true"></i>
                        Información de la Cotización
                        @include('vistas._client_status')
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
                        <i data-lucide="list-checks" class="h-4 w-4 shrink-0 text-slate-500" aria-hidden="true"></i>
                        Resumen de Asignaciones
                    </h2>
                    @if(!empty($blockedEquipmentUnitKeys))
                        <div class="mb-4 rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="status">
                            Hay {{ count($blockedEquipmentUnitKeys) }} unidad(es) devuelta(s) o pendiente(s) de una etapa anterior. No se pueden confirmar aquí hasta que avancen desde esa etapa.
                        </div>
                    @endif
                    @if(isset($equipamiento) && count($equipamiento) > 0)
                        @php
                            $assignmentCategoryDefinitions = [
                                'plan' => ['label' => 'Planes', 'width' => 360],
                                'servicio' => ['label' => 'Servicios', 'width' => 380],
                                'producto' => ['label' => 'Productos / IMEI', 'width' => 420],
                                'sensor' => ['label' => 'Sensores / IMEI', 'width' => 420],
                                'accesorio' => ['label' => 'Accesorios / IMEI', 'width' => 420],
                            ];
                            $usedAssignmentCategories = [];
                            foreach ($equipamiento as $equipmentRow) {
                                for ($unitIndex = 0; $unitIndex < (int) $equipmentRow->cantidad; $unitIndex++) {
                                    $selectedAssignments = $equipmentRow->planes_seleccionados[$unitIndex] ?? [];
                                    foreach (is_array($selectedAssignments) ? $selectedAssignments : [] as $selectedId) {
                                        [$serviceId] = array_pad(explode('_', (string) $selectedId, 2), 2, '');
                                        $assignedService = collect($servicios ?? [])->firstWhere('iddetalleCotizacion', $serviceId);
                                        if (!$assignedService) continue;

                                        $assignedCategory = \App\Support\TicketAssignmentCategory::forService(
                                            $assignedService->tipo_nombre ?? null,
                                            $assignedService->usaRedMovil ?? null
                                        );
                                        $usedAssignmentCategories[$assignedCategory] = true;
                                    }
                                }
                            }
                            $visibleAssignmentCategories = array_intersect_key(
                                $assignmentCategoryDefinitions,
                                $usedAssignmentCategories
                            );
                            $fuelCsvByEquipmentUnit = $fuelCsvByEquipmentUnit ?? [];
                            $hasFuelCsvColumn = $fuelCsvByEquipmentUnit !== [];
                            $maxFuelCsvComponents = collect($fuelCsvByEquipmentUnit)
                                ->map(fn ($components) => count(is_array($components) ? $components : []))
                                ->max();
                            $maxFuelCsvComponents = max(1, (int) ($maxFuelCsvComponents ?? 1));
                            $fuelCsvColumnWidth = 320 * $maxFuelCsvComponents;
                            $summaryTableWidth = 1044 + ($hasFuelCsvColumn ? $fuelCsvColumnWidth : 0);
                            foreach ($visibleAssignmentCategories as $categoryDefinition) {
                                $summaryTableWidth += $categoryDefinition['width'];
                            }
                        @endphp
                        <div class="mb-6 w-full min-w-0 max-w-full overflow-hidden rounded-3xl border border-slate-300 bg-slate-50 shadow-sm">
                            <div class="w-full min-w-0 max-w-full overflow-x-auto overscroll-x-contain">
                                <table class="w-full table-fixed text-left text-sm text-slate-600" style="min-width: {{ $summaryTableWidth }}px;">
                                    <thead class="bg-slate-200 text-xs uppercase tracking-[0.16em] text-slate-700">
                                        <tr>
                                            <th class="whitespace-nowrap px-2 py-3 text-center" style="width: 64px;">
                                                <input type="checkbox" data-row-completion-toggle
                                                    class="h-7 w-7" style="width: 28px !important; height: 28px !important; min-width: 28px !important; min-height: 28px !important; color: #c71010 !important; accent-color: #c71010 !important; border: 2px solid #c71010 !important; --tw-ring-color: rgba(180, 27, 41, 0.2) !important;"
                                                    aria-label="Marcar o desmarcar todas las filas">
                                            </th>
                                            <th class="whitespace-nowrap px-4 py-3" style="width: 300px;">Producto / IMEI</th>
                                            <th class="whitespace-nowrap px-4 py-3" style="width: 220px;">Placa / Vehículo</th>
                                            <th class="whitespace-nowrap px-4 py-3" style="width: 240px;">Número Telefónico</th>
                                            <th class="whitespace-nowrap px-4 py-3" style="width: 220px;">Plataforma</th>
                                            @foreach($visibleAssignmentCategories as $definition)
                                                <th class="whitespace-nowrap px-4 py-3" style="width: {{ $definition['width'] }}px;">{{ $definition['label'] }}</th>
                                            @endforeach
                                            @if($hasFuelCsvColumn)
                                                <th class="whitespace-nowrap px-4 py-3" style="width: {{ $fuelCsvColumnWidth }}px;">
                                                    Tabla combustible (CSV)
                                                </th>
                                            @endif
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($equipamiento as $item)
                                            @for($i = 0; $i < (int) $item->cantidad; $i++)
                                                @php
                                                    $imeiRaw = trim((string) ($item->imeis_seleccionados[$i] ?? ''));
                                                    $placaRaw = trim((string) ($item->placas_seleccionadas[$i] ?? ''));
                                                    $numeroRaw = trim((string) ($item->numeros_seleccionados[$i] ?? ''));
                                                    $planIds = $item->planes_seleccionados[$i] ?? [];
                                                    $assignedByCategory = [
                                                        'plan' => [],
                                                        'servicio' => [],
                                                        'producto' => [],
                                                        'sensor' => [],
                                                        'accesorio' => [],
                                                    ];

                                                    foreach (is_array($planIds) ? $planIds : [] as $planId) {
                                                        [$detailId, $unitIndex] = array_pad(explode('_', (string) $planId, 2), 2, '');
                                                        $service = collect($servicios ?? [])->firstWhere('iddetalleCotizacion', $detailId);
                                                        if (!$service) continue;

                                                        $category = \App\Support\TicketAssignmentCategory::forService(
                                                            $service->tipo_nombre ?? null,
                                                            $service->usaRedMovil ?? null
                                                        );
                                                        $period = $category === 'plan'
                                                            ? \App\Support\ServicePeriod::label($service->periodo ?? null)
                                                            : '';
                                                        $assignment = [
                                                            'producto' => (string) $service->producto . ($period !== '' ? ' - ' . $period : ''),
                                                            'imei' => null,
                                                            'plataforma' => trim((string) ($service->plataforma ?? '')),
                                                        ];

                                                        if (in_array($category, ['producto', 'sensor', 'accesorio'], true)) {
                                                            $componentKey = $detailId . '_' . (int) $unitIndex;
                                                            $componentList = $category === 'producto'
                                                                ? ($componentAssignments['products'] ?? [])
                                                                : ($category === 'sensor'
                                                                    ? ($componentAssignments['sensors'] ?? [])
                                                                    : ($componentAssignments['accessories'] ?? []));
                                                            $component = collect($componentList)->first(function ($entry) use ($componentKey, $item, $i) {
                                                                return $entry['key'] === $componentKey
                                                                    && $entry['equipmentDetailId'] === (string) $item->iddetalleCotizacion
                                                                    && $entry['equipmentIndex'] === $i;
                                                            });
                                                            $assignment['imei'] = trim((string) ($component['selectedImei'] ?? '')) ?: 'No asignado';
                                                        }

                                                        $assignedByCategory[$category][] = $assignment;
                                                    }

                                                    $platforms = collect($assignedByCategory['plan'])
                                                        ->pluck('plataforma')
                                                        ->filter()
                                                        ->unique()
                                                        ->values();
                                                @endphp
                                                @php
                                                    $rowCompletionKey = (string) $item->iddetalleCotizacion . ':' . $i;
                                                    $isPersistedUnit = isset($persistedUnitLookup[$rowCompletionKey]);
                                                    $isConfirmedRow = in_array($rowCompletionKey, $rowCompletionSelected ?? [], true);
                                                    $returnInfo = $returnedEquipmentUnits[$rowCompletionKey] ?? [];
                                                    $isReturnedUnit = ($returnInfo['status'] ?? '') === 'returned';
                                                    $blockedReason = $blockedEquipmentUnitKeys[$rowCompletionKey] ?? null;
                                                    $isBlockedUnit = $blockedReason !== null;
                                                    $fuelCsvComponents = $fuelCsvByEquipmentUnit[$rowCompletionKey] ?? [];
                                                    $isFuelCsvPending = collect($fuelCsvComponents)
                                                        ->contains(fn ($component) => empty($component['downloadUrl']));
                                                    $isFuelCsvSelectionPending = isset($pendingFuelCsvSelectionLookup[$rowCompletionKey]);
                                                    $isReadyToConfirm = !$isBlockedUnit
                                                        && !$isFuelCsvPending
                                                        && !empty($rowCompletionSaved)
                                                        && $isConfirmedRow;
                                                    $confirmationStatus = $isReturnedUnit
                                                        ? 'returned'
                                                        : ($isReadyToConfirm ? 'confirmed' : 'pending');
                                                @endphp
                                                @continue(isset($activeEquipmentUnitKeys) && !in_array($rowCompletionKey, $activeEquipmentUnitKeys, true) && empty($showCompletedViewHistory))
                                                <tr data-persisted-unit="{{ $isPersistedUnit ? 'true' : 'false' }}" data-fuel-row="{{ $rowCompletionKey }}" class="border-t border-slate-300 {{ !empty($showRowConfirmationStatus) && !empty($rowCompletionSaved) && $isConfirmedRow && $confirmationStatus === 'confirmed' ? 'confirmation-row-confirmed' : 'bg-white' }}">
                                                    <td class="px-2 py-4 text-center">
                                                        @if(($partialMode ?? false) && $isConfirmedRow && !$isBlockedUnit)
                                                            <input type="hidden" form="ticket-flow-form" name="row_completion[{{ $vista->idvista }}][]" value="{{ $rowCompletionKey }}">
                                                        @endif
                                                        <input type="checkbox" data-row-completion-item form="ticket-flow-form" name="row_completion[{{ $vista->idvista }}][]" value="{{ $rowCompletionKey }}"
                                                            class="h-7 w-7" style="width: 28px !important; height: 28px !important; min-width: 28px !important; min-height: 28px !important; color: #c71010 !important; accent-color: #c71010 !important; border: 2px solid #c71010 !important; --tw-ring-color: rgba(180, 27, 41, 0.2) !important;"
                                                            aria-label="Marcar fila {{ $i + 1 }} como completada"
                                                            data-fuel-csv-pending="{{ $isFuelCsvPending ? 'true' : 'false' }}"
                                                            @checked($isPersistedUnit || (($isConfirmedRow || $isFuelCsvSelectionPending) && !$isBlockedUnit))
                                                            @disabled($isPersistedUnit || $isBlockedUnit || (($partialMode ?? false) && $isConfirmedRow))>
                                                        @if($isFuelCsvPending)
                                                            <div class="mt-2 text-xs font-medium text-danger" data-fuel-pending-label>CSV pendiente</div>
                                                        @endif
                                                    </td>
                                                    <td class="px-4 py-4 text-slate-900">
                                                        <div class="flex min-w-0 items-start gap-2">
                                                            <span class="min-w-0 break-words font-semibold">{{ $item->producto }}</span>
                                                            @include('vistas._confirmation_status', ['confirmationStatus' => $confirmationStatus])
                                                        </div>
                                                        @if($isBlockedUnit)
                                                            <span class="mt-1 inline-flex rounded-full bg-slate-200 px-2 py-1 text-xs font-semibold text-slate-700">{{ $blockedReason }}</span>
                                                        @endif
                                                        <div class="mt-1 inline-flex max-w-full flex-wrap items-center gap-1 text-sm text-slate-900">
                                                            <span>IMEI: {{ $imeiRaw !== '' ? $imeiRaw : 'No asignado' }}</span>
                                                            <span role="button" tabindex="0" class="inline-flex cursor-pointer rounded p-1 text-slate-500 hover:bg-slate-200 hover:text-slate-800 focus:outline-none focus:ring-2 focus:ring-primary" data-copy-value="{{ $imeiRaw !== '' ? $imeiRaw : 'No asignado' }}" aria-label="Copiar IMEI" title="Copiar IMEI">
                                                                <i data-lucide="copy" class="h-4 w-4" aria-hidden="true"></i>
                                                            </span>
                                                            <span class="text-xs text-green-700" data-copy-feedback aria-live="polite"></span>
                                                        </div>
                                                    </td>
                                                    <td class="px-4 py-4 text-slate-900">
                                                        <div class="inline-flex max-w-full flex-wrap items-center gap-1">
                                                            <span>{{ $placaRaw !== '' ? $placaRaw : 'Falta placa' }}</span>
                                                            <span role="button" tabindex="0" class="inline-flex cursor-pointer rounded p-1 text-slate-500 hover:bg-slate-200 hover:text-slate-800 focus:outline-none focus:ring-2 focus:ring-primary" data-copy-value="{{ $placaRaw !== '' ? $placaRaw : 'Falta placa' }}" aria-label="Copiar placa" title="Copiar placa">
                                                                <i data-lucide="copy" class="h-4 w-4" aria-hidden="true"></i>
                                                            </span>
                                                            <span class="text-xs text-green-700" data-copy-feedback aria-live="polite"></span>
                                                        </div>
                                                    </td>
                                                    <td class="px-4 py-4 text-slate-900">
                                                        <div class="inline-flex max-w-full flex-wrap items-center gap-1">
                                                            <span>{{ $numeroRaw !== '' ? $numeroRaw : 'Sin número' }}</span>
                                                            <span role="button" tabindex="0" class="inline-flex cursor-pointer rounded p-1 text-slate-500 hover:bg-slate-200 hover:text-slate-800 focus:outline-none focus:ring-2 focus:ring-primary" data-copy-value="{{ $numeroRaw !== '' ? $numeroRaw : 'Sin número' }}" aria-label="Copiar número" title="Copiar número">
                                                                <i data-lucide="copy" class="h-4 w-4" aria-hidden="true"></i>
                                                            </span>
                                                            <span class="text-xs text-green-700" data-copy-feedback aria-live="polite"></span>
                                                        </div>
                                                    </td>
                                                    <td class="px-4 py-4 align-top text-slate-900">
                                                        @if($platforms->isEmpty())
                                                            <span class="text-slate-500">Sin plataforma</span>
                                                        @else
                                                            <ul class="m-0 list-none space-y-1 p-0">
                                                                @foreach($platforms as $platform)
                                                                    <li class="mb-1 break-words font-bold">{{ $platform }}</li>
                                                                @endforeach
                                                            </ul>
                                                        @endif
                                                    </td>
                                                    @foreach($visibleAssignmentCategories as $category => $definition)
                                                        <td class="px-4 py-4 align-top">
                                                            @if($assignedByCategory[$category] === [])
                                                                <span class="text-slate-500">Sin {{ mb_strtolower($definition['label'], 'UTF-8') }}</span>
                                                            @else
                                                                <ul class="m-0 list-none space-y-1 p-0">
                                                                    @foreach($assignedByCategory[$category] as $assignment)
                                                                        <li class="mb-1 break-words text-slate-700">
                                                                            <div class="font-semibold">{{ $assignment['producto'] }}</div>
                                                                            @if($assignment['imei'] !== null)
                                                                                <div class="inline-flex max-w-full flex-wrap items-center gap-1 text-sm text-slate-900">
                                                                                    <span>IMEI: {{ $assignment['imei'] }}</span>
                                                                                    <span role="button" tabindex="0" class="inline-flex cursor-pointer rounded p-1 text-slate-500 hover:bg-slate-200 hover:text-slate-800 focus:outline-none focus:ring-2 focus:ring-primary" data-copy-value="{{ $assignment['imei'] }}" aria-label="Copiar IMEI" title="Copiar IMEI">
                                                                                        <i data-lucide="copy" class="h-4 w-4" aria-hidden="true"></i>
                                                                                    </span>
                                                                                    <span class="text-xs text-green-700" data-copy-feedback aria-live="polite"></span>
                                                                                </div>
                                                                            @endif
                                                                        </li>
                                                                    @endforeach
                                                                </ul>
                                                            @endif
                                                        </td>
                                                    @endforeach
                                                    @if($hasFuelCsvColumn)
                                                        <td class="px-4 py-4 align-top" style="width: {{ $fuelCsvColumnWidth }}px;">
                                                            @forelse($fuelCsvComponents as $fuelCsvComponent)
                                                                <div class="inline-block w-80 align-top rounded-lg border border-amber-200 bg-amber-50 p-3 mr-3">
                                                                    <div class="font-normal text-slate-800 text-xs">{{ $fuelCsvComponent['label'] }}</div>
                                                                    @if(!empty($fuelCsvComponent['downloadUrl']))
                                                                        <a href="{{ $fuelCsvComponent['downloadUrl'] }}"
                                                                            class="mt-1 inline-flex items-center gap-1 font-medium text-primary underline"
                                                                            download>
                                                                            <i data-lucide="download" class="h-4 w-4" aria-hidden="true"></i>
                                                                            Descargar {{ $fuelCsvComponent['fileName'] }}
                                                                        </a>
                                                                    @endif
                                                                    <label
                                                                        class="relative mt-2 flex cursor-pointer flex-col items-center justify-center overflow-hidden rounded-md border border-dashed px-3 py-4 text-center text-sm transition"
                                                                        style="height:9rem;min-height:9rem;max-height:9rem;box-sizing:border-box;padding:8px;border-color:#fca5a5;background-color:#fff5f5;color:#475569;"
                                                                        data-fuel-file-dropzone
                                                                        data-fuel-file-loaded="{{ !empty($fuelCsvComponent['downloadUrl']) ? 'true' : 'false' }}"
                                                                        tabindex="0"
                                                                        role="button"
                                                                        aria-label="{{ !empty($fuelCsvComponent['downloadUrl']) ? 'Reemplazar tabla de combustible' : 'Subir tabla de combustible' }}">
                                                                        <input
                                                                            type="file"
                                                                            name="combustible_csv[{{ $fuelCsvComponent['key'] }}]"
                                                                            form="ticket-flow-form"
                                                                            accept=".csv,.xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv"
                                                                            class="absolute inset-0 z-10 h-full w-full cursor-pointer opacity-0"
                                                                            data-fuel-file-input
                                                                            aria-label="Subir tabla CSV o XLSX de {{ $fuelCsvComponent['label'] }}">
                                                                        <span class="pointer-events-none flex flex-col items-center" data-fuel-file-empty>
                                                                            <i data-lucide="upload-cloud" class="mb-2 h-6 w-6 text-slate-600" aria-hidden="true"></i>
                                                                            <span class="font-semibold text-slate-800" data-fuel-file-label>Cargar tabla de combustible</span>
                                                                            <span class="mt-1 text-xs text-slate-500">Haz clic o arrastra el archivo aquí</span>
                                                                            <span class="mt-1 text-xs text-slate-400">CSV o XLSX (máx. 10 MB)</span>
                                                                        </span>
                                                                        <div class="pointer-events-none hidden w-full" style="width:100%;" data-fuel-file-preview>
                                                                            <i data-lucide="file-spreadsheet" class="mx-auto mb-2 h-8 w-8 text-emerald-600" aria-hidden="true"></i>
                                                                            <span class="block truncate text-xs font-medium text-slate-700" data-fuel-file-name></span>
                                                                            <span class="mt-1 block text-xs text-slate-400">Archivo seleccionado</span>
                                                                        </div>
                                                                    </label>
                                                                </div>
                                                            @empty
                                                                <span class="text-slate-500">No aplica</span>
                                                            @endforelse
                                                        </td>
                                                    @endif
                                                </tr>
                                            @endfor
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    @else
                        <div class="text-slate-600 text-base font-semibold mb-6">
                            No hay equipamiento para confirmar.
                        </div>
                    @endif
            @endif
            @include('vistas._previous_comments')
            <form id="ticket-flow-form" method="POST" action="{{ $advanceUrl ?? '#' }}" enctype="multipart/form-data" data-lock-action="ticket.vista">
                    @csrf
                    <input type="hidden" name="current_vista_id" value="{{ $vista->idvista ?? '' }}">
                    <input type="hidden" id="erp-lock-resource" value="{{ $lockResource ?? 'ticket.vista' }}">
                    <input type="hidden" id="erp-lock-id" value="{{ $lockId ?? ($ticket->idticket ?? '') }}">

                    @if(!empty($credentialServices ?? []) && (empty($isGestionesWorkflow) || !empty($clienteNuevo)))
                        <h2 class="mb-3 mt-6 flex items-center gap-2 border-b pb-2 text-base font-semibold text-slate-800">
                            <i data-lucide="key-round" class="h-4 w-4 shrink-0 text-slate-500" aria-hidden="true"></i>
                            Credenciales del Cliente
                        </h2>
                        <div class="space-y-4">
                            @foreach($credentialServices as $credentialService)
                                @php
                                    $credentialDetailId = (string) $credentialService['detailId'];
                                    $storedCredential = $tempData['credenciales'][$credentialDetailId] ?? [];
                                    $suggestedCredentialUser = trim((string) ($credentialService['suggestedUser'] ?? ''));
                                    $suggestedCredentialPassword = (string) ($credentialService['suggestedPassword'] ?? '');
                                    $credentialUser = trim((string) ($storedCredential['usuario'] ?? ''))
                                        ?: ($clienteNuevo ? $suggestedCredentialUser : '');
                                    $credentialPassword = (string) ($storedCredential['clave'] ?? '');
                                    if ($credentialPassword === '' && !empty($clienteNuevo)) {
                                        $credentialPassword = $suggestedCredentialPassword;
                                    }
                                @endphp
                                <section class="mb-3 rounded-xl border border-slate-200 bg-slate-50 p-4">
                                    <h3 class="mb-4 text-sm font-semibold text-slate-800">{{ $credentialService['label'] }}</h3>
                                    <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                                        <div>
                                            <label for="credencial-usuario-{{ $credentialDetailId }}" class="mb-1 block text-sm font-medium text-slate-700">Usuario</label>
                                            <input
                                                id="credencial-usuario-{{ $credentialDetailId }}"
                                                name="credenciales[{{ $credentialDetailId }}][usuario]"
                                                type="text"
                                                minlength="2"
                                                maxlength="100"
                                                autocomplete="username"
                                                value="{{ old("credenciales.{$credentialDetailId}.usuario", $credentialUser) }}"
                                                @if(!($partialMode ?? false) && !empty($isGestionesWorkflow) && !empty($clienteNuevo)) required @endif
                                                class="form-control w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 focus:border-primary focus:ring-1 focus:ring-primary">
                                            @if($errors->has("credenciales.{$credentialDetailId}.usuario"))
                                                <p class="mt-1 text-xs text-danger">{{ $errors->first("credenciales.{$credentialDetailId}.usuario") }}</p>
                                            @endif
                                        </div>
                                        <div>
                                            <label for="credencial-clave-{{ $credentialDetailId }}" class="mb-1 block text-sm font-medium text-slate-700">Clave</label>
                                            <div class="relative">
                                                <input
                                                    id="credencial-clave-{{ $credentialDetailId }}"
                                                    name="credenciales[{{ $credentialDetailId }}][clave]"
                                                    type="password"
                                                    minlength="8"
                                                    maxlength="100"
                                                    autocomplete="new-password"
                                                    value="{{ old("credenciales.{$credentialDetailId}.clave", $credentialPassword) }}"
                                                    @if(!($partialMode ?? false) && !empty($isGestionesWorkflow) && !empty($clienteNuevo)) required @endif
                                                    @if(($partialMode ?? false) && trim((string) ($storedCredential['clave'] ?? '')) !== '' && empty($canEditPartialCurrentData)) readonly @endif
                                                    class="form-control w-full rounded-lg border border-slate-300 px-3 py-2 pr-10 text-sm text-slate-900 focus:border-primary focus:ring-1 focus:ring-primary">
                                                <button
                                                    type="button"
                                                    class="absolute inset-y-0 right-0 flex items-center px-3 text-slate-500 hover:text-slate-700"
                                                    data-toggle-password="{{ 'credencial-clave-' . $credentialDetailId }}"
                                                    aria-label="Mostrar contraseña"
                                                    aria-pressed="false">
                                                    <svg data-password-icon="show" xmlns="http://www.w3.org/2000/svg" class="hidden h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                        <path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"/>
                                                        <circle cx="12" cy="12" r="3"/>
                                                    </svg>
                                                    <svg data-password-icon="hide" xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                        <path d="m3 3 18 18"/>
                                                        <path d="M10.6 10.6a2 2 0 0 0 2.8 2.8"/>
                                                        <path d="M9.9 5.2A10.7 10.7 0 0 1 12 5c6.4 0 10 7 10 7a15.8 15.8 0 0 1-3.1 3.9"/>
                                                        <path d="M6.6 6.6C3.6 8.5 2 12 2 12s3.6 7 10 7a10.7 10.7 0 0 0 4-.8"/>
                                                    </svg>
                                                </button>
                                            </div>
                                            @if($errors->has("credenciales.{$credentialDetailId}.clave"))
                                                <p class="mt-1 text-xs text-danger">{{ $errors->first("credenciales.{$credentialDetailId}.clave") }}</p>
                                            @endif
                                        </div>
                                        <div>
                                            <span class="mb-1 block text-sm font-medium text-slate-700">Plataforma</span>
                                            <p class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-bold text-slate-900">{{ $credentialService['platform'] }}</p>
                                        </div>
                                    </div>
                                </section>
                            @endforeach
                        </div>
                    @endif
                    <div class="mt-6">
                        <label for="comentario" class="mb-2 inline-block font-medium text-slate-600">Comentario / Observaciones *</label>
                        <textarea
                            id="comentario"
                            name="comentario"
                            rows="3"
                            @if(($partialMode ?? false) && trim((string) data_get($tempData, 'comentarios.2', '')) !== '' && empty($canEditPartialCurrentData)) disabled @endif
                            required
                            maxlength="150"
                            class="form-control w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 focus:border-primary focus:ring-1 focus:ring-primary"
                            placeholder="Añade un comentario sobre este pedido...">{{ old('comentario', data_get($tempData, 'comentario_vista5', data_get($tempData, 'comentarios.2', ''))) }}</textarea>
                        @if($errors->has('comentario'))
                            <p class="mt-1 text-xs text-danger">{{ $errors->first('comentario') }}</p>
                        @endif
                    </div>

                    <div class="mt-6 flex flex-wrap items-center justify-end gap-3">
                        @include('vistas._actions')
                    </div>
            </form>
            </div>
        </div>
    </div>
    @if($readerMode ?? false)
        </fieldset>
    @endif
@endsection
@push('scripts')
    <script>
        function submitRejectAction(button) {
            const formId = button.getAttribute('data-form-id') || 'ticket-flow-form';
            const form = document.getElementById(formId);
            if (!form) return;

            form.querySelectorAll('input[name="action"]').forEach((input) => {
                input.value = 'reject';
                input.setAttribute('value', 'reject');
            });

            form.submit();
        }

        document.addEventListener('DOMContentLoaded', function () {
            document.querySelectorAll('[data-toggle-password]').forEach((button) => {
                button.addEventListener('click', function () {
                    const input = document.getElementById(button.dataset.togglePassword);
                    if (!input) return;

                    const shouldShow = input.type === 'password';
                    input.type = shouldShow ? 'text' : 'password';
                    button.setAttribute('aria-pressed', shouldShow ? 'true' : 'false');
                    button.setAttribute('aria-label', shouldShow ? 'Ocultar contraseña' : 'Mostrar contraseña');
                    button.querySelector('[data-password-icon="show"]').classList.toggle('hidden', !shouldShow);
                    button.querySelector('[data-password-icon="hide"]').classList.toggle('hidden', shouldShow);
                });
            });

            document.querySelectorAll('[data-fuel-file-dropzone]').forEach((dropzone) => {
                const input = dropzone.querySelector('[data-fuel-file-input]');
                const label = dropzone.querySelector('[data-fuel-file-label]');
                const empty = dropzone.querySelector('[data-fuel-file-empty]');
                const preview = dropzone.querySelector('[data-fuel-file-preview]');
                const filename = dropzone.querySelector('[data-fuel-file-name]');
                if (!input || !label || !empty || !preview) return;

                const syncFuelRow = () => {
                    const row = dropzone.closest('[data-fuel-row]');
                    if (!row) return;
                    const checkbox = row.querySelector('[data-row-completion-item]');
                    const pendingLabel = row.querySelector('[data-fuel-pending-label]');
                    const rowDropzones = Array.from(row.querySelectorAll('[data-fuel-file-dropzone]'));
                    const ready = rowDropzones.length > 0 && rowDropzones.every((card) => {
                        if (card.dataset.fuelFileLoaded === 'true') return true;
                        const cardInput = card.querySelector('[data-fuel-file-input]');
                        return !!(cardInput && cardInput.files && cardInput.files.length > 0);
                    });

                    if (checkbox && row.dataset.persistedUnit !== 'true') {
                        checkbox.dataset.fuelCsvPending = ready ? 'false' : 'true';
                    }
                    if (pendingLabel) pendingLabel.classList.toggle('hidden', ready);
                };

                const validateFile = (file) => {
                    const name = file ? (file.name || '') : '';
                    const extension = name.split('.').pop()?.toLowerCase() || '';
                    if (!['csv', 'xlsx'].includes(extension)) {
                        input.value = '';
                        input.setCustomValidity('Selecciona un archivo CSV o XLSX.');
                        label.textContent = 'Formato no permitido';
                        dropzone.classList.add('border-red-500', 'bg-red-100');
                        syncFuelRow();
                        return false;
                    }
                    if (file.size > 10 * 1024 * 1024) {
                        input.value = '';
                        input.setCustomValidity('El archivo no debe superar los 10 MB.');
                        label.textContent = 'El archivo supera los 10 MB';
                        dropzone.classList.add('border-red-500', 'bg-red-100');
                        syncFuelRow();
                        return false;
                    }

                    input.setCustomValidity('');
                    label.textContent = name;
                    if (filename) filename.textContent = name;
                    empty.classList.add('hidden');
                    preview.classList.remove('hidden');
                    dropzone.classList.remove('border-red-500', 'bg-red-100');
                    dropzone.classList.add('border-emerald-400', 'bg-emerald-50');
                    syncFuelRow();
                    return true;
                };

                input.addEventListener('change', () => {
                    validateFile(input.files && input.files[0] ? input.files[0] : null);
                });
                dropzone.addEventListener('keydown', (event) => {
                    if (event.key === 'Enter' || event.key === ' ') {
                        event.preventDefault();
                        input.click();
                    }
                });
                dropzone.addEventListener('dragover', (event) => {
                    event.preventDefault();
                    dropzone.classList.add('border-red-500', 'bg-red-100');
                });
                dropzone.addEventListener('dragleave', () => {
                    dropzone.classList.remove('border-red-500', 'bg-red-100');
                });
                dropzone.addEventListener('drop', (event) => {
                    event.preventDefault();
                    dropzone.classList.remove('border-red-500', 'bg-red-100');
                    const file = event.dataTransfer?.files?.[0];
                    if (!file || !validateFile(file)) return;
                    if (typeof DataTransfer === 'undefined') return;
                    const transfer = new DataTransfer();
                    transfer.items.add(file);
                    input.files = transfer.files;
                });
                syncFuelRow();
            });

            const form = document.getElementById('ticket-flow-form');
            if (!form) return;

            form.addEventListener('submit', function (e) {
                const actionInput = document.getElementById('form-action-input');
                const isRejectAction = actionInput && actionInput.value === 'reject';
                if (isRejectAction) {
                    return;
                }

                const isActionAdvance = (actionInput && actionInput.name !== '');

                if (!isActionAdvance) return;

                if (form.dataset.confirmed === 'true') return;

                e.preventDefault();

                const submitter = e.submitter;
                const actionUrl = submitter ? submitter.getAttribute('formaction') : '';

                function onModalConfirm() {
                    form.dataset.confirmed = 'true';
                    if (actionUrl) form.action = actionUrl;
                    form.submit();
                }

                const actionLabel = submitter ? submitter.textContent.trim() : 'Confirmar';

                showConfirmModal(
                    'Confirmación',
                    '¿Estás seguro que deseas guardar y continuar con el proceso?',
                    actionLabel,
                    onModalConfirm
                );
            });
        });

        function showConfirmModal(title, text, confirmText, onConfirm) {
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
                                            <button type="button" id="btn-confirm-modal" style="min-width:120px;padding:10px 18px;border-radius:10px;background:#c71010;color:#ffffff;font-weight:600;border:none;cursor:pointer;">${confirmText}</button>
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

        function abrirModalRechazar() {
            const form = document.getElementById('rechazar-form');
            showConfirmModal(
                'Confirmación',
                '¿Estás seguro que deseas rechazar y regresar a la vista anterior?',
                'Rechazar',
                () => {
                    if (form) {
                        form.submit();
                    }
                }
            );
        }
    </script>
@endpush

@push('styles')
    <style>
        .table-scroll-wrapper {
            overflow-x: visible;
            width: 100%;
        }

        .table-scroll-wrapper table {
            width: 100%;
            min-width: 0;
        }

        @media (max-width: 768px) {
            .table-scroll-wrapper {
                display: block;
                overflow-x: auto;
                -webkit-overflow-scrolling: touch;
                width: 100%;
                position: relative;
            }

            .table-scroll-wrapper::-webkit-scrollbar {
                height: 8px;
            }

            .table-scroll-wrapper::-webkit-scrollbar-thumb {
                background: rgba(15, 23, 42, 0.18);
                border-radius: 9999px;
            }

            .table-scroll-wrapper table {
                width: auto !important;
                min-width: 920px;
                max-width: none !important;
            }
        }
    </style>
@endpush