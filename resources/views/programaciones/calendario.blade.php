@extends('dashboard.overview-1')

@section('title', $title ?? 'Programaciones: Calendario')
@section('header', $title ?? 'Programaciones: Calendario')

@section('breadcrumb')
    <nav aria-label="breadcrumb" class="flex hidden flex-1 xl:block">
        <ol class="flex items-center text-theme-1">
            <li><a href="{{ route('home') }}">Inicio</a></li>
            <li class="relative ml-5 pl-0.5 before:content-[''] before:w-[14px] before:h-[14px] before:bg-chevron-black before:transform before:rotate-[-90deg] before:bg-[length:100%] before:-ml-[1.125rem] before:absolute before:my-auto before:inset-y-0 text-slate-600 cursor-text">
                <span>{{ $title ?? 'Programaciones: Calendario' }}</span>
            </li>
        </ol>
    </nav>
@endsection

@section('content')
    <div class="grid w-full grid-cols-12 gap-x-6 gap-y-10">
        <div class="col-span-12">
            <div class="flex flex-col gap-y-3 md:h-10 md:flex-row md:items-center">
                <div class="text-3xl font-bold group-[.mode--light]:text-white">
                    Calendario
                </div>
                @if($canCreateCalendar)
                    <div class="flex flex-col gap-x-3 gap-y-2 sm:flex-row md:ml-auto">
                        <a href="{{ route('modules.programaciones.operaciones.index') }}" title="Ir a Operaciones"
                            class="transition duration-200 border shadow-sm inline-flex items-center justify-center py-2 px-3 rounded-md font-medium bg-primary border-primary text-white hover:opacity-90">
                            <i data-lucide="copy-plus" class="mr-3 h-4 w-4 stroke-[1.3]"></i>
                            Programar
                        </a>
                    </div>
                @endif
            </div>

            <div class="mt-3.5">
                <section class="w-full" aria-label="Calendario de programaciones">
                    <div class="box box--stacked flex flex-col p-5">
                        <div class="programaciones-calendar-filters__layout mb-5" aria-label="Filtro del calendario">
                            <label class="programaciones-calendar-filters__select-label">
                                Filtro
                                <select data-calendar-filter
                                    class="w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm text-slate-700 focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary">
                                    <option value="">Selecciona un filtro</option>
                                    <option value="technician">Técnico</option>
                                    <option value="company">Empresa</option>
                                    <option value="time">Hora</option>
                                    <option value="operationType">Tipo de operación</option>
                                </select>
                            </label>
                            <div class="programaciones-calendar-filters__action">
                                <button type="button" data-calendar-filter-apply
                                    class="transition duration-200 border shadow-sm inline-flex items-center justify-center py-2 px-3 rounded-md font-medium bg-primary border-primary text-white hover:opacity-90">
                                    <i data-lucide="filter" class="mr-2 h-4 w-4 stroke-[1.3]"></i>
                                    Filtrar
                                </button>
                            </div>
                        </div>
                        <div class="full-calendar mt-4">
                            <div data-programaciones-calendar data-events='@json($events)'></div>
                        </div>
                    </div>
                </section>
            </div>
        </div>
    </div>

    <div class="programaciones-event-modal" data-programaciones-event-modal hidden>
        <div class="programaciones-event-modal__backdrop"></div>
        <section class="programaciones-event-modal__dialog" role="dialog" aria-modal="true"
            aria-labelledby="programaciones-event-modal-title" tabindex="-1">
            <header class="programaciones-event-modal__header">
                <div>
                    <div class="programaciones-event-modal__eyebrow">
                        <h2 id="programaciones-event-modal-title">Detalle de programación</h2>
                        <span class="programaciones-event-modal__ticket" data-event-detail-ticket></span>
                    </div>
                    <p class="programaciones-event-modal__company">
                        <span data-event-detail-company></span>
                    </p>
                </div>
                <div class="programaciones-event-modal__header-actions">
                    <div class="programaciones-event-modal__actions" data-event-detail-actions>
                        <button type="button"
                            class="programaciones-event-modal__action programaciones-event-modal__action--secondary"
                            data-event-detail-copy>Copiar</button>
                        <a class="programaciones-event-modal__action programaciones-event-modal__action--primary"
                            data-event-detail-reprogram hidden>Reprogramar</a>
                    </div>
                    <button type="button" class="programaciones-event-modal__close" data-event-modal-close
                        aria-label="Cerrar detalle">&times;</button>
                </div>
            </header>
            <section class="programaciones-event-modal__schedule">
                <div class="programaciones-event-modal__schedule-item">
                    <span class="programaciones-event-modal__label">Placa</span>
                    <strong class="programaciones-event-modal__plate" data-event-detail-plate></strong>
                </div>
                <div class="programaciones-event-modal__schedule-item programaciones-event-modal__vehicle">
                    <span class="programaciones-event-modal__label">Vehículo</span>
                    <strong data-event-detail-vehicle></strong>
                </div>
                <div class="programaciones-event-modal__schedule-item">
                    <span class="programaciones-event-modal__label">Inicio</span>
                    <strong data-event-detail-start></strong>
                </div>
                <div class="programaciones-event-modal__schedule-item">
                    <span class="programaciones-event-modal__label">Fin</span>
                    <strong data-event-detail-end></strong>
                </div>
            </section>
            <dl class="programaciones-event-modal__details">
                <div class="programaciones-event-modal__detail">
                    <dt class="programaciones-event-modal__detail-label">Servicio</dt>
                    <dd data-event-detail-service></dd>
                </div>
                <div class="programaciones-event-modal__detail">
                    <dt class="programaciones-event-modal__detail-label">Técnicos</dt>
                    <dd class="programaciones-event-modal__technicians" data-event-detail-technicians></dd>
                </div>
                <div class="programaciones-event-modal__detail">
                    <dt class="programaciones-event-modal__detail-label">Equipo</dt>
                    <dd data-event-detail-equipment></dd>
                </div>
                <div class="programaciones-event-modal__detail">
                    <dt class="programaciones-event-modal__detail-label">IMEI</dt>
                    <dd data-event-detail-imei></dd>
                </div>
                <div class="programaciones-event-modal__detail">
                    <dt class="programaciones-event-modal__detail-label">Número telefónico</dt>
                    <dd data-event-detail-phone-number></dd>
                </div>
                <div class="programaciones-event-modal__detail">
                    <dt class="programaciones-event-modal__detail-label">Operador</dt>
                    <dd data-event-detail-operator></dd>
                </div>
                <div class="programaciones-event-modal__detail is-wide">
                    <dt class="programaciones-event-modal__detail-label">Ubicación</dt>
                    <dd class="ml-0" data-event-detail-location></dd>
                    <a class="programaciones-event-modal__map-link" data-event-detail-map-link
                        target="_blank" rel="noopener noreferrer" hidden></a>
                </div>
            </dl>
            <section class="programaciones-event-modal__contact">
                <h3>Contacto</h3>
                <dl>
                    <div><dt>Nombre</dt><dd data-event-detail-contact-name></dd></div>
                    <div><dt>Número</dt><dd data-event-detail-contact-phone></dd></div>
                    <div><dt>Tipo</dt><dd data-event-detail-contact-type></dd></div>
                </dl>
            </section>
            <section class="programaciones-event-modal__observation">
                <span class="programaciones-event-modal__label">Observación:</span>
                <p data-event-detail-observation></p>
            </section>
            <div class="programaciones-event-modal__components" data-event-detail-components></div>
        </section>
    </div>
