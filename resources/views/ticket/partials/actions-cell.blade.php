<td class="px-1 border-b dark:border-darkmode-300 relative border-dashed py-4 dark:bg-darkmode-600">
    <div class="flex items-center justify-center h-full">
        @php $isResolved = mb_strtolower(trim((string) ($row->estado ?? ''))) === 'resuelto'; @endphp
        @if(mb_strtolower(trim((string) ($row->estado ?? ''))) === 'anulado' && empty($canSeeFlow))
            <span class="inline-flex items-center justify-center rounded-md border px-2 py-1 text-xs font-semibold" style="color: #b91c1c; background-color: #fee2e2;">
                Anulado
            </span>
        @elseif(!$canAttend && empty($canSeeFlow))
            <div class="flex flex-col items-center gap-1">
                <span class="inline-flex items-center justify-center rounded-md border px-2 py-1 text-xs font-semibold text-slate-500 bg-slate-100 border-slate-200">
                    Rastreo
                </span>
            </div>
        @else
            <div class="flex flex-col items-center gap-1">
                <div
                    class="relative inline-flex"
                    data-ticket-vistas-dropdown
                    data-ticket-vistas-url="{{ route('modules.tickets.available-views', ['ticketId' => $row->idticket] + request()->only(['q', 'estado', 'tipo_operacion', 'emisor', 'etapa', 'desde', 'hasta', 'perPage', 'page'])) }}">
                    <button
                        type="button"
                        data-ticket-vistas-toggle
                        aria-haspopup="menu"
                        aria-expanded="false"
                        class="inline-flex items-center justify-center rounded-md border px-2 py-1 text-xs font-semibold transition duration-200"
                        style="{{ $isResolved ? 'background-color: #15803d; color: #FFFFFF;' : 'color: #ffffff; background-color: #c71010;' }}">
                        {{ !$canAttend ? 'Ver flujo' : ($isResolved ? 'Finalizado' : 'Gestionar') }}
                    </button>
                    <div
                        data-ticket-vistas-menu
                        role="menu"
                        class="fixed z-[99999] hidden max-h-64 min-w-56 overflow-y-auto rounded-md border border-slate-200 bg-white py-1 text-left text-xs shadow-xl">
                    </div>
                </div>
            </div>
        @endif
    </div>
</td>
