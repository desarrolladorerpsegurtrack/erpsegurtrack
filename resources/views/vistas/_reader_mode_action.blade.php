@if(($readerMode ?? false) && ($canEditCompletedView ?? false))
    <a href="{{ $editUrl }}"
        data-ticket-reader-mode="edit"
        data-ticket-reader-mode-action
        data-lock-resource="{{ $lockResource ?? 'ticket.vista' }}"
        data-lock-id="{{ $lockId ?? ($ticket->idticket ?? '') }}"
        data-vista-id="{{ $vista->idvista ?? '' }}"
        class="inline-flex items-center justify-center rounded-md border border-primary px-4 py-2 text-sm font-semibold text-primary transition duration-200 hover:bg-primary/10">
        <i data-lucide="pencil" class="mr-2 h-4 w-4"></i>
        Editar
    </a>
@endif
@php
    $canReturnFromVista3 = collect($returnedEquipmentUnits ?? [])
        ->contains(fn ($returnInfo) =>
            (int) ($returnInfo['from_view'] ?? 0) === 4
            && (string) ($returnInfo['status'] ?? '') === 'returned'
        );
@endphp
@if(($readerMode ?? false) && ($canAddPartial ?? false))
    <a href="{{ $partialUrl }}"
        data-ticket-reader-mode="partial"
        data-ticket-reader-mode-action
        data-lock-resource="{{ $lockResource ?? 'ticket.vista' }}"
        data-lock-id="{{ $lockId ?? ($ticket->idticket ?? '') }}"
        data-vista-id="{{ $vista->idvista ?? '' }}"
        data-can-correct-vista1="{{ !empty($canCorrectVista1Assignments) ? 'true' : 'false' }}"
        data-can-correct-vista2="{{ !empty($canCorrectVista2Assignments) ? 'true' : 'false' }}"
        data-can-edit-current-data="{{ !empty($canEditPartialCurrentData) ? 'true' : 'false' }}"
        data-can-update-contact="{{ !empty($canUpdateContactInPartial) ? 'true' : 'false' }}"
        data-can-return-from-vista3="{{ $canReturnFromVista3 ? 'true' : 'false' }}"
        data-confirm-label="{{ ($returnToDispatch ?? false) ? 'Confirmar' : (($nextRule ?? null) ? 'Continuar' : 'Confirmar datos pendientes') }}"
        class="inline-flex items-center justify-center rounded-md border border-primary px-4 py-2 text-sm font-semibold text-primary transition duration-200 hover:bg-primary/10">
        <i data-lucide="plus" class="mr-2 h-4 w-4"></i>
        Agregar datos pendientes
    </a>
