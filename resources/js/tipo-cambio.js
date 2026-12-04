const modal = document.getElementById('tipo-cambio-modal');

if (modal) {
    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || !modal.classList.contains('show')) return;
        event.preventDefault();
        event.stopImmediatePropagation();
    }, true);

    const tableBody = modal.querySelector('[data-tipo-cambio-rows]');
    const countLabel = modal.querySelector('[data-tipo-cambio-count]');
    const searchInput = modal.querySelector('[data-tipo-cambio-search]');
    const filterButton = modal.querySelector('[data-tipo-cambio-filter]');
    const syncButton = modal.querySelector('[data-tipo-cambio-sync-today]');
    const syncButtonLabel = syncButton?.querySelector('span');
    const fromInput = modal.querySelector('[data-tipo-cambio-from]');
    const toInput = modal.querySelector('[data-tipo-cambio-to]');
    const mainNotice = modal.querySelector('[data-tipo-cambio-error]');
    const layout = modal.querySelector('[data-tipo-cambio-layout]');
    const formPanel = modal.querySelector('[data-tipo-cambio-form-panel]');
    const form = modal.querySelector('[data-tipo-cambio-form]');
    const formMode = modal.querySelector('[data-tipo-cambio-form-mode]');
    const formTitle = modal.querySelector('[data-tipo-cambio-form-title]');
    const formDescription = modal.querySelector('[data-tipo-cambio-form-description]');
    const formMetaUser = modal.querySelector('[data-tipo-cambio-meta-user]');
    const formMetaUpdatedRow = modal.querySelector('[data-tipo-cambio-meta-updated-row]');
    const formMetaUpdated = modal.querySelector('[data-tipo-cambio-meta-updated]');
    const headerBadge = modal.querySelector('[data-tipo-cambio-header-badge]');
    const formNotice = modal.querySelector('[data-tipo-cambio-form-error]');
    const saveButton = modal.querySelector('[data-tipo-cambio-save]');
    const canEdit = modal.dataset.canEdit === 'true';
    const canCreate = modal.dataset.canCreate === 'true';
    const canSync = modal.dataset.canSync === 'true';
    const recordsUrl = modal.dataset.indexUrl;
    const syncTodayUrl = modal.dataset.syncTodayUrl;
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;
    let activeRecordId = null;
    let searchTimer = null;
    let currentRecords = [];
    let activeFilters = { includeSearch: true, includeDateRange: true };

    const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (character) => ({
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#039;',
    })[character]);

    const localDate = () => {
        if (modal.dataset.today) return modal.dataset.today;

        const now = new Date();
        const month = String(now.getMonth() + 1).padStart(2, '0');
        const day = String(now.getDate()).padStart(2, '0');
        return `${now.getFullYear()}-${month}-${day}`;
    };

    const formatDate = (value) => {
        const [year, month, day] = String(value ?? '').slice(0, 10).split('-');
        return year && month && day ? `${day}/${month}/${year}` : '—';
    };

    const formatDateTime = (value) => {
        const timestamp = String(value ?? '').replace('T', ' ').slice(0, 19);
        if (!timestamp) return '—';

        const [date, time] = timestamp.split(' ');
        return date && time ? `${formatDate(date)} ${time}` : timestamp;
    };

    const showNotice = (element, message, isError = true) => {
        if (!element) return;
        element.textContent = message;
        element.dataset.state = isError ? 'error' : 'success';
        element.hidden = false;
    };

    const clearNotice = (element) => {
        if (!element) return;
        element.textContent = '';
        element.hidden = true;
        delete element.dataset.state;
    };

    const requestJson = async (url, options = {}) => {
        const headers = {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...(options.headers ?? {}),
        };

        if (options.body) {
            if (!csrfToken) throw new Error('No se encontró el token de seguridad de la sesión.');
            headers['Content-Type'] = 'application/json';
            headers['X-CSRF-TOKEN'] = csrfToken;
        }

        const response = await fetch(url, { ...options, headers });
        const contentType = response.headers.get('content-type') ?? '';
        if (!contentType.includes('application/json')) {
            throw new Error(response.ok
                ? 'El servidor devolvió una respuesta inesperada.'
                : `No se pudo completar la solicitud (HTTP ${response.status}).`);
        }

        const payload = await response.json();
        if (!response.ok) {
            const validationMessage = Object.values(payload.errors ?? {}).flat()[0];
            throw new Error(validationMessage || payload.message || `No se pudo completar la solicitud (HTTP ${response.status}).`);
        }

        return payload;
    };

    const renderRows = (records) => {
        currentRecords = records;
        const columnCount = canEdit ? 6 : 5;
        if (!records.length) {
            tableBody.innerHTML = `<tr><td colspan="${columnCount}" class="tipo-cambio-empty">No se encontraron tipos de cambio.</td></tr>`;
            countLabel.textContent = 'Mostrando 0 registros';
            return;
        }

        tableBody.innerHTML = records.map((record) => {
            const isActive = String(record.estado) === '1';
            const isManual = String(record.tiporegistro).toUpperCase() === 'M';
            const updatedAt = String(record.fecha_actualizacion ?? '').replace('T', ' ').slice(0, 19);
            const action = canEdit
                ? `<td class="tipo-cambio-action-cell"><button type="button" data-tipo-cambio-edit="${escapeHtml(record.idtipodecambio)}" aria-label="Editar tipo de cambio del ${formatDate(record.fecha)}" class="tipo-cambio-edit-button"><i data-lucide="pencil" class="h-3.5 w-3.5"></i>Editar</button></td>`
                : '';

            return `<tr class="${isActive ? 'tipo-cambio-row--active' : ''}">
                <td class="tipo-cambio-date-cell"><strong>${formatDate(record.fecha)}</strong></td>
                <td class="tipo-cambio-value-cell">S/ ${escapeHtml(record.valor)}</td>
                <td><span class="tipo-cambio-type ${isManual ? 'tipo-cambio-type--manual' : 'tipo-cambio-type--automatic'}">${isManual ? 'Manual' : 'Automatico'}</span></td>
                <td><span class="tipo-cambio-status ${isActive ? 'tipo-cambio-status--active' : 'tipo-cambio-status--past'}">${isActive ? 'Activo' : 'Pasado'}</span></td>
                <td class="tipo-cambio-update-cell"><strong>${escapeHtml(formatDateTime(updatedAt))}</strong><small class="tipo-cambio-username" title="Usuario: ${escapeHtml(record.usuario)}">Usuario: ${escapeHtml(record.usuario || '—')}</small></td>
                ${action}
            </tr>`;
        }).join('');

        countLabel.textContent = `Mostrando ${records.length} ${records.length === 1 ? 'registro' : 'registros'}`;
        if (typeof window.createIcons === 'function' && window.icons) {
            window.createIcons({ icons: window.icons, nameAttr: 'data-lucide' });
        }
    };

    const loadRecords = async (filters = activeFilters) => {
        activeFilters = filters;
        clearNotice(mainNotice);
        tableBody.innerHTML = `<tr><td colspan="${canEdit ? 6 : 5}" class="tipo-cambio-empty">Cargando tipos de cambio...</td></tr>`;

        const url = new URL(recordsUrl, window.location.origin);
        if (filters.includeSearch && searchInput.value.trim()) {
            url.searchParams.set('buscar', searchInput.value.trim());
        }
        if (filters.includeDateRange && fromInput.value) {
            url.searchParams.set('fecha_inicio', fromInput.value);
        }
        if (filters.includeDateRange && toInput.value) {
            url.searchParams.set('fecha_fin', toInput.value);
        }

        try {
            const payload = await requestJson(url.toString());
            modal.dataset.today = payload.fecha_hoy;
            if (syncButton) syncButton.hidden = Boolean(payload.existe_hoy);
            renderRows(payload.data);
            return true;
        } catch (error) {
            tableBody.innerHTML = `<tr><td colspan="${canEdit ? 6 : 5}" class="tipo-cambio-empty">No se pudo cargar el historial.</td></tr>`;
            showNotice(mainNotice, error.message);
            return false;
        }
    };

    const setFormMode = (mode, record = null) => {
        if (!form || !formPanel) return;

        activeRecordId = mode === 'edit' ? record.idtipodecambio : null;
        form.reset();
        clearNotice(formNotice);
        formPanel.hidden = false;
        headerBadge.hidden = false;
        headerBadge.textContent = `Vista dividida · ${mode === 'create' ? 'Registro' : 'Edición'}`;
        layout.classList.add('tipo-cambio-modal--editing');

        const dateInput = form.elements.fecha;
        const valueInput = form.elements.valor;

        if (mode === 'create') {
            formMode.textContent = 'Crear';
            formTitle.textContent = 'Nuevo tipo de cambio';
            formDescription.textContent = 'Ingresa la fecha y el valor del día para registrarlo.';
            dateInput.value = localDate();
            dateInput.max = localDate();
            dateInput.disabled = false;
            valueInput.value = '';
            formMetaUser.textContent = modal.dataset.currentUser || '—';
            formMetaUpdatedRow.hidden = true;
            saveButton.textContent = 'Guardar';
        } else {
            formMode.textContent = 'Editando';
            formTitle.textContent = `Editar registro #${record.idtipodecambio}`;
            formDescription.textContent = `Modificando tipo de cambio del ${formatDate(record.fecha)}.`;
            dateInput.value = String(record.fecha).slice(0, 10);
            dateInput.disabled = true;
            valueInput.value = String(record.valor);
            formMetaUser.textContent = record.usuario || '—';
            formMetaUpdated.textContent = formatDateTime(record.fecha_actualizacion);
            formMetaUpdatedRow.hidden = false;
            saveButton.textContent = 'Actualizar';
        }

        valueInput.focus();
    };

    const closeForm = () => {
        if (!formPanel) return;
        formPanel.hidden = true;
        headerBadge.hidden = true;
        layout.classList.remove('tipo-cambio-modal--editing');
        activeRecordId = null;
        form?.reset();
        clearNotice(formNotice);
    };

    modal.querySelector('[data-tipo-cambio-create]')?.addEventListener('click', () => {
        if (canCreate) setFormMode('create');
    });

    modal.querySelectorAll('[data-tipo-cambio-cancel]').forEach((button) => {
        button.addEventListener('click', closeForm);
    });

    tableBody.addEventListener('click', (event) => {
        const button = event.target.closest('[data-tipo-cambio-edit]');
        if (!button || !canEdit) return;

        const record = currentRecords.find((item) => String(item.idtipodecambio) === button.dataset.tipoCambioEdit);
        if (record) setFormMode('edit', record);
    });

    form?.addEventListener('submit', async (event) => {
        event.preventDefault();
        clearNotice(formNotice);

        const isEditing = activeRecordId !== null;
        if ((isEditing && !canEdit) || (!isEditing && !canCreate)) return;

        const fields = new FormData(form);
        const body = { valor: fields.get('valor') };
        if (!isEditing) body.fecha = fields.get('fecha');

        const url = isEditing
            ? `${modal.dataset.updateBaseUrl}/${encodeURIComponent(activeRecordId)}`
            : modal.dataset.storeUrl;

        saveButton.disabled = true;
        saveButton.textContent = isEditing ? 'Actualizando...' : 'Guardando...';
        try {
            const payload = await requestJson(url, {
                method: isEditing ? 'PATCH' : 'POST',
                body: JSON.stringify(body),
            });
            closeForm();
            if (await loadRecords()) {
                showNotice(mainNotice, payload.message, false);
            }
        } catch (error) {
            showNotice(formNotice, error.message);
        } finally {
            saveButton.disabled = false;
            saveButton.textContent = isEditing ? 'Actualizar' : 'Guardar';
        }
    });

    filterButton?.addEventListener('click', () => {
        loadRecords({ includeSearch: false, includeDateRange: true });
    });
    syncButton?.addEventListener('click', async () => {
        if (!canSync || syncButton.disabled) return;

        clearNotice(mainNotice);
        syncButton.disabled = true;
        if (syncButtonLabel) syncButtonLabel.textContent = 'Actualizando...';

        try {
            const payload = await requestJson(syncTodayUrl, {
                method: 'POST',
                body: JSON.stringify({}),
            });
            await loadRecords();
            showNotice(mainNotice, payload.message, false);
        } catch (error) {
            showNotice(mainNotice, error.message);
            await loadRecords();
        } finally {
            syncButton.disabled = false;
            if (syncButtonLabel) syncButtonLabel.textContent = 'Actualizar hoy';
        }
    });
    searchInput.addEventListener('input', () => {
        window.clearTimeout(searchTimer);
        searchTimer = window.setTimeout(() => {
            loadRecords({ includeSearch: true, includeDateRange: false });
        }, 250);
    });
    searchInput.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            window.clearTimeout(searchTimer);
            loadRecords({ includeSearch: true, includeDateRange: false });
        }
    });
    document.querySelectorAll('[data-tw-target="#tipo-cambio-modal"]').forEach((button) => {
        button.addEventListener('click', loadRecords);
    });
}
