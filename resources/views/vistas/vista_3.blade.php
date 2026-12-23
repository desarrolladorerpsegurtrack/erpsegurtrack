@extends('dashboard.overview-1')

@section('title', $title ?? 'Confirmacion de equipamiento')
@section('header', $title ?? 'Confirmacion de equipamiento')

@section('breadcrumb')
    <nav aria-label="breadcrumb" class="flex hidden flex-1 xl:block">
        <ol class="flex items-center text-theme-1">
            <li><a href="{{ route('home') }}">Inicio</a></li>
            <li
                class="relative ml-5 pl-0.5 before:content-[''] before:w-[14px] before:h-[14px] before:bg-chevron-black before:transform before:rotate-[-90deg] before:bg-[length:100%] before:-ml-[1.125rem] before:absolute before:my-auto before:inset-y-0 text-slate-600 cursor-text">
                <span>{{ $title ?? 'Confirmacion de equipamiento' }}</span>
            </li>
        </ol>
    </nav>
@endsection
@section('content')
    @php
        $persistedUnitLookup = array_fill_keys($persistedUnits ?? [], true);
        $equipmentUnitCount = collect($equipamiento ?? [])->sum(fn ($equipment) => (int) ($equipment->cantidad ?? 0));
        $completeUnitCount = count($completeEquipmentUnitKeys ?? []);
        $pendingUnitCount = max(0, $equipmentUnitCount - $completeUnitCount);
        $hasVista4ReturnedUnits = collect($returnedEquipmentUnits ?? [])
            ->contains(fn ($returnInfo) =>
                (int) ($returnInfo['from_view'] ?? 0) === 4
                && in_array((string) ($returnInfo['status'] ?? ''), ['returned', 'reingresado'], true)
            );
    @endphp
    <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
        <h1 class="inline-flex min-w-0 flex-1 items-center gap-2 rounded-sm pr-2 text-2xl font-semibold text-slate-900">
            <span class="h-5 w-1.5 shrink-0 rounded-full bg-danger" aria-hidden="true"></span>
            <span class="truncate">Confirmación de Equipamiento</span>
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
    <div class="box box--stacked grid min-w-0 grid-cols-12 gap-6">
        <div class="col-span-12 min-w-0">
            <div class="box min-w-0 max-w-full p-5">
            <!-- Confirmación de Vista 1 -->
            @if(isset($cotizaciones) && count($cotizaciones) > 0)
                @php
                    $cotizacionesToShow = collect($cotizaciones)->take(1);
                @endphp
                    <h2 class="mb-3 flex items-center gap-2 border-b pb-2 text-base font-semibold text-slate-800">
                        <i data-lucide="file-text" class="h-4 w-4 shrink-0 text-slate-500" aria-hidden="true"></i>
                        Información de la Cotización
                        @include('vistas._client_status')
                    </h2>
                    @if($pendingUnitCount > 0 && $completeUnitCount > 0)
                        <div class="alert alert-info mb-5 rounded-md p-4" role="status">
                            {{ $completeUnitCount }} unidad(es) están completas. Las {{ $pendingUnitCount }} restantes seguirán pendientes para completarse después.
                        </div>
                    @endif
                    <div class="mb-4 overflow-x-auto">
                        <div class="grid items-stretch gap-4" style="min-width: 640px; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);">
                            @foreach($cotizacionesToShow as $cot)
                                @php
                                    $fechaEmision = data_get($cot, 'fechaEmision') ?? data_get($cot, 'fechaHoraEmision');
                                    $clienteDocumento = preg_replace('/\D/', '', data_get($cot, 'cliente_idcliente', ''));
                                    $clienteTipo = strlen($clienteDocumento) === 8 ? 'DNI' : (strlen($clienteDocumento) > 8 ? 'RUC' : 'Documento');
                                    $grupoCliente = trim((string) data_get($cot, 'grupo_cliente_label', ''));
                                    $cotizacionesComentarios = $cotizacionesComentarios ?? collect([]);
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
                            $summaryTableWidth = 1044;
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
                                                            'plataforma' => $category === 'plan' ? trim((string) ($service->plataforma ?? '')) : '',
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
                                                    $confirmationStatus = $isReturnedUnit
                                                        ? 'returned'
                                                        : ((!$isBlockedUnit && !empty($rowCompletionSaved) && $isConfirmedRow) ? 'confirmed' : 'pending');
                                                @endphp
                                                @continue(isset($activeEquipmentUnitKeys) && !in_array($rowCompletionKey, $activeEquipmentUnitKeys, true) && empty($showCompletedViewHistory))
                                                <tr data-persisted-unit="{{ $isPersistedUnit ? 'true' : 'false' }}" class="border-t border-slate-300 {{ !empty($showRowConfirmationStatus) && !empty($rowCompletionSaved) && $isConfirmedRow && !$isReturnedUnit && !$isBlockedUnit ? 'confirmation-row-confirmed' : 'bg-white' }}">
                                                    <td class="px-2 py-4 text-center">
                                                        @if(($partialMode ?? false) && $isConfirmedRow && !$isBlockedUnit)
                                                            <input type="hidden" form="ticket-flow-form" name="row_completion[{{ $vista->idvista }}][]" value="{{ $rowCompletionKey }}">
                                                        @endif
                                                        <input type="checkbox" data-row-completion-item form="ticket-flow-form" name="row_completion[{{ $vista->idvista }}][]" value="{{ $rowCompletionKey }}"
                                                            class="h-7 w-7" style="width: 28px !important; height: 28px !important; min-width: 28px !important; min-height: 28px !important; color: #c71010 !important; accent-color: #c71010 !important; border: 2px solid #c71010 !important; --tw-ring-color: rgba(180, 27, 41, 0.2) !important;"
                                                            aria-label="Marcar fila {{ $i + 1 }} como completada"
                                                            @checked(($partialMode ?? false)
                                                                ? ($isConfirmedRow && !$isBlockedUnit)
                                                                : ($isPersistedUnit || ($isConfirmedRow && !$isBlockedUnit)))
                                                            @disabled(($partialMode ?? false)
                                                                ? (($isConfirmedRow && !$isReturnedUnit) || $isBlockedUnit)
                                                                : ($isPersistedUnit || $isBlockedUnit))>
                                                    </td>
                                                    <td class="px-2 py-2 text-slate-900">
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
                                                    <td class="px-2 py-2 text-slate-900">
                                                        <div class="inline-flex max-w-full flex-wrap items-center gap-1">
                                                            <span>{{ $placaRaw !== '' ? $placaRaw : 'Falta placa' }}</span>
                                                            <span role="button" tabindex="0" class="inline-flex cursor-pointer rounded p-1 text-slate-500 hover:bg-slate-200 hover:text-slate-800 focus:outline-none focus:ring-2 focus:ring-primary" data-copy-value="{{ $placaRaw !== '' ? $placaRaw : 'Falta placa' }}" aria-label="Copiar placa" title="Copiar placa">
                                                                <i data-lucide="copy" class="h-4 w-4" aria-hidden="true"></i>
                                                            </span>
                                                            <span class="text-xs text-green-700" data-copy-feedback aria-live="polite"></span>
                                                        </div>
                                                    </td>
                                                    <td class="px-2 py-2 text-slate-900">
                                                        <div class="inline-flex max-w-full flex-wrap items-center gap-1">
                                                            <span>{{ $numeroRaw !== '' ? $numeroRaw : 'Sin número' }}</span>
                                                            <span role="button" tabindex="0" class="inline-flex cursor-pointer rounded p-1 text-slate-500 hover:bg-slate-200 hover:text-slate-800 focus:outline-none focus:ring-2 focus:ring-primary" data-copy-value="{{ $numeroRaw !== '' ? $numeroRaw : 'Sin número' }}" aria-label="Copiar número" title="Copiar número">
                                                                <i data-lucide="copy" class="h-4 w-4" aria-hidden="true"></i>
                                                            </span>
                                                            <span class="text-xs text-green-700" data-copy-feedback aria-live="polite"></span>
                                                        </div>
                                                    </td>
                                                    <td class="px-2 py-2 align-top text-slate-900">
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
                                                    @foreach($visibleAssignmentCategories as $category => $definition)
                                                        <td class="px-2 py-2 align-top">
                                                            @if($assignedByCategory[$category] === [])
                                                                <span class="text-slate-500">Sin {{ mb_strtolower($definition['label'], 'UTF-8') }}</span>
                                                            @else
                                                                <ul class="m-0 list-none space-y-1 p-0">
                                                                    @foreach($assignedByCategory[$category] as $assignment)
                                                                        <li class="mb-2 break-words text-slate-700">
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
            <form id="ticket-flow-form" method="POST" action="{{ $advanceUrl ?? '#' }}" data-lock-action="ticket.vista">
                    @csrf
                    <input type="hidden" name="current_vista_id" value="{{ $vista->idvista ?? '' }}">
                    <input type="hidden" id="erp-lock-resource" value="{{ $lockResource ?? 'ticket.vista' }}">
                    <input type="hidden" id="erp-lock-id" value="{{ $lockId ?? ($ticket->idticket ?? '') }}">

                    <div class="mt-6">
                        <label for="comentario" class="inline-block mb-2 text-slate-600 font-medium">Comentario / Observaciones *</label>
                        <textarea id="comentario" name="comentario" rows="3" required @if(($partialMode ?? false) && trim((string) data_get($tempData, 'comentario_vista3', '')) !== '' && empty($canEditPartialCurrentData)) disabled @endif
                            class="form-control w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 focus:border-primary focus:ring-1 focus:ring-primary"
                            placeholder="Añade una observación sobre los datos revisados...">{{ old('comentario', $tempData['comentario_vista3'] ?? '') }}</textarea>
                        @if(isset($errors) && $errors->has('comentario'))
                            <p class="mt-1 text-xs text-danger">{{ $errors->first('comentario') }}</p>
                        @endif
                    </div>

                    @php
                        $hasActiveVista4Return = collect($returnedEquipmentUnits ?? [])
                            ->contains(fn ($returnInfo) =>
                                (int) ($returnInfo['from_view'] ?? 0) === 4
                                && (string) ($returnInfo['status'] ?? '') === 'returned'
                            );
                        $vista4ReturnComment = trim((string) data_get(
                            $tempData,
                            'comentario_devolucion_vista4',
                            data_get($tempData, 'comentario_devolucion', '')
                        ));
                    @endphp
                    @if($hasActiveVista4Return && $vista4ReturnComment !== '')
                        <div class="mt-4 rounded-lg border bg-white p-3" style="border-color: #000000;" role="note" aria-label="Motivo de devolución desde Vista 4">
                            <p class="mb-1 text-sm font-semibold text-amber-900">Motivo de devolución:</p>
                            <p class="whitespace-pre-line break-words text-sm text-amber-800">{{ $vista4ReturnComment }}</p>
                        </div>
                    @endif

                    <div class="mt-6 flex flex-wrap items-center justify-end gap-3">
                        @if(
                            (($canAdvance ?? false) || ($partialMode ?? false))
                            && $hasVista4ReturnedUnits
                            && collect($equipamiento ?? [])->isNotEmpty()
                            && !($readerMode ?? false)
                        )
                            <button type="submit"
                                data-ticket-return
                                class="inline-flex items-center justify-center rounded-md border border-danger bg-white px-4 py-2 text-sm font-semibold text-slate-800 transition hover:bg-amber-100">
                                Devolver
                            </button>
                        @endif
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

        const initializeVista3 = function () {
            const form = document.querySelector('form[data-lock-action="ticket.vista"]');
            if (!form) return;

            const commentField = form.querySelector('#comentario');
            if (commentField) {
                commentField.addEventListener('input', () => {
                    commentField.setCustomValidity('');
                });
            }

            const handleSubmit = function (e) {
                const actionInput = document.getElementById('form-action-input');
                const isRejectAction = actionInput && actionInput.value === 'reject';
                if (isRejectAction) {
                    return;
                }

                const submitter = e.submitter;
                const isReturn = Boolean(
                    (submitter && submitter.hasAttribute('data-ticket-return'))
                    || form.dataset.returnRequested === 'true'
                );
                delete form.dataset.returnRequested;
                const isActionAdvance = (actionInput && actionInput.name !== '');
                if (actionInput && actionInput.value !== 'back_to_2') {
                    actionInput.dataset.defaultAction = actionInput.value;
                }
                if (isReturn && actionInput) {
                    actionInput.value = 'back_to_2';
                } else if (!isReturn && actionInput && actionInput.dataset.defaultAction) {
                    actionInput.value = actionInput.dataset.defaultAction;
                }

                // Si no es avanzar (es cancelar), dejamos que se envíe
                if (!isActionAdvance) {
                    return;
                }

                // Si ya fue confirmado, permitimos el envío real
                if (form.dataset.confirmed === 'true') {
                    return;
                }

                e.preventDefault(); // Detenemos el submit real para mostrar modal

                form.querySelectorAll('[data-return-row-input]').forEach((input) => input.remove());
                if (commentField) commentField.setCustomValidity('');

                const actionUrl = submitter ? submitter.getAttribute('formaction') : '';
                if (isReturn) {
                    const selectableRows = Array.from(
                        document.querySelectorAll('input[data-row-completion-item]')
                    ).filter((checkbox) => checkbox.form === form && !checkbox.disabled);
                    selectableRows.forEach((checkbox) => checkbox.setCustomValidity(''));
                    const selectedRows = selectableRows.filter((checkbox) => checkbox.checked);
                    if (selectedRows.length === 0) {
                        if (selectableRows[0]) {
                            selectableRows[0].setCustomValidity('Marca las filas que deseas devolver.');
                            selectableRows[0].reportValidity();
                        }
                        return;
                    }
                    selectedRows.forEach((checkbox) => {
                        const input = document.createElement('input');
                        input.type = 'hidden';
                        input.name = 'return_rows[]';
                        input.value = checkbox.value;
                        input.dataset.returnRowInput = 'true';
                        form.appendChild(input);
                    });

                    if (commentField && commentField.value.trim() === '') {
                        commentField.setCustomValidity('Escribe el motivo de devolución antes de continuar.');
                        commentField.reportValidity();
                        return;
                    }
                }

                function onModalConfirm() {
                    form.dataset.confirmed = 'true';
                    if (actionUrl) form.action = actionUrl;
                    form.submit();
                }

                const actionLabel = submitter ? submitter.textContent.trim() : 'Confirmar';

                showConfirmModal(
                    isReturn ? 'Confirmar devolución' : 'Confirmación',
                    isReturn
                        ? '¿Estás seguro que deseas devolver las filas seleccionadas a Despacho?'
                        : '¿Estás seguro que deseas guardar y continuar con el proceso?',
                    isReturn ? 'Sí, devolver' : actionLabel,
                    onModalConfirm
                );
            };

            form.addEventListener('submit', handleSubmit);
            window.handleVista3Return = function (targetForm, submitter) {
                if (targetForm !== form) return;
                handleSubmit({
                    target: form,
                    currentTarget: form,
                    submitter,
                    preventDefault() {},
                });
            };
        };

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initializeVista3, { once: true });
        } else {
            initializeVista3();
        }

        // Función utilitaria para crear el modal dinámico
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