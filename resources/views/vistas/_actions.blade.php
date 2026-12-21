@php
    $cancelUrl = $cancelUrl ?? route('modules.tickets.cancel', ['ticketId' => $ticket->idticket]);
    $advanceUrl = $advanceUrl ?? route('modules.tickets.advance', ['ticketId' => $ticket->idticket]);
    $actionLabel = $actionLabel ?? 'Confirmar';
    $actionValue = $actionValue ?? 'complete';
@endphp

@if(!($readerMode ?? false))
<input type="hidden" name="current_vista_id" value="{{ $vista->idvista ?? '' }}">
<input type="hidden" id="erp-lock-resource" value="{{ $lockResource ?? 'ticket.vista' }}">
<input type="hidden" id="erp-lock-id" value="{{ $lockId ?? $ticket->idticket }}">
<input type="hidden" name="action" id="form-action-input" value="{{ $actionValue }}">
@if(($canSaveRowProgress ?? false) && (int) ($vista->idvista ?? 0) !== 7)
    <input type="hidden" name="row_completion_present" value="1">
@endif

<button type="submit" formaction="{{ $cancelUrl }}" formnovalidate
    data-ticket-cancel
    onclick="document.getElementById('form-action-input').name='';"
    class="inline-flex items-center justify-center rounded-md duration-200 border shadow-sm py-2 px-3 rounded-md font-medium cursor-pointer focus:ring-4 focus:ring-primary focus:ring-opacity-20 focus-visible:outline-none dark:focus:ring-slate-700 dark:focus:ring-opacity-50 [&:hover:not(:disabled)]:bg-opacity-90 [&:hover:not(:disabled)]:border-opacity-90 [&:not(button)]:text-center disabled:opacity-70 disabled:cursor-not-allowed border-secondary text-slate-500 dark:border-darkmode-100/40 dark:text-slate-300 [&:hover:not(:disabled)]:bg-secondary/20 [&:hover:not(:disabled)]:dark:bg-darkmode-100/10 border border-slate-600 px-4 py-2 text-sm font-semibold text-slate-600 transition duration-200 hover:bg-slate-100"> 
    Cancelar
</button>

@if($canAdvance ?? false)
    <button type="submit" formaction="{{ $advanceUrl }}"
        @if((int) ($vista->idvista ?? 0) !== 7 && !in_array($actionValue, ['partial_save', 'edit_save'], true)) data-row-completion-submit @endif
        @if((int) ($vista->idvista ?? 0) === 6) data-vista6-status-submit data-default-label="{{ $actionLabel }}" @endif
        class="inline-flex items-center justify-center rounded-md border px-4 py-2 text-sm font-semibold text-white shrink-0 transition duration-200 border shadow-sm inline-flex items-center justify-center py-2 px-3 rounded-md font-medium cursor-pointer focus:ring-4 focus:ring-primary focus:ring-opacity-20 focus-visible:outline-none dark:focus:ring-slate-700 dark:focus:ring-opacity-50 [&:hover:not(:disabled)]:bg-opacity-90 [&:hover:not(:disabled)]:border-opacity-90 [&:not(button)]:text-center disabled:opacity-70 disabled:cursor-not-allowed border-secondary text-slate-500 dark:border-darkmode-100/40 dark:text-slate-300 [&:hover:not(:disabled)]:bg-secondary/20 [&:hover:not(:disabled)]:dark:bg-darkmode-100/10 transition duration-200"
        style="background-color:#c71010;">
        {{ $actionLabel }}
    </button>
@endif
@endif

