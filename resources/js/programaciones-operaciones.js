import '../css/programaciones-operaciones.css';
import '../tailwise/css/vendors/leaflet.css';
import '../tailwise/js/vendors/leaflet-map.js';

const config = window.programacionesAttendanceConfig;
const limaCenter = [-12.0464, -77.0428];
const geocodeCache = new Map();
let lastGeocodeRequestAt = 0;
let modal;
let panelContainer;
let errorContainer;
let statusConfirmModal;
let statusConfirmError;
let pendingStatusChange;
let savedChanges = false;

const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (character) => ({
    '&': '&amp;',
    '<': '&lt;',
    '>': '&gt;',
    '"': '&quot;',
    "'": '&#039;',
}[character]));

const showError = (message) => {
    errorContainer.textContent = message;
    errorContainer.classList.remove('attendance-error--success');
    errorContainer.hidden = false;
};

const showSuccess = (message) => {
    errorContainer.textContent = message;
    errorContainer.classList.add('attendance-error--success');
    errorContainer.hidden = false;
};

const clearError = () => {
    errorContainer.textContent = '';
    errorContainer.classList.remove('attendance-error--success');
    errorContainer.hidden = true;
};

const createModal = () => {
    modal = document.createElement('div');
    modal.id = 'programaciones-attendance-modal';
    modal.hidden = true;
    modal.innerHTML = `
        <div class="attendance-dialog" role="dialog" aria-modal="true" aria-labelledby="programaciones-attendance-title">
            <header class="attendance-header">
                <h2 id="programaciones-attendance-title" class="attendance-dialog-title">
                    <span class="attendance-heading-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                            <rect x="3" y="5" width="18" height="16" rx="2"></rect>
                            <path d="M16 3v4M8 3v4M3 10h18"></path>
                        </svg>
                    </span>
                    <span data-attendance-heading>Programar gestión</span>
                </h2>
                <button type="button" class="attendance-close-icon" data-attendance-close aria-label="Cerrar">
                    <span aria-hidden="true">&times;</span>
                </button>
            </header>
            <div class="attendance-body">
                <div class="attendance-error" data-attendance-error role="alert" hidden></div>
                <div data-attendance-panels></div>
            </div>
        </div>`;
    document.body.appendChild(modal);
    panelContainer = modal.querySelector('[data-attendance-panels]');
    errorContainer = modal.querySelector('[data-attendance-error]');
    createStatusConfirmModal();
};

const createStatusConfirmModal = () => {
    statusConfirmModal = document.createElement('div');
    statusConfirmModal.id = 'programaciones-status-confirm-modal';
    statusConfirmModal.hidden = true;
    statusConfirmModal.innerHTML = `
        <section class="status-confirm-dialog" role="alertdialog" aria-modal="true" tabindex="-1"
            aria-labelledby="programaciones-status-confirm-title"
            aria-describedby="programaciones-status-confirm-message">
            <header class="status-confirm-header">
                <h2 id="programaciones-status-confirm-title">Confirmar cambio de estado</h2>
                <button type="button" class="status-confirm-close" data-status-confirm-close aria-label="Cerrar">&times;</button>
            </header>
            <p id="programaciones-status-confirm-message" class="status-confirm-message" data-status-confirm-message></p>
            <div class="status-confirm-error" data-status-confirm-error role="alert" hidden></div>
            <footer class="status-confirm-actions">
                <button type="button" class="status-confirm-button" data-status-confirm-no>No</button>
                <button type="button" class="status-confirm-button status-confirm-button--yes" data-status-confirm-yes>Sí</button>
            </footer>
        </section>`;
    document.body.appendChild(statusConfirmModal);
    statusConfirmError = statusConfirmModal.querySelector('[data-status-confirm-error]');
    statusConfirmModal.addEventListener('keydown', (event) => {
        if (statusConfirmModal.hidden) {
            return;
        }

        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            return;
        }

        if (event.key === 'Tab') {
            const focusable = [...statusConfirmModal.querySelectorAll('button:not(:disabled)')];
            if (!focusable.length) {
                event.preventDefault();
                statusConfirmModal.querySelector('.status-confirm-dialog').focus();
                return;
            }

            const first = focusable[0];
            const last = focusable[focusable.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        }
    });
};

const openStatusConfirmation = (button) => {
    const nextStatus = button.dataset.status;
    const statusLabels = {
        0: 'Programado',
        1: 'En proceso',
        2: 'Finalizado',
    };
    const currentLabel = statusLabels[button.dataset.currentStatus];
    const nextLabel = statusLabels[nextStatus];
    pendingStatusChange = {
        button,
        panel: button.closest('[data-attendance-panel]'),
        operationId: Number(button.dataset.operationId),
        serviceId: Number(button.dataset.serviceId),
        plate: button.dataset.plate,
        status: nextStatus,
    };
    statusConfirmModal.querySelector('[data-status-confirm-message]').textContent =
        `¿Estás seguro de que quieres cambiar el estado de ${currentLabel} a ${nextLabel}?`;
    statusConfirmError.textContent = '';
    statusConfirmError.hidden = true;
    statusConfirmModal.hidden = false;
    statusConfirmModal.querySelector('[data-status-confirm-yes]').focus();
};

const closeStatusConfirmation = () => {
    if (statusConfirmModal.querySelector('[data-status-confirm-yes]').disabled) {
        return;
    }

    const trigger = pendingStatusChange?.button;
    statusConfirmModal.hidden = true;
    pendingStatusChange = null;
    if (trigger?.isConnected) {
        trigger.focus();
    }
};

const assignmentKey = (assignment, operationId = assignment.operation_id) =>
    `${Number(operationId)}|${Number(assignment.service_id)}|${String(assignment.plate).toLocaleUpperCase()}`;

const technicianPicker = (technicians) => `
    <div class="attendance-tech-picker">
        <div class="attendance-tech-input" data-tech-input>
            <div class="attendance-tech-chips" data-tech-chips></div>
            <input type="search" data-technician-search placeholder="Buscar técnico..." autocomplete="off">
        </div>
        <div class="attendance-tech-options" data-tech-options hidden>
            ${technicians.map((technician) => `
                <label class="attendance-tech-option">
                    <input type="checkbox" value="${escapeHtml(technician.dni)}"
                        data-technician-value="${escapeHtml(technician.dni)}"
                        data-technician-name="${escapeHtml(technician.name)}">
                    <span class="attendance-tech-option-name">${escapeHtml(technician.name)}</span>
                    <span class="attendance-tech-option-status" data-tech-status></span>
                </label>`).join('')}
            ${technicians.length ? '' : '<span class="attendance-muted">No hay personal activo del Área técnica.</span>'}
        </div>
    </div>`;

