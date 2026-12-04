@if(($readerMode ?? false) && ($canEditCompletedView ?? false))
    <a href="{{ $editUrl }}"
        class="inline-flex items-center justify-center rounded-md border border-primary px-4 py-2 text-sm font-semibold text-primary transition duration-200 hover:bg-primary/10">
        <i data-lucide="pencil" class="mr-2 h-4 w-4"></i>
        Editar
    </a>
@endif
@if(($readerMode ?? false) && ($canAddPartial ?? false))
    <a href="{{ $partialUrl }}"
        class="inline-flex items-center justify-center rounded-md border border-primary px-4 py-2 text-sm font-semibold text-primary transition duration-200 hover:bg-primary/10">
        <i data-lucide="plus" class="mr-2 h-4 w-4"></i>
        Agregar datos pendientes
    </a>
@endif
@if($readerMode ?? false)
    <a href="{{ $ticketUrl ?? '#' }}"
        class="inline-flex items-center justify-center rounded-md border border-slate-300 bg-white px-4 py-2 text-sm font-semibold text-slate-700 transition duration-200 hover:bg-slate-100">
        <i data-lucide="arrow-left" class="mr-2 h-4 w-4"></i>
        Volver
    </a>
    <script>
        (() => {
            const disableReaderWidgets = () => {
                document.querySelectorAll('select').forEach((select) => {
                    if (!select.matches(':disabled') || !select.tomselect) return;
                    select.tomselect.close();
                    select.tomselect.disable();
                });

                document.querySelectorAll('.leaflet-container').forEach((map) => {
                    if (!map.closest('fieldset[disabled]')) return;
                    if (map.dataset.readerModeDisabled) return;
                    map.style.pointerEvents = 'none';
                    map.tabIndex = -1;
                    map.setAttribute('aria-disabled', 'true');
                    map.querySelectorAll('.leaflet-control-zoom').forEach((control) => control.remove());
                    map.dataset.readerModeDisabled = 'true';
                });
            };

            disableReaderWidgets();
            new MutationObserver(disableReaderWidgets).observe(document.documentElement, {
                childList: true,
                subtree: true,
            });
        })();
    </script>
@endif
