@php
    $componentesVehiculo = $componentesVehiculo ?? collect();
    $vehicleComponentsView = $vehicleComponentsView ?? false;
@endphp

@if($componentesVehiculo->isNotEmpty() || $vehicleComponentsView)
    <div class="mt-4 mb-6">
        <div class="mb-2 flex flex-wrap items-center justify-between gap-3">
            <label class="block text-sm font-semibold text-slate-700">
                {{ $componentesTitle ?? 'Accesorios' }}
            </label>
            @if($vehicleComponentsView && ($canAddVehicleComponent ?? false) && !($lockBlocked ?? false))
                <button type="button" id="vehicle-components-add-open" class="rounded-md bg-primary px-3 py-2 text-sm font-medium text-white transition hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-50 inline-flex items-center gap-1 " disabled>
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-3 w-3 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" /></svg>
                    Agregar dispositivo
                </button>
            @endif
        </div>

        @if($vehicleComponentsView || ($componentCardsView ?? false))
            @if(($canAddVehicleComponent ?? false) || ($canDeactivateVehicleComponent ?? false))
                <style>
                    .vehicle-component-modal-backdrop {
                        position: fixed;
                        inset: 0;
                        z-index: 2147483647;
                        display: none;
                        align-items: center;
                        justify-content: center;
                        overflow-y: auto;
                        padding: 1rem;
                        background: rgba(0, 0, 0, 0.8);
                    }

                    .vehicle-component-modal-backdrop.visible {
                        display: flex;
                    }

                    .vehicle-component-modal-dialog {
                        position: relative;
                        width: min(620px, 100%);
                        max-height: calc(100vh - 2rem);
                        overflow-y: auto;
                        border-radius: 12px;
                        background: #fff;
                        padding: 20px;
                        box-shadow: 0 20px 40px rgba(2, 6, 23, 0.22);
                    }

                    @media (max-width: 640px) {
                        .vehicle-component-modal-dialog {
                            padding: 22px;
                        }
                    }
                </style>
            @endif
            @if($componentesVehiculo->isEmpty())
                <p class="rounded-md border border-slate-200 bg-slate-100 px-4 py-3 text-sm text-slate-700">
                    No hay accesorios, sensores ni dispositivos sin red móvil activos vinculados a este vehículo.
                </p>
            @else
                <div class="overflow-x-auto rounded-md border border-slate-200 bg-slate-100 p-3 shadow-sm">
                    <div class="flex w-max min-w-full gap-3 pb-1">
                        @foreach($componentesVehiculo as $componente)
                            @php
                                $nombreComponente = trim((string) ($componente->producto ?? ''));
                                if ($nombreComponente === '') {
                                    $nombreComponente = $componente->categoria;
                                }
                            @endphp
                            <article class="shrink-0 rounded-lg border border-slate-200 bg-white p-4 shadow-sm" style="box-sizing:border-box;width:360px;min-width:360px;max-width:360px;flex:0 0 360px;">
                                <div class="flex min-h-8 items-center justify-between gap-3">
                                    <span class="inline-flex shrink-0 rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold text-slate-600">
                                        Tipo: {{ $componente->categoria }}
                                    </span>
                                    @if($vehicleComponentsView && ($canDeactivateVehicleComponent ?? false) && !($lockBlocked ?? false))
                                        <button
                                            type="button"
                                            class="shrink-0 rounded-md border border-danger/30 px-3 py-1.5 text-sm font-semibold text-danger transition hover:bg-danger/5 disabled:cursor-not-allowed disabled:opacity-50"
                                            data-component-deactivate
                                            data-imei="{{ $componente->imei }}"
                                            data-name="{{ $nombreComponente }}"
                                            disabled
                                        >
                                            Desactivar
                                        </button>
                                    @endif
                                </div>
                                <h3 class="mt-3 min-h-10 break-words text-sm font-semibold text-slate-800">{{ $nombreComponente }}</h3>
                                <div class="mt-4 rounded-md border border-slate-100 bg-slate-200 px-3 py-2">
                                    <p class="text-xs font-medium text-slate-700">IMEI</p>
                                    <p class="mt-1 break-all text-sm font-medium text-slate-700">{{ $componente->imei }}</p>
                                </div>
                            </article>
                        @endforeach
                    </div>
                </div>
            @endif

            @if(($canAddVehicleComponent ?? false) && !($lockBlocked ?? false))
                <div
                    id="vehicle-components-add-dialog"
                    class="vehicle-component-modal-backdrop"
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby="vehicle-components-add-title"
                    data-available-url="{{ $availableComponentsUrl }}"
                    data-store-url="{{ $storeComponentUrl }}"
                    data-csrf-token="{{ csrf_token() }}"
                    data-vehicle-plate="{{ $vehiclePlate }}"
                >
                    <div class="vehicle-component-modal-dialog">
                        <div class="mb-4 flex items-center justify-between gap-4">
                            <h2 id="vehicle-components-add-title" class="text-left text-lg font-semibold text-slate-800">Agregar dispositivo</h2>
                            <button type="button" data-close-add-dialog aria-label="Cerrar" class="ml-auto flex h-10 w-10 items-center justify-center rounded-full border border-slate-200 bg-white text-slate-500 transition hover:bg-slate-50 hover:text-slate-700">
                                <i data-lucide="x" class="h-4 w-4"></i>
                            </button>
                        </div>
                        <p class="mt-2 text-sm leading-5 text-slate-500">Selecciona un dispositivo disponible en almacén e indica su fecha de instalación.</p>
                        <div class="mt-5 mb-4 space-y-4">
                            <div class="mb-2 rounded-lg border border-slate-200 bg-slate-50 px-4 py-3">
                                <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Vehículo seleccionado</p>
                                <p class="mt-1 text-sm font-semibold text-slate-800">{{ $vehiclePlate }}</p>
                            </div>
                            <div class="mb-2">
                                <label for="vehicle-components-imei" class="mb-1.5 block text-sm font-semibold text-slate-700">IMEI de almacén</label>
                                <select id="vehicle-components-imei" class="w-full rounded-md border border-slate-200 bg-white px-3 py-2.5 text-sm shadow-sm transition focus:border-primary focus:ring-4 focus:ring-primary/10">
                                    <option value="">Selecciona un IMEI</option>
                                </select>
                            </div>
                            <div class="mb-2">
                                <label for="vehicle-components-install-date" class="mb-1.5 block text-sm font-semibold text-slate-700">Fecha de instalación</label>
                                <input id="vehicle-components-install-date" type="date" value="{{ now()->format('Y-m-d') }}" class="w-full rounded-md border border-slate-200 bg-white px-3 py-2.5 text-sm shadow-sm transition focus:border-primary focus:ring-4 focus:ring-primary/10">
                            </div>
                            <p id="vehicle-components-add-error" class="hidden rounded-md border border-danger/20 bg-danger/5 px-3 py-2 text-sm text-danger" role="alert"></p>
                        </div>
                        <div class="flex justify-end gap-3 border-t border-slate-200 pt-3">
                            <button type="button" data-close-add-dialog class="min-w-[120px] rounded-md border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 transition hover:bg-slate-50">Cancelar</button>
                            <button type="button" id="vehicle-components-add-submit" class="min-w-[120px] rounded-md bg-danger px-4 py-2 text-sm font-semibold text-white transition hover:bg-danger/90 disabled:cursor-not-allowed disabled:opacity-60">Guardar</button>
                        </div>
                    </div>
                </div>
            @endif

            @if(($canDeactivateVehicleComponent ?? false) && !($lockBlocked ?? false))
                <div
                    id="vehicle-components-deactivate-dialog"
                    class="vehicle-component-modal-backdrop"
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby="vehicle-components-deactivate-title"
                    data-deactivate-url="{{ $deactivateComponentUrl }}"
                    data-csrf-token="{{ csrf_token() }}"
                >
                    <div class="vehicle-component-modal-dialog">
                        <div class="mb-4 flex items-center justify-between gap-4">
                            <h2 id="vehicle-components-deactivate-title" class="text-left text-lg font-semibold text-slate-800">¿Desactivar este dispositivo?</h2>
                            <button type="button" data-close-deactivate-dialog aria-label="Cerrar" class="ml-auto flex h-10 w-10 items-center justify-center rounded-full border border-slate-200 bg-white text-slate-500 transition hover:bg-slate-50 hover:text-slate-700">
                                <i data-lucide="x" class="h-4 w-4"></i>
                            </button>
                        </div>
                        <p id="vehicle-components-deactivate-message" class="mt-2 text-sm leading-5 text-slate-500"></p>
                        <p class="mt-2 text-sm leading-5 text-slate-500">El dispositivo dejará de mostrarse entre los dispositivos activos del vehículo.</p>
                        <p id="vehicle-components-deactivate-error" class="mt-3 hidden rounded-md border border-danger/20 bg-danger/5 px-3 py-2 text-sm text-danger" role="alert"></p>
                        <div class="mt-4 flex justify-end gap-3 border-t border-slate-200 pt-3">
                            <button type="button" id="vehicle-components-deactivate-no" class="min-w-[120px] rounded-md border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 transition hover:bg-slate-50">No</button>
                            <button type="button" id="vehicle-components-deactivate-yes" class="min-w-[120px] rounded-md bg-danger px-4 py-2 text-sm font-semibold text-white transition hover:bg-danger/90 disabled:cursor-not-allowed disabled:opacity-60">Sí</button>
                        </div>
                    </div>
                </div>
            @endif

            @if(($canAddVehicleComponent ?? false) || ($canDeactivateVehicleComponent ?? false))
                <script>
                    (() => {
                        const addModal = document.getElementById('vehicle-components-add-dialog');
                        const deactivateModal = document.getElementById('vehicle-components-deactivate-dialog');
                        const openAddButton = document.getElementById('vehicle-components-add-open');
                        const addSelect = document.getElementById('vehicle-components-imei');
                        const addDate = document.getElementById('vehicle-components-install-date');
                        const addError = document.getElementById('vehicle-components-add-error');
                        const addSubmit = document.getElementById('vehicle-components-add-submit');
                        const deactivateMessage = document.getElementById('vehicle-components-deactivate-message');
                        const deactivateError = document.getElementById('vehicle-components-deactivate-error');
                        const deactivateYes = document.getElementById('vehicle-components-deactivate-yes');
                        let selectedImei = '';
                        let previousOverflow = null;

                        [addModal, deactivateModal].forEach((modal) => {
                            if (modal) document.body.appendChild(modal);
                        });

                        const showModal = (modal) => {
                            if (!modal) return;
                            if (previousOverflow === null) {
                                previousOverflow = {
                                    html: document.documentElement.style.overflow,
                                    body: document.body.style.overflow
                                };
                            }
                            document.documentElement.style.overflow = 'hidden';
                            document.body.style.overflow = 'hidden';
                            modal.classList.add('visible');
                        };
                        const hideModal = (modal) => {
                            if (!modal) return;
                            modal.classList.remove('visible');
                            if (previousOverflow !== null) {
                                document.documentElement.style.overflow = previousOverflow.html;
                                document.body.style.overflow = previousOverflow.body;
                                previousOverflow = null;
                            }
                        };
                        const responseMessage = async (response) => {
                            const payload = await response.json();
                            if (!response.ok) {
                                const validationMessage = payload.errors
                                    ? Object.values(payload.errors).flat()[0]
                                    : null;
                                throw new Error(validationMessage || payload.message || 'No se pudo completar la operación.');
                            }
                            return payload;
                        };

                        if (openAddButton && addModal) {
                            openAddButton.addEventListener('click', async () => {
                                addError.textContent = '';
                                addError.classList.add('hidden');
                                addSelect.innerHTML = '<option value="">Cargando IMEI disponibles...</option>';
                                showModal(addModal);
                                try {
                                    const response = await fetch(addModal.dataset.availableUrl, {
                                        headers: { 'Accept': 'application/json' }
                                    });
                                    const components = await responseMessage(response);
                                    addSelect.innerHTML = '<option value="">Selecciona un IMEI</option>';
                                    components.forEach((component) => {
                                        const option = document.createElement('option');
                                        option.value = component.imei;
                                        option.textContent = component.label;
                                        addSelect.appendChild(option);
                                    });
                                    if (components.length === 0) {
                                        addError.textContent = 'No hay accesorios o sensores disponibles en almacén.';
                                        addError.classList.remove('hidden');
                                    }
                                } catch (error) {
                                    addSelect.innerHTML = '<option value="">No se pudieron cargar los IMEI</option>';
                                    addError.textContent = error.message;
                                    addError.classList.remove('hidden');
                                }
                            });

                            addSubmit.addEventListener('click', async () => {
                                addError.textContent = '';
                                addError.classList.add('hidden');
                                addSubmit.disabled = true;
                                try {
                                    const body = new FormData();
                                    body.append('imei', addSelect.value);
                                    body.append('fechaInstalacion', addDate.value);
                                    const response = await fetch(addModal.dataset.storeUrl, {
                                        method: 'POST',
                                        headers: {
                                            'Accept': 'application/json',
                                            'X-CSRF-TOKEN': addModal.dataset.csrfToken
                                        },
                                        body
                                    });
                                    await responseMessage(response);
                                    window.location.reload();
                                } catch (error) {
                                    addError.textContent = error.message;
                                    addError.classList.remove('hidden');
                                } finally {
                                    addSubmit.disabled = false;
                                }
                            });

                            addModal.querySelectorAll('[data-close-add-dialog]').forEach((button) => {
                                button.addEventListener('click', () => hideModal(addModal));
                            });
                        }

                        if (deactivateModal && deactivateYes) {
                            document.querySelectorAll('[data-component-deactivate]').forEach((button) => {
                                button.addEventListener('click', () => {
                                    selectedImei = button.dataset.imei;
                                    deactivateMessage.textContent = `¿Deseas desactivar "${button.dataset.name}" (IMEI ${selectedImei})?`;
                                    deactivateError.textContent = '';
                                    deactivateError.classList.add('hidden');
                                    showModal(deactivateModal);
                                });
                            });

                            document.getElementById('vehicle-components-deactivate-no').addEventListener('click', () => hideModal(deactivateModal));
                            deactivateModal.querySelector('[data-close-deactivate-dialog]').addEventListener('click', () => hideModal(deactivateModal));
                            deactivateYes.addEventListener('click', async () => {
                                deactivateError.textContent = '';
                                deactivateError.classList.add('hidden');
                                deactivateYes.disabled = true;
                                try {
                                    const body = new FormData();
                                    body.append('imei', selectedImei);
                                    const response = await fetch(deactivateModal.dataset.deactivateUrl, {
                                        method: 'POST',
                                        headers: {
                                            'Accept': 'application/json',
                                            'X-CSRF-TOKEN': deactivateModal.dataset.csrfToken
                                        },
                                        body
                                    });
                                    await responseMessage(response);
                                    window.location.reload();
                                } catch (error) {
                                    deactivateError.textContent = error.message;
                                    deactivateError.classList.remove('hidden');
                                } finally {
                                    deactivateYes.disabled = false;
                                }
                            });
                        }

                    })();
                </script>
            @endif
        @else
            <div class="overflow-hidden rounded-md border border-slate-200 bg-white shadow-sm">
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[640px] text-left text-sm text-slate-700">
                        <thead class="bg-slate-200 text-slate-700">
                            <tr>
                                <th class="px-3 py-3 font-semibold">Tipo</th>
                                <th class="px-3 py-3 font-semibold">Accesorio o sensor</th>
                                <th class="px-3 py-3 font-semibold">IMEI</th>
                                <th class="px-3 py-3 font-semibold">Usa red móvil</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($componentesVehiculo as $componente)
                                <tr class="border-t border-slate-200 hover:bg-slate-50">
                                    <td class="px-3 py-3">{{ $componente->categoria }}</td>
                                    <td class="px-3 py-3">{{ $componente->producto ?: '-' }}</td>
                                    <td class="px-3 py-3 font-medium">{{ $componente->imei }}</td>
                                    <td class="px-3 py-3">{{ $componente->usa_red_movil_label }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    </div>
@endif