const serviceDetails = (assignment) => {
    const components = assignment.components || [];
    const contact = assignment.contact || {};
    const normalize = (value) => String(value || '')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLocaleLowerCase();
    const sensors = components.filter((device) => normalize(`${device.type} ${device.product}`).includes('sensor'));
    const accessories = components.filter((device) => normalize(`${device.type} ${device.product}`).includes('accesor'));
    const componentRows = (label, items) => items.map((device) => `
        <div class="attendance-component-row">
            <div><span>${label}</span><strong>${escapeHtml(device.product || label)}</strong></div>
            <div><span>IMEI</span><strong>${escapeHtml(device.identifier || '-')}</strong></div>
        </div>`).join('');

    return `
        <div class="attendance-service-details" data-service-details hidden>
            <div class="attendance-detail-grid">
                <div><span>Equipo</span><strong>${escapeHtml(assignment.equipment || '-')}</strong></div>
                <div><span>IMEI</span><strong>${escapeHtml(assignment.imei || '-')}</strong></div>
                <div><span>Número telefónico</span><strong>${escapeHtml(assignment.phone_number || '-')}</strong></div>
                <div><span>Operador</span><strong>${escapeHtml(assignment.operator || '-')}</strong></div>
                <div><span>Marca del vehículo</span><strong>${escapeHtml(assignment.vehicle_brand || '-')}</strong></div>
                <div><span>Modelo del vehículo</span><strong>${escapeHtml(assignment.vehicle_model || '-')}</strong></div>
                <div><span>Contacto</span><strong>${escapeHtml(contact.name || '-')}</strong></div>
                <div><span>Número de contacto</span><strong>${escapeHtml(contact.phone || '-')}</strong></div>
                <div><span>Tipo de contacto</span><strong>${escapeHtml(contact.type || '-')}</strong></div>
            </div>
            ${sensors.length || accessories.length ? `
                <div class="attendance-components-list">
                    ${componentRows('Sensor', sensors)}
                    ${componentRows('Accesorio', accessories)}
                </div>` : ''}
        </div>`;
};

const renderServiceAssignments = (assignments, mode) => {
    const groups = new Map();
    assignments.forEach((assignment) => {
        const groupKey = `${assignment.operation_id}|${String(assignment.plate).toLocaleUpperCase()}`;
        if (!groups.has(groupKey)) {
            groups.set(groupKey, { plate: assignment.plate, ticketId: assignment.ticket_id, services: [] });
        }
        groups.get(groupKey).services.push(assignment);
    });

    return [...groups.values()].map(({ plate, ticketId, services }) => `
        <article class="attendance-plate-card">
            ${services.map((assignment) => {
                const registered = Boolean(assignment.registered);
                const finalized = assignment.schedule?.status === 'Finalizado';
                const key = assignmentKey(assignment, assignment.operation_id);
                const technicians = (assignment.technicians || []).map((technician) => technician.name).join(', ');

                return `
                    <div class="attendance-service-entry" data-service-row data-service-key="${escapeHtml(key)}"
                        data-operation-id="${Number(assignment.operation_id)}" data-ticket-id="${Number(ticketId)}"
                        data-service-id="${Number(assignment.service_id)}" data-service-plate="${escapeHtml(plate)}"
                        data-service-registered="${registered ? '1' : '0'}">
                        <div class="attendance-service-card ${registered ? 'is-registered' : ''}">
                            <label class="attendance-service-select">
                                <input type="checkbox" data-service-select
                                    ${mode === 'view' || (registered && finalized) || (!registered && mode === 'reprogram') ? 'disabled' : ''}>
                                <span class="attendance-service-checkmark" aria-hidden="true"></span>
                            </label>
                            <div class="attendance-service-summary">
                                <strong>${escapeHtml(plate)}</strong>
                                <span class="attendance-heading-badge attendance-heading-badge--id">ID #${Number(ticketId)}</span>
                                <span class="attendance-status ${registered ? 'attendance-status--done' : 'attendance-status--pending'}">
                                    ${registered ? 'Ya registrado' : 'Pendiente'}
                                </span>
                                <span data-service-name>${escapeHtml(assignment.service_name)}</span>
                            </div>
                            <button type="button" class="attendance-service-expand" data-service-expand aria-expanded="false"
                                aria-label="Ver más información del servicio">
                                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8"
                                    stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <path d="m5 7.5 5 5 5-5"></path>
                                </svg>
                            </button>
                        </div>
                        ${serviceDetails(assignment)}
                        ${registered ? `<div class="attendance-service-technicians"><strong>Técnicos:</strong><span>${escapeHtml(technicians || 'Sin técnico registrado')}</span></div>` : ''}
                    </div>`;
            }).join('')}
        </article>`).join('');
};

const renderRegisteredTable = (records) => {
    const rows = records.map((record) => {
        const statusClass = record.status_code === '2'
            ? 'attendance-status--done'
            : (record.status_code === '0' ? 'attendance-status--scheduled' : 'attendance-status--pending');
        const nextStatus = record.status_code === '2'
            ? record.reopen_status_code
            : (record.status_code === '0' ? '1' : '2');
        const canEditStatus = config.canEditServiceStatus && record.editable !== false;

        return `
        <tr>
            <td>#${Number(record.ticket_id || 0)}</td>
            <td>${escapeHtml(record.plate)}</td>
            <td>${escapeHtml(record.service_name)}</td>
            <td>${escapeHtml((record.technicians || []).map((technician) => technician.name).join(', '))}</td>
            <td>${escapeHtml(record.start || '-')}</td>
            <td>${escapeHtml(record.end || '-')}</td>
            <td><span class="attendance-status ${statusClass}">${escapeHtml(record.status)}</span></td>
            ${config.canEditServiceStatus ? `<td>${canEditStatus ? `<button type="button" class="attendance-button attendance-button--status" data-service-status
                data-operation-id="${Number(record.operation_id || 0)}"
                data-service-id="${Number(record.service_id || 0)}"
                data-plate="${escapeHtml(record.plate)}"
                data-current-status="${record.status_code}"
                data-status="${nextStatus}">
                Editar
            </button>` : ''}</td>` : ''}
            <td>${escapeHtml(record.location || '-')}</td>
            <td>${escapeHtml(record.observation || '-')}</td>
        </tr>`;
    }).join('');

    return `
        <div class="attendance-registered-scroll">
            <table class="attendance-table attendance-table--registered">
                <thead><tr><th>Gestión</th><th>Placa</th><th>Servicio</th><th>Técnicos</th><th>Inicio</th><th>Fin</th><th>Estado</th>${config.canEditServiceStatus ? '<th>Acción</th>' : ''}<th>Lugar</th><th>Comentario</th></tr></thead>
                <tbody>${rows || `<tr><td colspan="${config.canEditServiceStatus ? '10' : '9'}" class="attendance-empty">Aún no hay servicios registrados.</td></tr>`}</tbody>
            </table>
        </div>`;
};

