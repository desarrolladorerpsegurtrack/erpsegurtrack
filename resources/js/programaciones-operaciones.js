import '../css/programaciones-operaciones.css';
import '../tailwise/css/vendors/leaflet.css';
import '../tailwise/js/vendors/leaflet-map.js';
import { copyTextToClipboard, formatWhatsAppMessage } from './programaciones-copy.js';

const config = window.programacionesAttendanceConfig;
const limaCenter = [-12.0464, -77.0428];
const geocodeCache = new Map();
let lastGeocodeRequestAt = 0;
let modal;
let panelContainer;
let errorContainer;
let deleteConfirmation;
let deleteConfirmationMessage;
let pendingDeletionButton = null;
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
        </div>
        <div class="attendance-delete-confirmation" data-delete-confirmation hidden>
            <section class="attendance-delete-confirmation-dialog" role="dialog" aria-modal="true"
                aria-labelledby="attendance-delete-confirmation-title">
                <h2 id="attendance-delete-confirmation-title">Confirmar eliminación</h2>
                <p data-delete-confirmation-message></p>
                <div class="attendance-delete-confirmation-actions">
                    <button type="button" class="attendance-button" data-delete-confirm-cancel>Cancelar</button>
                    <button type="button" class="attendance-button attendance-button--primary"
                        data-delete-confirm-accept>Eliminar</button>
                </div>
            </section>
        </div>`;
    document.body.appendChild(modal);
    panelContainer = modal.querySelector('[data-attendance-panels]');
    errorContainer = modal.querySelector('[data-attendance-error]');
    deleteConfirmation = modal.querySelector('[data-delete-confirmation]');
    deleteConfirmationMessage = modal.querySelector('[data-delete-confirmation-message]');
};

const assignmentKey = (assignment, operationId = assignment.operation_id) => {
    const identity = assignment.assignment_key
        ? `assignment|${assignment.assignment_key}`
        : `${Number(assignment.service_id)}|${String(assignment.plate).toLocaleUpperCase()}`;

    return `${Number(operationId)}|${identity}`;
};

const matchesServiceAssignment = (item, assignmentKeyValue, serviceId, plate) => assignmentKeyValue !== ''
    ? item.assignment_key === assignmentKeyValue
    : Number(item.service_id) === serviceId
        && String(item.plate || '').toLocaleUpperCase() === plate;

const registeredRecordsForOperation = (data) => {
    const legacyAssignments = new Map();
    const keyedAssignments = new Set(data.registered
        .map((record) => record.assignment_key)
        .filter(Boolean));
    data.assignments.filter((assignment) =>
        assignment.registered && !keyedAssignments.has(assignment.assignment_key)
    ).forEach((assignment) => {
        const key = `${Number(assignment.service_id)}|${String(assignment.plate || '').toLocaleUpperCase()}`;
        const candidates = legacyAssignments.get(key) || [];
        candidates.push(assignment);
        legacyAssignments.set(key, candidates);
    });

    return data.registered.map((record) => {
        const assignment = record.assignment_key
            ? data.assignments.find((item) => item.assignment_key === record.assignment_key)
            : legacyAssignments.get(
                `${Number(record.service_id)}|${String(record.plate || '').toLocaleUpperCase()}`
            )?.shift();

        return {
            ...record,
            operation_id: Number(data.operation.id),
            ticket_id: Number(data.operation.ticket),
            assignment: assignment || null,
        };
    });
};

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

const serviceDetails = (assignment, isVisible = false) => {
    const components = assignment.components || [];
    const contact = assignment.contact || {};
    const sensors = components.filter((device) => device.category === 'sensor');
    const accessories = components.filter((device) => device.category === 'accesorio');
    const componentRows = (label, items) => items.map((device) => `
        <div class="attendance-component-row">
            <div><span>${label}</span><strong>${escapeHtml(device.product || label)}</strong></div>
            <div><span>IMEI</span><strong>${escapeHtml(device.identifier || '-')}</strong></div>
        </div>`).join('');

    return `
        <div class="attendance-service-details" data-service-details ${isVisible ? '' : 'hidden'}>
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
                <div><span>Inicio sugerido</span><strong>${escapeHtml(assignment.suggested_schedule?.start || '-')}</strong></div>
                <div><span>Fin sugerido</span><strong>${escapeHtml(assignment.suggested_schedule?.end || '-')}</strong></div>
                <div><span>Ubicación sugerida</span><strong>${escapeHtml(assignment.suggested_schedule?.location || '-')}</strong></div>
            </div>
            ${sensors.length || accessories.length ? `
                <div class="attendance-components-list">
                    ${componentRows('Sensor', sensors)}
                    ${componentRows('Accesorio', accessories)}
                </div>` : ''}
        </div>`;
};

const isServiceAssignmentSelectable = (assignment, mode) => {
    const registered = Boolean(assignment.registered);
    const excluded = assignment.schedule?.status === 'Excluido';
    const finalized = assignment.schedule?.status === 'Finalizado';

    return mode !== 'view'
        && !excluded
        && !(registered && finalized)
        && !(mode === 'reprogram' && !registered);
};

const serviceAssignmentStatus = (assignment) => assignment.schedule?.status
    || (assignment.registered ? 'Ya registrado' : 'Pendiente');

const serviceAssignmentStatusClass = (status) => ({
    Finalizado: 'attendance-status--done',
    Programado: 'attendance-status--scheduled',
    'En proceso': 'attendance-status--in-progress',
    Excluido: 'attendance-status--excluded',
    Pendiente: 'attendance-status--pending',
    'Ya registrado': 'attendance-status--done',
}[status] || 'attendance-status--pending');

const serviceAssignmentStatusKey = (status) => ({
    Finalizado: 'finalized',
    Programado: 'scheduled',
    'En proceso': 'in-progress',
    Excluido: 'excluded',
    Pendiente: 'pending',
    'Ya registrado': 'registered',
}[status] || 'pending');

const serviceGroupKey = (assignment) =>
    String(assignment.service_name || '').trim().toLocaleLowerCase();

const serviceDetailsKey = (assignment) => {
    const contact = assignment.contact || {};
    const components = (assignment.components || [])
        .filter((device) => ['sensor', 'accesorio'].includes(device.category))
        .map((device) => [device.category, device.product || '', device.identifier || '']);
    const suggestedSchedule = assignment.suggested_schedule || {};

    return JSON.stringify([
        assignment.equipment || '',
        assignment.imei || '',
        assignment.phone_number || '',
        assignment.operator || '',
        assignment.vehicle_brand || '',
        assignment.vehicle_model || '',
        contact.name || '',
        contact.phone || '',
        contact.type || '',
        suggestedSchedule.start || '',
        suggestedSchedule.end || '',
        suggestedSchedule.location || '',
        components,
    ]);
};

const renderServiceAssignment = (assignment, mode, index = 0, groupSize = 1, showDetails = true) => {
    const registered = Boolean(assignment.registered);
    const grouped = groupSize > 1;
    const plate = assignment.plate;
    const ticketId = assignment.ticket_id;
    const key = assignmentKey(assignment, assignment.operation_id);
    const technicians = (assignment.technicians || []).map((technician) => technician.name).join(', ');
    const statusLabel = serviceAssignmentStatus(assignment);
    const statusClass = serviceAssignmentStatusClass(statusLabel);
    const statusKey = serviceAssignmentStatusKey(statusLabel);

    return `
        <div class="attendance-service-entry ${grouped ? 'attendance-service-group-item' : ''}"
            data-service-status="${statusKey}"
            data-service-row data-service-key="${escapeHtml(key)}"
            data-operation-id="${Number(assignment.operation_id)}" data-ticket-id="${Number(ticketId)}"
            data-service-id="${Number(assignment.service_id)}" data-service-plate="${escapeHtml(plate)}"
            data-assignment-key="${escapeHtml(assignment.assignment_key || '')}"
            data-suggested-start="${escapeHtml(assignment.suggested_schedule?.start || '')}"
            data-suggested-end="${escapeHtml(assignment.suggested_schedule?.end || '')}"
            data-suggested-location="${escapeHtml(assignment.suggested_schedule?.location || '')}"
            data-suggested-coordinates="${escapeHtml(assignment.suggested_schedule?.coordinates || '')}"
            data-service-registered="${registered ? '1' : '0'}">
            <div class="attendance-service-card ${registered ? 'is-registered' : ''} ${grouped ? 'attendance-service-card--group-child' : ''}">
                <label class="attendance-service-select">
                    <input type="checkbox" data-service-select
                        ${isServiceAssignmentSelectable(assignment, mode) ? '' : 'disabled'}>
                    <span class="attendance-service-checkmark" aria-hidden="true"></span>
                </label>
                <div class="attendance-service-summary">
                    <strong>${grouped ? `${index + 1}. ${escapeHtml(assignment.service_name)}` : escapeHtml(plate)}</strong>
                    ${grouped ? '' : `<span class="attendance-heading-badge attendance-heading-badge--id">ID #${Number(ticketId)}</span>`}
                    <span class="attendance-status ${statusClass}">${statusLabel}</span>
                    ${grouped ? '' : `<span data-service-name>${escapeHtml(assignment.service_name)}</span>`}
                    ${registered && grouped ? `<span class="attendance-service-child-technician"><strong>Técnicos:</strong> ${escapeHtml(technicians || 'Sin técnico registrado')}</span>` : ''}
                </div>
                ${showDetails ? `<button type="button" class="attendance-service-expand" data-service-expand aria-expanded="false"
                    aria-label="Ver más información de ${grouped ? `la asignación ${index + 1}` : 'este servicio'}">
                    <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8"
                        stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="m5 7.5 5 5 5-5"></path>
                    </svg>
                </button>` : ''}
            </div>
            ${showDetails ? serviceDetails(assignment) : ''}
            ${registered && !grouped ? `<div class="attendance-service-technicians"><strong>Técnicos:</strong><span>${escapeHtml(technicians || 'Sin técnico registrado')}</span></div>` : ''}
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

    return [...groups.values()].map(({ plate, ticketId, services }) => {
        const serviceGroups = new Map();
        services.forEach((assignment) => {
            const serviceKey = serviceGroupKey(assignment);
            if (!serviceGroups.has(serviceKey)) {
                serviceGroups.set(serviceKey, []);
            }
            serviceGroups.get(serviceKey).push(assignment);
        });

        return `
            <article class="attendance-plate-card">
                ${[...serviceGroups.values()].map((serviceAssignments) => {
                    if (serviceAssignments.length === 1) {
                        return renderServiceAssignment(serviceAssignments[0], mode);
                    }

                    const selectableCount = serviceAssignments.filter((assignment) =>
                        isServiceAssignmentSelectable(assignment, mode)
                    ).length;
                    const groupLabel = `${serviceAssignments.length} asignaciones`;
                    const statusCounts = [...serviceAssignments.reduce((counts, assignment) => {
                        const status = serviceAssignmentStatus(assignment);
                        counts.set(status, (counts.get(status) || 0) + 1);
                        return counts;
                    }, new Map())];
                    const groupStatusKey = statusCounts.length === 1
                        ? serviceAssignmentStatusKey(statusCounts[0][0])
                        : 'mixed';
                    const technicianSets = serviceAssignments.map((assignment) =>
                        (assignment.technicians || [])
                            .map((technician) => String(technician.dni || technician.name || ''))
                            .sort()
                            .join('|')
                    );
                    const sameTechnicians = technicianSets.every((set) => set === technicianSets[0]);
                    const registeredAssignment = serviceAssignments.find((assignment) => assignment.registered);
                    const groupTechnicians = sameTechnicians
                        ? (registeredAssignment?.technicians || [])
                            .map((technician) => technician.name)
                            .join(', ') || 'Sin técnico registrado'
                        : 'Ver técnicos por asignación';
                    const sharedDetails = serviceAssignments.every((assignment) =>
                        serviceDetailsKey(assignment) === serviceDetailsKey(serviceAssignments[0])
                    );
                    return `
                        <section class="attendance-service-group" data-service-group
                            data-service-status="${groupStatusKey}">
                            <div class="attendance-service-card attendance-service-group-card"
                                data-service-status="${groupStatusKey}">
                                <label class="attendance-service-select">
                                    <input type="checkbox" data-service-group-select
                                        aria-label="Seleccionar todas las ${groupLabel} de ${escapeHtml(plate)}"
                                        ${selectableCount ? '' : 'disabled'}>
                                    <span class="attendance-service-checkmark" aria-hidden="true"></span>
                                </label>
                                <div class="attendance-service-summary">
                                    <strong>${escapeHtml(plate)}</strong>
                                    <span class="attendance-heading-badge attendance-heading-badge--id">ID #${Number(ticketId)}</span>
                                    <span class="attendance-service-group-status">
                                        ${statusCounts.map(([status, count]) => `
                                            <span class="attendance-status ${serviceAssignmentStatusClass(status)}">${count} ${escapeHtml(status)}</span>
                                        `).join('')}
                                    </span>
                                    <span class="attendance-service-group-name" title="${escapeHtml(serviceAssignments[0].service_name)}">${escapeHtml(serviceAssignments[0].service_name)}</span>
                                </div>
                                <button type="button" class="attendance-service-expand attendance-service-group-expand"
                                    data-service-group-expand aria-expanded="false"
                                    aria-label="Mostrar las ${groupLabel}">
                                    <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8"
                                        stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="m5 7.5 5 5 5-5"></path>
                                    </svg>
                                </button>
                            </div>
                            ${registeredAssignment
        ? `<div class="attendance-service-technicians"><strong>Técnicos:</strong><span>${escapeHtml(groupTechnicians)}</span></div>`
        : ''}
                            <div class="attendance-service-group-items" data-service-group-items hidden>
                                ${sharedDetails ? serviceDetails(serviceAssignments[0], true) : ''}
                                ${serviceAssignments.map((assignment, index) =>
            renderServiceAssignment(
                assignment,
                mode,
                index,
                serviceAssignments.length,
                !sharedDetails
            )
                                ).join('')}
                            </div>
                        </section>`;
                }).join('')}
            </article>`;
    }).join('');
};