@endsection

@push('modals')
    <!-- Botón FAB -->
    <button id="fab-states-btn"
        class="flex items-center justify-center rounded-full bg-primary text-white hover:bg-primary/90 focus:outline-none cursor-pointer"
        style="position: fixed; bottom: 24px; right: 24px; z-index: 50; width: 56px; height: 56px; box-shadow: 0 4px 14px 0 rgba(0,0,0,0.39); transition: all 0.3s ease;"
        title="Ver significados de estados">
        <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor"
            stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <circle cx="12" cy="12" r="10"></circle>
            <path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"></path>
            <path d="M12 17h.01"></path>
        </svg>
    </button>

    <!-- Panel de información de estados -->
    <div id="fab-states-panel" class="bg-white border overflow-hidden flex flex-col rounded-lg"
        style="position: fixed; bottom: 96px; right: 24px; z-index: 100; width: 320px; box-shadow: 0 10px 40px -10px rgba(0,0,0,0.3); opacity: 0; pointer-events: none; transform: translateY(16px); transition: all 0.3s ease;">
        <div class="bg-primary px-5 py-4 text-white">
            <h3 class="font-medium text-lg flex items-center gap-2" style="margin: 0; color: white;">
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none"
                    stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                    <polyline points="14 2 14 8 20 8"></polyline>
                    <line x1="16" y1="13" x2="8" y2="13"></line>
                    <line x1="16" y1="17" x2="8" y2="17"></line>
                    <polyline points="10 9 9 9 8 9"></polyline>
                </svg>
                Significados de Estados
            </h3>
        </div>
        <div class="p-5 flex flex-col gap-4 overflow-y-auto" style="max-height: 60vh;">
            <div class="flex items-start gap-3">
                <div class="mt-0.5 flex-shrink-0 flex items-center justify-center rounded-full bg-primary text-white text-xs font-bold"
                    style="width:25px; height: 25px;">
                    1</div>
                <div>
                    <div class="font-semibold" style="color: #3f90e6; font-weight: 700;">Programado</div>
                    <div class="text-sm text-slate-500 mt-0.5">La operación está programada.</div>
                </div>
            </div>
            <div class="flex items-start gap-3">
                <div class="mt-0.5 flex-shrink-0 flex items-center justify-center rounded-full bg-primary text-white text-xs font-bold"
                    style="width:25px; height: 25px;">
                    2</div>
                <div>
                    <div class="font-semibold" style="color: #d97706; font-weight: 700;">En proceso</div>
                    <div class="text-sm text-slate-500 mt-0.5">La operación está en proceso.</div>
                </div>
            </div>
            <div class="flex items-start gap-3">
                <div class="mt-0.5 flex-shrink-0 flex items-center justify-center rounded-full bg-primary text-white text-xs font-bold"
                    style="width:25px; height: 25px;">
                    3</div>
                <div>
                    <div class="font-semibold" style="color: #16a34a; font-weight: 700;">Finalizado</div>
                    <div class="text-sm text-slate-500 mt-0.5">La operación está completada.</div>
                </div>
            </div>
        </div>
    </div>
