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
    @php $hasMissingImeis = false; @endphp
    <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
        <h1 class="inline-flex min-w-0 flex-1 items-center gap-2 rounded-sm pr-2 text-2xl font-semibold text-slate-900">
            <span class="h-5 w-1.5 shrink-0 rounded-full bg-danger" aria-hidden="true"></span>
            <span class="truncate">{{ $title ?? 'Confirmación de realización y pruebas' }}</span>
        </h1>
        <span class="inline-flex shrink-0 items-center rounded-full border border-danger bg-danger px-2.5 py-1 text-xs font-medium text-white"
            aria-label="Paso {{ $currentStep }} de {{ $totalSteps }}">
            Fase {{ $currentStep }} de {{ $totalSteps }}
        </span>
        @if(($vista->idvista ?? 0) >= 2 && ($vista->idvista ?? 0) <= 7)
            <form method="POST" action="{{ $advanceUrl ?? '#' }}" class="shrink-0" id="rechazar-form" data-lock-action="ticket.vista">
                @csrf
                <input type="hidden" name="action" value="back_to_previous">
                <input type="hidden" name="current_vista_id" value="{{ $vista->idvista ?? '' }}">
                <button type="button" onclick="abrirModalRechazar()"
                    class="inline-flex items-center justify-center rounded-md border border-slate-600 bg-white px-4 py-2 text-sm font-semibold text-slate-600 transition duration-200 hover:bg-slate-100">
                    <i data-lucide="x-circle" class="mr-2 h-4 w-4"></i>
                    Rechazar
                </button>
            </form>
        @endif
    </div>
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
                    </h2>
                    @foreach($cotizacionesToShow as $cot)
                        @php
                            $fechaEmision = data_get($cot, 'fechaEmision') ?? data_get($cot, 'fechaHoraEmision');
                        @endphp
                        <div class="mb-4 rounded-xl border p-5" style="border: 2px solid #93c5fd; background-color: #eff6ff;">
                            @php
                                $clienteDocumento = preg_replace('/\D/', '', data_get($cot, 'cliente_idcliente', ''));
                                $clienteTipo = strlen($clienteDocumento) === 8 ? 'DNI' : (strlen($clienteDocumento) > 8 ? 'RUC' : 'Documento');
                                $grupoCliente = trim((string) data_get($cot, 'grupo_cliente_label', ''));
                                $comentarioCotizacion = trim((string) data_get($cot, 'comentario', ''));
                            @endphp
                            <h3 class="mb-4 flex items-center gap-3 text-lg font-bold text-slate-900">
                                <span class="flex h-9 w-9 items-center justify-center rounded-full" style="background-color: #dbeafe; color: #2563eb;">
                                    <i data-lucide="user" class="h-5 w-5" aria-hidden="true"></i>
                                </span>
                                Datos del Cliente
                            </h3>
                            <div class="grid grid-cols-1 gap-x-8 gap-y-3 md:grid-cols-3">
                                <div class="space-y-2 text-sm text-slate-800 md:border-r md:border-slate-200 md:pr-6">
                                    <div><strong class="font-semibold text-slate-900">Fecha Emisión:</strong> {{ $fechaEmision ? \Carbon\Carbon::parse($fechaEmision)->format('d/m/Y H:i') : '-' }}</div>
                                    <div><strong class="font-semibold text-slate-900">Teléfono:</strong> {{ $cot->telefono ?? $cot->cliente_telefono ?? 'No tiene teléfono' }}</div>
                                    <div><strong class="font-semibold text-slate-900">Dirección:</strong> {{ $cot->direccion ?? $cot->cliente_direccion ?? 'No tiene dirección' }}</div>
                                </div>
                                <div class="pl-2 space-y-2 text-sm text-slate-800 md:border-r md:border-slate-200 md:px-6">
                                    <div><strong class="font-semibold text-slate-900">Cliente:</strong> {{ $cot->razonSocial ?? $cot->nombreComercial ?? $cot->cliente_label ?? '-' }}</div>
                                    <div><strong class="font-semibold text-slate-900">Correo:</strong> {{ $cot->correo ?? $cot->cliente_correo ?? 'No tiene correo' }}</div>
                                </div>
                                <div class="pl-2 space-y-2 text-sm text-slate-800 md:pl-6">
                                    <div><strong class="font-semibold text-slate-900">{{ $clienteTipo }}:</strong> {{ data_get($cot, 'cliente_idcliente', '-') }}</div>
                                    <div><strong class="font-semibold text-slate-900">Grupo Cliente:</strong> {{ $grupoCliente !== '' ? $grupoCliente : 'No tiene grupo' }}</div>
                                </div>
                            </div>
                        </div>

                        <div class="grid grid-cols-1 md:grid-cols-1 gap-4 mb-4">
                            <div class="rounded-xl border p-4" style="border: 2px solid #fde68a; background-color: #fffbeb;">
                                <h3 class="mb-3 flex items-center gap-3 text-base font-bold text-slate-900">
                                    <span class="flex h-9 w-9 items-center justify-center rounded-full" style="background-color: #fef3c7; color: #d97706;">
                                        <i data-lucide="message-circle" class="h-5 w-5" aria-hidden="true"></i>
                                    </span>
                                    Comentarios de la Cotización:
                                </h3>
                                @php
                                    $cotizacionesComentarios = $cotizacionesComentarios ?? collect([]);
                                @endphp
                                @if($cotizacionesComentarios->isNotEmpty())
                                    <ol class="m-0 space-y-1 pl-5 text-sm text-slate-700">
                                        @foreach($cotizacionesComentarios as $idx => $comentario)
                                            @if(!empty($comentario->comentario))
                                                <li class="mb-2 list-decimal break-words">{{ $comentario->comentario }}</li>
                                            @endif
                                        @endforeach
                                    </ol>
                                @else
                                    <div class="pl-5 text-sm text-slate-600">No hay comentarios</div>
                                @endif
                            </div>
                        </div>
                    @endforeach

                    @include('vistas._ticket-contacto')

                    <section class="mb-6" aria-labelledby="programmed-assignments-title">
                        <div class="mb-3 flex flex-wrap items-center justify-between gap-2 border-b pb-2">
                            <h2 id="programmed-assignments-title" class="flex items-center gap-2 text-base font-semibold text-slate-800">
                                <i data-lucide="calendar-check-2" class="h-4 w-4 text-slate-500" aria-hidden="true"></i>
                                Servicios programados
                            </h2>
                            @if(!empty($programmedOperation))
                                <span class="rounded-full px-3 py-1 text-xs font-semibold {{ ($programmedOperation['status'] ?? '') === '2' ? : 'bg-danger text-white' }}">
                                    Operación: {{ $programmedOperation['status_label'] ?? 'Programado' }}
                                </span>
                            @endif
                        </div>

                        @if(count($programmedAssignments ?? []) > 0)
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
                                $tableMinWidth = 1725 + ($hasSensorColumn ? 220 : 0) + ($hasAccessoryColumn ? 220 : 0);
                            @endphp
                            <div class="mb-6 w-full min-w-0 max-w-full overflow-hidden rounded-2xl border border-slate-300 bg-slate-50 shadow-sm">
                                <div class="max-h-[28rem] w-full min-w-0 max-w-full overflow-auto overscroll-contain">
                                    <table class="w-full table-fixed text-left text-sm text-slate-600" style="min-width: {{ $tableMinWidth }}px;">
                                        <colgroup>
                                            <col style="width: 90px;">
                                            <col style="width: 145px;">
                                            <col style="width: 190px;">
                                            <col style="width: 250px;">
                                            <col style="width: 120px;">
                                            <col style="width: 140px;">
                                            <col style="width: 180px;">
                                            <col style="width: 220px;">
                                            <col style="width: 220px;">
                                            @if($hasSensorColumn)
                                                <col style="width: 220px;">
                                            @endif
                                            @if($hasAccessoryColumn)
                                                <col style="width: 220px;">
                                            @endif
                                            <col style="width: 170px;">
                                        </colgroup>
                                        <thead class="text-[11px] uppercase tracking-wide text-slate-700">
                                            <tr>
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Placa</th>
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Vehículo</th>
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Equipo / IMEI</th>
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Servicio</th>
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
                                                <th scope="col" class="sticky top-0 z-10 bg-slate-200 px-3 py-3">Estado / acción</th>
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
                                                    $isAssignmentFinished = ($assignment['status'] ?? '') === 'Finalizado';
                                                @endphp
                                                <tr class="align-top even:bg-slate-50/70">
                                                    <td class="break-words px-3 py-3 font-bold text-slate-900">{{ $assignment['plate'] }}</td>
                                                    <td class="break-words px-3 py-3 font-medium text-slate-800">{{ $vehicleName !== '' ? $vehicleName : 'Sin datos del vehículo' }}</td>
                                                    <td class="break-words px-3 py-3">
                                                        @forelse($equipmentDevices as $device)
                                                            <div class="mb-1 text-xs text-slate-700">
                                                                <div class="font-semibold text-slate-900">{{ trim((string) ($device['product'] ?? '')) ?: (trim(($device['brand'] ?? '').' '.($device['model'] ?? '')) ?: 'Equipo') }}</div>
                                                                @if(!empty($device['identifier']))
                                                                    <span class="text-slate-500">IMEI: {{ $device['identifier'] }}</span>
                                                                @endif
                                                            </div>
                                                        @empty
                                                            <span class="text-xs text-slate-500">Sin equipo registrado</span>
                                                        @endforelse
                                                    </td>
                                                    <td class="break-words px-3 py-3 text-xs text-slate-700">{{ $assignment['service_name'] }}</td>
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
                                                            <div class="mb-1 text-xs text-slate-800">{{ $technician['name'] }}</div>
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
                                                                        <span class="block text-slate-500">IMEI: {{ $device['identifier'] }}</span>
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
                                                                        <span class="block text-slate-500">IMEI: {{ $device['identifier'] }}</span>
                                                                    @endif
                                                                </div>
                                                            @empty
                                                                <span class="text-xs text-slate-500">—</span>
                                                            @endforelse
                                                        </td>
                                                    @endif
                                                    <td class="px-3 py-3">
                                                        <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-semibold {{ $isAssignmentFinished ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700' }}">
                                                            {{ $assignment['status'] }}
                                                        </span>
                                                        @unless($isAssignmentFinished)
                                                            <form method="POST" action="{{ route('modules.tickets.programaciones.finalize', ['ticketId' => $ticket->idticket, 'detailId' => $assignment['detail_id']]) }}" class="mt-2" onsubmit="return confirm('¿Confirmas que este servicio ya fue instalado y finalizado?');">
                                                                @csrf
                                                                <button type="submit" class="rounded-md border border-slate-300 bg-danger px-2 py-1.5 text-xs font-semibold text-white transition ">
                                                                    Marcar finalizado
                                                                </button>
                                                            </form>
                                                        @endunless
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        @else
                            <div class="mb-6 rounded-xl border border-dashed border-slate-300 bg-slate-50 p-5 text-sm text-slate-600">
                                Esta gestión todavía no tiene servicios programados para mostrar.
                            </div>
                        @endif
                    </section>
                    <form id="ticket-flow-form" method="POST" action="{{ $advanceUrl ?? '#' }}" data-lock-action="ticket.vista">
                        @csrf
                        <input type="hidden" name="current_vista_id" value="{{ $vista->idvista ?? '' }}">
                        <input type="hidden" id="erp-lock-resource" value="{{ $lockResource ?? 'ticket.vista' }}">
                        <input type="hidden" id="erp-lock-id" value="{{ $lockId ?? ($ticket->idticket ?? '') }}">

                        @if($hasMissingImeis)
                            <div class="alert alert-danger mb-5 p-4 rounded-md flex items-center">
                                <i data-lucide="alert-circle" class="w-6 h-6 mr-3"></i>
                                <div>
                                    <strong>¡Atención!</strong> Faltan IMEIs por asignar. No puedes avanzar a la finalización del
                                    ticket hasta que todos los equipos tengan su IMEI.
                                </div>
                            </div>

                            <!-- Regresa a la vista 2, donde se asignan los IMEIs -->
                            <input type="hidden" name="action" value="back_to_2">
                            <div class="mt-6 flex justify-end">
                                <button type="submit"
                                    class="transition duration-200 border shadow-sm inline-flex items-center justify-center py-2 px-3 rounded-md font-medium cursor-pointer focus:ring-4 focus:ring-primary focus:ring-opacity-20 focus-visible:outline-none dark:focus:ring-slate-700 dark:focus:ring-opacity-50 bg-primary border-primary text-white">
                                    <i data-lucide="corner-up-left" class="w-4 h-4 mr-2"></i>
                                    Regresar a Completar IMEIs
                                </button>
                            </div>
                        @else
                            <div class="mt-2">
                                <label for="comentario" class="mb-2 inline-block text-sm font-semibold text-slate-700">Comentario / Observaciones *</label>
                                <textarea
                                    id="comentario"
                                    name="comentario"
                                    rows="3"
                                    required
                                    maxlength="100"
                                    class="form-control w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 focus:border-primary focus:ring-1 focus:ring-primary"
                                    placeholder="Añade un comentario sobre esta etapa...">{{ old('comentario', data_get($tempData, 'comentarios.3', '')) }}</textarea>
                                @if($errors->has('comentario'))
                                    <p class="mt-1 text-xs text-danger">{{ $errors->first('comentario') }}</p>
                                @endif
                            </div>
                            <div class="mt-6 flex flex-wrap items-center justify-end gap-3">
                                @include('vistas._actions')
                            </div>
                        @endif
                    </form>
                </div>
            @endif
        </div>
    </div>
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
                const actionLabel = submitter ? submitter.textContent.trim() : 'Confirmar';

                function onModalConfirm() {
                    form.dataset.confirmed = 'true';
                    if (actionUrl) form.action = actionUrl;
                    form.submit();
                }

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
