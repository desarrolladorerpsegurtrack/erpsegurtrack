export const normalizedComponentText = (component) => `${component.type || ''} ${component.product || ''}`
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLocaleLowerCase();

export const formatWhatsAppMessage = (details, event) => {
    const asDate = (value) => value instanceof Date ? value : new Date(value);
    const start = asDate(details.startDateTime || event.start);
    const end = asDate(details.endDateTime || event.end);
    const validStart = !Number.isNaN(start.getTime());
    const validEnd = !Number.isNaN(end.getTime());
    const dateOptions = { day: '2-digit', month: '2-digit', year: 'numeric' };
    const timeOptions = { hour: '2-digit', minute: '2-digit', hour12: true };
    const startDate = validStart ? start.toLocaleDateString('es-PE', dateOptions) : '-';
    const endDate = validEnd ? end.toLocaleDateString('es-PE', dateOptions) : '-';
    const startTime = validStart ? start.toLocaleTimeString('es-PE', timeOptions) : '-';
    const endTime = validEnd ? end.toLocaleTimeString('es-PE', timeOptions) : '-';
    const scheduledDate = startDate === endDate ? startDate : `${startDate} - ${endDate}`;
    const companyIdentifiers = [...new Set(
        (Array.isArray(details.companies) ? details.companies : [])
            .map((company) => String(company.id || '').trim())
            .filter(Boolean),
    )].join(', ') || '-';
    const components = Array.isArray(details.components) ? details.components : [];
    const formatComponents = (matchingComponents, identifierLabel) => matchingComponents.length
        ? matchingComponents.map((component) => {
            const name = component.product || component.type || 'Componente';
            const identifier = component.identifier
                ? ` (${identifierLabel}: ${component.identifier})`
                : '';
            return `${name}${identifier}`;
        }).join('; ')
        : '-';
    const vehicle = [details.vehicleBrand, details.vehicleModel].filter(Boolean).join(' ');
    const observation = String(details.observation || '').trim();
    const observationLines = observation
        ? observation.split(/\r?\n/).map((line) => `> ${line}`).join('\n')
        : '> -';

    return [
        '👤 *DATOS DEL CLIENTE*',
        `• *Razón Social:* ${details.company || '-'}`,
        `• *RUC / DNI:* ${companyIdentifiers}`,
        `• *Contacto:* ${details.contactName || '-'}`,
        `• *Teléfono:* ${details.contactPhone || '-'}`,
        `• *Tipo de contacto:* ${details.contactType || '-'}`,
        '',
        '🚘 *UNIDAD VEHICULAR*',
        `• *Placa:* ${details.plate ? `*${details.plate}*` : '-'}`,
        `• *Vehículo:* ${vehicle || '-'}`,
        '',
        '🔧 *DETALLE DE LA GESTIÓN*',
        `• *Gestión:* #${details.ticket || '-'}`,
        `• *Servicio:* ${details.service || '-'}`,
        `• *Equipo / Modelo:* ${details.equipment || '-'}`,
        `• *IMEI:* ${details.imei || '-'}`,
        `• *Numero Teléfonico del equipo:* ${details.phoneNumber || '-'}`,
        `• *Operador:* ${details.operator || '-'}`,
        `• *Técnicos:* ${details.technician || '-'}`,
        `• *Sensores:* ${formatComponents(
            components.filter((component) => normalizedComponentText(component).includes('sensor')),
            'IMEI',
        )}`,
        `• *Accesorios:* ${formatComponents(
            components.filter((component) => normalizedComponentText(component).includes('accesor')),
            'Identificador',
        )}`,
        `• *Fecha:* ${scheduledDate}`,
        `• *Horario:* ${startTime} - ${endTime}`,
        '',
        '📍 *UBICACIÓN DE ATENCIÓN*',
        `• *Dirección:* ${details.location || '-'}`,
        '',
        '📌 *OBSERVACIONES*',
        observationLines,
    ].join('\n');
};

export const copyTextToClipboard = async (text, errorContext) => {
    if (!navigator.clipboard || typeof navigator.clipboard.writeText !== 'function') {
        window.alert('No se pudo acceder al portapapeles. Verifica los permisos del navegador.');
        return false;
    }

    try {
        await navigator.clipboard.writeText(text);
    } catch (error) {
        console.error(errorContext, error);
        window.alert('No se pudo copiar la información. Verifica los permisos del navegador e inténtalo nuevamente.');
        return false;
    }

    return true;
};