const registeredRecordGroupKey = (record) => {
    const assignment = record.assignment || {};
    const technicians = (record.technicians || [])
        .map((technician) => [String(technician.dni || ''), String(technician.name || '')])
        .sort((left, right) => left.join('|').localeCompare(right.join('|')));

    return JSON.stringify([
        Number(record.operation_id),
        Number(record.ticket_id),
        String(record.plate || '').toLocaleUpperCase(),
        Number(record.service_id),
        String(record.service_name || '').trim().toLocaleLowerCase(),
        String(record.start || ''),
        String(record.end || ''),
        String(record.location || ''),
        String(record.coordinates || ''),
        String(record.observation || ''),
        technicians,
        assignment.equipment || '',
        assignment.imei || '',
        assignment.phone_number || '',
        assignment.operator || '',
        assignment.vehicle_brand || '',
        assignment.vehicle_model || '',
        assignment.devices || [],
        assignment.components || [],
        assignment.contact || {},
    ]);
};

const registeredRecordStatusClass = (record) => record.status_code === '3'
    ? 'attendance-status--excluded'
    : (record.status_code === '2'
        ? 'attendance-status--done'
        : (record.status_code === '0' ? 'attendance-status--scheduled' : 'attendance-status--in-progress'));

const registeredRecordStatusKey = (record) => record.status_code === '3'
    ? 'excluded'
    : (record.status_code === '2'
        ? 'finalized'
        : (record.status_code === '0' ? 'scheduled' : 'in-progress'));

