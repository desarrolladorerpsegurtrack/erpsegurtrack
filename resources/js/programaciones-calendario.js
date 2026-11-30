import '../css/programaciones-calendario.css';
import '../tailwise/css/vendors/full-calendar.css';
import '../tailwise/js/vendors/calendar/calendar.js';
import '../tailwise/js/vendors/calendar/plugins/interaction.js';
import '../tailwise/js/vendors/calendar/plugins/day-grid.js';
import '../tailwise/js/vendors/calendar/plugins/time-grid.js';
import '../tailwise/js/vendors/calendar/plugins/list.js';

const calendarElement = document.querySelector('[data-programaciones-calendar]');

if (calendarElement) {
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
    document.body.append(eventModal);
    const eventModalTitle = eventModal.querySelector('[data-event-detail-title]');
    const eventModalTicket = eventModal.querySelector('[data-event-detail-ticket]');
    const eventModalComponents = eventModal.querySelector('[data-event-detail-components]');
    const eventModalCloseButton = eventModal.querySelector('.programaciones-event-modal__close');
    let eventModalTrigger = null;

    const asDate = (value) => value instanceof Date ? value : new Date(value);
    const formatDateAndTime = (value) => {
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

        return `${datePart}\n${timePart}`;
    };

    const setDetailText = (selector, value, fallback = '-') => {
        eventModal.querySelector(selector).textContent = value || fallback;
    };

    const normalizedComponentText = (component) => `${component.type || ''} ${component.product || ''}`
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLocaleLowerCase();

    const appendComponentSection = (title, components) => {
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
            identifier.textContent = component.identifier || '-';
            row.append(product, identifier);
            section.append(row);
        });

        eventModalComponents.append(section);
    };

    const openEventDetails = (event, trigger) => {
        const details = event.extendedProps || {};
        eventModalTitle.textContent = details.service || 'Programación técnica';
        eventModalTicket.textContent = `Gestión #${details.ticket || '-'}`;
        eventModalComponents.replaceChildren();

        setDetailText('[data-event-detail-plate]', details.plate);
        setDetailText('[data-event-detail-vehicle]', [details.vehicleBrand, details.vehicleModel].filter(Boolean).join(' · '));
        setDetailText('[data-event-detail-start]', formatDateAndTime(event.start));
        setDetailText('[data-event-detail-end]', formatDateAndTime(event.end));
        setDetailText('[data-event-detail-service]', details.service);
        setDetailText('[data-event-detail-equipment]', details.equipment);
        setDetailText('[data-event-detail-imei]', details.imei);
        setDetailText('[data-event-detail-location]', details.location);
        setDetailText('[data-event-detail-contact-name]', details.contactName, 'Sin datos');
        setDetailText('[data-event-detail-contact-phone]', details.contactPhone, 'Sin datos');
        setDetailText('[data-event-detail-contact-type]', details.contactType, 'Sin datos');
        setDetailText('[data-event-detail-observation]', details.observation, 'Sin observación');

        const techniciansContainer = eventModal.querySelector('[data-event-detail-technicians]');
        techniciansContainer.replaceChildren();
        (details.technician || '').split(',').map((name) => name.trim()).filter(Boolean).forEach((name) => {
            const chip = document.createElement('span');
            chip.className = 'programaciones-event-modal__technician';
            chip.textContent = name;
            techniciansContainer.append(chip);
        });
        if (!techniciansContainer.childElementCount) {
            techniciansContainer.textContent = 'Sin datos';
        }

        const components = Array.isArray(details.components) ? details.components : [];
        appendComponentSection('Sensores', components.filter((component) => normalizedComponentText(component).includes('sensor')));
        appendComponentSection('Accesorios', components.filter((component) => normalizedComponentText(component).includes('accesor')));

        eventModalTrigger = trigger;
        eventModal.hidden = false;
        eventModalCloseButton.focus();
    };

    const closeEventDetails = () => {
        if (eventModal.hidden) {
            return;
        }

        eventModal.hidden = true;
        if (eventModalTrigger?.isConnected) {
            eventModalTrigger.focus();
        }
        eventModalTrigger = null;
    };

    eventModalCloseButton.addEventListener('click', closeEventDetails);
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
        events: initialEvents,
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

    window.programacionesCalendar = calendar;
    calendarElement._fullCalendar = calendar;
}