const updateServiceStatus = async () => {
    const change = pendingStatusChange;
    if (!change) {
        return;
    }

    const confirmButton = statusConfirmModal.querySelector('[data-status-confirm-yes]');
    const closeButtons = statusConfirmModal.querySelectorAll('[data-status-confirm-no], [data-status-confirm-close]');
    confirmButton.disabled = true;
    closeButtons.forEach((button) => { button.disabled = true; });
    change.button.disabled = true;
    statusConfirmModal.querySelector('.status-confirm-dialog').focus();

    try {
        const response = await fetch(config.serviceStatusUrlTemplate.replace('__OPERATION_ID__', String(change.operationId)), {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': config.csrfToken,
            },
            body: JSON.stringify({
                service_id: change.serviceId,
                plate: change.plate,
                status: change.status,
            }),
        });
        if (!response.ok) {
            throw new Error(await responseMessage(response));
        }

        const result = await response.json();
        const operationData = change.panel.__operationsData.get(change.operationId);
        operationData.assignments = result.assignments;
        operationData.registered = result.registered;
        operationData.operation.status = result.operation_status;
        statusConfirmModal.hidden = true;
        pendingStatusChange = null;
        updateOperationListRow(change.operationId, result.operation_status);
        refreshCombinedPanel(change.panel);
        showSuccess(result.message);
    } catch (error) {
        statusConfirmError.textContent = error.message;
        statusConfirmError.hidden = false;
    } finally {
        confirmButton.disabled = false;
        closeButtons.forEach((button) => { button.disabled = false; });
        change.button.disabled = false;
    }
};

const combinedPanel = (operations, mode) => {
    const assignments = operations.flatMap((data) => data.assignments.map((assignment) => ({
        ...assignment,
        operation_id: Number(data.operation.id),
        ticket_id: Number(data.operation.ticket),
        contact: data.operation.contact || {},
    })));
    const registered = operations.flatMap((data) => data.registered.map((record) => ({
        ...record,
        operation_id: Number(data.operation.id),
        ticket_id: Number(data.operation.ticket),
    })));
    return `
        <section class="attendance-operation ${mode === 'view' ? 'attendance-operation--readonly' : ''} ${mode === 'reprogram' ? 'attendance-operation--reprogram' : ''}" data-attendance-panel>
            <div class="attendance-operation-summaries">
                ${operations.map((data) => {
                    const registeredCount = data.assignments.filter((assignment) => assignment.registered).length;
                    return `
                        <div class="attendance-operation-summary" data-operation-summary="${Number(data.operation.id)}">
                            <div class="attendance-heading-brand">
                                <span class="attendance-heading-badge attendance-heading-badge--id">ID #${Number(data.operation.ticket)}</span>
                                ${data.operation.client ? `<span class="attendance-heading-badge attendance-heading-badge--company">Empresa: ${escapeHtml(data.operation.client)}</span>` : ''}
                                ${data.operation.contact?.name ? `<span class="attendance-heading-badge attendance-heading-badge--contact">Contacto: ${escapeHtml(data.operation.contact.name)}${data.operation.contact.phone ? ` · Número: ${escapeHtml(data.operation.contact.phone)}` : ''}</span>` : ''}
                            </div>
                            <span class="attendance-progress" data-operation-progress>${registeredCount} de ${data.assignments.length} servicios registrados</span>
                        </div>`;
                }).join('')}
            </div>
            <div class="attendance-grid">
                <div class="attendance-services-column">
                    <div class="attendance-column-heading">
                        <div class="attendance-section-title">Placa / Servicio</div>
                        <span class="attendance-muted">${new Set(assignments.map((assignment) => `${assignment.operation_id}|${assignment.plate}`)).size} asignaciones</span>
                    </div>
                    <div class="attendance-service-list" data-service-list>
                        ${renderServiceAssignments(assignments, mode) || '<div class="attendance-empty">No se encontraron servicios técnicos asignados a una placa en las gestiones seleccionadas.</div>'}
                    </div>
                    <label class="attendance-field attendance-observation-field">
                        Comentario para las gestiones seleccionadas
                        <textarea class="attendance-textarea" maxlength="200" placeholder="Agregar comentarios u observaciones..." required data-observation></textarea>
                    </label>
                </div>
                <div class="attendance-location-column">
                    <div class="attendance-section-title attendance-date-heading">Fecha y hora *</div>
                    <div class="grid grid-cols-2 gap-3 mb-2">
                        <label class="attendance-field">
                            Fecha y hora de inicio *
                            <input class="attendance-input" type="datetime-local" data-start required>
                        </label>
                        <label class="attendance-field">
                            Fecha y hora de fin *
                            <input class="attendance-input" type="datetime-local" data-end required>
                        </label>
                    </div>
                    <div class="attendance-section-title">Técnicos *</div>
                    <div class="attendance-tech-assignment" data-tech-assignment>
                        <span class="attendance-tech-assignment-label" data-tech-assignment-label>Selecciona servicios para asignarles técnicos</span>
                        ${technicianPicker(operations[0]?.technicians || [])}
                    </div>
                    <input type="hidden" data-latitude>
                    <input type="hidden" data-longitude>
                    <label class="attendance-field attendance-location-field">
                        <div class="attendance-section-title">Ubicación *</div>
                        <span class="attendance-location-picker">
                            <span class="attendance-location-search">
                                <input class="attendance-input" type="search" maxlength="200" placeholder="Busca una dirección" data-location-search autocomplete="off">
                                <button type="button" class="attendance-button attendance-button--primary" data-location-search-button>Buscar</button>
                            </span>
                            <span class="attendance-search-results" data-location-results hidden></span>
                        </span>
                        <span class="attendance-muted" data-location-message>Escribe una dirección para ver sugerencias o selecciona un punto del mapa.</span>
                    </label>
                    <div class="attendance-map" data-operation-map aria-label="Mapa para seleccionar ubicación"></div>
                    <div class="attendance-panel-actions">
                        <button type="button" class="attendance-button" data-attendance-clear>Limpiar</button>
                        <button type="button" class="attendance-button attendance-button--primary" data-attendance-register>${mode === 'reprogram' ? 'Guardar reprogramación' : '＋ Registrar'}</button>
                    </div>
                </div>
            </div>
            <div class="attendance-registered-section">
                <div class="attendance-column-heading">
                    <div class="attendance-section-title">Detalle de servicios programados</div>
                    <span class="attendance-live-label" ${registered.length ? '' : 'hidden'}>● Se actualiza en vivo</span>
                    <span class="attendance-muted" data-registered-count>${registered.length} registro${registered.length === 1 ? '' : 's'}</span>
                </div>
                <div data-registered-table>${renderRegisteredTable(registered)}</div>
            </div>
        </section>`;
};

const waitForGeocodeSlot = async (signal) => {
    const wait = Math.max(0, 1100 - (Date.now() - lastGeocodeRequestAt));
    if (wait > 0) {
        await new Promise((resolve) => {
            let timer;
            const finish = () => {
                window.clearTimeout(timer);
                signal?.removeEventListener('abort', finish);
                resolve();
            };
            timer = window.setTimeout(finish, wait);
            signal?.addEventListener('abort', finish, { once: true });
            if (signal?.aborted) {
                finish();
            }
        });
    }
    if (signal?.aborted) {
        return false;
    }
    lastGeocodeRequestAt = Date.now();
    return true;
};