const renderRegisteredRecordRow = (record, index, group = null) => {
    const rowMode = group?.mode || 'view';
    const isGroupChild = Boolean(group?.id);
    const isEditable = ['0', '1'].includes(String(record.status_code));
    const canReprogram = rowMode !== 'view' && config.canAttendOperations && isEditable;
    const canDelete = rowMode !== 'view' && config.canDeleteServiceSchedule && isEditable;
    const actionsMenuId = `registered-actions-${Number(record.operation_id)}-${index}`;
    const actions = canReprogram || canDelete
        ? `<div class="attendance-record-actions" data-registered-actions>
            <button type="button" class="attendance-record-actions-toggle"
                aria-label="Acciones de programación" aria-haspopup="true" aria-expanded="false"
                aria-controls="${actionsMenuId}" data-registered-actions-toggle>
                <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <circle cx="10" cy="4" r="1.5"></circle>
                    <circle cx="10" cy="10" r="1.5"></circle>
                    <circle cx="10" cy="16" r="1.5"></circle>
                </svg>
            </button>
            <div class="attendance-record-actions-menu" id="${actionsMenuId}"
                data-registered-actions-menu hidden>
                ${canReprogram ? `<button type="button" data-registered-edit
                    data-operation-id="${Number(record.operation_id || 0)}"
                    data-service-id="${Number(record.service_id || 0)}"
                    data-assignment-key="${escapeHtml(record.assignment_key || '')}"
                    data-plate="${escapeHtml(record.plate)}"
                    data-service-name="${escapeHtml(record.service_name)}">Editar</button>` : ''}
                ${canDelete ? `<button type="button" class="is-danger" data-registered-delete
                    data-operation-id="${Number(record.operation_id || 0)}"
                    data-service-id="${Number(record.service_id || 0)}"
                    data-assignment-key="${escapeHtml(record.assignment_key || '')}"
                    data-plate="${escapeHtml(record.plate)}"
                    data-service-name="${escapeHtml(record.service_name)}">Eliminar</button>` : ''}
            </div>
        </div>`
        : '<span class="attendance-muted">-</span>';
    const statusKey = registeredRecordStatusKey(record);
    const groupAttributes = isGroupChild
        ? `class="attendance-registered-group-child" data-service-status="${statusKey}" data-registered-group-child="${escapeHtml(group.id)}" hidden`
        : `data-service-status="${statusKey}"`;
    const groupLabel = isGroupChild
        ? `<small class="attendance-registered-group-label">Detalle ${group.index + 1} de ${group.count}</small>`
        : '';

    return `
        <tr ${groupAttributes}>
            <td>#${Number(record.ticket_id || 0)}</td>
            <td>${escapeHtml(record.plate)}</td>
            <td class="attendance-record-actions-cell">${actions}</td>
            <td>${escapeHtml(record.service_name)}${groupLabel}</td>
            <td>${escapeHtml((record.technicians || []).map((technician) => technician.name).join(', '))}</td>
            <td>${escapeHtml(record.start || '-')}</td>
            <td>${escapeHtml(record.end || '-')}</td>
            <td><span class="attendance-status ${registeredRecordStatusClass(record)}">${escapeHtml(record.status)}</span></td>
            <td><button type="button" class="attendance-button attendance-button--copy" data-registered-copy
                data-operation-id="${Number(record.operation_id || 0)}"
                data-service-id="${Number(record.service_id || 0)}"
                data-assignment-key="${escapeHtml(record.assignment_key || '')}"
                data-plate="${escapeHtml(record.plate)}">Copiar</button></td>
            <td>${escapeHtml(record.location || '-')}</td>
            <td>${escapeHtml(record.observation || '-')}</td>
        </tr>`;
};

