@extends('dashboard.overview-1')

@section('title', $title ?? 'Confirmación de Equipamiento')
@section('header', $title ?? 'Confirmación de Equipamiento')

@section('breadcrumb')
    <nav aria-label="breadcrumb" class="flex hidden flex-1 xl:block">
        <ol class="flex items-center text-theme-1">
            <li><a href="{{ route('home') }}">Inicio</a></li>
            <li
                class="relative ml-5 pl-0.5 before:content-[''] before:w-[14px] before:h-[14px] before:bg-chevron-black before:transform before:rotate-[-90deg] before:bg-[length:100%] before:-ml-[1.125rem] before:absolute before:my-auto before:inset-y-0 text-slate-600 cursor-text">
                <span>{{ $title ?? 'Confirmación de Equipamiento' }}</span>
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
                        $cotizacionesComentarios = $cotizacionesComentarios ?? collect([]);
                    @endphp
                    <h2 class="mb-3 flex items-center gap-2 border-b pb-2 text-base font-semibold text-slate-800">
                        <i data-lucide="file-text" class="h-4 w-4 shrink-0 text-slate-500" aria-hidden="true"></i>
                        Información de la Cotización
                        @if(($operationFlow ?? null) === 'accessory_installation')
                            @include('vistas._client_status')
                        @endif
                    </h2>
                    <div class="mb-4 overflow-x-auto">
                        <div class="grid items-stretch gap-4" style="min-width: 640px; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);">
                            @foreach($cotizacionesToShow as $cot)
                                @php
                                    $fechaEmision = data_get($cot, 'fechaEmision') ?? data_get($cot, 'fechaHoraEmision');
                                    $clienteDocumento = preg_replace('/\D/', '', (string) data_get($cot, 'cliente_idcliente', ''));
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
                @endif
            @if(($operationFlow ?? null) === 'accessory_installation')
                <section class="mb-6" aria-labelledby="nia-view10-title">
                    <h2 id="nia-view10-title" class="mb-3 flex items-center gap-2 border-b pb-2 text-base font-semibold text-slate-800">
                        <i data-lucide="list-checks" class="h-4 w-4 text-slate-500" aria-hidden="true"></i>
                        Resumen de Asignaciones
                    </h2>
                    <p class="mb-3 text-sm text-slate-600">Selecciona los vehículos que avanzan a la siguiente vista. Los demás quedarán pendientes.</p>
                    @php
                        $persistedNiaPlates = collect(data_get(
                            $tempData ?? [],
                            'operation_13.view_10.selected_vehicle_plates',
                            []
                        ))
                            ->filter(fn ($plate) => is_scalar($plate))
                            ->map(fn ($plate) => mb_strtoupper(trim((string) $plate)))
                            ->filter()
                            ->unique()
                            ->values()
                            ->all();
                        $selectedNiaPlates = old(
                            'operation_13_selected_plates',
                            $persistedNiaPlates
                        );
                        $selectedNiaPlates = is_array($selectedNiaPlates)
                            ? array_values(array_filter(array_map(
                                fn ($plate) => is_scalar($plate)
                                    ? mb_strtoupper(trim((string) $plate))
                                    : '',
                                $selectedNiaPlates
                            )))
                            : [];
                    @endphp
                    <div class="w-full min-w-0 max-w-full overflow-hidden rounded-3xl border border-slate-300 bg-slate-50 shadow-sm">
                        <div class="w-full min-w-0 max-w-full overflow-x-auto overscroll-x-contain">
                            <table class="w-full table-fixed text-left text-sm text-slate-600" style="min-width: 1524px;">
                                <thead class="bg-slate-200 text-xs uppercase tracking-[0.16em] text-slate-700">
                                    <tr>
                                        <th class="whitespace-nowrap px-2 py-3 text-center" style="width: 64px;">
                                            <input type="checkbox" data-row-completion-toggle
                                                class="h-7 w-7" style="width:28px!important;height:28px!important;min-width:28px!important;min-height:28px!important;color:#c71010!important;accent-color:#c71010!important;border:2px solid #c71010!important;--tw-ring-color:rgba(180,27,41,.2)!important;"
                                                aria-label="Marcar o desmarcar todos los vehículos">
                                        </th>
                                        <th class="whitespace-nowrap px-4 py-3" style="width: 190px;">Vehículo</th>
                                        <th class="whitespace-nowrap px-4 py-3" style="width: 190px;">Plataforma</th>
                                        <th class="whitespace-nowrap px-4 py-3" style="width: 360px;">Servicios</th>
                                        <th class="whitespace-nowrap px-4 py-3" style="width: 360px;">Sensores / IMEI</th>
                                        <th class="whitespace-nowrap px-4 py-3" style="width: 360px;">Accesorios / IMEI</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($accessoryInstallationReviewRows ?? [] as $assignment)
                                        @php
                                            $niaPlateKey = mb_strtoupper(trim((string) $assignment['vehicle_plate']));
                                            $confirmationStatus = in_array($niaPlateKey, $persistedNiaPlates, true)
                                                ? 'confirmed'
                                                : 'pending';
                                        @endphp
                                        <tr class="border-t border-slate-300 {{ !empty($showRowConfirmationStatus) && in_array($niaPlateKey, $persistedNiaPlates, true) ? 'confirmation-row-confirmed' : 'bg-white' }}">
                                            <td class="px-2 py-4 text-center">
                                                <input type="checkbox" data-row-completion-item form="ticket-flow-form"
                                                    name="operation_13_selected_plates[]"
                                                    value="{{ mb_strtoupper(trim((string) $assignment['vehicle_plate'])) }}"
                                                    class="h-7 w-7"
                                                    style="width:28px!important;height:28px!important;min-width:28px!important;min-height:28px!important;color:#c71010!important;accent-color:#c71010!important;border:2px solid #c71010!important;--tw-ring-color:rgba(180,27,41,.2)!important;"
                                                    aria-label="Seleccionar {{ $assignment['vehicle_plate'] }}"
                                                    @checked(in_array(mb_strtoupper(trim((string) $assignment['vehicle_plate'])), $selectedNiaPlates, true))>
                                            </td>
                                            <td class="break-words px-4 py-3 font-semibold text-slate-900">
                                                {{ $assignment['vehicle_plate'] }}
                                                @include('vistas._confirmation_status', ['confirmationStatus' => $confirmationStatus])
                                            </td>
                                            <td class="break-words px-4 py-3 text-slate-900">
                                                {{ $assignment['platform'] ?: 'Sin plataforma' }}
                                            </td>
                                            <td class="px-4 py-3 align-top text-slate-900">
                                                @forelse($assignment['services'] ?? [] as $service)
                                                    <div class="mb-2 break-words last:mb-0">{{ $service }}</div>
                                                @empty
                                                    <span class="text-slate-500">Sin servicios</span>
                                                @endforelse
                                            </td>
                                            @foreach(['sensors', 'accessories'] as $category)
                                                <td class="px-4 py-3 align-top text-slate-900">
                                                    @forelse($assignment[$category] ?? [] as $component)
                                                        <div class="mb-2 break-words last:mb-0">
                                                            <div class="font-semibold">{{ $component['product'] }}</div>
                                                            <div>IMEI: @include('vistas._copyable_value', ['value' => $component['selectedImei'] ?: '—', 'label' => 'IMEI'])</div>
                                                        </div>
                                                    @empty
                                                        <span class="text-slate-500">Sin {{ $category === 'sensors' ? 'sensores' : 'accesorios' }}</span>
                                                    @endforelse
                                                </td>
                                            @endforeach
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="6" class="px-4 py-6 text-center text-slate-600">
                                                No hay vehículos para confirmar.
                                            </td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                </section>
            @endif
            @include('vistas._previous_comments')
            <form id="ticket-flow-form" method="POST" action="{{ $advanceUrl ?? '#' }}" data-lock-action="ticket.vista">
                    @csrf
                    <input type="hidden" name="current_vista_id" value="{{ $vista->idvista ?? '' }}">
                    <input type="hidden" id="erp-lock-resource" value="{{ $lockResource ?? 'ticket.vista' }}">
                    <input type="hidden" id="erp-lock-id" value="{{ $lockId ?? ($ticket->idticket ?? '') }}">

                    <div class="mt-6">
                        <label for="comentario" class="inline-block mb-2 text-slate-600 font-medium">Comentario / Observaciones *</label>
                        <textarea id="comentario" name="comentario"                         rows="3" required @if(($partialMode ?? false) && trim((string) data_get($tempData, 'comentario_vista3', '')) !== '' && empty($canEditPartialCurrentData)) disabled @endif
                            class="form-control w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 focus:border-primary focus:ring-1 focus:ring-primary"
                        placeholder="Añade una observación sobre los datos revisados...">{{ old('comentario', ($operationFlow ?? null) === 'accessory_installation'
                            ? data_get($tempData, 'operation_13.view_10.comment', '')
                            : ($tempData['comentario_vista3'] ?? '')) }}</textarea>
                        @if(isset($errors) && $errors->has('comentario'))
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
            const form = document.querySelector('form[data-lock-action="ticket.vista"]');
            if (!form) return;

            form.addEventListener('submit', function (e) {
                const actionInput = document.getElementById('form-action-input');
                const isRejectAction = actionInput && actionInput.value === 'reject';
                if (isRejectAction) {
                    return;
                }

                const isActionAdvance = (actionInput && actionInput.name !== '');

                // Si no es avanzar (es cancelar), dejamos que se envíe
                if (!isActionAdvance) {
                    return;
                }

                // Si ya fue confirmado, permitimos el envío real
                if (form.dataset.confirmed === 'true') {
                    return;
                }

                e.preventDefault(); // Detenemos el submit real para mostrar modal

                const submitter = e.submitter; // Botón que disparó el evento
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