@endif
@if($readerMode ?? false)
    <a href="{{ $ticketUrl ?? '#' }}"
        data-ticket-reader-mode-action
        class="inline-flex items-center justify-center rounded-md border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 transition duration-200 hover:bg-slate-100">
        <i data-lucide="arrow-left" class="mr-2 h-4 w-4"></i>
        Volver
    </a>
    <script>
        (() => {
            const initialize = () => {
                const fieldset = document.querySelector('fieldset[disabled]');
                if (!fieldset) return;
                const modeLinks = Array.from(document.querySelectorAll('[data-ticket-reader-mode-action]'));
                const startLinks = modeLinks.filter((link) => link.dataset.ticketReaderMode);
                const form = fieldset.querySelector('form[data-lock-action="ticket.vista"]');
                const partialEditorFieldsets = Array.from(fieldset.querySelectorAll('[data-partial-editor-fieldset]'));
                const initialSelectDisabled = new Map(
                    Array.from(fieldset.querySelectorAll('select'))
                        .map((select) => [select, select.disabled])
                );

                let activeMode = null;
                let activeLock = null;
                let beforeUnloadHandler = null;
                let originalDisabled = new Map();
                let originalReadOnly = new Map();
                const originalPartialEditorDisabled = new Map(
                    partialEditorFieldsets.map((partialFieldset) => [partialFieldset, partialFieldset.disabled])
                );
                const originalPartialEditorHidden = new Map(
                    partialEditorFieldsets
                        .map((partialFieldset) => partialFieldset.closest('[data-partial-assignment-editor]'))
                        .filter(Boolean)
                        .map((editor) => [editor, editor.hidden])
                );
                let originalAction = null;
                let originalNoValidate = form?.noValidate ?? false;
                const getRowCompletionCheckboxes = () => Array.from(
                    document.querySelectorAll('input[data-row-completion-item]')
                ).filter((checkbox) => checkbox.form === form);

                const updateSelectWidgets = () => {
                    if (!form) return;
                    fieldset.querySelectorAll('select').forEach((select) => {
                        if (!select.tomselect) return;
                        if (fieldset.disabled
                            || Boolean(select.closest('fieldset[disabled]'))
                            || initialSelectDisabled.get(select)) {
                            select.tomselect.disable();
                        } else {
                            select.tomselect.enable();
                        }
                    });
                };

                const disableReaderWidgets = () => {
                    document.querySelectorAll('select').forEach((select) => {
                        if (!select.matches(':disabled') || !select.tomselect) return;
                        select.tomselect.close();
                        select.tomselect.disable();
                    });

                    document.querySelectorAll('.leaflet-container, [data-reference-map]').forEach((map) => {
                        if (!map.closest('fieldset[disabled]')) return;
                        if (!map.dataset.readerModeDisabled) {
                            map.dataset.readerModePointerEvents = map.style.pointerEvents;
                            map.dataset.readerModeTabIndex = map.getAttribute('tabindex') ?? '__none__';
                            map.dataset.readerModeAriaDisabled = map.getAttribute('aria-disabled') ?? '__none__';
                        }
                        map.style.pointerEvents = 'none';
                        map.tabIndex = -1;
                        map.setAttribute('aria-disabled', 'true');
                        map.querySelectorAll('.leaflet-control-zoom').forEach((control) => {
                            if (!control.dataset.readerModeDisplay) {
                                control.dataset.readerModeDisplay = control.style.display;
                            }
                            control.style.display = 'none';
                        });
                        map.dataset.readerModeDisabled = 'true';
                    });
                };

                const enableReaderWidgets = () => {
                updateSelectWidgets();
                document.querySelectorAll('[data-reader-mode-disabled="true"]').forEach((map) => {
                    map.style.pointerEvents = map.dataset.readerModePointerEvents || '';
                    if (map.dataset.readerModeTabIndex === '__none__') {
                        map.removeAttribute('tabindex');
                    } else if (map.dataset.readerModeTabIndex !== undefined) {
                        map.setAttribute('tabindex', map.dataset.readerModeTabIndex);
                    }
                    if (map.dataset.readerModeAriaDisabled === '__none__') {
                        map.removeAttribute('aria-disabled');
                    } else if (map.dataset.readerModeAriaDisabled !== undefined) {
                        map.setAttribute('aria-disabled', map.dataset.readerModeAriaDisabled);
                    }
                    map.querySelectorAll('.leaflet-control-zoom').forEach((control) => {
                        control.style.display = control.dataset.readerModeDisplay || '';
                    });
                    delete map.dataset.readerModeDisabled;
                });
            };

            const addHiddenInput = (name, value, id = '') => {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = name;
                input.value = value;
                input.dataset.liveModeGenerated = 'true';
                if (id) input.id = id;
                form.append(input);
                return input;
            };

            const ensureHiddenInput = (name, value, id = '') => {
                let input = Array.from(form.querySelectorAll('input[type="hidden"]'))
                    .find((candidate) => candidate.name === name);
                if (!input && id) {
                    input = Array.from(form.querySelectorAll('input[type="hidden"]'))
                        .find((candidate) => candidate.id === id);
                }
                if (!input) input = addHiddenInput(name, value, id);
                input.name = name;
                input.value = value;
                if (id) input.id = id;
                return input;
            };

            const ensureLockInput = (id, value) => {
                let input = Array.from(form.querySelectorAll('input[type="hidden"]'))
                    .find((candidate) => candidate.id === id);
                if (!input) input = addHiddenInput('', value, id);
                input.value = value;
                return input;
            };

            const setControlDisabled = (control, disabled) => {
                if (!originalDisabled.has(control)) {
                    originalDisabled.set(control, control.disabled);
                }
                control.disabled = disabled;
            };

            const hasValue = (control) => {
                if (control instanceof HTMLSelectElement) {
                    const selectedOptions = control.multiple
                        ? Array.from(control.selectedOptions)
                        : [control.selectedOptions[0]].filter(Boolean);
                    return selectedOptions.some((option) => option.value.trim() !== '');
                }
                if (control instanceof HTMLInputElement) {
                    if (control.type === 'hidden' || control.type === 'submit' || control.type === 'button') return false;
                    if (control.type === 'checkbox' || control.type === 'radio') return control.checked;
                    return control.value.trim() !== '';
                }
                return false;
            };

            const canEditAssignment = (control, link) => {
                const name = control.name || '';
                if (control.classList.contains('btn-add-plan') || name.startsWith('placas[') || name.startsWith('planes[')) {
                    return link.dataset.canCorrectVista1 === 'true';
                }
                if (name.startsWith('imeis[')
                    || name.startsWith('component_imeis[')
                    || name.startsWith('numeros[')) {
                    return link.dataset.canCorrectVista2 === 'true';
                }
                if (name.startsWith('operadores[')) {
                    return link.dataset.canCorrectVista1 === 'true'
                        || link.dataset.canCorrectVista2 === 'true';
                }
                return false;
            };

            const setControlReadOnly = (control, readOnly) => {
                if (!(control instanceof HTMLInputElement || control instanceof HTMLTextAreaElement)) return;
                if (!originalReadOnly.has(control)) {
                    originalReadOnly.set(control, control.readOnly);
                }
                control.readOnly = readOnly;
            };

            const lockStoredPartialValues = (link) => {
                const canEditCurrentData = link.dataset.canEditCurrentData === 'true';
                const canUpdateContact = link.dataset.canUpdateContact === 'true';
                fieldset.querySelectorAll('input, select, textarea, button').forEach((control) => {
                    if (control.closest('tbody tr') || control.type === 'hidden') return;
                    if (control.id === 'abrir-modal-contacto') {
                        const contactInput = fieldset.querySelector('#contacto_idcontacto');
                        if (!canUpdateContact && contactInput && contactInput.value.trim() !== '') {
                            setControlDisabled(control, true);
                        }
                        return;
                    }

                    const name = control.name || '';
                    const isCredential = name.startsWith('credenciales[');
                    const isCurrentViewData = name === 'comentario' || name.startsWith('referencia_cliente[');
                    if (!hasValue(control) || (!isCredential && !isCurrentViewData) || canEditCurrentData) return;
                    if (isCredential) {
                        setControlReadOnly(control, true);
                    } else {
                        setControlDisabled(control, true);
                    }
                });

                const reference = fieldset.querySelector('[data-ticket-reference]');
                const locationInput = reference?.querySelector('[data-reference-location-search]');
                if (!canEditCurrentData && locationInput && locationInput.value.trim() !== '') {
                    const searchButton = reference.querySelector('[data-reference-location-search-button]');
                    if (searchButton) setControlDisabled(searchButton, true);
                    const map = reference.querySelector('[data-reference-map]');
                    if (map && !map.dataset.partialModeDisabled) {
                        map.dataset.partialModePointerEvents = map.style.pointerEvents;
                        map.style.pointerEvents = 'none';
                        map.dataset.partialModeDisabled = 'true';
                    }
                }
            };

            const enablePartialMode = (link) => {
                const rowCheckboxes = getRowCompletionCheckboxes();
                rowCheckboxes.forEach((checkbox) => {
                    if (!checkbox.checked || checkbox.disabled) return;
                    addHiddenInput(checkbox.name, checkbox.value);
                    setControlDisabled(checkbox, true);
                });
                if (rowCheckboxes.length > 0) {
                    ensureHiddenInput('row_completion_present', '1');
                }

                Array.from(document.querySelectorAll('tbody tr'))
                    .filter((row) => Array.from(row.querySelectorAll('input[data-row-completion-item]'))
                        .some((checkbox) => checkbox.form === form))
                    .forEach((row) => {
                        const rowCheckbox = row.querySelector('input[data-row-completion-item]');
                        const returnedRow = row.dataset.returnedRow === 'true'
                            || row.textContent.includes('Devuelto');
                        if (returnedRow || row.dataset.persistedUnit === 'true') return;

                        row.querySelectorAll('input, select, textarea, button').forEach((control) => {
                            if (control === rowCheckbox || control.type === 'hidden') return;
                            const hasStoredPlan = control.classList.contains('btn-add-plan')
                                && Array.from(row.querySelectorAll('.plan-hidden-input')).some((input) => input.value.trim() !== '');
                            const hasStoredValue = hasValue(control) || hasStoredPlan;
                            const wasInitiallyDisabled = control instanceof HTMLSelectElement
                                ? initialSelectDisabled.get(control) === true
                                : originalDisabled.get(control) === true;
                            const disabled = wasInitiallyDisabled
                                || (hasStoredValue && !canEditAssignment(control, link));
                            setControlDisabled(control, disabled);
                            if (control instanceof HTMLSelectElement && control.tomselect) {
                                if (disabled) {
                                    control.tomselect.disable();
                                } else {
                                    control.tomselect.enable();
                                }
                            }
                        });
                    });

                Array.from(document.querySelectorAll('tbody tr[data-nia-partial-locked-row="true"]'))
                    .filter((row) => Array.from(row.querySelectorAll('input[data-row-completion-item]'))
                        .some((checkbox) => checkbox.form === form && checkbox.checked))
                    .forEach((row) => {
                        row.querySelectorAll('input, select, textarea, button').forEach((control) => {
                            if (control.type === 'hidden') return;
                            setControlDisabled(control, true);
                            if (control instanceof HTMLSelectElement && control.tomselect) {
                                control.tomselect.disable();
                            }
                        });
                    });

                partialEditorFieldsets.forEach((partialFieldset) => {
                    partialFieldset.disabled = false;
                    const editor = partialFieldset.closest('[data-partial-assignment-editor]');
                    if (editor) editor.hidden = false;
                });
                lockStoredPartialValues(link);
                updateSelectWidgets();
            };

            const resetMode = async () => {
                if (!activeMode) return;
                const runtime = window.ERPRealtime;
                if (activeLock && runtime?.releaseLock) {
                    await runtime.releaseLock(activeLock.resource, activeLock.id);
                    runtime.currentResource = activeLock.previousResource;
                    runtime.currentResourceId = activeLock.previousResourceId;
                    activeLock = null;
                }

                form.querySelectorAll('[data-live-mode-generated="true"]').forEach((input) => input.remove());
                const actionInput = form.querySelector('input[name="action"]');
                if (actionInput && originalAction) {
                    actionInput.value = originalAction.value;
                    actionInput.id = originalAction.id;
                }
                originalDisabled.forEach((disabled, control) => {
                    control.disabled = control instanceof HTMLSelectElement
                        ? initialSelectDisabled.get(control)
                        : disabled;
                });
                originalDisabled = new Map();
                originalReadOnly.forEach((readOnly, control) => {
                    control.readOnly = readOnly;
                });
                originalReadOnly = new Map();
                originalPartialEditorDisabled.forEach((disabled, partialFieldset) => {
                    partialFieldset.disabled = disabled;
                });
                originalPartialEditorHidden.forEach((hidden, editor) => {
                    editor.hidden = hidden;
                });
                fieldset.querySelectorAll('[data-partial-mode-disabled="true"]').forEach((map) => {
                    map.style.pointerEvents = map.dataset.partialModePointerEvents || '';
                    delete map.dataset.partialModeDisabled;
                    delete map.dataset.partialModePointerEvents;
                });
                form.noValidate = originalNoValidate;
                fieldset.disabled = true;
                disableReaderWidgets();
                modeLinks.forEach((link) => {
                    link.hidden = false;
                    link.style.display = '';
                    link.removeAttribute('aria-busy');
                });
                activeMode.remove();
                activeMode = null;
                originalAction = null;
            };

            const startMode = async (link) => {
                if (activeMode) return;
                delete form.dataset.confirmed;
                delete form.dataset.returnRequested;
                const runtime = window.ERPRealtime;
                const resource = link.dataset.lockResource || 'ticket.vista';
                const lockId = link.dataset.lockId || '';
                if (!form || !runtime?.acquireLock || !lockId) {
                    window.location.href = link.href;
                    return;
                }

                modeLinks.forEach((modeLink) => {
                    modeLink.setAttribute('aria-busy', 'true');
                });
                if (!await runtime.acquireLock(resource, lockId)) {
                    modeLinks.forEach((modeLink) => modeLink.removeAttribute('aria-busy'));
                    return;
                }

                activeLock = {
                    resource,
                    id: lockId,
                    previousResource: runtime.currentResource,
                    previousResourceId: runtime.currentResourceId,
                };
                runtime.currentResource = resource;
                runtime.currentResourceId = lockId;
                const topic = `${resource}:${lockId}`;
                if (!runtime.subscribedTopics.has(topic)) {
                    runtime.subscribedTopics.add(topic);
                    runtime.sendWs({ type: 'subscribe', resource, id: lockId });
                }
                runtime.startLockHeartbeat(resource, lockId);

                originalDisabled = new Map(
                    Array.from(fieldset.querySelectorAll('input, select, textarea, button'))
                        .map((control) => [control, control.disabled])
                );
                originalAction = {
                    value: form.querySelector('input[name="action"]')?.value ?? '',
                    id: form.querySelector('input[name="action"]')?.id ?? '',
                };
                originalNoValidate = form.noValidate;

                fieldset.disabled = false;
                ensureHiddenInput('current_vista_id', link.dataset.vistaId || '');
                ensureLockInput('erp-lock-resource', resource);
                ensureLockInput('erp-lock-id', lockId);
                const action = link.dataset.ticketReaderMode === 'partial' ? 'partial_save' : 'edit_save';
                ensureHiddenInput('action', action, 'form-action-input');
                if (action === 'edit_save' && getRowCompletionCheckboxes().length > 0) {
                    ensureHiddenInput('row_completion_present', '1');
                }
                enableReaderWidgets();

                if (action === 'partial_save') {
                    form.noValidate = true;
                    enablePartialMode(link);
                }

                modeLinks.forEach((modeLink) => {
                    modeLink.hidden = true;
                    modeLink.style.display = 'none';
                    modeLink.removeAttribute('aria-busy');
                });

                activeMode = document.createElement('div');
                activeMode.dataset.liveModeActions = 'true';
                activeMode.className = 'mt-6 flex flex-wrap items-center justify-end gap-3';
                const cancelButton = document.createElement('button');
                cancelButton.type = 'button';
                cancelButton.className = 'inline-flex items-center justify-center rounded-md border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 transition duration-200 hover:bg-slate-100';
                cancelButton.textContent = 'Cancelar';
                cancelButton.addEventListener('click', resetMode);
                const canReturnFromVista3 = link.dataset.canReturnFromVista3 === 'true';
                if (action === 'partial_save'
                    && (link.dataset.vistaId === '4'
                        || (link.dataset.vistaId === '3' && canReturnFromVista3))) {
                    const returnButton = document.createElement('button');
                    returnButton.type = 'submit';
                    returnButton.className = 'inline-flex items-center justify-center rounded-md border border-danger bg-white px-4 py-2 text-sm font-semibold text-slate-800 transition hover:bg-amber-100';
                    returnButton.dataset.ticketReturn = 'true';
                    returnButton.textContent = 'Devolver';
                    returnButton.addEventListener('click', (event) => {
                        event.preventDefault();
                        event.stopImmediatePropagation();
                        if (typeof window.handleVista3Return === 'function') {
                            window.handleVista3Return(form, returnButton);
                            return;
                        }
                        form.dataset.returnRequested = 'true';
                        form.requestSubmit(returnButton);
                    });
                    activeMode.append(returnButton, cancelButton);
                } else {
                    activeMode.append(cancelButton);
                }
                const submitButton = document.createElement('button');
                submitButton.type = 'submit';
                submitButton.className = 'inline-flex items-center justify-center rounded-md border px-4 py-2 text-sm font-semibold text-white transition duration-200';
                submitButton.style.backgroundColor = '#c71010';
                submitButton.textContent = action === 'edit_save'
                    ? 'Confirmar'
                    : (link.dataset.confirmLabel || 'Confirmar datos pendientes');
                activeMode.append(submitButton);
                form.append(activeMode);

                if (!beforeUnloadHandler) {
                    beforeUnloadHandler = () => {
                        if (!activeLock || runtime.suppressUnloadRelease) return;
                        runtime.releaseLock(activeLock.resource, activeLock.id);
                    };
                    window.addEventListener('beforeunload', beforeUnloadHandler);
                }
                form.addEventListener('submit', () => {
                    runtime.suppressUnloadRelease = true;
                    window.setTimeout(() => {
                        runtime.suppressUnloadRelease = false;
                    }, 3000);
                });
            };

                disableReaderWidgets();
                new MutationObserver(disableReaderWidgets).observe(document.documentElement, {
                    childList: true,
                    subtree: true,
                });
                if (!form || startLinks.length === 0) return;

                document.addEventListener('click', (event) => {
                    const link = event.target instanceof Element
                        ? event.target.closest('a[data-ticket-reader-mode]')
                        : null;
                    if (!link) return;
                    event.preventDefault();
                    startMode(link);
                });
            };

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', initialize, { once: true });
            } else {
                initialize();
            }
        })();
    </script>
@endif