const requestGeocoder = async (url, cacheKey, signal) => {
    if (geocodeCache.has(cacheKey)) {
        return geocodeCache.get(cacheKey);
    }

    if (!await waitForGeocodeSlot(signal)) {
        return null;
    }
    const response = await fetch(url, {
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
        signal,
    });
    if (!response.ok) {
        throw new Error('El buscador de direcciones no respondió correctamente. Inténtalo nuevamente.');
    }

    const data = await response.json();
    geocodeCache.set(cacheKey, data);
    return data;
};

const initializeMap = (panel) => {
    if (!window.L || typeof window.L.map !== 'function') {
        throw new Error('No se pudo cargar Leaflet para seleccionar la ubicación.');
    }

    const mapElement = panel.querySelector('[data-operation-map]');
    const locationInput = panel.querySelector('[data-location-search]');
    const resultsElement = panel.querySelector('[data-location-results]');
    const messageElement = panel.querySelector('[data-location-message]');
    const latitudeInput = panel.querySelector('[data-latitude]');
    const longitudeInput = panel.querySelector('[data-longitude]');
    const map = window.L.map(mapElement).setView(limaCenter, 12);
    let marker = null;
    let searchTimer = null;
    let searchToken = 0;
    let searchAbortController = null;

    window.L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap</a> contributors',
    }).addTo(map);

    const setCoordinates = (latitude, longitude) => {
        const lat = Number(latitude);
        const lon = Number(longitude);
        latitudeInput.value = String(lat);
        longitudeInput.value = String(lon);
        if (marker) {
            marker.setLatLng([lat, lon]);
        } else {
            marker = window.L.marker([lat, lon], {
                icon: window.L.divIcon({
                    className: 'attendance-map-pin',
                    html: '<svg viewBox="0 0 32 42" aria-hidden="true"><path fill="#a51f2d" stroke="#ffffff" stroke-width="2" d="M16 1C7.7 1 1 7.7 1 16c0 11.1 15 25 15 25s15-13.9 15-25C31 7.7 24.3 1 16 1Z"/><circle cx="16" cy="16" r="5" fill="#ffffff"/></svg>',
                    iconSize: [32, 42],
                    iconAnchor: [16, 41],
                }),
                keyboard: false,
            }).addTo(map);
        }
    };

    panel.__clearMapLocation = () => {
        window.clearTimeout(searchTimer);
        searchAbortController?.abort();
        searchToken++;
        latitudeInput.value = '';
        longitudeInput.value = '';
        locationInput.value = '';
        resultsElement.innerHTML = '';
        resultsElement.hidden = true;
        if (marker) {
            map.removeLayer(marker);
            marker = null;
        }
        messageElement.textContent = 'Busca una dirección o selecciona un punto del mapa.';
        map.setView(limaCenter, 12);
    };

    panel.__setMapLocation = (location, coordinates) => {
        locationInput.value = String(location || '');
        const [latitude, longitude] = String(coordinates || '').split(',').map((value) => Number(value.trim()));
        if (Number.isFinite(latitude) && Number.isFinite(longitude)) {
            setCoordinates(latitude, longitude);
            map.setView([latitude, longitude], 16);
            messageElement.textContent = 'Ubicación programada cargada.';
        } else {
            latitudeInput.value = '';
            longitudeInput.value = '';
            messageElement.textContent = 'Selecciona en el mapa o busca una dirección para actualizar la ubicación.';
        }
    };

    const showResults = (places) => {
        resultsElement.__places = places;
        resultsElement.innerHTML = places.map((place, index) => `
            <button type="button" class="attendance-search-result" data-geocode-result="${index}">
                ${escapeHtml(place.display_name)}
            </button>`).join('');
        resultsElement.hidden = places.length === 0;
        if (places.length === 0) {
            messageElement.textContent = 'No se encontraron direcciones. Prueba con otro término.';
        }
    };

    const selectPlace = (place) => {
        window.clearTimeout(searchTimer);
        searchAbortController?.abort();
        searchToken++;
        const address = String(place.display_name || '').slice(0, 200);
        locationInput.value = address;
        setCoordinates(place.lat, place.lon);
        map.setView([Number(place.lat), Number(place.lon)], 16);
        resultsElement.hidden = true;
        messageElement.textContent = 'Dirección y coordenadas listas para guardar.';
    };

    const searchAddress = async (selectFirstResult = false) => {
        window.clearTimeout(searchTimer);
        searchAbortController?.abort();
        searchAbortController = new AbortController();
        const term = locationInput.value.trim();
        const requestToken = ++searchToken;
        if (term.length < 3) {
            resultsElement.hidden = true;
            messageElement.textContent = 'Escribe al menos 3 caracteres para buscar.';
            return;
        }

        messageElement.textContent = 'Buscando dirección...';
        const query = new URLSearchParams({ q: term });

        try {
            const places = await requestGeocoder(
                `${config.locationSearchUrl}?${query.toString()}`,
                `search:${term.toLocaleLowerCase()}`,
                searchAbortController.signal
            );
            if (requestToken !== searchToken || !places) {
                return;
            }
            const results = Array.isArray(places) ? places : [];
            showResults(results);
            if (results.length > 0) {
                if (selectFirstResult) {
                    selectPlace(results[0]);
                } else {
                    messageElement.textContent = 'Elige una sugerencia para centrar el mapa y marcarla.';
                }
            }
        } catch (error) {
            if (error.name === 'AbortError') {
                return;
            }
            if (requestToken === searchToken) {
                resultsElement.hidden = true;
                messageElement.textContent = error.message || 'No se pudo buscar la dirección.';
            }
        }
    };

    locationInput.addEventListener('input', () => {
        latitudeInput.value = '';
        longitudeInput.value = '';
        searchAbortController?.abort();
        searchToken++;
        resultsElement.hidden = true;
        resultsElement.innerHTML = '';
        if (marker) {
            map.removeLayer(marker);
            marker = null;
        }
        window.clearTimeout(searchTimer);
        if (locationInput.value.trim().length < 3) {
            resultsElement.hidden = true;
            resultsElement.innerHTML = '';
            return;
        }
        messageElement.textContent = 'Buscando sugerencias...';
        searchTimer = window.setTimeout(searchAddress, 450);
    });

    panel.querySelector('[data-location-search-button]').addEventListener('click', () => searchAddress(true));
    locationInput.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            window.clearTimeout(searchTimer);
            searchAddress(true);
        }
    });

    resultsElement.addEventListener('click', (event) => {
        const resultButton = event.target.closest('[data-geocode-result]');
        if (!resultButton) {
            return;
        }

        const place = resultsElement.__places?.[Number(resultButton.dataset.geocodeResult)];
        if (!place) {
            return;
        }

        selectPlace(place);
    });

    map.on('click', async (event) => {
        window.clearTimeout(searchTimer);
        searchAbortController?.abort();
        searchToken++;
        const { lat, lng } = event.latlng;
        setCoordinates(lat, lng);
        locationInput.value = '';
        resultsElement.hidden = true;
        messageElement.textContent = 'Buscando el nombre de este lugar...';
        const query = new URLSearchParams({ lat: String(lat), lon: String(lng) });

        try {
            const place = await requestGeocoder(
                `${config.locationReverseUrl}?${query.toString()}`,
                `reverse:${lat.toFixed(5)},${lng.toFixed(5)}`
            );
            if (place.display_name) {
                locationInput.value = String(place.display_name).slice(0, 200);
                messageElement.textContent = 'Nombre del lugar y coordenadas listos para guardar.';
            } else {
                messageElement.textContent = 'No se pudo obtener el nombre del lugar. Busca una dirección para continuar.';
            }
        } catch (error) {
            messageElement.textContent = error.message || 'No se pudo obtener el nombre del lugar.';
        }
    });

    panel.__attendanceMap = map;
};