const renderRegisteredGroupRow = (entries, id) => {
    const record = entries[0].record;
    const statusCounts = new Map();
    entries.forEach(({ record: groupedRecord }) => {
        const statusCode = String(groupedRecord.status_code || '');
        const state = statusCounts.get(statusCode) || { record: groupedRecord, count: 0 };
        state.count += 1;
        statusCounts.set(statusCode, state);
    });

    return `
    <tr class="attendance-registered-group-row" data-service-status="mixed">
        <td>#${Number(record.ticket_id || 0)}</td>
        <td>${escapeHtml(record.plate)}</td>
        <td class="attendance-record-actions-cell">
            <button type="button" class="attendance-registered-group-toggle"
                data-registered-group-toggle="${escapeHtml(id)}" aria-expanded="false"
                aria-label="Mostrar ${entries.length} detalles individuales">
                <span>${entries.length} iguales</span>
                <svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8"
                    stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="m5 7.5 5 5 5-5"></path>
                </svg>
            </button>
        </td>
        <td>${escapeHtml(record.service_name)}</td>
        <td>${escapeHtml((record.technicians || []).map((technician) => technician.name).join(', '))}</td>
        <td>${escapeHtml(record.start || '-')}</td>
        <td>${escapeHtml(record.end || '-')}</td>
        <td><div class="attendance-registered-group-status">
            ${[...statusCounts.values()].map(({ record: statusRecord, count }) => `
                <span class="attendance-status ${registeredRecordStatusClass(statusRecord)}">${count} ${escapeHtml(statusRecord.status)}</span>
            `).join('')}
        </div></td>
        <td><button type="button" class="attendance-button attendance-button--copy" data-registered-copy
            data-operation-id="${Number(record.operation_id || 0)}"
            data-service-id="${Number(record.service_id || 0)}"
            data-assignment-key="${escapeHtml(record.assignment_key || '')}"
            data-plate="${escapeHtml(record.plate)}">Copiar</button></td>
        <td>${escapeHtml(record.location || '-')}</td>
        <td>${escapeHtml(record.observation || '-')}</td>
    </tr>`;
};

const renderRegisteredTable = (records, mode = 'view') => {
    const groups = new Map();
    const statusOrder = { 2: 0, 0: 1, 1: 2, 3: 3 };
    records.map((record, index) => ({ record, index }))
        .sort((left, right) => {
            const leftOrder = statusOrder[String(left.record.status_code)] ?? 4;
            const rightOrder = statusOrder[String(right.record.status_code)] ?? 4;
            return leftOrder - rightOrder
                || String(left.record.start || '').localeCompare(String(right.record.start || ''));
        })
        .forEach(({ record, index }) => {
            const key = registeredRecordGroupKey(record);
            const entries = groups.get(key) || [];
            entries.push({ record, index });
            groups.set(key, entries);
        });

    let groupIndex = 0;
    const rows = [...groups.values()].map((entries) => {
        if (entries.length === 1) {
            return renderRegisteredRecordRow(entries[0].record, entries[0].index, { mode });
        }

        const groupId = `registered-group-${Number(entries[0].record.operation_id)}-${groupIndex++}`;
        return [
            renderRegisteredGroupRow(entries, groupId),
            ...entries.map(({ record, index }, childIndex) => renderRegisteredRecordRow(record, index, {
                id: groupId,
                index: childIndex,
                count: entries.length,
                mode,
            })),
        ].join('');
    }).join('');

    return `
        <div class="attendance-registered-scroll">
            <table class="attendance-table attendance-table--registered">
                <thead><tr><th>Gestión</th><th>Placa</th><th>Acciones</th><th>Servicio</th><th>Técnicos</th><th>Inicio</th><th>Fin</th><th>Estado</th><th>Copiar</th><th>Lugar</th><th>Comentario</th></tr></thead>
                <tbody>${rows || '<tr><td colspan="11" class="attendance-empty">Aún no hay servicios registrados.</td></tr>'}</tbody>
            </table>
        </div>`;
};