@endpush

@push('scripts')
    <script>
        window.programacionesCalendarConfig = {
            operationsUrl: @json(route('modules.programaciones.operaciones.index')),
            assignmentDetailsUrl: @json(route('modules.programaciones.calendario.assignment-details', ['operationId' => '__OPERATION_ID__'])),
        };
    </script>
    @vite('resources/js/programaciones-calendario.js')
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const pdfModal = document.getElementById('cotizacion-pdf-preview-modal');
            const pdfFrame = document.getElementById('cotizacion-pdf-preview-frame');
            const pdfNumber = document.getElementById('cotizacion-pdf-preview-number');
            const closePdfModal = function () {
                if (!pdfModal) {
                    return;
                }
                pdfModal.classList.add('hidden');
                pdfModal.classList.remove('flex');
                if (pdfFrame) {
                    pdfFrame.src = 'about:blank';
                }
                document.body.style.overflow = '';
            };

            document.addEventListener('click', function (event) {
                const previewButton = event.target.closest('[data-cotizacion-pdf-preview]');
                if (previewButton && pdfModal && pdfFrame) {
                    event.preventDefault();
                    pdfFrame.src = previewButton.dataset.cotizacionPdfPreview || 'about:blank';
                    if (pdfNumber) {
                        pdfNumber.textContent = previewButton.dataset.cotizacionNumber
                            ? 'Cotización ' + previewButton.dataset.cotizacionNumber
                            : '';
                    }
                    pdfModal.classList.remove('hidden');
                    pdfModal.classList.add('flex');
                    document.body.style.overflow = 'hidden';
                    return;
                }

                if (event.target.closest('[data-cotizacion-pdf-preview-close]')) {
                    closePdfModal();
                }
            });

            document.addEventListener('keydown', function (event) {
                if (event.key === 'Escape' && pdfModal && !pdfModal.classList.contains('hidden')) {
                    closePdfModal();
                }
            });

            const fabBtn = document.getElementById('fab-states-btn');
            const fabPanel = document.getElementById('fab-states-panel');

            if (fabBtn && fabPanel) {
                // Movemos los elementos directamente al body para evitar problemas de posicionamiento
                // document.body.appendChild(fabBtn);
                // document.body.appendChild(fabPanel);

                let isOpen = false;

                fabBtn.addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    isOpen = !isOpen;
                    togglePanel();
                });

                // Cerrar al hacer clic fuera del panel
                document.addEventListener('click', function (e) {
                    if (isOpen && !fabPanel.contains(e.target)) {
                        isOpen = false;
                        togglePanel();
                    }
                });

                // Evitar que el clic dentro del panel lo cierre
                fabPanel.addEventListener('click', function (e) {
                    e.stopPropagation();
                });

                function togglePanel() {
                    if (isOpen) {
                        fabPanel.style.opacity = '1';
                        fabPanel.style.pointerEvents = 'auto';
                        fabPanel.style.transform = 'translateY(0)';
                        fabBtn.style.transform = 'rotate(0deg) scale(1.05)';
                    } else {
                        fabPanel.style.opacity = '0';
                        fabPanel.style.pointerEvents = 'none';
                        fabPanel.style.transform = 'translateY(16px)';
                        fabBtn.style.transform = 'rotate(0deg) scale(1)';
                    }
                }
            }
        });
    </script>
@endpush