const updateTechnicianChips = (picker) => {
    const selected = [...picker.querySelectorAll('[data-technician-value]:checked')];
    const chips = picker.querySelector('[data-tech-chips]');
    chips.innerHTML = selected.map((checkbox) => {
        const name = checkbox.parentElement.querySelector('.attendance-tech-option-name')?.textContent.trim()
            || checkbox.dataset.technicianName
            || '';

        return `
            <span class="attendance-chip">
                <span>${escapeHtml(name)}</span>
                <button type="button" data-tech-remove="${escapeHtml(checkbox.dataset.technicianValue)}" aria-label="Quitar ${escapeHtml(name)}">&times;</button>
            </span>`;
    }).join('');
};

const selectedServiceRows = (panel) => [...panel.querySelectorAll('[data-service-row]')]
    .filter((row) => row.querySelector('[data-service-select]').checked);

const normalizeDateTimeLocal = (value) => String(value || '').replace(' ', 'T').slice(0, 16);

const applyReferenceDefaults = (panel) => {
    const operationIds = [...new Set(selectedServiceRows(panel).map((row) => Number(row.dataset.operationId)))].sort();
    const selectionKey = operationIds.join(',');
    if (selectionKey === panel.__referenceSelectionKey) {
        return;
    }
    panel.__referenceSelectionKey = selectionKey;

    if (!operationIds.length) {
        panel.querySelector('[data-start]').value = '';
        panel.querySelector('[data-end]').value = '';
        panel.__clearMapLocation?.();
        return;
    }

    const references = operationIds.map((operationId) =>
        panel.__operationsData.get(operationId)?.operation.client_reference || {}
    );
    const sharedValue = (key) => {
        const values = references.map((reference) => String(reference[key] || '').trim());
        return values.every((value) => value !== '' && value === values[0]) ? values[0] : '';
    };
    const start = sharedValue('start');
    const end = sharedValue('end');
    const location = sharedValue('location');
    const latitude = sharedValue('latitude');
    const longitude = sharedValue('longitude');
    const message = panel.querySelector('[data-location-message]');
    const hasConflictingReference = ['start', 'end', 'location', 'latitude', 'longitude'].some((key) => {
        const values = references.map((reference) => String(reference[key] || '').trim());
        return values.some(Boolean) && !values.every((value) => value === values[0]);
    });

    panel.querySelector('[data-start]').value = normalizeDateTimeLocal(start);
    panel.querySelector('[data-end]').value = normalizeDateTimeLocal(end);
    if (location && latitude && longitude) {
        panel.__setMapLocation?.(location, `${latitude},${longitude}`);
    } else {
        panel.__clearMapLocation?.();
    }
    if (hasConflictingReference) {
        message.textContent = 'Las gestiones seleccionadas tienen fechas u ubicaciones distintas; completa valores comunes para programarlas juntas.';
    }
};

const setTechnicianAssignmentTarget = (panel) => {
    const selectedRows = selectedServiceRows(panel);
    const label = panel.querySelector('[data-tech-assignment-label]');
    const picker = panel.querySelector('.attendance-tech-picker');
    if (!selectedRows.length) {
        panel.__selectedTechnicians = [];
    }
    const start = panel.querySelector('[data-start]').value;
    const end = panel.querySelector('[data-end]').value;
    const hasValidRange = Boolean(start && end && new Date(end) > new Date(start));
    const state = panel.__availability;
    if (!selectedRows.length) {
        label.textContent = 'Selecciona servicios para asignarles técnicos';
    } else if (!hasValidRange) {
        label.textContent = 'Selecciona primero una fecha y hora de inicio y fin.';
    } else if (state?.loading) {
        label.textContent = 'Consultando disponibilidad de técnicos...';
    } else if (state?.error) {
        label.textContent = 'No se pudo verificar la disponibilidad. Cambia la fecha para intentar de nuevo.';
    } else {
        label.textContent = `Los técnicos seleccionados se asignarán a los ${selectedRows.length} servicios elegidos.`;
    }

    const canSelectTechnicians = panel.__mode !== 'view'
        && selectedRows.length > 0
        && hasValidRange
        && Boolean(state?.known)
        && !state?.loading
        && !state?.error;
    picker.classList.toggle('is-disabled', !canSelectTechnicians);
    picker.querySelectorAll('[data-technician-value]').forEach((checkbox) => {
        const unavailable = state?.unavailable?.get(checkbox.dataset.technicianValue) || '';
        const selected = (panel.__selectedTechnicians || []).includes(checkbox.dataset.technicianValue);
        const option = checkbox.closest('.attendance-tech-option');
        const status = option.querySelector('[data-tech-status]');
        checkbox.checked = selected && !unavailable;
        checkbox.disabled = !canSelectTechnicians || Boolean(unavailable);
        option.classList.toggle('is-selected', checkbox.checked);
        option.classList.toggle('is-unavailable', Boolean(unavailable));
        option.title = unavailable;
        status.textContent = unavailable;
    });
    picker.querySelector('[data-technician-search]').value = '';
    picker.querySelectorAll('[data-tech-options] [data-technician-value]').forEach((checkbox) => {
        checkbox.closest('.attendance-tech-option').hidden = false;
    });
    updateTechnicianChips(picker);
};

const refreshTechnicianAvailability = async (panel) => {
    panel.__availability?.controller?.abort();

    const selectedRows = selectedServiceRows(panel);
    const start = panel.querySelector('[data-start]').value;
    const end = panel.querySelector('[data-end]').value;
    const operationIds = [...new Set(selectedRows.map((row) => Number(row.dataset.operationId)))];
    const hasValidRange = Boolean(start && end && new Date(end) > new Date(start));
    panel.__availability = null;
    if (panel.__mode === 'view' || !selectedRows.length || !hasValidRange) {
        setTechnicianAssignmentTarget(panel);
        return;
    }

    const state = {
        controller: new AbortController(),
        known: false,
        loading: true,
        error: '',
        unavailable: new Map(),
    };
    panel.__availability = state;
    setTechnicianAssignmentTarget(panel);

    const query = new URLSearchParams({
        fechaHoraInicio: start,
        fechaHoraFin: end,
    });
    if (panel.__mode === 'reprogram' && operationIds.length === 1) {
        query.set('mode', 'reprogram');
        query.set('operation_id', String(operationIds[0]));
    } else if (operationIds.length === 1) {
        query.set('mode', 'attend');
        query.set('operation_id', String(operationIds[0]));
    }

    try {
        const response = await fetch(`${config.technicianAvailabilityUrl}?${query.toString()}`, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
            signal: state.controller.signal,
        });
        if (!response.ok) {
            throw new Error(await responseMessage(response));
        }

        const data = await response.json();
        if (panel.__availability !== state) {
            return;
        }

        state.unavailable = new Map(
            (data.unavailable || []).map((item) => [String(item.dni), String(item.reason || 'No disponible')])
        );
        const blockedIds = new Set(state.unavailable.keys());
        panel.__selectedTechnicians = (panel.__selectedTechnicians || []).filter((dni) => !blockedIds.has(dni));
        selectedServiceRows(panel).forEach((row) => {
            panel.__technicianAssignments[row.dataset.serviceKey] = [...panel.__selectedTechnicians];
        });
        state.known = true;
    } catch (error) {
        if (error.name === 'AbortError') {
            return;
        }
        state.error = error.message || 'No se pudo consultar la disponibilidad de técnicos.';
        showError(state.error);
    } finally {
        if (panel.__availability === state) {
            state.loading = false;
            setTechnicianAssignmentTarget(panel);
        }
    }
};

