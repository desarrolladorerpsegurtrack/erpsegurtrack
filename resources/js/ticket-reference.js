import '../tailwise/css/vendors/leaflet.css';
import '../tailwise/js/vendors/leaflet-map.js';

const config = window.ticketReferenceLocationConfig;
const limaCenter = [-12.0464, -77.0428];
const cache = new Map();
let lastRequestAt = 0;

const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (character) => ({
    '&': '&amp;',
    '<': '&lt;',
    '>': '&gt;',
    '"': '&quot;',
    "'": '&#039;',
}[character]));

const waitForRequestSlot = async () => {
    const delay = Math.max(0, 1100 - (Date.now() - lastRequestAt));
    if (delay) {
        await new Promise((resolve) => window.setTimeout(resolve, delay));
    }
    lastRequestAt = Date.now();
};

const requestGeocoder = async (url, key, signal) => {
    if (cache.has(key)) {
        return cache.get(key);
    }

    await waitForRequestSlot();
    const response = await fetch(url, {
        credentials: 'same-origin',
        headers: { Accept: 'application/json' },
        signal,
    });
    const data = await response.json().catch(() => ({}));
    if (!response.ok) {
        throw new Error(data.message || 'No se pudo buscar la dirección. Inténtalo nuevamente.');
    }
    cache.set(key, data);
    return data;
};

