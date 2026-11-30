@if(!empty($ticketContacto))
    <h2 class="mb-3 flex items-center gap-2 border-b pb-2 text-base font-semibold text-slate-800">
        <i data-lucide="user" class="h-5 w-5" aria-hidden="true"></i>
        Tipo de contacto
    </h2>
    <div class="mb-4 flex flex-wrap items-center gap-x-2 gap-y-2 rounded-lg  bg-slate-200 px-4 py-3 text-sm text-slate-900">
        <span class="inline-flex items-center gap-1">
            Nombre del contacto:
        </span>
        <span class="inline-flex items-center gap-1 font-semibold text-slate-900">{{ $ticketContacto->nombreApellido }}</span>
        @if($ticketContacto->tipoDetalle)
            <span>Tipo contacto: <span class="inline-flex items-center gap-1 font-semibold text-slate-900">{{ $ticketContacto->tipoDetalle }}</span></span>
        @endif
        @if($ticketContacto->numero)
            <span>Numero: <span class="inline-flex items-center gap-1 font-semibold text-slate-900">{{ $ticketContacto->numero }}</span></span>
        @endif
        @if($ticketContacto->correo)
            <span>Correo: <span class="inline-flex items-center gap-1 font-semibold text-slate-900">{{ $ticketContacto->correo }}</span></span>
        @endif
    </div>
@endif