const syncSelectedTechnicians = (panel) => {
    const picker = panel.querySelector('.attendance-tech-picker');
    panel.__selectedTechnicians = [...picker.querySelectorAll('[data-technician-value]:checked')]
        .map((checkbox) => checkbox.dataset.technicianValue);
    selectedServiceRows(panel).forEach((row) => {
        panel.__technicianAssignments[row.dataset.serviceKey] = [...panel.__selectedTechnicians];
    });
};

const responseMessage = async (response) => {
    const payload = await response.json().catch(() => ({}));
    if (payload.message) {
        return payload.message;
    }

    const firstError = Object.values(payload.errors || {}).flat()[0];
    return firstError || `La solicitud falló (${response.status}).`;
};

const collectPayload = (panel) => {
    const selectedRows = selectedServiceRows(panel);
    if (!selectedRows.length) {
        throw new Error('Selecciona al menos un servicio asociado a una placa.');
    }
    syncSelectedTechnicians(panel);
    const state = panel.__availability;
    if (!state) {
        throw new Error('Espera a que se confirme la disponibilidad de los técnicos.');
    }
    if (state.error) {
        throw new Error('No se pudo confirmar la disponibilidad de los técnicos.');
    }
    if (!state.known || state.loading) {
        throw new Error('Espera a que se confirme la disponibilidad de los técnicos.');
    }

    const servicesByOperation = new Map();
    selectedRows.forEach((row) => {
        const operationId = Number(row.dataset.operationId);
        const services = servicesByOperation.get(operationId) || [];
        services.push({
            service_id: Number(row.dataset.serviceId),
            vehicle_plate: row.dataset.servicePlate,
            technicians: panel.__technicianAssignments[row.dataset.serviceKey] || [],
            registered: row.dataset.serviceRegistered === '1',
        });
        servicesByOperation.set(operationId, services);
    });
    const hasMissingTechnicians = [...servicesByOperation.values()]
        .flat()
        .some((service) => !service.technicians.length);
    if (hasMissingTechnicians) {
        throw new Error('Asigna al menos un técnico a cada servicio seleccionado.');
    }

    const latitude = panel.querySelector('[data-latitude]').value;
    const longitude = panel.querySelector('[data-longitude]').value;
    const start = panel.querySelector('[data-start]').value;
    const end = panel.querySelector('[data-end]').value;
    const observation = panel.querySelector('[data-observation]').value.trim();
    const locationName = panel.querySelector('[data-location-search]').value.trim();

    if (latitude === '' || longitude === '' || !locationName) {
        throw new Error('Selecciona en el mapa o busca el lugar donde se realizará el servicio.');
    }
    if (!start || !end) {
        throw new Error('Completa la fecha y hora estimadas de inicio y fin.');
    }
    if (new Date(end) <= new Date(start)) {
        throw new Error('La fecha y hora de fin debe ser posterior al inicio.');
    }
    if (!observation) {
        throw new Error('El comentario es obligatoria.');
    }

    const makePayload = (operationId, services, mode) => ({
        mode,
        operation_id: operationId,
        services: services.map(({ registered, ...service }) => service),
        latitude: Number(latitude),
        longitude: Number(longitude),
        location_name: locationName,
        fechaHoraInicio: start,
        fechaHoraFin: end,
        observacion: observation,
    });

    return [...servicesByOperation.entries()].flatMap(([operationId, services]) => {
        const toRegister = services.filter((service) => !service.registered);
        const toReprogram = services.filter((service) => service.registered);
        if (panel.__mode === 'reprogram' && toRegister.length) {
            throw new Error('Solo se pueden reprogramar servicios que ya estén registrados.');
        }

        return [
            ...(toRegister.length ? [makePayload(operationId, toRegister)] : []),
            ...(toReprogram.length ? [makePayload(operationId, toReprogram, 'reprogram')] : []),
        ];
    });
};

const openAttendanceModal = async (operationIds, mode = 'attend') => {
    clearError();
    savedChanges = false;
    modal.querySelector('[data-attendance-heading]').textContent = mode === 'view'
        ? 'Ver proceso de gestión'
        : mode === 'reprogram'
            ? 'Reprogramar gestión'
            : 'Programar gestión';
    panelContainer.innerHTML = `
        <div class="attendance-loading" role="status" aria-live="polite">
            <span class="despacho-spinner" aria-hidden="true"></span>
            <span class="attendance-muted">Cargando datos de la gestión...</span>
        </div>`;
    modal.hidden = false;
    document.documentElement.classList.add('programaciones-attendance-modal-open');
    document.body.classList.add('programaciones-attendance-modal-open');

    try {
        const responses = await Promise.all(operationIds.map(async (id) => {
            const url = config.dataUrlTemplate.replace('__OPERATION_ID__', encodeURIComponent(id));
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            if (!response.ok) {
                throw new Error(await responseMessage(response));
            }
            return response.json();
        }));

        panelContainer.innerHTML = combinedPanel(responses, mode);
        const panel = panelContainer.querySelector('[data-attendance-panel]');
        panel.__mode = mode;
        panel.__operationsData = new Map(responses.map((data) => [Number(data.operation.id), data]));
        panel.__technicians = responses[0]?.technicians || [];
        panel.__technicianAssignments = {};
        panel.__selectedTechnicians = [];
        panel.__availability = null;
        if (mode !== 'view') {
            initializeMap(panel);
            window.requestAnimationFrame(() => {
                panel.__attendanceMap.invalidateSize();
            });
        }
    } catch (error) {
        panelContainer.innerHTML = '';
        showError(error.message || 'No se pudo cargar la información para programar.');
    }
};

const closeModal = () => {
    modal.hidden = true;
    document.documentElement.classList.remove('programaciones-attendance-modal-open');
    document.body.classList.remove('programaciones-attendance-modal-open');
    panelContainer.innerHTML = '';
    clearError();
    if (savedChanges) {
        savedChanges = false;
        window.location.reload();
    }
};

