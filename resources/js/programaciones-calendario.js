import '../css/programaciones-calendario.css';
import '../tailwise/css/vendors/full-calendar.css';
import '../tailwise/js/vendors/calendar/calendar.js';
import '../tailwise/js/vendors/calendar/plugins/interaction.js';
import '../tailwise/js/vendors/calendar/plugins/day-grid.js';
import '../tailwise/js/vendors/calendar/plugins/time-grid.js';
import '../tailwise/js/vendors/calendar/plugins/list.js';
import {
    copyTextToClipboard,
    formatWhatsAppMessage,
    googleMapsSearchUrl,
    normalizedComponentText,
} from './programaciones-copy.js';

const calendarElement = document.querySelector('[data-programaciones-calendar]');

if (calendarElement) {
    const config = window.programacionesCalendarConfig;
    if (!config) {
        throw new Error('Falta la configuración de acciones del calendario de Programaciones.');
    }

    if (typeof window.Calendar !== 'function') {
        throw new Error('No se pudo cargar el calendario de Programaciones.');
    }

    const plugins = [
        window.interactionPlugin,
        window.dayGridPlugin,
        window.timeGridPlugin,
        window.listPlugin,
    ].filter(Boolean);

    let initialEvents = [];
    if (calendarElement.dataset.events) {
        try {
            initialEvents = JSON.parse(calendarElement.dataset.events);
        } catch (e) {
            console.error('Error al parsear eventos:', e);
        }
    } else if (Array.isArray(window.programacionesEventos)) {
        initialEvents = window.programacionesEventos;
    }

    // Scroll automático a la hora actual del sistema (1 hora antes para que quede centrada)
    const now = new Date();
    const scrollPad = (n) => String(n).padStart(2, '0');
    const targetHour = Math.max(0, now.getHours() - 1);
    const scrollTime = scrollPad(targetHour) + ':00:00';

    const DAY_NAMES = ['DOM', 'LUN', 'MAR', 'MIÉ', 'JUE', 'VIE', 'SÁB'];
    const eventModal = document.querySelector('[data-programaciones-event-modal]');
    if (!eventModal) {
        throw new Error('No se encontró el modal de detalle de Programaciones.');
    }
    document.body.append(eventModal);
    const requireModalElement = (selector) => {
        const element = eventModal.querySelector(selector);
        if (!element) {
            throw new Error(`Falta el elemento ${selector} en el modal de Programaciones.`);
        }

        return element;
    };
    const eventModalCompany = requireModalElement('[data-event-detail-company]');
    const eventModalTicket = requireModalElement('[data-event-detail-ticket]');
    const eventModalCopyButton = requireModalElement('[data-event-detail-copy]');
    const eventModalReprogramLink = requireModalElement('[data-event-detail-reprogram]');
    const eventModalComponents = requireModalElement('[data-event-detail-components]');
    const eventModalCloseButton = requireModalElement('.programaciones-event-modal__close');
    const eventModalMapLink = requireModalElement('[data-event-detail-map-link]');
    const eventModalTechnicians = requireModalElement('[data-event-detail-technicians]');
    const eventModalDetails = {
        plate: requireModalElement('[data-event-detail-plate]'),
        vehicle: requireModalElement('[data-event-detail-vehicle]'),
        start: requireModalElement('[data-event-detail-start]'),
        end: requireModalElement('[data-event-detail-end]'),
        service: requireModalElement('[data-event-detail-service]'),
        equipment: requireModalElement('[data-event-detail-equipment]'),
        imei: requireModalElement('[data-event-detail-imei]'),
        phoneNumber: requireModalElement('[data-event-detail-phone-number]'),
        operator: requireModalElement('[data-event-detail-operator]'),
        location: requireModalElement('[data-event-detail-location]'),
        contactName: requireModalElement('[data-event-detail-contact-name]'),
        contactPhone: requireModalElement('[data-event-detail-contact-phone]'),
        contactType: requireModalElement('[data-event-detail-contact-type]'),
        observation: requireModalElement('[data-event-detail-observation]'),
    };
    let eventModalTrigger = null;
    let eventModalCopyContent = '';
    let eventModalRequestId = 0;

    const asDate = (value) => value instanceof Date ? value : new Date(value);
    const formatDateAndTime = (value) => {
        if (value === null || value === undefined || value === '') {
            return '-';
        }

        const date = asDate(value);
        if (Number.isNaN(date.getTime())) {
            return '-';
        }

        const datePart = date.toLocaleDateString('es-PE', {
            day: '2-digit',
            month: '2-digit',
            year: 'numeric',
        });
        const timePart = date.toLocaleTimeString('es-PE', {
            hour: '2-digit',
            minute: '2-digit',
            hourCycle: 'h23',
        });

        return `${datePart} ${timePart}`;
    };

    const setDetailText = (element, value, fallback = '-') => {
        element.textContent = value || fallback;
    };

    const setMapLink = (coordinates) => {
        const url = googleMapsSearchUrl(coordinates);
        eventModalMapLink.hidden = !url;
        eventModalMapLink.textContent = url;
        if (url) {
            eventModalMapLink.href = url;
        } else {
            eventModalMapLink.removeAttribute('href');
        }
    };

    const appendComponentSection = (title, components, { identifierPrefix = '', emphasizeIdentifier = false } = {}) => {
        if (!components.length) {
            return;
        }

        const section = document.createElement('section');
        section.className = 'programaciones-event-modal__component-section';
        const heading = document.createElement('h3');
        heading.textContent = title;
        section.append(heading);

        components.forEach((component) => {
            const row = document.createElement('div');
            row.className = 'programaciones-event-modal__component-row';
            const product = document.createElement('span');
            const identifier = document.createElement('span');
            product.textContent = component.product || component.type || title;
            identifier.textContent = component.identifier
                ? `${identifierPrefix}${component.identifier}`
                : '-';
            if (emphasizeIdentifier) {
                identifier.className = 'programaciones-event-modal__component-identifier--emphasis';
            }
            row.append(product, identifier);
            section.append(row);
        });

        eventModalComponents.append(section);
    };

    const renderComponents = (details) => {
        eventModalComponents.replaceChildren();
        const components = Array.isArray(details.components) ? details.components : [];
        appendComponentSection(
            'Sensores',
            components.filter((component) => normalizedComponentText(component).includes('sensor')),
            { identifierPrefix: 'IMEI: ', emphasizeIdentifier: true },
        );
        appendComponentSection('Accesorios', components.filter((component) => normalizedComponentText(component).includes('accesor')));
    };

    const refreshEventDetails = async (details, requestId) => {
        if (!details.operationId || !details.serviceId || !details.plate) {
            return;
        }

        const endpoint = config.assignmentDetailsUrl.replace(
            '__OPERATION_ID__',
            encodeURIComponent(String(details.operationId)),
        );
        const url = new URL(endpoint, window.location.origin);
        url.searchParams.set('serviceId', String(details.serviceId));
        if (details.detailId) {
            url.searchParams.set('detailId', String(details.detailId));
        }
        url.searchParams.set('plate', String(details.plate));
        url.searchParams.set('assignmentKey', String(details.assignmentKey || ''));

        try {
            const response = await fetch(url.toString(), {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            const payload = await response.json();
            if (requestId !== eventModalRequestId || eventModal.hidden) {
                return;
            }
            if (response.status === 404) {
                return;
            }
            if (!response.ok) {
                throw new Error(payload.message || `Error HTTP ${response.status}`);
            }
            if (!payload.assignment || typeof payload.assignment !== 'object') {
                throw new Error('La respuesta no contiene el detalle actualizado de la asignación.');
            }

            const latestCoordinates = payload.assignment.coordinates || details.coordinates || '';
            Object.assign(details, payload.assignment, { coordinates: latestCoordinates });
            setDetailText(eventModalDetails.equipment, details.equipment);
            setDetailText(eventModalDetails.imei, details.imei);
            setDetailText(eventModalDetails.phoneNumber, details.phoneNumber);
            setDetailText(eventModalDetails.operator, details.operator);
            setDetailText(eventModalDetails.vehicle, [details.vehicleBrand, details.vehicleModel].filter(Boolean).join(' · '));
            setDetailText(eventModalDetails.location, details.location);
            setMapLink(details.coordinates);
            setDetailText(eventModalDetails.contactName, details.contactName, 'Sin datos');
            setDetailText(eventModalDetails.contactPhone, details.contactPhone, 'Sin datos');
            setDetailText(eventModalDetails.contactType, details.contactType, 'Sin datos');
            renderComponents(details);
            eventModalCopyContent = formatWhatsAppMessage(details, { title: details.service });
        } catch (error) {
            if (requestId !== eventModalRequestId || eventModal.hidden) {
                return;
            }

            console.error('Error al actualizar el detalle de la programación:', error);
        }
    };

    const openEventDetails = (event, trigger) => {
        const details = event.extendedProps || {};
        eventModalRequestId += 1;
        const requestId = eventModalRequestId;
        eventModalCopyContent = formatWhatsAppMessage(details, event);
        setDetailText(eventModalCompany, details.company, 'Sin datos');
        eventModalTicket.textContent = `Gestión #${details.ticket || '-'}`;
        eventModalReprogramLink.hidden = !details.canReprogram;
        if (details.canReprogram) {
            const reprogramUrl = new URL(config.operationsUrl, window.location.origin);
            reprogramUrl.searchParams.set('reprogram', String(details.operationId));
            eventModalReprogramLink.href = reprogramUrl.toString();
        }

        setDetailText(eventModalDetails.plate, details.plate);
        setDetailText(eventModalDetails.vehicle, [details.vehicleBrand, details.vehicleModel].filter(Boolean).join(' · '));
        setDetailText(eventModalDetails.start, formatDateAndTime(details.startDateTime || event.start));
        setDetailText(eventModalDetails.end, formatDateAndTime(details.endDateTime || event.end));
        setDetailText(eventModalDetails.service, details.service);
        setDetailText(eventModalDetails.equipment, details.equipment);
        setDetailText(eventModalDetails.imei, details.imei);
        setDetailText(eventModalDetails.phoneNumber, details.phoneNumber);
        setDetailText(eventModalDetails.operator, details.operator);
        setDetailText(eventModalDetails.location, details.location);
        setMapLink(details.coordinates);
        setDetailText(eventModalDetails.contactName, details.contactName, 'Sin datos');
        setDetailText(eventModalDetails.contactPhone, details.contactPhone, 'Sin datos');
        setDetailText(eventModalDetails.contactType, details.contactType, 'Sin datos');
        setDetailText(eventModalDetails.observation, details.observation, 'Sin observación');

        eventModalTechnicians.replaceChildren();
        (details.technician || '').split(',').map((name) => name.trim()).filter(Boolean).forEach((name) => {
            const chip = document.createElement('span');
            chip.className = 'programaciones-event-modal__technician';
            chip.textContent = name;
            eventModalTechnicians.append(chip);
        });
        if (!eventModalTechnicians.childElementCount) {
            eventModalTechnicians.textContent = 'Sin datos';
        }

        renderComponents(details);

        eventModalTrigger = trigger;
        eventModal.hidden = false;
        document.documentElement.classList.add('programaciones-event-modal-open');
        document.body.classList.add('programaciones-event-modal-open');
        eventModalCloseButton.focus();
        refreshEventDetails(details, requestId);
    };

    const closeEventDetails = () => {
        if (eventModal.hidden) {
            return;
        }

        eventModal.hidden = true;
        eventModalRequestId += 1;
        document.documentElement.classList.remove('programaciones-event-modal-open');
        document.body.classList.remove('programaciones-event-modal-open');
        if (eventModalTrigger?.isConnected) {
            eventModalTrigger.focus();
        }
        eventModalTrigger = null;
    };

    const calendarFilterSelect = document.querySelector('[data-calendar-filter]');
    const calendarEventsForDisplay = () => {
        const filterType = calendarFilterSelect.value;
        if (!filterType) {
            return initialEvents;
        }

        return initialEvents
            .map((event) => {
                const details = event.extendedProps || {};
                let title = event.title;

                switch (filterType) {
                    case 'technician':
                        title = details.technician || title;
                        break;
                    case 'company':
                        title = details.company || title;
                        break;
                    case 'time':
                        title = details.timeLabel || title;
                        break;
                    case 'operationType':
                        title = details.operationTypeLabel || title;
                        break;
                }

                return { ...event, title };
            });
    };

    eventModalCloseButton.addEventListener('click', closeEventDetails);
    eventModalCopyButton.addEventListener('click', async () => {
        const copied = await copyTextToClipboard(
            eventModalCopyContent,
            'No se pudo copiar el detalle de la programación:',
        );
        if (!copied) {
            return;
        }

        eventModalCopyButton.textContent = '¡Copiado!';
        window.setTimeout(() => {
            if (eventModalCopyButton.isConnected) {
                eventModalCopyButton.textContent = 'Copiar';
            }
        }, 1800);
    });
    document.querySelectorAll('[data-upcoming-event]').forEach((button) => {
        button.addEventListener('click', () => {
            const event = initialEvents.find((item) => String(item.id) === button.dataset.upcomingEvent);
            if (event) {
                openEventDetails(event, button);
            }
        });
    });

    const calendar = new window.Calendar(calendarElement, {
        plugins,
        locales: [{
            code: 'es',
            week: { dow: 0, doy: 4 }, // Domingo = 0
            buttonText: {
                today: 'Hoy',
                month: 'Mes',
                week: 'Semana',
                day: 'Día',
                list: 'Lista',
            },
            allDayText: 'Todo el día',
            moreLinkText: 'más',
            noEventsText: 'No hay programaciones para mostrar',
        }],
        locale: 'es',
        firstDay: 0, // Inicia la semana en Domingo (0) y termina en Sábado (6)
        initialView: 'dayGridMonth',
        headerToolbar: {
            left: 'prev,next today',
            center: 'title',
            right: 'dayGridMonth,timeGridWeek,timeGridDay,listWeek',
        },
        navLinks: true,
        nowIndicator: true, // Línea roja con la hora actual en tiempo real
        dayMaxEvents: true,
        editable: false,
        events: function (_fetchInfo, successCallback) {
            successCallback(calendarEventsForDisplay());
        },
        eventDidMount: function (info) {
            info.el.title = info.event.title;
            const titleElement = info.el.querySelector('.fc-event-title');
            const titleContainer = info.el.querySelector('.fc-event-title-container');
            if (titleElement) {
                titleElement.title = info.event.title;
            }
            if (titleContainer) {
                titleContainer.title = info.event.title;
            }
            const timeElement = info.el.querySelector('.fc-event-time');
            const timeLabel = info.event.extendedProps?.timeLabel;
            if (timeElement && info.el.closest('.fc-popover') && timeLabel) {
                timeElement.textContent = timeLabel;
            }
            if (info.el.closest('.fc-popover') && !info.el.querySelector('.fc-daygrid-event-dot')) {
                const dot = document.createElement('span');
                dot.className = 'fc-daygrid-event-dot programaciones-popover-event-dot';
                dot.setAttribute('aria-hidden', 'true');
                info.el.prepend(dot);
            }
        },
        eventClick: function (info) {
            info.jsEvent.preventDefault();
            openEventDetails(info.event, info.el);
        },

        // Scroll automático a la hora actual
        scrollTime: scrollTime,
        scrollTimeReset: false,

        // Cabecera de días (usa getUTCDay y getUTCDate porque FullCalendar maneja fechas UTC internamente)
        dayHeaderContent: function (arg) {
            const dayName = DAY_NAMES[arg.date.getUTCDay()];

            // En vista Mes: SOLO el nombre del día en mayúsculas (DOM, LUN, MAR...), SIN NÚMEROS
            if (arg.view.type === 'dayGridMonth') {
                return dayName;
            }

            // En vista Semana o Día: nombre arriba ("DOM"), número grande abajo ("15")
            const dayNum = arg.date.getUTCDate();
            const el = document.createElement('div');
            el.className = 'fc-gcal-header';
            el.innerHTML =
                '<span class="fc-gcal-dayname">' + dayName + '</span>' +
                '<span class="fc-gcal-daynum' + (arg.isToday ? ' fc-gcal-today' : '') + '">' + dayNum + '</span>';
            return { domNodes: [el] };
        },

        // Etiquetas de hora en formato 12h: "1 AM", "2 AM" ... "12 PM", "1 PM"
        slotLabelContent: function (arg) {
            const hour = arg.date.getHours();
            if (hour === 0) return ''; // ocultar medianoche
            const ampm = hour >= 12 ? 'PM' : 'AM';
            const h12 = hour % 12 || 12;
            return h12 + ' ' + ampm;
        },

        // Scroll suave a la hora actual cuando el usuario cambia a Semana o Día
        datesSet: function (info) {
            if (info.view.type.startsWith('timeGrid')) {
                const currentNow = new Date();
                const currentTargetHour = Math.max(0, currentNow.getHours() - 1);
                const currentScrollStr = scrollPad(currentTargetHour) + ':00:00';
                setTimeout(() => {
                    if (typeof calendar.scrollToTime === 'function') {
                        calendar.scrollToTime(currentScrollStr);
                    }
                }, 50);
            }
        },
    });

    calendar.render();
    document.querySelector('[data-calendar-filter-apply]').addEventListener('click', () => {
        calendarElement.classList.toggle('programaciones-calendar--filtered', Boolean(calendarFilterSelect.value));
        calendar.refetchEvents();
    });

    window.programacionesCalendar = calendar;
    calendarElement._fullCalendar = calendar;
}
