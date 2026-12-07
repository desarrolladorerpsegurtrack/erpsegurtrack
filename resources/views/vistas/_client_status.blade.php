@php
    $isNewClient = filter_var($clienteNuevo ?? false, FILTER_VALIDATE_BOOLEAN);
@endphp
<span class="ml-auto inline-flex shrink-0 items-center gap-2 rounded-full border px-3 py-1.5 text-xs font-semibold"
    @if($isNewClient)
        style="border-color: #bbf7d0; background-color: #f0fdf4; color: #166534;"
    @else
        style="border-color: #cbd5e1; background-color: #f8fafc; color: #475569;"
    @endif
    aria-label="Tipo de cliente">
    <span class="h-2 w-2 rounded-full" style="background-color: {{ $isNewClient ? '#22c55e' : '#94a3b8' }};" aria-hidden="true"></span>
    {{ $isNewClient ? 'Cliente Nuevo' : 'Cliente no es nuevo' }}
</span>
