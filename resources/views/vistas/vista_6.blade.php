@extends('dashboard.overview-1')
@section('title', $title ?? 'Confirmación de realización y pruebas')
@section('header', $title ?? 'Confirmación de realización y pruebas')
@section('breadcrumb')
    <nav aria-label="breadcrumb" class="flex hidden flex-1 xl:block">
        <ol class="flex items-center text-theme-1">
            <li><a href="{{ route('home') }}">Inicio</a></li>
            <li
                class="relative ml-5 pl-0.5 before:content-[''] before:w-[14px] before:h-[14px] before:bg-chevron-black before:transform before:rotate-[-90deg] before:bg-[length:100%] before:-ml-[1.125rem] before:absolute before:my-auto before:inset-y-0 text-slate-600 cursor-text">
                <span>{{ $title ?? 'Confirmación de realización y pruebas' }}</span>
            </li>
        </ol>
    </nav>
@endsection
@section('content')
    @php
        $persistedProgrammedAssignmentLookup = array_fill_keys($persistedProgrammedAssignmentKeys ?? [], true);
        $activeProgrammedAssignmentKeys = $activeProgrammedAssignmentKeys ?? [];
        $pendingVista6CommentDrafts = old('vista6_exclusion_comments', []);
        $pendingVista6CommentDrafts = is_array($pendingVista6CommentDrafts) ? $pendingVista6CommentDrafts : [];
        $vista6ExcludedAssignments = $vista6ExcludedAssignments
            ?? data_get($tempData ?? [], 'vista6_excluded_assignments', []);
        $vista6ExcludedAssignments = is_array($vista6ExcludedAssignments) ? $vista6ExcludedAssignments : [];
    @endphp
    <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
        <h1 class="inline-flex min-w-0 flex-1 items-center gap-2 rounded-sm pr-2 text-2xl font-semibold text-slate-900">
            <span class="h-5 w-1.5 shrink-0 rounded-full bg-danger" aria-hidden="true"></span>
            <span class="truncate">{{ $title ?? 'Confirmación de realización y pruebas' }}</span>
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
    @if(session('success'))
        <div class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800" role="status">
            {{ session('success') }}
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
            @if(isset($cotizaciones) && count($cotizaciones) > 0)
                @php
                    $cotizacionesToShow = collect($cotizaciones)->take(1);
                @endphp
                <div class="box min-w-0 max-w-full p-5">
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

                    @include('vistas._ticket-contacto')

                    <section class="mb-6" aria-labelledby="programmed-assignments-title">
                        <div class="mb-2 flex flex-wrap items-center justify-between gap-2 border-b">
                            <h2 id="programmed-assignments-title" class="flex items-center gap-2 text-base font-semibold text-slate-800">
                                <i data-lucide="calendar-check-2" class="h-4 w-4 text-slate-500" aria-hidden="true"></i>
                                Servicios programados
                            </h2>
                        </div>

                        @if(!empty($showCompletedViewHistory))
                            <div class="mb-2 flex items-start gap-2 rounded-lg bg-white px-2 py-2 text-sm text-slate-600" role="status">
                                <span>Historial de servicios registrados en esta gestión.</span>
                            </div>
                        @elseif(!empty($readyEquipmentUnitKeys))
                            <div class="mb-2 flex items-start gap-2 rounded-lg  px-2 py-2 text-sm text-danger" role="status">
                                <span>Los servicios seleccionados se guardarán al confirmar la gestion. Los demás permanecerán pendientes.</span>
                            </div>
                        @elseif(count($programmedAssignments ?? []) > 0)
                            <div class="mb-2 flex items-start gap-2 rounded-lg bg-white px-2 py-2 text-sm text-slate-600" role="status">
                                <span>La programación ya está registrada. Solo se guardarán los vehículos Finalizados; los que estén En proceso permanecerán pendientes.</span>
                            </div>
                        @else
                            <div class="mb-2 flex items-start gap-2 rounded-lg bg-white px-2 py-2 text-sm text-danger" role="status">
                                <span>La programación está pendiente; si quiere continuar, debe estar programada.</span>
                            </div>
                        @endif

                        @if((!empty($showCompletedViewHistory) || !empty($readyEquipmentUnitKeys) || !empty($activeProgrammedAssignmentKeys)) && count($programmedAssignments ?? []) > 0)
                            @php
                                $hasSensorColumn = false;
                                $hasAccessoryColumn = false;
                                foreach ($programmedAssignments as $programmedAssignment) {
                                    foreach ($programmedAssignment['devices'] as $programmedDevice) {
                                        $programmedDeviceType = mb_strtolower(trim((string) ($programmedDevice['type'] ?? '')), 'UTF-8');
                                        $hasSensorColumn = $hasSensorColumn || str_contains($programmedDeviceType, 'sensor');
                                        $hasAccessoryColumn = $hasAccessoryColumn || str_contains($programmedDeviceType, 'accesor');
                                    }
                                }
                                $tableMinWidth = 2440 + ($hasSensorColumn ? 220 : 0) + ($hasAccessoryColumn ? 220 : 0);
                            @endphp
                            <div class="mb-6 w-full min-w-0 max-w-full overflow-hidden rounded-md border border-slate-300 bg-slate-50 shadow-sm">
                                <div class="max-h-[28rem] w-full min-w-0 max-w-full overflow-auto overscroll-contain">
                                    <table class="w-full table-fixed text-left text-sm text-slate-600" style="min-width: {{ $tableMinWidth }}px;">
                                        <colgroup>
                                            <col style="width: 64px;">
                                            <col style="width: 90px;">
                                            <col style="width: 135px;">
                                            <col style="width: 95px;">
                                            <col style="width: 210px;">
                                            <col style="width: 160px;">
                                            <col style="width: 200px;">
                                            <col style="width: 85px;">
                                            <col style="width: 120px;">
                                            <col style="width: 120px;">
                                            <col style="width: 160px;">
                                            <col style="width: 220px;">
                                            <col style="width: 220px;">
                                            @if($hasSensorColumn)
                                                <col style="width: 220px;">
                                            @endif
                                            @if($hasAccessoryColumn)
                                                <col style="width: 220px;">
                                            @endif
                                        </colgroup>
                                        <thead class="text-[11px] uppercase tracking-wide text-slate-700">
                                            <tr>
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3 text-center" style="width: 64px;">
                                                    <input type="checkbox" data-row-completion-toggle
                                                        class="h-7 w-7" style="width: 28px !important; height: 28px !important; min-width: 28px !important; min-height: 28px !important; color: #c71010 !important; accent-color: #c71010 !important; border: 2px solid #c71010 !important; --tw-ring-color: rgba(180, 27, 41, 0.2) !important;"
                                                        aria-label="Marcar o desmarcar todas las filas">
                                                </th>
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Placa</th>
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Vehículo</th>
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Comentario</th>
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Equipo / IMEI</th>
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Número Telefónico</th>
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Servicio</th>
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Estado</th>
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Fecha</th>
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Horario / duración</th>
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Técnicos</th>
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Ubicación</th>
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Observación</th>
                                                @if($hasSensorColumn)
                                                    <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Sensor</th>
                                                @endif
                                                @if($hasAccessoryColumn)
                                                    <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Accesorio</th>
                                                @endif
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-slate-200 bg-white">
                                            @foreach($programmedAssignments as $assignment)
                                                @php
                                                    $vehicleName = trim(implode(' ', array_filter([
                                                        $assignment['vehicle_brand'] ?? '',
                                                        $assignment['vehicle_model'] ?? '',
                                                    ])));
                                                    $equipmentDevices = [];
                                                    $sensorDevices = [];
                                                    $accessoryDevices = [];
                                                    foreach ($assignment['devices'] as $device) {
                                                        $deviceType = mb_strtolower(trim((string) ($device['type'] ?? '')), 'UTF-8');
                                                        if (str_contains($deviceType, 'sensor')) {
                                                            $sensorDevices[] = $device;
                                                        } elseif (str_contains($deviceType, 'accesor')) {
                                                            $accessoryDevices[] = $device;
                                                        } else {
                                                            $equipmentDevices[] = $device;
                                                        }
                                                    }
                                                    $startAt = !empty($assignment['start']) ? \Illuminate\Support\Carbon::parse($assignment['start']) : null;
                                                    $endAt = !empty($assignment['end']) ? \Illuminate\Support\Carbon::parse($assignment['end']) : null;
                                                    $durationMinutes = $startAt && $endAt ? $startAt->diffInMinutes($endAt) : null;
                                                    $originalAssignmentStatus = ($assignment['status'] ?? '') === 'Finalizado' ? '2' : '1';
                                                    $isAssignmentFinished = $originalAssignmentStatus === '2';
                                                    $assignmentKey = (string) ($assignment['completion_key'] ?? '');
                                                    $assignmentCommentRecord = $vista6ExcludedAssignments[$assignmentKey] ?? [];
                                                    $assignmentCommentRecord = is_array($assignmentCommentRecord) ? $assignmentCommentRecord : [];
                                                    $pendingAssignmentComment = $pendingVista6CommentDrafts[$assignmentKey] ?? '';
                                                    $pendingAssignmentComment = is_scalar($pendingAssignmentComment)
                                                        ? trim((string) $pendingAssignmentComment)
                                                        : '';
                                                    $assignmentCommentText = $pendingAssignmentComment !== ''
                                                        ? $pendingAssignmentComment
                                                        : trim((string) ($assignmentCommentRecord['comment'] ?? ''));
                                                    $isAssignmentExcluded = array_key_exists($assignmentKey, $vista6ExcludedAssignments);
                                                    $isAssignmentCommentReady = $isAssignmentExcluded || $pendingAssignmentComment !== '';
                                                    $selectedAssignmentKeys = old('row_completion.6', $rowCompletionSelected ?? []);
                                                    $selectedAssignmentKeys = is_array($selectedAssignmentKeys) ? $selectedAssignmentKeys : [];
                                                    $isAssignmentEditable = !($readerMode ?? false)
                                                        && $assignmentKey !== ''
                                                        && in_array($assignmentKey, $activeProgrammedAssignmentKeys ?? [], true)
                                                        && !isset($persistedProgrammedAssignmentLookup[$assignmentKey]);
                                                    $oldAssignmentStatus = old(
                                                        'assignment_status.'.$assignmentKey,
                                                        $originalAssignmentStatus
                                                    );
                                                    $assignmentStatus = $isAssignmentEditable && is_scalar($oldAssignmentStatus)
                                                        ? (string) $oldAssignmentStatus
                                                        : ($isAssignmentFinished ? '2' : '1');
                                                    $isAssignmentFinished = $assignmentStatus === '2';
                                                @endphp
                                                @continue(isset($activeProgrammedAssignmentKeys)
                                                    && !in_array((string) $assignment['completion_key'], $activeProgrammedAssignmentKeys, true)
                                                    && empty($showCompletedViewHistory))
                                                <tr class="align-top even:bg-slate-50/70">
                                                    <td class="px-3 py-3 text-center">
                                                        @if($isAssignmentExcluded)
                                                            <input type="checkbox" data-row-completion-item checked disabled
                                                                class="h-7 w-7" style="width: 28px !important; height: 28px !important; min-width: 28px !important; min-height: 28px !important; color: #c71010 !important; accent-color: #c71010 !important; border: 2px solid #c71010 !important;"
                                                                aria-label="Fila excluida de Servicio al Cliente">
                                                            <input type="hidden" form="ticket-flow-form" name="row_completion[{{ $vista->idvista }}][]" value="{{ $assignmentKey }}">
                                                        @else
                                                            <input type="checkbox" data-row-completion-item form="ticket-flow-form" name="row_completion[{{ $vista->idvista }}][]" value="{{ $assignment['completion_key'] }}"
                                                                class="h-7 w-7" style="width: 28px !important; height: 28px !important; min-width: 28px !important; min-height: 28px !important; color: #c71010 !important; accent-color: #c71010 !important; border: 2px solid #c71010 !important; --tw-ring-color: rgba(180, 27, 41, 0.2) !important;"
                                                                aria-label="Marcar servicio de {{ $assignment['plate'] }} como completado"
                                                                @checked(isset($persistedProgrammedAssignmentLookup[$assignmentKey]) || ($isAssignmentFinished && in_array($assignmentKey, $selectedAssignmentKeys, true)))
                                                                @disabled(isset($persistedProgrammedAssignmentLookup[(string) $assignment['completion_key']]) || !$isAssignmentFinished)>
                                                        @endif
                                                    </td>
                                                    <td class="break-words px-3 py-3 font-bold text-slate-900">{{ $assignment['plate'] }}</td>
                                                    <td class="break-words px-3 py-3 font-medium text-slate-800">{{ $vehicleName !== '' ? $vehicleName : 'Sin datos del vehículo' }}</td>
                                                    <td class="px-3 py-3">
                                                        @if($isAssignmentExcluded)
                                                            <a href="#" role="button"
                                                                class="inline-flex rounded-md border border-emerald-600 px-3 py-1.5 text-xs font-semibold text-emerald-800"
                                                                style="background-color:#dcfce7!important;color:#166534!important;border:1px solid #16a34a!important;"
                                                                data-assignment-comment-trigger
                                                                data-assignment-comment-readonly="true"
                                                                data-assignment-key="{{ $assignmentKey }}"
                                                                data-assignment-comment="{{ $assignmentCommentText }}">
                                                                Comentario guardado
                                                            </a>
                                                            <span class="mt-1 block text-xs text-slate-500">No se enviará al cliente</span>
                                                        @elseif($isAssignmentEditable)
                                                            <button type="button"
                                                                class="rounded-md border px-3 py-1.5 text-xs font-semibold {{ $isAssignmentCommentReady ? 'border-emerald-600 text-emerald-700 hover:bg-emerald-50' : 'border-danger text-danger hover:bg-red-50' }}"
                                                                @if($isAssignmentCommentReady) style="background-color:#dcfce7!important;color:#166534!important;border:1px solid #16a34a!important;" @endif
                                                                data-assignment-comment-trigger
                                                                data-assignment-comment-readonly="false"
                                                                data-assignment-key="{{ $assignmentKey }}"
                                                                data-assignment-comment="{{ $assignmentCommentText }}">
                                                                {{ $pendingAssignmentComment !== '' ? 'Comentario listo' : 'Comentario' }}
                                                            </button>
                                                        @else
                                                            <span class="text-xs text-slate-400">—</span>
                                                        @endif
                                                    </td>
                                                    <td class="break-words px-3 py-3">
                                                        @forelse($equipmentDevices as $device)
                                                            <div class="mb-1 text-xs text-slate-700">
                                                                <div class="font-semibold text-slate-900">{{ trim((string) ($device['product'] ?? '')) ?: (trim(($device['brand'] ?? '').' '.($device['model'] ?? '')) ?: 'Equipo') }}</div>
                                                                @if(!empty($device['identifier']))
                                                                    <div class="text-slate-500">IMEI: @include('vistas._copyable_value', ['value' => $device['identifier'], 'label' => 'IMEI'])</div>
                                                                @endif
                                                            </div>
                                                        @empty
                                                            <span class="text-xs text-slate-500">Sin equipo registrado</span>
                                                        @endforelse
                                                    </td>
                                                    <td class="break-words px-3 py-3 text-slate-800">@include('vistas._copyable_value', ['value' => trim((string) ($assignment['phone_number'] ?? '')) ?: '—', 'label' => 'número telefónico'])</td>
                                                    <td class="break-words px-3 py-3 text-xs text-slate-700">
                                                        @foreach($assignment['services'] ?? [$assignment['service_name'] ?? 'Servicio'] as $serviceName)
                                                            <div class="mb-1 last:mb-0">{{ $serviceName }}</div>
                                                        @endforeach
                                                    </td>
                                                    <td class="px-3 py-3">
                                                        @if($isAssignmentExcluded)
                                                            <span class="inline-flex rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-700">No se guardardo</span>
                                                        @elseif($isAssignmentEditable)
                                                            <span class="relative inline-flex">
                                                                <select
                                                                    form="ticket-flow-form"
                                                                    name="assignment_status[{{ $assignmentKey }}]"
                                                                    data-assignment-status-select
                                                                    data-assignment-plate="{{ mb_strtoupper(trim((string) $assignment['plate'])) }}"
                                                                    data-initial-status="{{ $originalAssignmentStatus }}"
                                                                    class="appearance-none cursor-pointer rounded-lg border-2 border-slate-300 bg-white px-3 py-1.5 pr-8 text-sm font-bold text-slate-800 shadow-sm transition hover:shadow-md"
                                                                    style="{{ $isAssignmentFinished ? 'background-color: #dcfce7; color: #166534; border-color: #059669;' : 'background-color: #fef3c7; color: #92400e; border-color: #d97706;' }}"
                                                                    aria-label="Estado del servicio {{ $assignment['service_name'] }} para la placa {{ $assignment['plate'] }}">
                                                                    <option value="1" style="background-color: #fef3c7; color: #92400e;" @selected(!$isAssignmentFinished)>En proceso</option>
                                                                    <option value="2" style="background-color: #dcfce7; color: #166534;" @selected($isAssignmentFinished) @disabled(!empty($assignment['fuel_csv_pending']))>Finalizado</option>
                                                                </select>
                                                            </span>
                                                            @if(!empty($assignment['fuel_csv_pending']))
                                                                <p class="mt-1 max-w-[12rem] text-xs font-medium text-danger">
                                                                    Falta cargar el CSV de combustible.
                                                                </p>
                                                            @endif
                                                        @else
                                                            <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold {{ $isAssignmentFinished ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-800' }}"
                                                                style="{{ $isAssignmentFinished ? 'background-color: #dcfce7; color: #166534;' : 'background-color: #fef3c7; color: #92400e;' }}">
                                                                {{ $assignment['status'] }}
                                                            </span>
                                                        @endif
                                                    </td>
                                                    <td class="px-3 py-3">
                                                        @if($startAt && $endAt)
                                                            <div class="font-semibold text-slate-800">{{ $startAt->format('d/m/Y') }}</div>
                                                        @else
                                                            <span class="text-xs text-slate-500">Sin fecha</span>
                                                        @endif
                                                    </td>
                                                    <td class="px-3 py-3">
                                                        @if($startAt && $endAt)
                                                            <div class="font-bold text-danger">{{ $startAt->format('H:i') }} – {{ $endAt->format('H:i') }}</div>
                                                            <div class="text-xs text-slate-500">
                                                                Duración: {{ intdiv($durationMinutes, 60) }} h
                                                                @if($durationMinutes % 60)
                                                                    {{ $durationMinutes % 60 }} min
                                                                @endif
                                                            </div>
                                                        @else
                                                            <span class="text-xs text-slate-500">Sin horario registrado</span>
                                                        @endif
                                                    </td>
                                                    <td class="break-words px-3 py-3">
                                                        @forelse($assignment['technicians'] as $technician)
                                                            <div class="mb-1 text-md text-slate-800">{{ $technician['name'] }}</div>
                                                        @empty
                                                            <span class="text-xs text-slate-500">Sin técnico asignado</span>
                                                        @endforelse
                                                    </td>
                                                    <td class="break-words px-3 py-3 text-xs font-medium text-slate-800">{{ $assignment['location'] !== '' ? $assignment['location'] : 'Sin ubicación' }}</td>
                                                    <td class="break-words px-3 py-3 text-xs text-slate-600">{{ $assignment['observation'] !== '' ? $assignment['observation'] : 'Sin comentario' }}</td>
                                                    @if($hasSensorColumn)
                                                        <td class="break-words px-3 py-3">
                                                            @forelse($sensorDevices as $device)
                                                                <div class="mb-1 text-xs text-slate-700">
                                                                    {{ trim((string) ($device['product'] ?? '')) ?: (trim(($device['brand'] ?? '').' '.($device['model'] ?? '')) ?: 'Sensor') }}
                                                                    @if(!empty($device['identifier']))
                                                                        <span class="block text-slate-500">IMEI: @include('vistas._copyable_value', ['value' => $device['identifier'], 'label' => 'IMEI'])</span>
                                                                    @endif
                                                                </div>
                                                            @empty
                                                                <span class="text-xs text-slate-500">—</span>
                                                            @endforelse
                                                        </td>
                                                    @endif
                                                    @if($hasAccessoryColumn)
                                                        <td class="break-words px-3 py-3">
                                                            @forelse($accessoryDevices as $device)
                                                                <div class="mb-1 text-xs text-slate-700">
                                                                    {{ trim((string) ($device['product'] ?? '')) ?: (trim(($device['brand'] ?? '').' '.($device['model'] ?? '')) ?: 'Accesorio') }}
                                                                    @if(!empty($device['identifier']))
                                                                        <span class="block text-slate-500">IMEI: @include('vistas._copyable_value', ['value' => $device['identifier'], 'label' => 'IMEI'])</span>
                                                                    @endif
                                                                </div>
                                                            @empty
                                                                <span class="text-xs text-slate-500">—</span>
                                                            @endforelse
                                                        </td>
                                                    @endif
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        @elseif(!empty($readyEquipmentUnitKeys))
                            <div class="mb-6 rounded-xl border border-dashed border-slate-300 bg-slate-50 p-5 text-sm text-slate-600">
                                Esta gestión todavía no tiene servicios programados para mostrar.
                            </div>
                        @elseif(!empty($showCompletedViewHistory))
                            <div class="mb-6 rounded-xl border border-dashed border-slate-300 bg-slate-50 p-5 text-sm text-slate-600">
                                No hay servicios programados registrados para mostrar.
                            </div>
                        @endif
                    </section>
                    @if(count($programmedAssignments ?? []) > 0)
                        @php
                            $vista6ExcludedAssignmentLookup = array_fill_keys(array_keys($vista6ExcludedAssignments), true);
                            $vehicleImageCards = collect($programmedAssignments)
                                ->filter(fn ($assignment) => trim((string) ($assignment['plate'] ?? '')) !== '')
                                ->groupBy(fn ($assignment) => mb_strtoupper(trim((string) $assignment['plate'])))
                                ->map(function ($vehicleAssignments, $plate) use ($activeProgrammedAssignmentKeys, $persistedProgrammedAssignmentLookup, $vista6ExcludedAssignmentLookup) {
                                    $firstAssignment = $vehicleAssignments->first();
                                    $imagePath = (string) ($vehicleAssignments
                                        ->pluck('image_path')
                                        ->first(fn ($path) => trim((string) $path) !== '') ?? '');
                                    $completionKeys = $vehicleAssignments
                                        ->pluck('completion_key')
                                        ->map(fn ($key) => (string) $key);
                                    $isEditable = $completionKeys->contains(fn ($key) =>
                                        in_array($key, $activeProgrammedAssignmentKeys ?? [], true)
                                        && !isset($persistedProgrammedAssignmentLookup[$key])
                                        && !isset($vista6ExcludedAssignmentLookup[$key])
                                    );

                                    return [
                                        'plate' => (string) $firstAssignment['plate'],
                                        'image_path' => $imagePath,
                                        'editable' => $isEditable,
                                        'finalized_count' => $vehicleAssignments->filter(
                                            fn ($assignment) => ($assignment['status'] ?? '') === 'Finalizado'
                                        )->count(),
                                    ];
                                })
                                ->values();
                        @endphp
                        <section class="mb-6" aria-labelledby="vehicle-images-title">
                            <h2 id="vehicle-images-title" class="mb-3 flex items-center gap-2 border-b pb-2 text-base font-semibold text-slate-800">
                                <i data-lucide="image" class="h-4 w-4 text-slate-500" aria-hidden="true"></i>
                                Evidencia fotográfica por vehículo
                            </h2>
                            <div class="flex gap-3 overflow-x-auto pb-3" style="overscroll-behavior-x: contain;">
                                @foreach($vehicleImageCards as $vehicleImageCard)
                                    @php
                                        $vehiclePlateKey = mb_strtoupper(trim($vehicleImageCard['plate']));
                                        $vehicleImageUrl = $vehicleImageCard['image_path'] !== ''
                                            ? \Illuminate\Support\Facades\Storage::disk('public')->url($vehicleImageCard['image_path'])
                                            : '';
                                    @endphp
                                    <article
                                        class="shrink-0 rounded-lg border border-slate-200 bg-white p-3 shadow-sm"
                                        style="flex: 0 0 calc((100% - 36px) / 4); min-width: 260px;"
                                        data-vehicle-image-card
                                        data-plate="{{ $vehiclePlateKey }}"
                                        data-editable="{{ !($readerMode ?? false) && $vehicleImageCard['editable'] ? 'true' : 'false' }}"
                                        data-initial-finalized-count="{{ $vehicleImageCard['finalized_count'] }}">
                                        <div class="mb-2 flex items-center justify-between gap-2" style="display:flex;width:100%;align-items:center;justify-content:space-between;gap:8px;">
                                            <h3 class="text-sm font-bold text-slate-900" style="flex:1;min-width:0;margin:0;">Placa: {{ $vehicleImageCard['plate'] }}</h3>
                                            @if($vehicleImageUrl === '')
                                                <button
                                                    type="button"
                                                    class="hidden shrink-0 rounded px-2 py-1 text-xs font-semibold text-white"
                                                    style="margin-left:auto;background-color:#c71010;"
                                                    data-remove-vehicle-image>
                                                    Quitar
                                                </button>
                                            @endif
                                        </div>
                                        @if($vehicleImageUrl !== '')
                                            <a href="{{ $vehicleImageUrl }}"
                                                class="inline-flex w-full items-center justify-center rounded-md px-3 py-2 text-sm font-semibold"
                                                style="min-height:40px;border:1px solid #b91c1c;border-radius:6px;background:#c71010!important;color:#fff!important;text-decoration:none;"
                                                data-vehicle-image-preview-trigger
                                                data-image-src="{{ $vehicleImageUrl }}"
                                                data-image-alt="Imagen guardada de la placa {{ $vehicleImageCard['plate'] }}"
                                                aria-label="Ver imagen guardada de la placa {{ $vehicleImageCard['plate'] }}">
                                                <i data-lucide="image" class="mr-2 h-4 w-4" style="color:#fff!important;" aria-hidden="true"></i>
                                                <span style="color:#fff!important;font-size:14px;font-weight:600;">Ver imagen</span>
                                            </a>
                                        @else
                                            <label
                                                class="relative flex min-h-28 cursor-pointer flex-col items-center justify-center overflow-hidden rounded-md border border-dashed px-3 py-4 text-center text-sm transition"
                                                style="height:9rem;min-height:9rem;max-height:9rem;box-sizing:border-box;padding:8px;border-color:#fca5a5;background-color:#fff5f5;color:#475569;"
                                                tabindex="0"
                                                role="button"
                                                aria-label="Cargar imagen del vehículo {{ $vehicleImageCard['plate'] }}"
                                                data-vehicle-image-dropzone>
                                                <input
                                                    type="file"
                                                    name="vehicle_images[{{ $vehiclePlateKey }}]"
                                                    form="ticket-flow-form"
                                                    accept="image/jpeg,image/png,image/webp"
                                                    class="absolute inset-0 z-10 h-full w-full cursor-pointer opacity-0"
                                                    data-vehicle-image-input
                                                    @disabled(($readerMode ?? false) || !$vehicleImageCard['editable'] || $vehicleImageCard['finalized_count'] === 0)>
                                                <span class="pointer-events-none flex flex-col items-center" data-vehicle-image-empty>
                                                    <i data-lucide="upload-cloud" class="mb-2 h-6 w-6 text-slate-600" aria-hidden="true"></i>
                                                    <span class="font-semibold text-slate-800" data-vehicle-image-title>Cargar imagen del vehículo</span>
                                                    <span class="mt-1 text-xs text-slate-500" data-vehicle-image-hint>Haz clic, arrastra o pasa el cursor y presiona Ctrl + V</span>
                                                    <span class="mt-1 text-xs text-slate-400">JPG, PNG o WEBP (máx. 5 MB)</span>
                                                </span>
                                                <div class="pointer-events-none hidden w-full" style="width:100%;" data-vehicle-image-preview>
                                                    <img src="" alt="Vista previa de la imagen del vehículo" class="mx-auto rounded object-contain" style="display:block;width:100%;height:72px;max-height:72px;object-fit:contain;" data-vehicle-image-preview-img>
                                                    <span class="mt-2 block truncate text-xs font-medium text-slate-700" data-vehicle-image-filename></span>
                                                </div>
                                            </label>
                                            <div class="mt-2 flex min-h-6 items-center justify-between gap-2 text-xs" style="display:flex;width:100%;min-height:24px;align-items:center;justify-content:space-between;gap:8px;">
                                                <p class="text-slate-500" style="flex:1;min-width:0;margin:0;" data-vehicle-image-status>
                                                @if(($readerMode ?? false) || !$vehicleImageCard['editable'])
                                                    La carga no está disponible en esta vista.
                                                @elseif($vehicleImageCard['finalized_count'] > 0)
                                                    Imagen obligatoria para guardar este vehículo.
                                                @else
                                                    Se habilitará al marcar esta placa como Finalizada.
                                                @endif
                                                </p>
                                                <button type="button"
                                                    class="hidden shrink-0 font-semibold text-danger underline"
                                                    style="margin-left:auto;flex:0 0 auto;"
                                                    data-pending-vehicle-image-link
                                                    data-vehicle-image-preview-trigger>
                                                    Ver imagen
                                                </button>
                                            </div>
                                        @endif
                                    </article>
                                @endforeach
                            </div>
                            @if($errors->has('vehicle_images'))
                                <p class="mt-1 text-sm font-medium text-danger" role="alert">{{ $errors->first('vehicle_images') }}</p>
                            @endif
                        </section>
                        <div
                            style="position:fixed!important;inset:0!important;width:100vw!important;height:100vh!important;display:none;align-items:center!important;justify-content:center!important;box-sizing:border-box;padding:16px;z-index:2147483647!important;background:rgba(15,23,42,.78)!important;"
                            data-vehicle-image-preview-modal
                            role="dialog"
                            aria-modal="true"
                            aria-labelledby="vehicle-image-preview-title">
                            <div style="position:relative;z-index:2147483647!important;display:flex;flex-direction:column;width:fit-content;min-width:280px;max-width:min(900px, calc(100vw - 32px));max-height:min(700px, calc(100vh - 32px));overflow:hidden;border:1px solid #e2e8f0;border-radius:12px;background:#fff;box-shadow:0 24px 70px rgba(2,6,23,.4);">
                                <header style="display:flex;flex:0 0 auto;align-items:center;justify-content:space-between;gap:24px;padding:12px 16px;border-bottom:1px solid #e2e8f0;background:#fff;">
                                    <h2 id="vehicle-image-preview-title" style="margin:0;color:#1e293b;font-size:15px;font-weight:600;white-space:nowrap;">Vista previa de la imagen</h2>
                                    <button
                                        type="button"
                                        style="display:inline-flex;flex:0 0 auto;align-items:center;justify-content:center;width:34px;height:34px;border:0;border-radius:999px;background:transparent;color:#64748b;cursor:pointer;"
                                        data-close-vehicle-image-preview
                                        aria-label="Cerrar vista previa">
                                        <i data-lucide="x" class="h-5 w-5" aria-hidden="true"></i>
                                    </button>
                                </header>
                                <div style="display:flex;min-width:0;min-height:0;align-items:center;justify-content:center;overflow:auto;padding:12px;background:#f1f5f9;">
                                    <img
                                        src=""
                                        alt=""
                                        style="display:block;width:auto;height:auto;max-width:min(860px, calc(100vw - 64px));max-height:min(620px, calc(100vh - 104px));border-radius:6px;object-fit:contain;"
                                        data-vehicle-image-preview-modal-img>
                                </div>
                            </div>
                        </div>
                    @endif
                    <div
                        style="position:fixed;inset:0;display:none;align-items:center;justify-content:center;padding:16px;z-index:2147483646;background:rgba(15,23,42,.72);"
                        data-assignment-comment-modal
                        role="dialog"
                        aria-modal="true"
                        aria-labelledby="assignment-comment-title">
                        <div
                            style="width:min(520px,100%);border-radius:12px;background:#fff;padding:24px;box-shadow:0 24px 70px rgba(2,6,23,.4);">
                            <input type="hidden" name="assignment_key" data-assignment-comment-key>
                            <div class="mb-2 flex items-center justify-between gap-3">
                                <h2 id="assignment-comment-title" class="text-lg font-semibold text-slate-900">Comentario de la fila</h2>
                                <button type="button"
                                    class="ml-auto inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-slate-500 hover:bg-slate-100 hover:text-slate-800"
                                    data-close-assignment-comment
                                    aria-label="Cerrar modal">
                                    <i data-lucide="x" class="h-5 w-5" aria-hidden="true"></i>
                                </button>
                            </div>
                            <p class="mb-4 text-sm text-slate-600" data-assignment-comment-description>Al guardar el comentario, la fila quedará marcada para excluirse cuando confirmes la Vista 6.</p>
                            <label for="assignment-comment-text" class="mb-2 block text-sm font-medium text-slate-700">Comentario *</label>
                            <textarea id="assignment-comment-text" name="assignment_comment" rows="4" maxlength="1000" required
                                class="w-full rounded-md border border-slate-300 p-3 text-sm text-slate-800 focus:border-danger focus:outline-none focus:ring-2 focus:ring-red-100"
                                placeholder="Indica por qué el cliente ya no requiere esta fila."
                                data-assignment-comment-text></textarea>
                            <div class="mt-5 flex justify-end gap-3">
                                <button type="button" class="rounded-md border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700" data-close-assignment-comment>Cancelar</button>
                                <button type="button" class="rounded-md bg-danger px-4 py-2 text-sm font-semibold text-white" data-save-assignment-comment>Guardar</button>
                            </div>
                        </div>
                    </div>
                    @include('vistas._previous_comments')
                    <form id="ticket-flow-form" method="POST" action="{{ $advanceUrl ?? '#' }}" enctype="multipart/form-data" data-lock-action="ticket.vista">
                        @csrf
                        @foreach($pendingVista6CommentDrafts as $pendingAssignmentKey => $pendingAssignmentComment)
                            @if(is_scalar($pendingAssignmentKey)
                                && is_string($pendingAssignmentComment)
                                && trim($pendingAssignmentComment) !== ''
                                && in_array((string) $pendingAssignmentKey, $activeProgrammedAssignmentKeys, true))
                                <input type="hidden"
                                    name="vista6_exclusion_comments[{{ $pendingAssignmentKey }}]"
                                    value="{{ $pendingAssignmentComment }}"
                                    data-vista6-exclusion-comment
                                    data-assignment-key="{{ $pendingAssignmentKey }}">
                                <input type="hidden"
                                    name="row_completion[6][]"
                                    value="{{ $pendingAssignmentKey }}"
                                    data-vista6-excluded-row>
                            @endif
                        @endforeach
                        <input type="hidden" name="current_vista_id" value="{{ $vista->idvista ?? '' }}">
                        <input type="hidden" id="erp-lock-resource" value="{{ $lockResource ?? 'ticket.vista' }}">
                        <input type="hidden" id="erp-lock-id" value="{{ $lockId ?? ($ticket->idticket ?? '') }}">

                        <div class="mt-2">
                            <label for="comentario" class="mb-2 inline-block text-sm font-semibold text-slate-700">Comentario / Observaciones *</label>
                            <textarea
                                id="comentario"
                                name="comentario"
                                rows="3"
                                required
                                maxlength="300"
                                class="form-control w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 focus:border-primary focus:ring-1 focus:ring-primary"
                                placeholder="Añade un comentario sobre esta etapa...">{{ old('comentario', data_get($tempData, 'comentarios.3', '')) }}</textarea>
                            @if($errors->has('comentario'))
                                <p class="mt-1 text-xs text-danger">{{ $errors->first('comentario') }}</p>
                            @endif
                        </div>
                        <div class="mt-6 flex flex-wrap items-center justify-end gap-3">
                            @include('vistas._actions')
                        </div>
                    </form>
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

        const initializeVistaSix = function () {
            const imagePreviewModal = document.querySelector('[data-vehicle-image-preview-modal]');
            const imagePreviewModalImg = imagePreviewModal
                ? imagePreviewModal.querySelector('[data-vehicle-image-preview-modal-img]')
                : null;
            const assignmentCommentModal = document.querySelector('[data-assignment-comment-modal]');
            const assignmentCommentKey = assignmentCommentModal
                ? assignmentCommentModal.querySelector('[data-assignment-comment-key]')
                : null;
            const assignmentCommentText = assignmentCommentModal
                ? assignmentCommentModal.querySelector('[data-assignment-comment-text]')
                : null;
            const assignmentCommentSave = assignmentCommentModal
                ? assignmentCommentModal.querySelector('[data-save-assignment-comment]')
                : null;
            const assignmentCommentDescription = assignmentCommentModal
                ? assignmentCommentModal.querySelector('[data-assignment-comment-description]')
                : null;
            let imagePreviewTrigger = null;
            let assignmentCommentTrigger = null;
            let previousBodyOverflow = '';

            const closeImagePreview = () => {
                if (!imagePreviewModal || imagePreviewModal.style.display === 'none') return;
                imagePreviewModal.style.display = 'none';
                if (imagePreviewModalImg) {
                    imagePreviewModalImg.src = '';
                    imagePreviewModalImg.alt = '';
                }
                document.body.style.overflow = previousBodyOverflow;
                if (imagePreviewTrigger && imagePreviewTrigger.isConnected) imagePreviewTrigger.focus();
            };

            if (imagePreviewModal) {
                document.body.appendChild(imagePreviewModal);
                document.addEventListener('click', (event) => {
                    const trigger = event.target instanceof Element
                        ? event.target.closest('[data-vehicle-image-preview-trigger]')
                        : null;
                    if (!trigger || !imagePreviewModalImg || !trigger.dataset.imageSrc) return;

                    event.preventDefault();
                    imagePreviewTrigger = trigger;
                    imagePreviewModalImg.src = trigger.dataset.imageSrc;
                    imagePreviewModalImg.alt = trigger.dataset.imageAlt || 'Vista previa de la imagen';
                    previousBodyOverflow = document.body.style.overflow;
                    document.body.style.overflow = 'hidden';
                    imagePreviewModal.style.display = 'flex';
                    imagePreviewModal.querySelector('[data-close-vehicle-image-preview]')?.focus();
                });
                imagePreviewModal.addEventListener('click', (event) => {
                    if (event.target === imagePreviewModal
                        || (event.target instanceof Element
                            && event.target.closest('[data-close-vehicle-image-preview]'))) {
                        closeImagePreview();
                    }
                });
                document.addEventListener('keydown', (event) => {
                    if (event.key === 'Escape') closeImagePreview();
                });
            }

            const closeAssignmentCommentModal = () => {
                if (!assignmentCommentModal || assignmentCommentModal.style.display === 'none') return;
                assignmentCommentModal.style.display = 'none';
                document.body.style.overflow = previousBodyOverflow;
                if (assignmentCommentTrigger && assignmentCommentTrigger.isConnected) assignmentCommentTrigger.focus();
            };

            if (assignmentCommentModal) {
                document.body.appendChild(assignmentCommentModal);
                document.addEventListener('keydown', (event) => {
                    if (event.key !== ' ' || !(event.target instanceof Element)) return;
                    const trigger = event.target.closest('a[data-assignment-comment-trigger][role="button"]');
                    if (!trigger) return;
                    event.preventDefault();
                    trigger.click();
                });
                document.addEventListener('click', (event) => {
                    const trigger = event.target instanceof Element
                        ? event.target.closest('[data-assignment-comment-trigger]')
                        : null;
                    if (trigger && assignmentCommentKey && assignmentCommentText) {
                        event.preventDefault();
                        assignmentCommentTrigger = trigger;
                        assignmentCommentKey.value = trigger.dataset.assignmentKey || '';
                        assignmentCommentText.value = trigger.dataset.assignmentComment || '';
                        const readOnly = trigger.dataset.assignmentCommentReadonly === 'true';
                        assignmentCommentText.readOnly = readOnly;
                        assignmentCommentText.required = !readOnly;
                        if (assignmentCommentSave) assignmentCommentSave.hidden = readOnly;
                        if (assignmentCommentDescription) {
                            assignmentCommentDescription.textContent = readOnly
                                ? 'Comentario registrado para esta fila; no se enviará a Servicio al Cliente.'
                                : 'Al guardar el comentario, la fila quedará marcada para excluirse cuando confirmes la Vista 6.';
                        }
                        assignmentCommentText.setCustomValidity('');
                        previousBodyOverflow = document.body.style.overflow;
                        document.body.style.overflow = 'hidden';
                        assignmentCommentModal.style.display = 'flex';
                        assignmentCommentText.focus();
                        return;
                    }

                    if (event.target instanceof Element
                        && event.target.closest('[data-save-assignment-comment]')
                        && assignmentCommentKey
                        && assignmentCommentText
                        && assignmentCommentTrigger) {
                        if (assignmentCommentTrigger.dataset.assignmentCommentReadonly === 'true') return;
                        const comment = assignmentCommentText.value.trim();
                        if (comment === '') {
                            assignmentCommentText.setCustomValidity('Escribe un comentario para esta fila.');
                            assignmentCommentText.reportValidity();
                            return;
                        }

                        assignmentCommentText.setCustomValidity('');
                        const assignmentKey = assignmentCommentKey.value;
                        const flowForm = document.getElementById('ticket-flow-form');
                        if (!flowForm || assignmentKey === '') return;

                        const pendingComments = Array.from(
                            flowForm.querySelectorAll('[data-vista6-exclusion-comment]')
                        );
                        let pendingComment = pendingComments.find(
                            (input) => input.dataset.assignmentKey === assignmentKey
                        );
                        if (!pendingComment) {
                            pendingComment = document.createElement('input');
                            pendingComment.type = 'hidden';
                            pendingComment.dataset.vista6ExclusionComment = '';
                            pendingComment.dataset.assignmentKey = assignmentKey;
                            flowForm.appendChild(pendingComment);
                        }
                        pendingComment.name = `vista6_exclusion_comments[${assignmentKey}]`;
                        pendingComment.value = comment;

                        const selectedRows = Array.from(
                            flowForm.querySelectorAll('input[name="row_completion[6][]"]')
                        );
                        const hasHiddenSelection = selectedRows.some(
                            (input) => input.type === 'hidden' && input.value === assignmentKey
                        );
                        if (!hasHiddenSelection) {
                            const selectedRow = document.createElement('input');
                            selectedRow.type = 'hidden';
                            selectedRow.name = 'row_completion[6][]';
                            selectedRow.value = assignmentKey;
                            selectedRow.dataset.vista6ExcludedRow = '';
                            flowForm.appendChild(selectedRow);
                        }

                        assignmentCommentTrigger.dataset.assignmentComment = comment;
                        assignmentCommentTrigger.textContent = 'Comentario listo';
                        assignmentCommentTrigger.classList.remove(
                            'border-danger',
                            'text-danger',
                            'hover:bg-red-50'
                        );
                        assignmentCommentTrigger.classList.add(
                            'border-emerald-600',
                            'text-emerald-700',
                            'hover:bg-emerald-50'
                        );
                        assignmentCommentTrigger.style.setProperty('background-color', '#dcfce7', 'important');
                        assignmentCommentTrigger.style.setProperty('color', '#166534', 'important');
                        assignmentCommentTrigger.style.setProperty('border', '1px solid #16a34a', 'important');
                        closeAssignmentCommentModal();
                        return;
                    }

                    if (event.target instanceof Element
                        && event.target.closest('[data-close-assignment-comment]')) {
                        closeAssignmentCommentModal();
                    }
                });
            }

            const form = document.getElementById('ticket-flow-form');
            if (!form) return;

            const statusSelects = Array.from(document.querySelectorAll('[data-assignment-status-select]'))
                .filter((select) => select.form === form);
            const imageCards = Array.from(document.querySelectorAll('[data-vehicle-image-card]'));
            const allowedImageTypes = new Set(['image/jpeg', 'image/png', 'image/webp']);
            let activePasteTarget = null;
            const hasStatusChanges = () => statusSelects.some(
                (select) => select.value !== select.dataset.initialStatus
            );
            const renderPendingImage = (card) => {
                const input = card.querySelector('[data-vehicle-image-input]');
                const emptyContent = card.querySelector('[data-vehicle-image-empty]');
                const previewContent = card.querySelector('[data-vehicle-image-preview]');
                const previewImage = card.querySelector('[data-vehicle-image-preview-img]');
                const filename = card.querySelector('[data-vehicle-image-filename]');
                const previewLink = card.querySelector('[data-pending-vehicle-image-link]');
                const removeButton = card.querySelector('[data-remove-vehicle-image]');
                const status = card.querySelector('[data-vehicle-image-status]');
                const file = input && input.files ? input.files[0] : null;

                if (!file) {
                    if (card.dataset.previewObjectUrl) {
                        URL.revokeObjectURL(card.dataset.previewObjectUrl);
                        delete card.dataset.previewObjectUrl;
                    }
                    if (previewImage) previewImage.src = '';
                    if (emptyContent) emptyContent.classList.remove('hidden');
                    if (previewContent) previewContent.classList.add('hidden');
                    if (previewLink) {
                        previewLink.classList.add('hidden');
                        previewLink.removeAttribute('data-image-src');
                    }
                    if (removeButton) removeButton.classList.add('hidden');
                    if (status && card.dataset.editable === 'true') {
                        status.classList.remove('text-danger');
                        status.classList.add('text-slate-500');
                        const ready = card.dataset.finalized === 'true';
                        status.textContent = ready
                            ? 'Imagen obligatoria para guardar este vehículo.'
                            : 'Se habilitará al marcar esta placa como Finalizada.';
                    }
                    return;
                }

                if (!allowedImageTypes.has(file.type) || file.size > 5 * 1024 * 1024) {
                    input.value = '';
                    if (card.dataset.previewObjectUrl) {
                        URL.revokeObjectURL(card.dataset.previewObjectUrl);
                        delete card.dataset.previewObjectUrl;
                    }
                    if (previewImage) previewImage.src = '';
                    if (emptyContent) emptyContent.classList.remove('hidden');
                    if (previewContent) previewContent.classList.add('hidden');
                    if (previewLink) {
                        previewLink.classList.add('hidden');
                        previewLink.removeAttribute('data-image-src');
                    }
                    if (removeButton) removeButton.classList.add('hidden');
                    if (status) {
                        status.textContent = !allowedImageTypes.has(file.type)
                            ? 'Formato no válido. Usa JPG, PNG o WEBP.'
                            : 'La imagen no debe superar los 5 MB.';
                        status.classList.remove('text-slate-500');
                        status.classList.add('text-danger');
                    }
                    return;
                }

                if (card.dataset.previewObjectUrl) {
                    URL.revokeObjectURL(card.dataset.previewObjectUrl);
                }
                const previewUrl = URL.createObjectURL(file);
                card.dataset.previewObjectUrl = previewUrl;
                if (previewImage) previewImage.src = previewUrl;
                if (filename) filename.textContent = file.name || 'Imagen pegada';
                if (emptyContent) emptyContent.classList.add('hidden');
                if (previewContent) previewContent.classList.remove('hidden');
                if (previewLink) {
                    previewLink.dataset.imageSrc = previewUrl;
                    previewLink.dataset.imageAlt = `Vista previa de la imagen para la placa ${card.dataset.plate || ''}`;
                    previewLink.classList.remove('hidden');
                }
                if (removeButton) removeButton.classList.remove('hidden');
                if (status) {
                    status.textContent = 'Imagen lista.';
                    status.classList.remove('text-danger');
                    status.classList.add('text-slate-500');
                }
            };
            const assignPendingImage = (card, file) => {
                const input = card.querySelector('[data-vehicle-image-input]');
                if (!input || input.disabled || !file) return;

                const transfer = new DataTransfer();
                transfer.items.add(file);
                input.files = transfer.files;
                input.dispatchEvent(new Event('change', { bubbles: true }));
            };
            const updatePasteTarget = (card, isHovering) => {
                const input = card.querySelector('[data-vehicle-image-input]');
                const isActiveTarget = Boolean(isHovering && input && !input.disabled);
                if (activePasteTarget === card && !isActiveTarget) activePasteTarget = null;
                if (isActiveTarget) activePasteTarget = card;

                card.style.borderColor = isActiveTarget ? '#c71010' : '';
                card.style.boxShadow = isActiveTarget ? '0 0 0 3px rgba(199,16,16,.2)' : '';
                card.style.backgroundColor = isActiveTarget ? '#fffafa' : '';
                card.dataset.pasteTarget = isActiveTarget ? 'true' : 'false';

                const hint = card.querySelector('[data-vehicle-image-hint]');
                if (hint && input && !input.disabled) {
                    hint.textContent = isActiveTarget
                        ? 'Presiona Ctrl + V para pegar en esta placa'
                        : 'Haz clic, arrastra o pasa el cursor y presiona Ctrl + V';
                }
            };
            const selectedPlatesForForm = () => new Set(
                Array.from(document.querySelectorAll('[data-row-completion-item]'))
                    .filter((checkbox) => checkbox.form === form && checkbox.checked && !checkbox.disabled)
                    .map((checkbox) => {
                        const assignmentKey = String(checkbox.value || '');
                        const separatorIndex = assignmentKey.indexOf('|');
                        return separatorIndex === -1
                            ? ''
                            : assignmentKey.slice(separatorIndex + 1).trim().toUpperCase();
                    })
                    .filter(Boolean)
            );
            document.addEventListener('paste', (event) => {
                const card = activePasteTarget;
                const input = card ? card.querySelector('[data-vehicle-image-input]') : null;
                if (!card || !input || input.disabled) return;

                const items = Array.from(event.clipboardData ? event.clipboardData.items : []);
                const imageItem = items.find((item) => allowedImageTypes.has(item.type));
                const file = imageItem ? imageItem.getAsFile() : null;
                if (!file) return;

                event.preventDefault();
                assignPendingImage(card, file);
            });
            const syncVehicleImageCard = (card) => {
                const plate = card.dataset.plate || '';
                const selects = statusSelects.filter((select) => select.dataset.assignmentPlate === plate);
                const initialFinalizedCount = Number(card.dataset.initialFinalizedCount || 0);
                const initialVisibleFinalizedCount = selects.filter(
                    (select) => select.dataset.initialStatus === '2'
                ).length;
                const currentVisibleFinalizedCount = selects.filter((select) => select.value === '2').length;
                const finalizedCount = initialFinalizedCount
                    - initialVisibleFinalizedCount
                    + currentVisibleFinalizedCount;
                const isFinalized = finalizedCount > 0;
                card.dataset.finalized = isFinalized ? 'true' : 'false';
                const input = card.querySelector('[data-vehicle-image-input]');
                const status = card.querySelector('[data-vehicle-image-status]');
                const emptyTitle = card.querySelector('[data-vehicle-image-title]');
                const emptyHint = card.querySelector('[data-vehicle-image-hint]');

                if (input) {
                    const canUploadImage = card.dataset.editable === 'true' && isFinalized;
                    input.disabled = !canUploadImage;
                    input.required = canUploadImage && selectedPlatesForForm().has(card.dataset.plate || '');
                    input.setAttribute('aria-required', input.required ? 'true' : 'false');
                    updatePasteTarget(card, card.matches(':hover'));
                }
                if (card.dataset.editable === 'true') {
                    if (emptyTitle) {
                        emptyTitle.textContent = isFinalized
                            ? 'Cargar imagen del vehículo'
                            : 'Disponible al finalizar esta placa';
                    }
                    if (emptyHint) {
                        emptyHint.textContent = isFinalized
                            ? 'Haz clic, arrastra o pasa el cursor y presiona Ctrl + V'
                            : 'Se habilitará cuando esta placa esté Finalizada.';
                    }
                }
                if (!card.querySelector('[data-pending-vehicle-image-link]:not(.hidden)')) {
                    renderPendingImage(card);
                }
            };

            form.addEventListener('submit', function (e) {
                const actionInput = document.getElementById('form-action-input');
                const isRejectAction = actionInput && actionInput.value === 'reject';
                if (isRejectAction) {
                    return;
                }

                const isActionAdvance = (actionInput && actionInput.name !== '');

                if (!isActionAdvance) return;

                if (form.dataset.confirmed === 'true') return;

                const selectedPlates = selectedPlatesForForm();
                const missingImageCard = imageCards.find((card) => {
                    if (card.dataset.finalized !== 'true' || !selectedPlates.has(card.dataset.plate || '')) {
                        return false;
                    }

                    const input = card.querySelector('[data-vehicle-image-input]');
                    return Boolean(input && !input.disabled && input.files.length === 0);
                });
                if (missingImageCard) {
                    e.preventDefault();
                    const status = missingImageCard.querySelector('[data-vehicle-image-status]');
                    const dropzone = missingImageCard.querySelector('[data-vehicle-image-dropzone]');
                    if (status) {
                        status.textContent = `La imagen de la placa ${missingImageCard.dataset.plate || ''} es obligatoria para continuar.`;
                        status.classList.remove('text-slate-500');
                        status.classList.add('text-danger');
                    }
                    if (dropzone) {
                        dropzone.style.borderColor = '#c71010';
                        dropzone.focus();
                    }
                    missingImageCard.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    return;
                }

                e.preventDefault();

                const submitter = e.submitter;
                const actionUrl = submitter ? submitter.getAttribute('formaction') : '';
                const actionLabel = submitter ? submitter.textContent.trim() : 'Confirmar';
                const confirmationText = hasStatusChanges()
                    ? '¿Confirmas la actualización de los estados? Los servicios En proceso seguirán pendientes.'
                    : '¿Estás seguro que deseas guardar y continuar con el proceso?';

                function onModalConfirm() {
                    form.dataset.confirmed = 'true';
                    if (actionUrl) form.action = actionUrl;
                    form.submit();
                }

                showConfirmModal(
                    'Confirmación',
                    confirmationText,
                    actionLabel,
                    onModalConfirm
                );
            });

            imageCards.forEach(syncVehicleImageCard);
            Array.from(document.querySelectorAll('[data-row-completion-item]'))
                .filter((checkbox) => checkbox.form === form)
                .forEach((checkbox) => {
                    checkbox.addEventListener('change', () => imageCards.forEach(syncVehicleImageCard));
                });
            statusSelects.forEach((select) => {
                select.addEventListener('change', () => {
                    imageCards
                        .filter((card) => card.dataset.plate === select.dataset.assignmentPlate)
                        .forEach(syncVehicleImageCard);
                });
            });
            imageCards.forEach((card) => {
                const input = card.querySelector('[data-vehicle-image-input]');
                const dropzone = card.querySelector('[data-vehicle-image-dropzone]');
                const removeButton = card.querySelector('[data-remove-vehicle-image]');
                card.addEventListener('mouseenter', () => updatePasteTarget(card, true));
                card.addEventListener('mouseleave', () => updatePasteTarget(card, false));
                if (!input || !dropzone) return;

                input.addEventListener('change', () => renderPendingImage(card));
                input.addEventListener('invalid', (event) => {
                    event.preventDefault();
                    const status = card.querySelector('[data-vehicle-image-status]');
                    if (status) {
                        status.textContent = `La imagen de la placa ${card.dataset.plate || ''} es obligatoria para continuar.`;
                        status.classList.remove('text-slate-500');
                        status.classList.add('text-danger');
                    }
                    dropzone.style.borderColor = '#c71010';
                    card.scrollIntoView({ behavior: 'smooth', block: 'center' });
                });
                if (removeButton) {
                    removeButton.addEventListener('click', () => {
                        input.value = '';
                        renderPendingImage(card);
                    });
                }

                dropzone.addEventListener('dragover', (event) => {
                    if (input.disabled) return;
                    event.preventDefault();
                    dropzone.style.backgroundColor = '#fee2e2';
                    dropzone.style.borderColor = '#c71010';
                });
                dropzone.addEventListener('dragleave', () => {
                    dropzone.style.backgroundColor = '#fff5f5';
                    dropzone.style.borderColor = '#fca5a5';
                });
                dropzone.addEventListener('drop', (event) => {
                    if (input.disabled) return;
                    event.preventDefault();
                    dropzone.style.backgroundColor = '#fff5f5';
                    dropzone.style.borderColor = '#fca5a5';
                    const file = event.dataTransfer && event.dataTransfer.files
                        ? event.dataTransfer.files[0]
                        : null;
                    assignPendingImage(card, file);
                });
                dropzone.addEventListener('keydown', (event) => {
                    if ((event.key === 'Enter' || event.key === ' ') && event.target === dropzone) {
                        event.preventDefault();
                        input.click();
                    }
                });
            });
        };

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initializeVistaSix, { once: true });
        } else {
            initializeVistaSix();
        }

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