const copyRegisteredRecord = async (button) => {
    const panel = button.closest('[data-attendance-panel]');
    const operation = panel.__operationsData.get(Number(button.dataset.operationId));
    if (!operation) {
        showError('No se encontró la gestión para copiar sus datos.');
        return;
    }

    const serviceId = Number(button.dataset.serviceId);
    const plate = String(button.dataset.plate || '').toLocaleUpperCase();
    const assignmentKeyValue = String(button.dataset.assignmentKey || '');
    const record = operation.registered.find((item) =>
        matchesServiceAssignment(item, assignmentKeyValue, serviceId, plate)
    );
    const assignment = operation.assignments.find((item) =>
        matchesServiceAssignment(item, assignmentKeyValue, serviceId, plate)
    );
    if (!record || !assignment) {
        showError('No se encontró la información completa del servicio para copiar.');
        return;
    }

    const companies = Array.isArray(operation.operation.companies) ? operation.operation.companies : [];
    const details = {
        company: companies.map((company) => company.name).filter(Boolean).join(', ') || operation.operation.client,
        companies,
        contactName: operation.operation.contact?.name || '',
        contactPhone: operation.operation.contact?.phone || '',
        contactType: operation.operation.contact?.type || '',
        plate: record.plate,
        vehicleBrand: assignment.vehicle_brand || '',
        vehicleModel: assignment.vehicle_model || '',
        ticket: operation.operation.ticket,
        service: record.service_name || assignment.service_name,
        equipment: assignment.equipment,
        imei: assignment.imei,
        phoneNumber: assignment.phone_number,
        operator: assignment.operator,
        technician: (record.technicians || []).map((technician) => technician.name).join(', '),
        components: assignment.components,
        startDateTime: record.start,
        endDateTime: record.end,
        location: record.location,
        coordinates: record.coordinates,
        observation: record.observation,
    };
    const message = formatWhatsAppMessage(details, { start: record.start, end: record.end });
    const copied = await copyTextToClipboard(message, 'No se pudo copiar el detalle de la programación:');
    if (!copied) {
        return;
    }

    button.textContent = '¡Copiado!';
    window.setTimeout(() => {
        if (button.isConnected) {
            button.textContent = 'Copiar';
        }
    }, 1800);
};

