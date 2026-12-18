@extends('layouts.crud-table')

@push('styles')
    <style>
        #list-table-wrapper.almacen-despacho-table table td{
            max-width: 280px !important;
        }

        #list-table-wrapper.almacen-despacho-table table tr > td:nth-child(5) {
            text-align: center !important;
        }

        @keyframes despacho-spinner-rotate {
            to { transform: rotate(360deg); }
        }

        .despacho-spinner {
            width: 24px;
            height: 24px;
            flex: 0 0 24px;
            border: 3px solid #fee2e2;
            border-top-color: #b4232f;
            border-radius: 50%;
            animation: despacho-spinner-rotate 0.75s linear infinite;
        }

        @media (prefers-reduced-motion: reduce) {
            .despacho-spinner {
                animation-duration: 1.5s;
            }
        }
    </style>
@endpush

@push('modals')
    <input type="hidden" id="erp-realtime-resource" value="ticket">

    <div
        id="dispatch-detail-modal"
        class="fixed inset-0 hidden flex items-center justify-center px-4 py-6 backdrop-blur-sm"
        style="z-index: 10001; background-color: rgba(0, 0, 0, 0.78);"
        role="dialog"
        aria-modal="true"
        aria-labelledby="dispatch-detail-title"
        aria-describedby="dispatch-detail-subtitle"
    >
        <div class="modal-dialog w-full overflow-hidden rounded-xl border-t-4 border-red-600 bg-white shadow-2xl ring-1 ring-slate-900/10" style="max-width: 1080px; max-height: calc(100vh - 3rem);">
            <div class="border-b border-slate-200 bg-gradient-to-r from-slate-50 to-white px-6 py-5">
                <div class="flex items-start justify-between gap-4">
                    <div class="min-w-0">
                        <h2 id="dispatch-detail-title" class="text-lg font-bold text-slate-900">Detalle de la Gestión</h2>
                        <p id="dispatch-detail-subtitle" class="mt-1 break-words text-sm text-slate-600">Consulta de equipos y asignaciones realizadas en Vista 2.</p>
                    </div>
                    <button
                        type="button"
                        data-dispatch-modal-close
                        class="ml-auto flex h-10 w-10 items-center justify-center rounded-full border border-slate-200 bg-white text-slate-500 transition hover:bg-slate-50 hover:text-slate-700"
                        aria-label="Cerrar detalle"
                    >
                        <i data-lucide="x" class="h-5 w-5"></i>
                    </button>
                </div>
            </div>

            <div id="dispatch-detail-content" class="overflow-y-auto p-5 sm:p-7" style="max-height: calc(100vh - 10rem);" aria-live="polite">
                <div class="flex min-h-40 items-center justify-center gap-3">
                     <span class="despacho-spinner" aria-hidden="true"></span>
                    <span class="text-sm font-medium text-slate-600">Cargando detalle del despacho…</span>
                </div>
            </div>

            <div class="flex justify-end border-t border-slate-200 bg-slate-50 px-5 py-4">
                <button type="button" data-dispatch-modal-close class="rounded-md border border-slate-300 bg-white px-5 py-2.5 text-sm font-semibold text-slate-700 transition hover:bg-slate-100">
                    Cerrar
                </button>
            </div>
        </div>
    </div>
@endpush