const clearUnsavedSelection = (panel, clearForm = false) => {
    panel.querySelectorAll('[data-service-select]').forEach((checkbox) => {
        checkbox.checked = false;
        checkbox.closest('[data-service-row]').querySelector('.attendance-service-card').classList.remove('is-selected');
    });
    panel.__technicianAssignments = {};
    panel.__selectedTechnicians = [];
    setTechnicianAssignmentTarget(panel);
    panel.querySelector('[data-observation]').value = '';
    if (clearForm) {
        panel.__referenceSelectionKey = '';
        panel.querySelector('[data-start]').value = '';
        panel.querySelector('[data-end]').value = '';
        panel.__clearMapLocation?.();
    }
    refreshTechnicianAvailability(panel);
};

const applyReprogramDefaults = (panel, row) => {
    const operationData = panel.__operationsData.get(Number(row.dataset.operationId));
    const assignment = operationData?.assignments.find((item) =>
        Number(item.service_id) === Number(row.dataset.serviceId)
        && String(item.plate).toLocaleUpperCase() === String(row.dataset.servicePlate).toLocaleUpperCase()
    );
    const schedule = assignment?.schedule;
    if (!assignment?.registered || !schedule) {
        return;
    }

    const selectedTechnicians = (assignment.technicians || [])
        .map((technician) => String(technician.dni))
        .filter(Boolean);
    panel.__selectedTechnicians = selectedTechnicians;
    panel.__technicianAssignments[row.dataset.serviceKey] = selectedTechnicians;
    panel.querySelector('[data-start]').value = String(schedule.start || '').replace(' ', 'T').slice(0, 16);
    panel.querySelector('[data-end]').value = String(schedule.end || '').replace(' ', 'T').slice(0, 16);
    panel.querySelector('[data-observation]').value = schedule.observation || '';
    panel.__setMapLocation?.(schedule.location, schedule.coordinates);
    setTechnicianAssignmentTarget(panel);
};

const refreshCombinedPanel = (panel) => {
    const operations = [...panel.__operationsData.values()];
    const assignments = operations.flatMap((data) => data.assignments.map((assignment) => ({
        ...assignment,
        operation_id: Number(data.operation.id),
        ticket_id: Number(data.operation.ticket),
        contact: data.operation.contact || {},
    })));
    const registered = operations.flatMap((data) => data.registered.map((record) => ({
        ...record,
        operation_id: Number(data.operation.id),
        ticket_id: Number(data.operation.ticket),
    })));

    panel.querySelector('[data-service-list]').innerHTML = renderServiceAssignments(assignments);
    panel.querySelector('[data-registered-table]').innerHTML = renderRegisteredTable(registered);
    panel.querySelector('[data-registered-count]').textContent =
        `${registered.length} registro${registered.length === 1 ? '' : 's'}`;
    panel.querySelector('.attendance-live-label').hidden = registered.length === 0;

    operations.forEach((data) => {
        const registeredCount = data.assignments.filter((assignment) => assignment.registered).length;
        const progress = panel.querySelector(`[data-operation-summary="${Number(data.operation.id)}"] [data-operation-progress]`);
        if (progress) {
            progress.textContent = `${registeredCount} de ${data.assignments.length} servicios registrados`;
        }
    });

    panel.querySelectorAll('[data-service-row]').forEach((row) => {
        const selected = Object.prototype.hasOwnProperty.call(panel.__technicianAssignments, row.dataset.serviceKey);
        const checkbox = row.querySelector('[data-service-select]');
        checkbox.checked = selected && !checkbox.disabled;
        row.querySelector('.attendance-service-card').classList.toggle('is-selected', checkbox.checked);
    });
    setTechnicianAssignmentTarget(panel);
    refreshTechnicianAvailability(panel);
};

const updateOperationListRow = (operationId, status) => {
    const rowCheckbox = [...document.querySelectorAll('.list-row-checkbox')]
        .find((checkbox) => Number(checkbox.value) === operationId);
    const actionMarker = document.querySelector(`[data-operation-actions="${operationId}"]`);
    const row = rowCheckbox?.closest('tr') || actionMarker?.closest('tr');
    const statusBadge = row?.querySelector('[data-operation-status]');
    const actions = row?.querySelector(`[data-operation-actions="${operationId}"]`);
    const statusDetails = {
        0: { label: 'Sin programar', background: '#fef3c7', color: '#b45309' },
        1: { label: 'Programado', background: '#dcfce7', color: '#166534' },
        2: { label: 'Finalizado', background: '#e0e7ff', color: '#3730a3' },
    }[String(status)];

    if (!row || !statusBadge || !actions || !statusDetails) {
        return;
    }

    statusBadge.textContent = statusDetails.label;
    statusBadge.dataset.operationStatus = String(status);
    statusBadge.style.backgroundColor = statusDetails.background;
    statusBadge.style.color = statusDetails.color;
    actions.innerHTML = String(status) === '2'
        ? `<button type="button" class="programaciones-operation-action" data-operation-view="${operationId}">Ver</button>`
        : `<button type="button" class="programaciones-operation-action" data-operation-attend="${operationId}">Atender</button>`;

    rowCheckbox.disabled = String(status) !== '0';
    if (rowCheckbox.disabled && rowCheckbox.checked) {
        rowCheckbox.checked = false;
        rowCheckbox.dispatchEvent(new Event('change', { bubbles: true }));
    }
};

const submitAttendance = async (panel, button) => {
    clearError();
    let payloads;
    try {
        payloads = collectPayload(panel);
    } catch (error) {
        showError(error.message);
        return;
    }

    button.disabled = true;
    button.textContent = 'Guardando...';
    const errors = [];
    const savedOperationIds = new Set();
    try {
        for (const payload of payloads) {
            try {
                const response = await fetch(config.storeUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': config.csrfToken,
                    },
                    body: JSON.stringify(payload),
                });
                if (!response.ok) {
                    throw new Error(await responseMessage(response));
                }

                const result = await response.json();
                const operationData = panel.__operationsData.get(payload.operation_id);
                operationData.assignments = result.assignments;
                operationData.registered = result.registered;
                updateOperationListRow(payload.operation_id, result.operation_status);
                payload.services.forEach((service) => {
                    delete panel.__technicianAssignments[assignmentKey(service, payload.operation_id)];
                });
                savedOperationIds.add(payload.operation_id);
                savedChanges = true;
            } catch (error) {
                errors.push(`Gestión #${panel.__operationsData.get(payload.operation_id)?.operation.ticket || payload.operation_id}: ${error.message}`);
            }
        }

        refreshCombinedPanel(panel);
        if (errors.length) {
            showError(`${savedOperationIds.size ? `Se guardaron cambios en ${savedOperationIds.size} gestión(es). ` : ''}${errors.join(' ')}`);
        } else {
            clearUnsavedSelection(panel);
            showSuccess(`Se guardaron correctamente los servicios seleccionados en ${savedOperationIds.size} gestión(es).`);
        }
    } catch (error) {
        showError(error.message || 'No se pudo guardar la programación.');
    } finally {
        button.disabled = false;
        button.textContent = panel.__mode === 'reprogram' ? 'Guardar reprogramación' : '＋ Registrar';
    }
};