const combinedPanel = (operations, mode) => {
    const sourceComments = mode === 'attend'
        ? operations.map((data) => {
            const comment = String(data.operation.source_view_comment || '').trim();
            if (!comment) return '';

            return `
                <div class="attendance-source-comment">
                    <strong>Comentario de ${escapeHtml(data.operation.source_view_author_name || 'Usuario no identificado')}</strong>
                    <p>${escapeHtml(comment)}</p>
                </div>`;
        }).join('')
        : '';
    const assignments = operations.flatMap((data) => data.assignments.map((assignment) => ({
        ...assignment,
        operation_id: Number(data.operation.id),
        ticket_id: Number(data.operation.ticket),
        contact: assignment.contact || data.operation.contact || {},
    })));
    const registered = operations.flatMap(registeredRecordsForOperation);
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
                    ${sourceComments ? `<section class="attendance-source-comments" aria-label="Comentario de la persona que registró la vista">${sourceComments}</section>` : ''}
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
                <div data-registered-table>${renderRegisteredTable(registered, mode)}</div>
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

    const selectPlace = async (place) => {
        window.clearTimeout(searchTimer);
        searchAbortController?.abort();
        const selectionToken = ++searchToken;
        const address = String(place.display_name || '').slice(0, 200);
        locationInput.value = address;
        setCoordinates(place.lat, place.lon);
        map.setView([Number(place.lat), Number(place.lon)], 16);
        resultsElement.hidden = true;
        if (place.needs_reverse !== true) {
            messageElement.textContent = 'Dirección y coordenadas listas para guardar.';
            return;
        }

        messageElement.textContent = 'Buscando el nombre de la ubicación...';
        const query = new URLSearchParams({ lat: String(place.lat), lon: String(place.lon) });
        try {
            const reversePlace = await requestGeocoder(
                `${config.locationReverseUrl}?${query.toString()}`,
                `reverse:${Number(place.lat).toFixed(5)},${Number(place.lon).toFixed(5)}`
            );
            if (selectionToken !== searchToken) {
                return;
            }
            if (reversePlace.display_name) {
                locationInput.value = String(reversePlace.display_name).slice(0, 200);
                messageElement.textContent = 'Nombre del lugar y coordenadas listos para guardar.';
            } else {
                messageElement.textContent = 'Ubicación encontrada; no se pudo obtener el nombre del lugar.';
            }
        } catch (error) {
            if (selectionToken === searchToken) {
                messageElement.textContent = error.message || 'Ubicación encontrada; no se pudo obtener el nombre del lugar.';
            }
        }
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

const updateServiceGroupSelections = (panel) => {
    panel.querySelectorAll('[data-service-group]').forEach((group) => {
        const groupCheckbox = group.querySelector('[data-service-group-select]');
        if (!groupCheckbox) {
            return;
        }

        const selectable = [...group.querySelectorAll('[data-service-select]')]
            .filter((checkbox) => !checkbox.disabled);
        const selectedCount = selectable.filter((checkbox) => checkbox.checked).length;
        groupCheckbox.disabled = selectable.length === 0;
        groupCheckbox.checked = selectable.length > 0 && selectedCount === selectable.length;
        groupCheckbox.indeterminate = selectedCount > 0 && selectedCount < selectable.length;
        groupCheckbox.setAttribute('aria-checked', groupCheckbox.indeterminate
            ? 'mixed'
            : String(groupCheckbox.checked));
        group.classList.toggle('has-selected-assignments', selectedCount > 0);
        groupCheckbox.closest('.attendance-service-group-card')
            .classList.toggle('is-selected', selectedCount > 0);
        group.dataset.selectedAssignments = String(selectedCount);
        group.dataset.selectableAssignments = String(selectable.length);
    });
};

const normalizeDateTimeLocal = (value) => String(value || '').replace(' ', 'T').slice(0, 16);

const applyReferenceDefaults = (panel) => {
    const selectedRows = selectedServiceRows(panel);
    const operationIds = [...new Set(selectedRows.map((row) => Number(row.dataset.operationId)))].sort();
    const selectionKey = selectedRows.map((row) => row.dataset.serviceKey).sort().join(',');
    if (selectionKey === panel.__referenceSelectionKey) {
        return;
    }
    panel.__referenceSelectionKey = selectionKey;
    const message = panel.querySelector('[data-location-message]');
    message.textContent = 'Escribe una dirección para ver sugerencias o selecciona un punto del mapa.';

    if (!operationIds.length) {
        panel.querySelector('[data-start]').value = '';
        panel.querySelector('[data-end]').value = '';
        panel.__clearMapLocation?.();
        return;
    }

    const suggestions = selectedRows.map((row) => {
        const [latitude = '', longitude = ''] = String(row.dataset.suggestedCoordinates || '')
            .split(',')
            .map((value) => value.trim());
        return {
            start: row.dataset.suggestedStart || '',
            end: row.dataset.suggestedEnd || '',
            location: row.dataset.suggestedLocation || '',
            latitude,
            longitude,
        };
    });
    const sharedValue = (key) => {
        const values = suggestions.map((suggestion) => String(suggestion[key] || '').trim());
        return values.length && values.every((value) => value !== '' && value === values[0]) ? values[0] : '';
    };
    const start = sharedValue('start');
    const end = sharedValue('end');
    const location = sharedValue('location');
    const latitude = sharedValue('latitude');
    const longitude = sharedValue('longitude');
    const hasConflictingReference = ['start', 'end', 'location', 'latitude', 'longitude'].some((key) => {
        const values = suggestions.map((suggestion) => String(suggestion[key] || '').trim());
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
        message.textContent = 'Los vehículos seleccionados tienen datos particulares distintos. Selecciónalos por separado para respetar sus fechas y ubicaciones.';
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
            assignment_key: row.dataset.assignmentKey || '',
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
    updateServiceGroupSelections(panel);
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
        matchesServiceAssignment(
            item,
            row.dataset.assignmentKey || '',
            Number(row.dataset.serviceId),
            String(row.dataset.servicePlate).toLocaleUpperCase()
        )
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

const applyReprogramDefaultsForRows = (panel, rows) => {
    const assignments = rows.map((row) => {
        const operationData = panel.__operationsData.get(Number(row.dataset.operationId));
        return operationData?.assignments.find((item) =>
            matchesServiceAssignment(
                item,
                row.dataset.assignmentKey || '',
                Number(row.dataset.serviceId),
                String(row.dataset.servicePlate).toLocaleUpperCase()
            )
        );
    }).filter((assignment) => assignment?.registered && assignment.schedule);

    if (!assignments.length) {
        return;
    }

    const firstSchedule = assignments[0].schedule;
    const sameSchedule = assignments.every((assignment) =>
        ['start', 'end', 'location', 'coordinates', 'observation']
            .every((key) => String(assignment.schedule[key] || '') === String(firstSchedule[key] || ''))
    );
    if (!sameSchedule) {
        return;
    }

    const technicianIds = (assignments[0].technicians || [])
        .map((technician) => String(technician.dni))
        .filter(Boolean)
        .sort();
    const sameTechnicians = assignments.every((assignment) =>
        (assignment.technicians || [])
            .map((technician) => String(technician.dni))
            .filter(Boolean)
            .sort()
            .join('|') === technicianIds.join('|')
    );

    panel.querySelector('[data-start]').value = String(firstSchedule.start || '').replace(' ', 'T').slice(0, 16);
    panel.querySelector('[data-end]').value = String(firstSchedule.end || '').replace(' ', 'T').slice(0, 16);
    panel.querySelector('[data-observation]').value = firstSchedule.observation || '';
    panel.__setMapLocation?.(firstSchedule.location, firstSchedule.coordinates);

    if (sameTechnicians) {
        panel.__selectedTechnicians = technicianIds;
        rows.forEach((row) => {
            panel.__technicianAssignments[row.dataset.serviceKey] = [...technicianIds];
        });
    }
    setTechnicianAssignmentTarget(panel);
};

const editRegisteredService = (button) => {
    const panel = button.closest('[data-attendance-panel]');
    const operationId = Number(button.dataset.operationId);
    const row = [...panel.querySelectorAll('[data-service-row]')].find((item) =>
        Number(item.dataset.operationId) === operationId
        && matchesServiceAssignment(
            {
                assignment_key: item.dataset.assignmentKey || '',
                service_id: Number(item.dataset.serviceId),
                plate: item.dataset.servicePlate,
            },
            button.dataset.assignmentKey || '',
            Number(button.dataset.serviceId),
            String(button.dataset.plate || '').toLocaleUpperCase()
        )
    );
    const checkbox = row?.querySelector('[data-service-select]');
    if (!checkbox || checkbox.disabled || row.dataset.serviceRegistered !== '1') {
        showError('No se encontró una programación editable para ese servicio.');
        return;
    }

    clearUnsavedSelection(panel, true);
    panel.__mode = 'reprogram';
    panel.classList.add('attendance-operation--reprogram');
    modal.querySelector('[data-attendance-heading]').textContent = 'Reprogramar gestión';
    panel.querySelector('[data-attendance-register]').textContent = 'Guardar reprogramación';
    panel.querySelector('.attendance-source-comments')?.setAttribute('hidden', '');

    checkbox.checked = true;
    row.querySelector('.attendance-service-card').classList.add('is-selected');
    panel.querySelectorAll('[data-service-row]').forEach((serviceRow) => {
        if (serviceRow.dataset.serviceRegistered !== '1') {
            serviceRow.querySelector('[data-service-select]').disabled = true;
        }
    });
    const serviceGroup = row.closest('[data-service-group]');
    if (serviceGroup) {
        serviceGroup.querySelector('[data-service-group-items]').hidden = false;
        serviceGroup.classList.add('is-expanded');
        serviceGroup.querySelector('[data-service-group-expand]').setAttribute('aria-expanded', 'true');
        serviceGroup.querySelector('[data-service-group-expand]').classList.add('is-open');
    }
    updateServiceGroupSelections(panel);
    applyReprogramDefaults(panel, row);
    setTechnicianAssignmentTarget(panel);
    syncSelectedTechnicians(panel);
    refreshTechnicianAvailability(panel);
};

const refreshCombinedPanel = (panel) => {
    const operations = [...panel.__operationsData.values()];
    const assignments = operations.flatMap((data) => data.assignments.map((assignment) => ({
        ...assignment,
        operation_id: Number(data.operation.id),
        ticket_id: Number(data.operation.ticket),
        contact: assignment.contact || data.operation.contact || {},
    })));
    const registered = operations.flatMap(registeredRecordsForOperation);

    panel.querySelector('[data-service-list]').innerHTML = renderServiceAssignments(assignments, panel.__mode);
    panel.querySelector('[data-registered-table]').innerHTML = renderRegisteredTable(registered, panel.__mode);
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
    updateServiceGroupSelections(panel);
    setTechnicianAssignmentTarget(panel);
    refreshTechnicianAvailability(panel);
};

const updateOperationListRow = (operationId, status, assignments = [], schedule = null) => {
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
        3: { label: 'Excluido', background: '#e5e7eb', color: '#374151' },
    }[String(status)];

    if (!row || !statusBadge || !actions || !statusDetails) {
        return;
    }

    statusBadge.textContent = statusDetails.label;
    statusBadge.dataset.operationStatus = String(status);
    statusBadge.style.backgroundColor = statusDetails.background;
    statusBadge.style.color = statusDetails.color;
    const progress = row.querySelector(`[data-operation-progress="${operationId}"]`);
    if (progress) {
        const scheduledCount = assignments.filter((assignment) => assignment.registered).length;
        progress.textContent = `${scheduledCount} de ${assignments.length}`;
    }
    if (schedule) {
        const start = document.querySelector(`[data-operation-schedule-start="${operationId}"]`);
        const end = document.querySelector(`[data-operation-schedule-end="${operationId}"]`);
        if (start) {
            start.textContent = schedule.start || '-';
        }
        if (end) {
            end.textContent = schedule.end || '-';
        }
    }
    actions.innerHTML = ['2', '3'].includes(String(status))
        ? `<button type="button" class="programaciones-operation-action" data-operation-view="${operationId}">Ver</button>`
        : (config.canAttendOperations
            ? `<button type="button" class="programaciones-operation-action" data-operation-attend="${operationId}">Atender</button>`
            : '');

    rowCheckbox.disabled = ['2', '3'].includes(String(status));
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
                updateOperationListRow(payload.operation_id, result.operation_status, result.assignments);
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

const deleteRegisteredService = async (button) => {
    const panel = button.closest('[data-attendance-panel]');
    const operationId = Number(button.dataset.operationId);
    const plate = button.dataset.plate || '';

    button.disabled = true;
    try {
        const url = config.serviceDeleteUrlTemplate.replace('__OPERATION_ID__', encodeURIComponent(operationId));
        const response = await fetch(url, {
            method: 'DELETE',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': config.csrfToken,
            },
            body: JSON.stringify({
                service_id: Number(button.dataset.serviceId),
                assignment_key: button.dataset.assignmentKey || '',
                plate,
            }),
        });
        if (!response.ok) {
            throw new Error(await responseMessage(response));
        }

        const result = await response.json();
        const operationData = panel.__operationsData.get(operationId);
        operationData.assignments = result.assignments;
        operationData.registered = result.registered;
        updateOperationListRow(operationId, result.operation_status, result.assignments, result.schedule);
        refreshCombinedPanel(panel);
        savedChanges = false;
        showSuccess(result.message);
    } catch (error) {
        showError(error.message || 'No se pudo eliminar la programación.');
    } finally {
        if (button.isConnected) {
            button.disabled = false;
        }
    }
};

const requestDeleteRegisteredService = (button) => {
    const serviceName = button.dataset.serviceName || 'este servicio';
    const plate = button.dataset.plate || '';
    pendingDeletionButton = button;
    deleteConfirmationMessage.textContent =
        `¿Eliminar la programación de ${serviceName} para la placa ${plate}? El servicio quedará pendiente y podrá programarse nuevamente.`;
    deleteConfirmation.hidden = false;
    deleteConfirmation.querySelector('[data-delete-confirm-accept]').focus();
};

const closeDeleteConfirmation = () => {
    deleteConfirmation.hidden = true;
    pendingDeletionButton = null;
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
        if (event.target.matches('[data-service-group-select]')) {
            const group = event.target.closest('[data-service-group]');
            const panel = group.closest('[data-attendance-panel]');
            const childCheckboxes = [...group.querySelectorAll('[data-service-select]')]
                .filter((childCheckbox) => !childCheckbox.disabled);

            childCheckboxes.forEach((childCheckbox) => {
                childCheckbox.checked = event.target.checked;
                childCheckbox.closest('[data-service-row]')
                    .querySelector('.attendance-service-card')
                    .classList.toggle('is-selected', event.target.checked);
                if (!event.target.checked) {
                    delete panel.__technicianAssignments[childCheckbox.closest('[data-service-row]').dataset.serviceKey];
                }
            });

            const selectedRows = selectedServiceRows(panel);
            if (event.target.checked && panel.__mode === 'attend') {
                applyReferenceDefaults(panel);
            } else if (event.target.checked && panel.__mode === 'reprogram') {
                applyReprogramDefaultsForRows(panel, childCheckboxes
                    .filter((childCheckbox) => childCheckbox.checked)
                    .map((childCheckbox) => childCheckbox.closest('[data-service-row]')));
            } else if (event.target.checked && selectedRows.length === 1) {
                applyReprogramDefaults(panel, selectedRows[0]);
            } else if (!selectedRows.length) {
                panel.__selectedTechnicians = [];
            }
            updateServiceGroupSelections(panel);
            setTechnicianAssignmentTarget(panel);
            syncSelectedTechnicians(panel);
            refreshTechnicianAvailability(panel);
            return;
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
            updateServiceGroupSelections(panel);
            setTechnicianAssignmentTarget(panel);
            syncSelectedTechnicians(panel);
            refreshTechnicianAvailability(panel);
        }
    });

    const closeRegisteredActionsMenu = (menu) => {
        const owner = menu.__registeredActionsOwner || menu.closest('[data-registered-actions]');
        menu.hidden = true;
        menu.classList.remove('is-floating', 'is-open-up');
        menu.removeAttribute('style');
        if (owner && owner.isConnected) {
            owner.append(menu);
            const toggle = owner.querySelector('[data-registered-actions-toggle]');
            if (toggle) {
                toggle.setAttribute('aria-expanded', 'false');
            }
        } else if (menu.parentElement === modal) {
            menu.remove();
        }
        delete menu.__registeredActionsOwner;
    };

    document.addEventListener('click', (event) => {
        if (!event.target.closest('[data-registered-actions]')) {
            modal.querySelectorAll('[data-registered-actions-menu]').forEach((menu) => {
                closeRegisteredActionsMenu(menu);
            });
        }

        const copyButton = event.target.closest('[data-registered-copy]');
        if (copyButton) {
            copyRegisteredRecord(copyButton);
            return;
        }

        if (event.target.closest('[data-delete-confirm-cancel]')) {
            closeDeleteConfirmation();
            return;
        }

        if (event.target.closest('[data-delete-confirm-accept]')) {
            const button = pendingDeletionButton;
            closeDeleteConfirmation();
            if (button) {
                deleteRegisteredService(button);
            }
            return;
        }

        const registeredGroupToggle = event.target.closest('[data-registered-group-toggle]');
        if (registeredGroupToggle) {
            const groupId = registeredGroupToggle.dataset.registeredGroupToggle;
            const expanded = registeredGroupToggle.getAttribute('aria-expanded') !== 'true';
            const table = registeredGroupToggle.closest('table');
            table.querySelectorAll('[data-registered-group-child]').forEach((row) => {
                if (row.dataset.registeredGroupChild === groupId) {
                    row.hidden = !expanded;
                }
            });
            registeredGroupToggle.setAttribute('aria-expanded', String(expanded));
            registeredGroupToggle.classList.toggle('is-open', expanded);
            return;
        }

        const actionsToggle = event.target.closest('[data-registered-actions-toggle]');
        if (actionsToggle) {
            const menu = document.getElementById(actionsToggle.getAttribute('aria-controls'));
            const shouldOpen = menu.hidden;
            modal.querySelectorAll('[data-registered-actions-menu]').forEach((item) => {
                closeRegisteredActionsMenu(item);
            });
            if (shouldOpen) {
                const actions = actionsToggle.closest('[data-registered-actions]');
                const toggleBounds = actionsToggle.getBoundingClientRect();
                menu.__registeredActionsOwner = actions;
                menu.classList.add('is-floating');
                modal.append(menu);
                menu.hidden = false;
                const menuBounds = menu.getBoundingClientRect();
                const left = Math.max(8, Math.min(
                    toggleBounds.right - menuBounds.width,
                    window.innerWidth - menuBounds.width - 8
                ));
                const belowTop = toggleBounds.bottom + 4;
                const top = belowTop + menuBounds.height <= window.innerHeight - 8
                    ? belowTop
                    : Math.max(8, toggleBounds.top - menuBounds.height - 4);
                menu.style.left = `${left}px`;
                menu.style.top = `${top}px`;
                actionsToggle.setAttribute('aria-expanded', 'true');
            }
            return;
        }

        const editRegisteredButton = event.target.closest('[data-registered-edit]');
        if (editRegisteredButton) {
            const actions = editRegisteredButton.closest('[data-registered-actions]');
            actions.querySelector('[data-registered-actions-menu]').hidden = true;
            actions.querySelector('[data-registered-actions-toggle]').setAttribute('aria-expanded', 'false');
            editRegisteredService(editRegisteredButton);
            return;
        }

        const deleteRegisteredButton = event.target.closest('[data-registered-delete]');
        if (deleteRegisteredButton) {
            const actions = deleteRegisteredButton.closest('[data-registered-actions]');
            actions.querySelector('[data-registered-actions-menu]').hidden = true;
            actions.querySelector('[data-registered-actions-toggle]').setAttribute('aria-expanded', 'false');
            requestDeleteRegisteredService(deleteRegisteredButton);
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

        const groupToggle = event.target.closest('[data-service-group-expand]');
        if (groupToggle) {
            const group = groupToggle.closest('[data-service-group]');
            const items = group.querySelector('[data-service-group-items]');
            items.hidden = !items.hidden;
            group.classList.toggle('is-expanded', !items.hidden);
            groupToggle.setAttribute('aria-expanded', String(!items.hidden));
            groupToggle.classList.toggle('is-open', !items.hidden);
            return;
        }

        const detailToggle = event.target.closest('[data-service-expand]');
        if (detailToggle) {
            const entry = detailToggle.closest('[data-service-row]');
            const details = entry.querySelector('[data-service-details]');
            details.hidden = !details.hidden;
            entry.classList.toggle('is-expanded', !details.hidden);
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