const initializeReferenceMap = (panel) => {
    const mapElement = panel.querySelector('[data-reference-map]');
    const locationInput = panel.querySelector('[data-reference-location-search]');
    const resultsElement = panel.querySelector('[data-reference-location-results]');
    const messageElement = panel.querySelector('[data-reference-location-message]');
    const latitudeInput = panel.querySelector('[data-reference-latitude]');
    const longitudeInput = panel.querySelector('[data-reference-longitude]');

    if (!window.L || typeof window.L.map !== 'function') {
        messageElement.textContent = 'No se pudo cargar el mapa. Recarga la página para volver a intentarlo.';
        return;
    }

    const map = window.L.map(mapElement).setView(limaCenter, 12);
    let marker = null;
    let searchTimer = null;
    let searchController = null;
    let searchToken = 0;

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
                    className: 'ticket-reference-map-pin',
                    html: '<svg viewBox="0 0 32 42" aria-hidden="true"><path fill="#a51f2d" stroke="#ffffff" stroke-width="2" d="M16 1C7.7 1 1 7.7 1 16c0 11.1 15 25 15 25s15-13.9 15-25C31 7.7 24.3 1 16 1Z"/><circle cx="16" cy="16" r="5" fill="#ffffff"/></svg>',
                    iconSize: [32, 42],
                    iconAnchor: [16, 41],
                }),
                keyboard: false,
            }).addTo(map);
        }
    };

    const clearCoordinates = () => {
        latitudeInput.value = '';
        longitudeInput.value = '';
        if (marker) {
            map.removeLayer(marker);
            marker = null;
        }
    };

    panel.__setReferenceLocation = (location, latitude, longitude) => {
        locationInput.value = String(location || '');
        if (latitude && longitude) {
            setCoordinates(latitude, longitude);
            map.setView([Number(latitude), Number(longitude)], 16);
            messageElement.textContent = 'Ubicación guardada cargada.';
        } else {
            clearCoordinates();
            map.setView(limaCenter, 12);
            messageElement.textContent = 'Selecciona una dirección sugerida o un punto del mapa.';
        }
        window.requestAnimationFrame(() => map.invalidateSize());
    };

    const selectPlace = async (place) => {
        window.clearTimeout(searchTimer);
        searchController?.abort();
        const selectionToken = ++searchToken;
        locationInput.value = String(place.display_name || '').slice(0, 200);
        setCoordinates(place.lat, place.lon);
        map.setView([Number(place.lat), Number(place.lon)], 16);
        resultsElement.hidden = true;
        if (place.needs_reverse !== true) {
            messageElement.textContent = 'Dirección y ubicación listas para guardar.';
            return;
        }

        messageElement.textContent = 'Buscando el nombre de la ubicación...';
        const query = new URLSearchParams({ lat: String(place.lat), lon: String(place.lon) });
        try {
            const reversePlace = await requestGeocoder(
                `${config.reverseUrl}?${query.toString()}`,
                `reverse:${Number(place.lat).toFixed(5)},${Number(place.lon).toFixed(5)}`
            );
            if (selectionToken !== searchToken) {
                return;
            }
            if (reversePlace.display_name) {
                locationInput.value = String(reversePlace.display_name).slice(0, 200);
                messageElement.textContent = 'Nombre del lugar y ubicación listos para guardar.';
            } else {
                messageElement.textContent = 'Ubicación encontrada; no se pudo obtener el nombre del lugar.';
            }
        } catch (error) {
            if (selectionToken === searchToken) {
                messageElement.textContent = error.message || 'Ubicación encontrada; no se pudo obtener el nombre del lugar.';
            }
        }
    };

    const showResults = (places) => {
        resultsElement.__places = places;
        resultsElement.innerHTML = places.map((place, index) => `
            <button type="button" class="ticket-reference-search-result" data-reference-result="${index}">
                ${escapeHtml(place.display_name)}
            </button>`).join('');
        resultsElement.hidden = places.length === 0;
        if (!places.length) {
            messageElement.textContent = 'No se encontraron direcciones. Prueba con otro término.';
        }
    };

    const searchAddress = async (selectFirstResult = false) => {
        window.clearTimeout(searchTimer);
        searchController?.abort();
        searchController = new AbortController();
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
                `${config.searchUrl}?${query.toString()}`,
                `search:${term.toLocaleLowerCase()}`,
                searchController.signal
            );
            if (requestToken !== searchToken) {
                return;
            }
            showResults(Array.isArray(places) ? places : []);
            if (places.length && selectFirstResult) {
                selectPlace(places[0]);
            } else if (places.length) {
                messageElement.textContent = 'Elige una sugerencia para centrar el mapa y marcarla.';
            }
        } catch (error) {
            if (error.name !== 'AbortError' && requestToken === searchToken) {
                resultsElement.hidden = true;
                messageElement.textContent = error.message || 'No se pudo buscar la dirección.';
            }
        }
    };

    panel.__clearReferenceLocation = () => {
        window.clearTimeout(searchTimer);
        searchController?.abort();
        searchToken++;
        locationInput.value = '';
        resultsElement.innerHTML = '';
        resultsElement.hidden = true;
        clearCoordinates();
        messageElement.textContent = 'Escribe una dirección para ver sugerencias o selecciona un punto del mapa.';
        map.setView(limaCenter, 12);
    };

    const initialLatitude = latitudeInput.value;
    const initialLongitude = longitudeInput.value;
    if (locationInput.value && initialLatitude && initialLongitude) {
        setCoordinates(initialLatitude, initialLongitude);
        map.setView([Number(initialLatitude), Number(initialLongitude)], 16);
        messageElement.textContent = 'Ubicación guardada cargada.';
    }
    mapElement.__ticketReferenceMap = map;

    locationInput.addEventListener('input', () => {
        clearCoordinates();
        searchController?.abort();
        searchToken++;
        resultsElement.innerHTML = '';
        resultsElement.hidden = true;
        window.clearTimeout(searchTimer);
        const term = locationInput.value.trim();
        if (term.length < 3) {
            messageElement.textContent = 'Escribe al menos 3 caracteres para buscar.';
            return;
        }
        messageElement.textContent = 'Buscando sugerencias...';
        searchTimer = window.setTimeout(() => searchAddress(), 450);
    });

    panel.querySelector('[data-reference-location-search-button]').addEventListener('click', () => searchAddress(true));
    locationInput.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            searchAddress(true);
        }
    });

    resultsElement.addEventListener('click', (event) => {
        const button = event.target.closest('[data-reference-result]');
        if (button) {
            const place = resultsElement.__places?.[Number(button.dataset.referenceResult)];
            if (place) {
                selectPlace(place);
            }
        }
    });

    map.on('click', async (event) => {
        const { lat, lng } = event.latlng;
        clearCoordinates();
        setCoordinates(lat, lng);
        locationInput.value = '';
        resultsElement.hidden = true;
        messageElement.textContent = 'Buscando el nombre de este lugar...';
        const query = new URLSearchParams({ lat: String(lat), lon: String(lng) });
        try {
            const place = await requestGeocoder(
                `${config.reverseUrl}?${query.toString()}`,
                `reverse:${lat.toFixed(5)},${lng.toFixed(5)}`
            );
            if (place.display_name) {
                locationInput.value = String(place.display_name).slice(0, 200);
                messageElement.textContent = 'Nombre del lugar y ubicación listos para guardar.';
            } else {
                clearCoordinates();
                messageElement.textContent = 'No se pudo obtener el nombre del lugar. Busca una dirección para continuar.';
            }
        } catch (error) {
            clearCoordinates();
            messageElement.textContent = error.message || 'No se pudo obtener el nombre del lugar.';
        }
    });

    window.requestAnimationFrame(() => map.invalidateSize());
};

const init = () => {
    const panels = document.querySelectorAll('[data-ticket-reference]');
    if (!panels.length) {
        return;
    }
    if (!config) {
        panels.forEach((panel) => {
            panel.querySelector('[data-reference-location-message]').textContent = 'No se pudo cargar la configuración del mapa.';
        });
        return;
    }
    panels.forEach(initializeReferenceMap);
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init, { once: true });
} else {
    init();
}