@push('scripts')
    <script>
        (() => {
            const modal = document.getElementById('dispatch-detail-modal');
            const dialog = modal ? modal.querySelector('.modal-dialog') : null;
            const title = document.getElementById('dispatch-detail-title');
            const subtitle = document.getElementById('dispatch-detail-subtitle');
            const content = document.getElementById('dispatch-detail-content');
            let activeRequest = null;
            let lastTrigger = null;

            if (!modal || !dialog || !content) return;

            const makeText = (tag, className, value) => {
                const element = document.createElement(tag);
                if (className) element.className = className;
                element.textContent = value === null || value === undefined || value === '' ? '—' : String(value);
                return element;
            };

            const showLoading = () => {
                content.replaceChildren();
                const loading = document.createElement('div');
                loading.className = 'flex min-h-40 items-center justify-center gap-3 text-sm text-slate-600';
                const spinner = document.createElement('span');
                spinner.className = 'despacho-spinner';
                spinner.setAttribute('aria-hidden', 'true');
                loading.append(spinner, document.createTextNode('Cargando detalle del despacho…'));
                content.appendChild(loading);
            };

            const renderComponents = (components) => {
                const list = document.createElement('div');
                list.className = 'space-y-2';
                if (!components.length) {
                    list.appendChild(makeText('span', 'text-slate-400', '—'));
                    return list;
                }

                components.forEach((component) => {
                    const item = document.createElement('div');
                    item.className = 'rounded-md bg-slate-50 px-3 py-2';
                    item.appendChild(makeText('div', 'font-medium text-slate-700', component.product));
                    item.appendChild(makeText('div', 'mt-1 break-all font-mono text-xs text-slate-500', component.imei || 'Sin IMEI'));
                    list.appendChild(item);
                });
                return list;
            };

            const render = (data) => {
                const ticket = data.ticket;
                title.textContent = `Detalle de la Gestión #${ticket.id}`;
                subtitle.textContent = `Pedido ${ticket.reference || '—'} · ${ticket.client || 'Sin cliente'}`;
                content.replaceChildren();

                const summary = document.createElement('div');
                summary.className = 'mb-7 grid grid-cols-1 gap-3 sm:grid-cols-3';
                [
                    {
                        label: 'Estado actual',
                        value: ticket.status,
                        background: '#fff7ed',
                        border: '#fed7aa',
                        accent: '#c2410c',
                        labelColor: '#9a3412',
                    },
                    {
                        label: 'Atendido por',
                        value: ticket.warehouseUser,
                        background: '#f0fdf4',
                        border: '#bbf7d0',
                        accent: '#15803d',
                        labelColor: '#166534',
                    },
                    {
                        label: 'Fecha de despacho',
                        value: ticket.dispatchedAt,
                        background: '#faf5ff',
                        border: '#e9d5ff',
                        accent: '#7e22ce',
                        labelColor: '#6b21a8',
                    },
                ].forEach((item) => {
                    const card = document.createElement('div');
                    card.className = 'rounded-xl border px-4 py-4 shadow-sm';
                    card.style.backgroundColor = item.background;
                    card.style.borderColor = item.border;

                    const label = makeText('div', 'text-[11px] font-semibold uppercase tracking-[0.12em]', item.label);
                    label.style.color = item.labelColor;
                    const value = makeText('div', 'mt-2 break-words text-base font-semibold');
                    value.style.color = '#1f2937';
                    value.textContent = item.value || '—';

                    const accent = document.createElement('div');
                    accent.className = 'mb-3 h-1 w-10 rounded-full';
                    accent.style.backgroundColor = item.accent;
                    card.append(accent, label, value);
                    summary.appendChild(card);
                });
                content.appendChild(summary);

                const sectionHeading = document.createElement('div');
                sectionHeading.className = 'mb-3 flex flex-wrap items-center justify-between gap-3';
                const heading = makeText('h3', 'text-base font-semibold', 'Productos y equipos asignados');
                heading.style.color = '#1f2937';
                const unitCount = makeText('span', 'rounded-full px-3 py-1 text-xs font-semibold', `${data.equipment.length} ${data.equipment.length === 1 ? 'unidad' : 'unidades'}`);
                unitCount.style.backgroundColor = '#fef2f2';
                unitCount.style.color = '#b4232f';
                sectionHeading.append(heading, unitCount);
                content.appendChild(sectionHeading);

                if (!data.equipment.length) {
                    content.appendChild(makeText('div', 'rounded-lg border border-dashed border-slate-300 bg-slate-50 px-4 py-8 text-center text-sm text-slate-500', 'Este ticket no tiene equipos o asignaciones registradas.'));
                    return;
                }

                const hasProducts = data.equipment.some((equipment) => (equipment.products || []).length > 0);
                const hasSensors = data.equipment.some((equipment) => (equipment.sensors || []).length > 0);
                const hasAccessories = data.equipment.some((equipment) => (equipment.accessories || []).length > 0);
                const hasComponents = hasProducts || hasSensors || hasAccessories;
                const tableWrapper = document.createElement('div');
                tableWrapper.className = 'overflow-auto rounded-lg border border-slate-200';
                tableWrapper.style.borderColor = '#e2e8f0';
                tableWrapper.style.backgroundColor = '#ffffff';
                tableWrapper.style.maxHeight = '320px';
                tableWrapper.style.overflowY = 'auto';
                tableWrapper.style.overscrollBehavior = 'contain';
                const table = document.createElement('table');
                table.className = 'w-full text-left text-sm';
                if (hasComponents) {
                    table.style.minWidth = '1120px';
                }
                const header = document.createElement('thead');
                header.className = 'text-xs uppercase tracking-wide text-slate-800 bg-slate-200';
                const headerRow = document.createElement('tr');
                const columns = [
                    ['Producto', 'product'],
                    ['Vehículo', 'vehicle'],
                    ['IMEI', 'imei'],
                ];
                if (hasProducts) columns.push(['Productos', 'products']);
                if (hasSensors) columns.push(['Sensores', 'sensors']);
                if (hasAccessories) columns.push(['Accesorios', 'accessories']);
                columns.forEach(([label]) => {
                    const cell = makeText('th', 'px-4 py-3 font-semibold', label);
                    cell.style.borderBottom = '1px solid #e2e8f0';
                    headerRow.appendChild(cell);
                });
                header.appendChild(headerRow);
                table.appendChild(header);

                const body = document.createElement('tbody');
                body.className = '';
                data.equipment.forEach((equipment) => {
                    const row = document.createElement('tr');
                    row.className = 'align-top transition';
                    row.style.borderBottom = '1px solid #e2e8f0';
                    row.addEventListener('mouseenter', () => { row.style.backgroundColor = '#f8fafc'; });
                    row.addEventListener('mouseleave', () => { row.style.backgroundColor = '#ffffff'; });
                    [
                        [equipment.product, 'font-semibold text-slate-800'],
                        [equipment.vehicle || 'Sin vehículo asignado', 'text-slate-700'],
                        [equipment.imei || 'Sin IMEI asignado', 'break-all font-mono text-slate-700'],
                    ].forEach(([value, className]) => {
                        const cell = document.createElement('td');
                        cell.className = 'px-4 py-4';
                        cell.style.color = '#334155';
                        cell.appendChild(makeText('span', className, value));
                        row.appendChild(cell);
                    });

                    const componentColumns = [];
                    if (hasProducts) componentColumns.push('products');
                    if (hasSensors) componentColumns.push('sensors');
                    if (hasAccessories) componentColumns.push('accessories');
                    componentColumns.forEach((key) => {
                        const cell = document.createElement('td');
                        cell.className = 'px-4 py-3';
                        cell.style.color = '#334155';
                        cell.appendChild(renderComponents(equipment[key] || []));
                        row.appendChild(cell);
                    });
                    body.appendChild(row);
                });
                table.appendChild(body);
                tableWrapper.appendChild(table);
                content.appendChild(tableWrapper);
                tableWrapper.style.overflowX = hasComponents ? 'auto' : 'hidden';
            };

            const closeModal = () => {
                if (activeRequest) {
                    activeRequest.abort();
                    activeRequest = null;
                }
                modal.classList.add('hidden');
                modal.classList.remove('flex');
                modal.style.display = 'none';
                document.body.style.overflow = '';
                if (lastTrigger) lastTrigger.focus();
            };

            const openModal = async (trigger) => {
                if (activeRequest) activeRequest.abort();
                activeRequest = new AbortController();
                lastTrigger = trigger;
                title.textContent = `Detalle de la Gestion #${trigger.textContent.trim()}`;
                subtitle.textContent = 'Consulta de equipos y asignaciones realizadas en Vista 2.';
                showLoading();

                modal.style.display = 'flex';
                modal.style.alignItems = window.innerWidth >= 768 ? 'center' : 'flex-start';
                modal.classList.remove('hidden');
                modal.classList.add('flex');
                dialog.style.maxHeight = 'calc(100vh - 2.5rem)';
                dialog.style.overflow = 'hidden';
                document.body.style.overflow = 'hidden';

                try {
                    const response = await fetch(trigger.dataset.url, {
                        headers: { 'Accept': 'application/json' },
                        credentials: 'same-origin',
                        signal: activeRequest.signal,
                    });
                    if (!response.ok) throw new Error('No se pudo cargar el detalle del ticket.');
                    render(await response.json());
                } catch (error) {
                    if (error.name === 'AbortError') return;
                    content.replaceChildren(makeText('div', 'rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700', error.message));
                }
            };

            document.addEventListener('click', (event) => {
                const trigger = event.target.closest('[data-dispatch-detail]');
                if (trigger) {
                    event.preventDefault();
                    openModal(trigger);
                    return;
                }
                if (event.target.closest('[data-dispatch-modal-close]')) closeModal();
            });
        })();
    </script>
@endpush
