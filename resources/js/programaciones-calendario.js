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