const initBulkAttendButton = () => {
    const button = document.getElementById('programaciones-attend-selected');

    const updateVisibility = () => {
        if (!button) {
            return;
        }
        const selected = document.querySelectorAll('.list-row-checkbox:checked:not(:disabled)');
        const enabled = selected.length >= 2;
        button.classList.toggle('hidden', !enabled);
        button.disabled = !enabled;
        button.classList.toggle('cursor-not-allowed', !enabled);
        button.classList.toggle('opacity-70', !enabled);
        button.style.backgroundColor = '#a51f2d';
        button.style.borderColor = '#a51f2d';
        button.style.color = '#ffffff';
    };

    document.addEventListener('change', (event) => {
        if (event.target.matches('#list-select-all, .list-row-checkbox')) {
            updateVisibility();
        }
        if (event.target.matches('[data-start], [data-end]')) {
            refreshTechnicianAvailability(event.target.closest('[data-attendance-panel]'));
        }
        const checkbox = event.target.closest('[data-technician-value]');
        if (checkbox) {
            const picker = checkbox.closest('.attendance-tech-picker');
            checkbox.closest('.attendance-tech-option').classList.toggle('is-selected', checkbox.checked);
            updateTechnicianChips(picker);
            const panel = picker.closest('[data-attendance-panel]');
            syncSelectedTechnicians(panel);
            setTechnicianAssignmentTarget(panel);
        }
        if (event.target.matches('[data-service-select]')) {
            const row = event.target.closest('[data-service-row]');
            const panel = row.closest('[data-attendance-panel]');
            row.querySelector('.attendance-service-card').classList.toggle('is-selected', event.target.checked);
            if (event.target.checked) {
                if (selectedServiceRows(panel).length === 1) {
                    if (row.dataset.serviceRegistered === '1') {
                        applyReprogramDefaults(panel, row);
                    } else if (panel.__mode === 'attend') {
                        applyReferenceDefaults(panel);
                    }
                }
            } else {
                delete panel.__technicianAssignments[row.dataset.serviceKey];
                if (!selectedServiceRows(panel).length) {
                    panel.__selectedTechnicians = [];
                }
            }
            setTechnicianAssignmentTarget(panel);
            syncSelectedTechnicians(panel);
            refreshTechnicianAvailability(panel);
        }
    });

    document.addEventListener('click', (event) => {
        if (event.target.closest('[data-status-confirm-close], [data-status-confirm-no]')) {
            closeStatusConfirmation();
            return;
        }

        if (event.target.closest('[data-status-confirm-yes]')) {
            updateServiceStatus();
            return;
        }

        const statusButton = event.target.closest('[data-service-status]');
        if (statusButton) {
            openStatusConfirmation(statusButton);
            return;
        }

        const viewButton = event.target.closest('[data-operation-view]');
        if (viewButton) {
            openAttendanceModal([viewButton.dataset.operationView], 'view');
            return;
        }

        const attendButton = event.target.closest('[data-operation-attend]');
        if (attendButton) {
            openAttendanceModal([attendButton.dataset.operationAttend], 'attend');
            return;
        }

        const reprogramButton = event.target.closest('[data-operation-reprogram]');
        if (reprogramButton) {
            openAttendanceModal([reprogramButton.dataset.operationReprogram], 'reprogram');
            return;
        }

        if (event.target.closest('[data-attendance-close]')) {
            closeModal();
            return;
        }

        if (event.target.closest('[data-tech-input]')) {
            const picker = event.target.closest('.attendance-tech-picker');
            if (!picker.classList.contains('is-disabled')) {
                picker.querySelector('[data-tech-options]').hidden = false;
            }
        } else if (!event.target.closest('.attendance-tech-picker')) {
            modal.querySelectorAll('[data-tech-options]').forEach((options) => {
                options.hidden = true;
            });
        }

        const detailToggle = event.target.closest('[data-service-expand]');
        if (detailToggle) {
            const entry = detailToggle.closest('[data-service-row]');
            const details = entry.querySelector('[data-service-details]');
            details.hidden = !details.hidden;
            detailToggle.setAttribute('aria-expanded', String(!details.hidden));
            detailToggle.classList.toggle('is-open', !details.hidden);
            entry.querySelector('.attendance-service-card').classList.toggle('is-expanded', !details.hidden);
            return;
        }

        const removeTechnician = event.target.closest('[data-tech-remove]');
        if (removeTechnician) {
            const panel = removeTechnician.closest('[data-attendance-panel]');
            const picker = removeTechnician.closest('.attendance-tech-picker');
            const checkbox = [...picker.querySelectorAll('[data-technician-value]')]
                .find((item) => item.dataset.technicianValue === removeTechnician.dataset.techRemove);
            if (checkbox) {
                checkbox.checked = false;
                updateTechnicianChips(picker);
                syncSelectedTechnicians(panel);
                setTechnicianAssignmentTarget(panel);
            }
            return;
        }

        const clearButton = event.target.closest('[data-attendance-clear]');
        if (clearButton) {
            clearUnsavedSelection(clearButton.closest('[data-attendance-panel]'), true);
            clearError();
            return;
        }

        const registerButton = event.target.closest('[data-attendance-register]');
        if (registerButton) {
            submitAttendance(registerButton.closest('[data-attendance-panel]'), registerButton);
            return;
        }

        if (event.target.closest('#programaciones-attend-selected')) {
            const operationIds = [...new Set([...document.querySelectorAll('.list-row-checkbox:checked:not(:disabled)')]
                .map((checkbox) => checkbox.value))];
            if (operationIds.length >= 2) {
                openAttendanceModal(operationIds);
            }
        }
    });

    document.addEventListener('input', (event) => {
        if (!event.target.matches('[data-technician-search]')) {
            return;
        }
        const term = event.target.value.trim().toLocaleLowerCase();
        event.target.closest('.attendance-tech-picker').querySelectorAll('.attendance-tech-option').forEach((option) => {
            option.hidden = !option.textContent.toLocaleLowerCase().includes(term);
        });
    });

    updateVisibility();
};

const init = () => {
    if (!config) {
        throw new Error('Falta la configuración de programación de Operaciones.');
    }
    createModal();
    initBulkAttendButton();

    const openRequestedReprogram = () => {
        const url = new URL(window.location.href);
        const reprogramOperationId = url.searchParams.get('reprogram');
        if (!reprogramOperationId || !/^\d+$/.test(reprogramOperationId)) {
            return;
        }

        url.searchParams.delete('reprogram');
        window.history.replaceState(window.history.state, '', `${url.pathname}${url.search}${url.hash}`);
        window.requestAnimationFrame(() => {
            window.requestAnimationFrame(() => {
                openAttendanceModal([reprogramOperationId], 'reprogram');
            });
        });
    };

    const url = new URL(window.location.href);
    if (url.searchParams.has('reprogram')) {
        if (document.readyState === 'complete') {
            openRequestedReprogram();
        } else {
            window.addEventListener('load', openRequestedReprogram, { once: true });
        }
    }
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init, { once: true });
} else {
    init();
}