@once
    @push('scripts')
        <script>
            (() => {
                const rowCheckboxes = (table) => Array.from(
                    table.querySelectorAll('input[data-row-completion-item]')
                ).filter((checkbox) => !checkbox.disabled);

                const validateRowSelection = (form) => {
                    const rows = Array.from(document.querySelectorAll('input[data-row-completion-item]'))
                        .filter((checkbox) => checkbox.form === form && !checkbox.disabled);
                    if (rows.length === 0) return true;

                    rows.forEach((checkbox) => checkbox.setCustomValidity(''));
                    const hasStatusChanges = Array.from(
                        form.querySelectorAll('[data-assignment-status-select]')
                    ).some((select) => select.value !== select.dataset.initialStatus);
                    if (rows.some((checkbox) => checkbox.checked)
                        || form.dataset.allowEmptyRowSelection === 'true'
                        || form.querySelector('[data-vista6-exclusion-comment]')
                        || hasStatusChanges) return true;

                    rows[0].setCustomValidity('Selecciona al menos una fila antes de continuar.');
                    rows[0].reportValidity();
                    return false;
                };

                const syncMasterCheckbox = (table) => {
                    const master = table.querySelector('input[data-row-completion-toggle]');
                    if (!master) return;

                    const rows = rowCheckboxes(table);
                    const checkedCount = rows.filter((checkbox) => checkbox.checked).length;
                    master.checked = rows.length > 0 && checkedCount === rows.length;
                    master.indeterminate = checkedCount > 0 && checkedCount < rows.length;
                };

                const syncAssignmentStatus = (select, updateCompletionSelection) => {
                    const row = select.closest('tr');
                    const checkbox = row && row.querySelector('input[data-row-completion-item]');
                    const isFinalized = select.value === '2';
                    if (checkbox) {
                        checkbox.disabled = !isFinalized;
                        if (updateCompletionSelection) {
                            checkbox.checked = isFinalized;
                        } else if (!isFinalized) {
                            checkbox.checked = false;
                        }
                    }

                    select.style.backgroundColor = isFinalized ? '#dcfce7' : '#fef3c7';
                    select.style.color = isFinalized ? '#166534' : '#92400e';
                    select.style.borderColor = isFinalized ? '#059669' : '#d97706';

                    const form = select.form;
                    if (form) {
                        const statusSubmit = form.querySelector('[data-vista6-status-submit]');
                        if (statusSubmit) {
                            const hasStatusChanges = Array.from(
                                form.querySelectorAll('[data-assignment-status-select]')
                            ).some((statusSelect) => statusSelect.value !== statusSelect.dataset.initialStatus);
                            statusSubmit.textContent = hasStatusChanges
                                ? 'Confirmar'
                                : (statusSubmit.dataset.defaultLabel || statusSubmit.textContent.trim());
                        }
                    }

                    if (updateCompletionSelection && checkbox) {
                        checkbox.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                };

                document.addEventListener('change', (event) => {
                    const target = event.target;
                    if (target instanceof HTMLSelectElement
                        && target.matches('select[data-assignment-status-select]')) {
                        syncAssignmentStatus(target, true);
                        return;
                    }
                    if (!(target instanceof HTMLInputElement)) return;
                    document.querySelectorAll('input[data-row-completion-item]')
                        .forEach((rowCheckbox) => rowCheckbox.setCustomValidity(''));

                    if (target.matches('input[data-row-completion-toggle]')) {
                        const table = target.closest('table');
                        if (!table) return;

                        rowCheckboxes(table).forEach((rowCheckbox) => {
                            rowCheckbox.checked = target.checked;
                        });
                        syncMasterCheckbox(table);
                        return;
                    }

                    if (target.matches('input[data-row-completion-item]')) {
                        const table = target.closest('table');
                        if (table) syncMasterCheckbox(table);
                    }
                });

                document.querySelectorAll('input[data-row-completion-toggle]').forEach((checkbox) => {
                    const table = checkbox.closest('table');
                    if (table) syncMasterCheckbox(table);
                });

                document.querySelectorAll('select[data-assignment-status-select]').forEach((select) => {
                    syncAssignmentStatus(select, false);
                });

                document.addEventListener('click', (event) => {
                    const target = event.target;
                    if (!(target instanceof Element)) return;

                    const submitter = target.closest('button[data-row-completion-submit]');
                    if (!(submitter instanceof HTMLButtonElement)
                        || !(submitter.form instanceof HTMLFormElement)) {
                        return;
                    }

                    if (!validateRowSelection(submitter.form)) event.preventDefault();
                }, true);

                document.addEventListener('submit', (event) => {
                    const form = event.target;
                    if (!(form instanceof HTMLFormElement)) return;

                    const submitter = event.submitter
                        || form.querySelector('button[data-row-completion-submit]');
                    if (!(submitter instanceof HTMLButtonElement)
                        || !submitter.matches('[data-row-completion-submit]')) {
                        return;
                    }

                    if (!validateRowSelection(form)) {
                        event.preventDefault();
                        event.stopImmediatePropagation();
                    }
                }, true);
            })();
        </script>
    @endpush
@endonce