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
    @php $persistedProgrammedAssignmentLookup = array_fill_keys($persistedProgrammedAssignmentKeys ?? [], true); @endphp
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
                                $tableMinWidth = 2280 + ($hasSensorColumn ? 220 : 0) + ($hasAccessoryColumn ? 220 : 0);
                            @endphp
                            <div class="mb-6 w-full min-w-0 max-w-full overflow-hidden rounded-md border border-slate-300 bg-slate-50 shadow-sm">
                                <div class="max-h-[28rem] w-full min-w-0 max-w-full overflow-auto overscroll-contain">
                                    <table class="w-full table-fixed text-left text-sm text-slate-600" style="min-width: {{ $tableMinWidth }}px;">
                                        <colgroup>
                                            <col style="width: 64px;">
                                            <col style="width: 90px;">
                                            <col style="width: 135px;">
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
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Equipo / IMEI</th>
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Número Telefónico</th>
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Servicio</th>
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Estado</th>
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Fecha</th>
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Horario / duración</th>
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Técnicos</th>
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Ubicación</th>
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Comentario</th>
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
                                                        <input type="checkbox" data-row-completion-item form="ticket-flow-form" name="row_completion[{{ $vista->idvista }}][]" value="{{ $assignment['completion_key'] }}"
                                                            class="h-7 w-7" style="width: 28px !important; height: 28px !important; min-width: 28px !important; min-height: 28px !important; color: #c71010 !important; accent-color: #c71010 !important; border: 2px solid #c71010 !important; --tw-ring-color: rgba(180, 27, 41, 0.2) !important;"
                                                            aria-label="Marcar servicio de {{ $assignment['plate'] }} como completado"
                                                            @checked(isset($persistedProgrammedAssignmentLookup[$assignmentKey]) || ($isAssignmentFinished && in_array($assignmentKey, $selectedAssignmentKeys, true)))
                                                            @disabled(isset($persistedProgrammedAssignmentLookup[(string) $assignment['completion_key']]) || !$isAssignmentFinished)>
                                                    </td>
                                                    <td class="break-words px-3 py-3 font-bold text-slate-900">{{ $assignment['plate'] }}</td>
                                                    <td class="break-words px-3 py-3 font-medium text-slate-800">{{ $vehicleName !== '' ? $vehicleName : 'Sin datos del vehículo' }}</td>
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
                                                    <td class="break-words px-3 py-3 text-xs text-slate-700">{{ $assignment['service_name'] }}</td>
                                                    <td class="px-3 py-3">
                                                        @if($isAssignmentEditable)
                                                            <span class="relative inline-flex">
                                                                <select
                                                                    form="ticket-flow-form"
                                                                    name="assignment_status[{{ $assignmentKey }}]"
                                                                    data-assignment-status-select
                                                                    data-initial-status="{{ $originalAssignmentStatus }}"
                                                                    class="appearance-none cursor-pointer rounded-lg border-2 border-slate-300 bg-white px-3 py-1.5 pr-8 text-sm font-bold text-slate-800 shadow-sm transition hover:shadow-md"
                                                                    style="{{ $isAssignmentFinished ? 'background-color: #dcfce7; color: #166534; border-color: #059669;' : 'background-color: #fef3c7; color: #92400e; border-color: #d97706;' }}"
                                                                    aria-label="Estado del servicio {{ $assignment['service_name'] }} para la placa {{ $assignment['plate'] }}">
                                                                    <option value="1" style="background-color: #fef3c7; color: #92400e;" @selected(!$isAssignmentFinished)>En proceso</option>
                                                                    <option value="2" style="background-color: #dcfce7; color: #166534;" @selected($isAssignmentFinished)>Finalizado</option>
                                                                </select>
                                                            </span>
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
                    @include('vistas._previous_comments')
                    <form id="ticket-flow-form" method="POST" action="{{ $advanceUrl ?? '#' }}" data-lock-action="ticket.vista">
                        @csrf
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
                                maxlength="200"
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
            const form = document.getElementById('ticket-flow-form');
            if (!form) return;

            const statusSelects = Array.from(form.querySelectorAll('[data-assignment-status-select]'));
            const hasStatusChanges = () => statusSelects.some(
                (select) => select.value !== select.dataset.initialStatus
            );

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
                const actionLabel = submitter ? submitter.textContent.trim() : 'Confirmar';
                const confirmationText = hasStatusChanges()
                    ? '¿Confirmas la actualización de los estados? Los servicios En proceso seguirán pendientes y no se avanzará a otra vista.'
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
