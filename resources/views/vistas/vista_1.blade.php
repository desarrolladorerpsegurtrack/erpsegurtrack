@extends('dashboard.overview-1')
@section('title', $title ?? 'Asignación de Placas y Servicios')
@section('header', $title ?? 'Asignación de Placas y Servicios')
@section('breadcrumb')
    <nav aria-label="breadcrumb" class="flex hidden flex-1 xl:block">
        <ol class="flex items-center text-theme-1">
            <li><a href="{{ route('home') }}">Inicio</a></li>
            <li class="relative ml-5 pl-0.5 before:content-[''] before:w-[14px] before:h-[14px] before:bg-chevron-black before:transform before:rotate-[-90deg] before:bg-[length:100%] before:-ml-[1.125rem] before:absolute before:my-auto before:inset-y-0 text-slate-600 cursor-text">
                <span>{{ $title ?? 'Asignación de Placas y Servicios' }}</span>
            </li>
        </ol>
    </nav>
@endsection
@php
    use App\Support\VehiculoData;
@endphp

@section('content')
    @php $persistedUnitLookup = array_fill_keys($persistedUnits ?? [], true); @endphp
    <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
        <h1 class="inline-flex min-w-0 flex-1 items-center gap-2 rounded-sm pr-2 text-2xl font-semibold text-slate-900">
            <span class="h-5 w-1.5 shrink-0 rounded-full bg-danger" aria-hidden="true"></span>
            <span class="truncate">{{ $title ?? 'Asignación de Placas y Servicios' }}</span>
        </h1>
        <span class="inline-flex shrink-0 items-center rounded-full border border-danger bg-danger px-2.5 py-1 text-xs font-medium text-white"
            aria-label="Paso {{ $currentStep }} de {{ $totalSteps }}">
            Fase {{ $currentStep }} de {{ $totalSteps }}
        </span>
        @include('vistas._reader_mode_action')
    </div>
    @if($readerMode ?? false)
        <fieldset disabled class="contents">
    @endif
    @if(session('error'))
        <div class="mb-4 rounded-md border border-danger/20 bg-danger/10 px-4 py-3 text-sm text-danger" role="alert">
            {{ session('error') }}
        </div>
    @endif
    <div class="box box--stacked grid grid-cols-12">
        <div class="col-span-12 box min-w-0 max-w-full p-5">
            <h2 class="mb-3 flex items-center gap-2 border-b pb-2 text-base font-semibold text-slate-800">
                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" data-lucide="file-text" class="lucide lucide-file-text h-4 w-4 shrink-0 text-slate-500" aria-hidden="true"><path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" x2="8" y1="13" y2="13"></line><line x1="16" x2="8" y1="17" y2="17"></line><line x1="10" x2="8" y1="9" y2="9"></line></svg>
                Información de la Cotización
            </h2>
            @if(isset($cotizaciones) && count($cotizaciones) > 0)
                @php
                    $cotizacionesToShow = collect($cotizaciones)->take(1);
                    $cotizacionesComentarios = $cotizacionesComentarios ?? collect([]);
                    $hasAssignableItems = isset($servicios) && count($servicios) > 0;
                @endphp
                <div class="mb-4 overflow-x-auto">
                    <div class="grid items-stretch gap-4" style="min-width: 640px; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);">
                        @foreach($cotizacionesToShow as $cot)
                            @php
                                $fechaEmision = data_get($cot, 'fechaEmision') ?? data_get($cot, 'fechaHoraEmision');
                                $clienteDocumento = preg_replace('/\D/', '', data_get($cot, 'cliente_idcliente', ''));
                                $clienteTipo = strlen($clienteDocumento) === 8 ? 'DNI' : (strlen($clienteDocumento) > 8 ? 'RUC' : 'Documento');
                                $grupoCliente = trim((string) data_get($cot, 'grupo_cliente_label', ''));
                            @endphp
                            <div class="min-w-0" style="padding: 18px 20px; border: 2px solid #93c5fd; border-radius: 12px; background-color: #eff6ff;">
                                <h3 class="mb-4 flex items-center gap-3 text-lg font-bold text-slate-900">
                                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full" style="background-color: #dbeafe; color: #2563eb;">
                                        <i data-lucide="user" class="h-5 w-5" aria-hidden="true"></i>
                                    </span>
                                    Datos del Cliente
                                </h3>
                                <div class="space-y-2 text-sm text-slate-800">
                                    <div class="mb-2 break-words"><strong class="font-semibold text-slate-900">Fecha Emisión:</strong> @include('vistas._copyable_value', ['value' => $fechaEmision ? \Carbon\Carbon::parse($fechaEmision)->format('d/m/Y H:i') : '-', 'label' => 'fecha de emisión'])</div>
                                    <div class="mb-2 break-words"><strong class="font-semibold text-slate-900">{{ $clienteTipo }}:</strong> @include('vistas._copyable_value', ['value' => data_get($cot, 'cliente_idcliente', '-'), 'label' => $clienteTipo])</div>
                                    <div class="mb-2 break-words"><strong class="font-semibold text-slate-900">Cliente:</strong> @include('vistas._copyable_value', ['value' => $cot->razonSocial ?? $cot->nombreComercial ?? $cot->cliente_label ?? '-', 'label' => 'cliente'])</div>
                                    <div class="mb-2 break-words"><strong class="font-semibold text-slate-900">Correo:</strong> @include('vistas._copyable_value', ['value' => $cot->correo ?? $cot->cliente_correo ?? 'No tiene correo', 'label' => 'correo'])</div>
                                    <div class="mb-2 break-words"><strong class="font-semibold text-slate-900">Teléfono:</strong> @include('vistas._copyable_value', ['value' => $cot->telefono ?? $cot->cliente_telefono ?? 'No tiene teléfono', 'label' => 'teléfono'])</div>
                                    <div class="mb-2 break-words"><strong class="font-semibold text-slate-900">Dirección:</strong> @include('vistas._copyable_value', ['value' => $cot->direccion ?? $cot->cliente_direccion ?? 'No tiene dirección', 'label' => 'dirección'])</div>
                                    <div class="mb-2 break-words"><strong class="font-semibold text-slate-900">Grupo Cliente:</strong> @include('vistas._copyable_value', ['value' => $grupoCliente !== '' ? $grupoCliente : 'No tiene grupo', 'label' => 'grupo de cliente'])</div>
                                </div>
                            </div>

                            <div class="min-w-0" style="padding: 16px 20px; border: 2px solid #fde68a; border-radius: 12px; background-color: #fffbeb;">
                                <h3 class="mb-4 flex items-center gap-3 text-base font-bold text-slate-900">
                                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full" style="background-color: #fef3c7; color: #d97706;">
                                        <i data-lucide="message-circle" class="h-5 w-5" aria-hidden="true"></i>
                                    </span>
                                    Comentarios de la Cotización
                                </h3>
                                @if($cotizacionesComentarios->isNotEmpty())
                                    <ol class="m-0 space-y-1 pl-5 text-sm text-slate-700">
                                        @foreach($cotizacionesComentarios as $comentario)
                                            @if(!empty($comentario->comentario))
                                                <li class="mb-3 list-decimal break-words">{{ $comentario->comentario }}</li>
                                            @endif
                                        @endforeach
                                    </ol>
                                @else
                                    <div class="pl-5 text-sm text-slate-600">No hay comentarios</div>
                                @endif
                            </div>
                        @endforeach
                        <div class="min-w-0" style="padding: 16px 20px; border: 2px solid #fca5a5; border-radius: 12px; background-color: #fef2f2;">
                            <h3 class="mb-3 flex items-center gap-3 text-base font-bold text-slate-900">
                                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full" style="background-color: #fee2e2; color: #dc2626;">
                                    <i data-lucide="package" class="h-5 w-5" aria-hidden="true"></i>
                                </span>
                                Planes, Servicios, Productos, Sensores y Accesorios Disponibles a Asignar:
                            </h3>
                            @if($hasAssignableItems)
                                <ul class="space-y-1 pl-8 text-sm text-slate-700">
                                    @foreach($servicios as $srv)
                                        @php
                                            $tipoNombre = mb_strtolower((string) ($srv->tipo_nombre ?? ''), 'UTF-8');
                                            $periodoPlan = str_contains($tipoNombre, 'plan')
                                                ? \App\Support\ServicePeriod::label($srv->periodo ?? null)
                                                : '';
                                        @endphp
                                        <li class="mb-2 list-disc marker:text-red-600 break-words">
                                            <strong>{{ (int) $srv->cantidad }}x</strong> {{ $srv->producto }}
                                            @if($periodoPlan !== '')
                                                - {{ $periodoPlan }}
                                            @endif
                                            @php
                                                $tipoGeneral = ucfirst(\App\Support\TicketAssignmentCategory::forService(
                                                    $srv->tipo_nombre ?? null,
                                                    $srv->usaRedMovil ?? null
                                                ));
                                            @endphp
                                            ({{ $tipoGeneral }})
                                        </li>
                                    @endforeach
                                </ul>
                            @else
                                <p class="m-0 text-sm text-slate-600">No hay elementos disponibles para asignar.</p>
                            @endif
                            @if($hasAssignableItems)
                                <p class="mt-3 text-sm font-medium" style="color: #dc2626;">* Debes asignar todos estos elementos entre
                                    los equipos mostrados abajo.</p>
                            @endif
                        </div>
                        <div class="min-w-0" style="padding: 2px 2px;">
                            <h3 class="mb-2 flex items-center gap-3 text-base font-bold text-slate-900">
                                <span class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full" style="background-color: #334155; color: #ffffff;">
                                    <i data-lucide="bookmark" class="h-4 w-4" aria-hidden="true"></i>
                                </span>
                                Referencia del cliente
                            </h3>
                            @php
                                $referenciaCliente = data_get($tempData ?? [], 'referencia_cliente', []);
                                $partialModeAvailable = ($partialMode ?? false)
                                    || (($readerMode ?? false) && ($canAddPartial ?? false));
                                $fechaInicioPorDefecto = \Carbon\Carbon::tomorrow()->setTime(8, 0)->format('Y-m-d\TH:i');
                                $fechaFinPorDefecto = \Carbon\Carbon::tomorrow()->setTime(23, 59)->format('Y-m-d\TH:i');
                                $canEditStoredReference = !$partialModeAvailable || !empty($canEditPartialCurrentData);
                                $storedLocation = trim((string) data_get($referenciaCliente, 'ubicacion', '')) !== ''
                                    || trim((string) data_get($referenciaCliente, 'latitud', '')) !== ''
                                    || trim((string) data_get($referenciaCliente, 'longitud', '')) !== '';
                            @endphp
                            <div data-ticket-reference class="space-y-2">
                                <div class="grid grid-cols-2 gap-2 mb-2">
                                    <label class="block text-xs font-medium text-slate-600">
                                        Fecha y hora de inicio *
                                        <input form="asignacion-form" type="datetime-local" name="referencia_cliente[fecha_inicio]"
                                            value="{{ old('referencia_cliente.fecha_inicio', data_get($referenciaCliente, 'fecha_inicio', $partialModeAvailable ? '' : $fechaInicioPorDefecto)) }}"
                                            required @disabled(!$canEditStoredReference && trim((string) data_get($referenciaCliente, 'fecha_inicio', '')) !== '') class="form-control mt-1 w-full rounded-lg border border-slate-300 px-2 py-2 text-xs text-slate-900">
                                        @error('referencia_cliente.fecha_inicio')
                                            <span class="mt-1 block text-xs text-danger">{{ $message }}</span>
                                        @enderror
                                    </label>
                                    <label class="block text-xs font-medium text-slate-600">
                                        Fecha y hora de fin *
                                        <input form="asignacion-form" type="datetime-local" name="referencia_cliente[fecha_fin]"
                                            value="{{ old('referencia_cliente.fecha_fin', data_get($referenciaCliente, 'fecha_fin', $partialModeAvailable ? '' : $fechaFinPorDefecto)) }}"
                                            required @disabled(!$canEditStoredReference && trim((string) data_get($referenciaCliente, 'fecha_fin', '')) !== '') class="form-control mt-1 w-full rounded-lg border border-slate-300 px-2 py-2 text-xs text-slate-900">
                                        @error('referencia_cliente.fecha_fin')
                                            <span class="mt-1 block text-xs text-danger">{{ $message }}</span>
                                        @enderror
                                    </label>
                                </div>
                                <label class="block text-xs font-medium text-slate-600">
                                    Ubicación de referencia (opcional)
                                    <span class="ticket-reference-location-search mt-1">
                                        <input form="asignacion-form" type="search" maxlength="200" name="referencia_cliente[ubicacion]"
                                            value="{{ old('referencia_cliente.ubicacion', data_get($referenciaCliente, 'ubicacion', '')) }}"
                                            placeholder="Busca una dirección (opcional)" autocomplete="off"
                                            data-reference-location-search
                                            @disabled(!$canEditStoredReference && $storedLocation)
                                            class="form-control min-w-0 flex-1 rounded-lg border border-slate-300 px-2 py-2 text-xs text-slate-900">
                                        <button type="button" data-reference-location-search-button
                                            @disabled(!$canEditStoredReference && $storedLocation)
                                            class="shrink-0 rounded-lg bg-danger px-3 py-2 text-xs font-semibold text-white">
                                            Buscar
                                        </button>
                                        <input form="asignacion-form" type="hidden" name="referencia_cliente[latitud]"
                                            value="{{ old('referencia_cliente.latitud', data_get($referenciaCliente, 'latitud', '')) }}"
                                            @disabled(!$canEditStoredReference && $storedLocation)
                                            data-reference-latitude>
                                        <input form="asignacion-form" type="hidden" name="referencia_cliente[longitud]"
                                            value="{{ old('referencia_cliente.longitud', data_get($referenciaCliente, 'longitud', '')) }}"
                                            @disabled(!$canEditStoredReference && $storedLocation)
                                            data-reference-longitude>
                                    </span>
                                    <span class="ticket-reference-search-results" data-reference-location-results hidden></span>
                                    <span class="mt-1 block text-[11px] font-normal text-slate-500" data-reference-location-message>
                                        Si no tienes la ubicación de referencia del cliente, puedes dejar este campo vacío.
                                    </span>
                                    @error('referencia_cliente.ubicacion')
                                        <span class="mt-1 block text-xs text-danger">{{ $message }}</span>
                                    @enderror
                                    @error('referencia_cliente.latitud')
                                        <span class="mt-1 block text-xs text-danger">{{ $message }}</span>
                                    @enderror
                                    @error('referencia_cliente.longitud')
                                        <span class="mt-1 block text-xs text-danger">{{ $message }}</span>
                                    @enderror
                                </label>
                                <div class="ticket-reference-map {{ !$canEditStoredReference && $storedLocation ? 'pointer-events-none opacity-60' : '' }}" data-reference-map aria-label="Mapa para seleccionar ubicación"></div>
                            </div>
                        </div>
                    </div>
                </div>
                    @php
                    $selectedContactoId = old(
                        'contacto_idcontacto',
                        data_get($tempData ?? [], 'contacto_general_id', $ticket->contacto_idcontacto ?? '')
                    );
                    $selectedContacto = collect($contactosCliente ?? [])
                        ->first(fn ($contacto) => (string) data_get($contacto, 'id', '') === (string) $selectedContactoId);
                    @endphp
                    <div class="flex flex-col gap-1 border-b pb-2 mb-4 md:flex-row md:items-center md:justify-between">
                        <h2 class="flex items-center gap-2 text-base font-semibold text-slate-800">
                            <i data-lucide="car-front" class="h-4 w-4 shrink-0 text-slate-500" aria-hidden="true"></i>
                            Asignación por Equipo
                        </h2>
                        <div class="flex flex-wrap items-center gap-2">
                            <button type="button"
                                class="inline-flex items-center justify-center rounded-md border px-4 py-2 text-sm font-semibold text-white transition duration-200 bg-danger" onclick="abrirModalPlaca()">
                                <i data-lucide="plus" class="w-4 h-4 mr-1"></i>
                                <span>Añadir Placa / Vehículo</span>
                            </button>
                            <div class="flex flex-wrap items-center gap-1">
                                <button type="button" id="abrir-modal-contacto"
                                    class="inline-flex items-center justify-center rounded-md border px-4 py-2 text-sm font-semibold text-white transition" style="background-color: #334155;"
                                    @disabled(empty($clienteId) || (($partialMode ?? false) && !empty($ticket->contacto_idcontacto) && empty($canUpdateContactInPartial)))>
                                    <i data-lucide="contact" class="mr-1 h-4 w-4"></i>
                                    <span>Contacto general *</span>
                                </button>
                                <span id="contacto-seleccionado-label" class="text-sm text-slate-900 font-semibold ">
                                    {{ $selectedContacto['label'] ?? ($selectedContactoId ? 'Contacto seleccionado' : 'Sin contacto seleccionado') }}
                                </span>
                            </div>
                            @if(!empty($isGestionesWorkflow))
                                @php
                                    $clienteNuevoSeleccionado = filter_var(
                                        old('cliente_nuevo', data_get($tempData ?? [], 'cliente_nuevo', false)),
                                        FILTER_VALIDATE_BOOLEAN
                                    );
                                @endphp
                                <div class="flex flex-wrap items-center gap-1">
                                    <span class="text-sm text-slate-700">Cliente nuevo:</span>
                                    <span class="cliente-nuevo-control">
                                        <span class="text-sm text-slate-700">No</span>
                                        <label class="cliente-nuevo-switch" for="cliente-nuevo-switch">
                                            <input
                                                id="cliente-nuevo-switch"
                                                type="checkbox"
                                                aria-label="Cliente nuevo"
                                                @checked($clienteNuevoSeleccionado)
                                                onchange="document.getElementById('cliente-nuevo-input').value = this.checked ? '1' : '0'">
                                            <span class="cliente-nuevo-switch-track" aria-hidden="true"></span>
                                        </label>
                                        <span class="text-sm text-slate-700">Sí</span>
                                    </span>
                                </div>
                            @endif
                        </div>
                    </div>

                    <form id="asignacion-form" method="POST" action="{{ $advanceUrl ?? '#' }}" data-options-refresh-url="{{ route('modules.tickets.assignment-options', ['ticketId' => $ticket->idticket, 'vistaId' => 1]) }}" data-lock-action="ticket.vista" @if($partialMode ?? false) novalidate @endif>
                        @csrf
                        <input type="hidden" name="current_vista_id" value="{{ $vista->idvista ?? '' }}">
                        <input type="hidden" name="action" value="{{ $actionValue ?? 'save' }}">
                        <input type="hidden" name="planes_present" value="1">
                        @if(!empty($isGestionesWorkflow))
                            <input type="hidden" id="cliente-nuevo-input" name="cliente_nuevo" value="{{ $clienteNuevoSeleccionado ? '1' : '0' }}">
                        @endif
                        <input type="hidden" id="contacto_idcontacto" name="contacto_idcontacto" value="{{ $selectedContactoId }}">
                        <input type="hidden" id="erp-lock-resource" value="{{ $lockResource ?? 'ticket.vista' }}">
                        <input type="hidden" id="erp-lock-id" value="{{ $lockId ?? ($ticket->idticket ?? '') }}">

                        @if(isset($equipamiento) && count($equipamiento) > 0)
                            @php
                                $categoriasAsignacion = [
                                    'plan' => 'Planes',
                                    'servicio' => 'Servicios',
                                    'producto' => 'Productos',
                                    'sensor' => 'Sensores',
                                    'accesorio' => 'Accesorios',
                                ];
                                $categoriasDisponibles = collect($servicios ?? [])
                                    ->map(function ($servicio) {
                                        return \App\Support\TicketAssignmentCategory::forService(
                                            $servicio->tipo_nombre ?? null,
                                            $servicio->usaRedMovil ?? null
                                        );
                                    })
                                    ->unique()
                                    ->all();
                                $categoriasAsignacion = array_intersect_key($categoriasAsignacion, array_flip($categoriasDisponibles));
                                $tablaMinWidth = 1116 + (count($categoriasAsignacion) * 320);
                            @endphp
                            <div id="form-validation-error" class="hidden mb-4 rounded-md border border-danger/20 bg-danger/10 px-4 py-3 text-sm text-danger"></div>
                            <div class="mb-6 w-full min-w-0 max-w-full overflow-hidden rounded-3xl border border-slate-300 bg-slate-50 shadow-sm">
                                <div class="assignment-table-scroll w-full min-w-0 max-w-full overflow-x-auto overscroll-x-contain">
                                    <table class="min-w-full table-fixed text-left text-sm text-slate-600"
                                        style="width: 100%; min-width: {{ $tablaMinWidth }}px;">
                                    <thead class="bg-slate-200 text-xs uppercase tracking-[0.16em] text-slate-700">
                                        <tr>
                                            <th class="whitespace-nowrap px-2 py-3 text-center" style="width: 64px;">
                                                <input type="checkbox" data-row-completion-toggle
                                                    class="h-7 w-7" style="width: 28px !important; height: 28px !important; min-width: 28px !important; min-height: 28px !important; color: #c71010 !important; accent-color: #c71010 !important; border: 2px solid #c71010 !important; --tw-ring-color: rgba(180, 27, 41, 0.2) !important;"
                                                    aria-label="Marcar o desmarcar todas las filas">
                                            </th>
                                            <th class="whitespace-nowrap px-4 py-3" style="width: 300px;">Producto</th>
                                            <th class="whitespace-nowrap px-4 py-3 text-center" style="width: 72px;">Mapa</th>
                                            <th class="whitespace-nowrap px-4 py-3" style="width: 220px;">Placa / Vehículo</th>
                                            <th class="whitespace-nowrap px-4 py-3" style="width: 240px;">Operador</th>
                                            <th class="whitespace-nowrap px-4 py-3" style="width: 220px;">Plataforma</th>
                                            @foreach($categoriasAsignacion as $categoriaLabel)
                                                <th class="whitespace-nowrap px-4 py-3" style="width: 320px;">{{ $categoriaLabel }}</th>
                                            @endforeach
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($equipamiento as $item)
                                            @for($i = 0; $i < (int) $item->cantidad; $i++)
                                                @php
                                                    $unitKey = (string) $item->iddetalleCotizacion . ':' . $i;
                                                    $isPersistedUnit = isset($persistedUnitLookup[$unitKey]);
                                                    $isConfirmedRow = in_array($unitKey, $rowCompletionSelected ?? [], true);
                                                    $confirmationStatus = !empty($rowCompletionSaved) && $isConfirmedRow
                                                        ? 'confirmed'
                                                        : 'pending';
                                                    $planesGuardados = old('planes_present')
                                                        ? old("planes.{$item->iddetalleCotizacion}.{$i}", [])
                                                        : ($item->planes_seleccionados[$i] ?? []);
                                                    $planOperator = collect($planesGuardados)
                                                        ->map(function ($planId) use ($servicios) {
                                                            [$serviceId] = array_pad(explode('_', (string) $planId, 2), 2, '');
                                                            $service = collect($servicios ?? [])->firstWhere('iddetalleCotizacion', $serviceId);
                                                            return $service && str_contains(mb_strtolower((string) ($service->tipo_nombre ?? ''), 'UTF-8'), 'plan')
                                                                ? ($service->operador_idoperador ?? '')
                                                                : '';
                                                        })
                                                        ->first(fn ($operatorId) => trim((string) $operatorId) !== '') ?? '';
                                                    $selectedOperator = old(
                                                        "operadores.{$item->iddetalleCotizacion}.{$i}",
                                                        $item->operadores_seleccionados[$i] ?? $planOperator
                                                    );
                                                    $vehicleProgramming = old(
                                                        "vehiculo_programacion.{$item->iddetalleCotizacion}.{$i}",
                                                        data_get($tempData ?? [], "vehiculo_programacion.{$item->iddetalleCotizacion}.{$i}", [])
                                                    );
                                                    $vehicleProgramming = is_array($vehicleProgramming) ? $vehicleProgramming : [];
                                                    $vehicleProgrammingFields = [
                                                        'fecha_inicio' => $vehicleProgramming['fecha_inicio'] ?? '',
                                                        'fecha_fin' => $vehicleProgramming['fecha_fin'] ?? '',
                                                        'ubicacion' => $vehicleProgramming['ubicacion'] ?? '',
                                                        'latitud' => $vehicleProgramming['latitud'] ?? '',
                                                        'longitud' => $vehicleProgramming['longitud'] ?? '',
                                                        'contacto_idcontacto' => $vehicleProgramming['contacto_idcontacto'] ?? '',
                                                    ];
                                                @endphp
                                                <tr class="planes-container border-t border-slate-300 {{ !empty($showRowConfirmationStatus) && !empty($rowCompletionSaved) && $isConfirmedRow ? 'confirmation-row-confirmed' : 'bg-white' }} {{ $isPersistedUnit && !empty($showRowConfirmationStatus) && !empty($rowCompletionSaved) && $isConfirmedRow ? 'opacity-75' : '' }}"
                                                    data-input-name="planes[{{ $item->iddetalleCotizacion }}][{{ $i }}][]"
                                                    data-row-id="{{ $item->iddetalleCotizacion }}_{{ $i }}"
                                                    data-detail-id="{{ $item->iddetalleCotizacion }}"
                                                    data-persisted-unit="{{ $isPersistedUnit ? 'true' : 'false' }}"
                                                    data-product-key="{{ $item->almacen_idalmacen }}">
                                                    <td class="px-2 py-4 text-center">
                                                        @if(($partialMode ?? false) && $isConfirmedRow)
                                                            <input type="hidden" name="row_completion[{{ $vista->idvista }}][]" value="{{ $unitKey }}">
                                                        @endif
                                                        <input type="checkbox" data-row-completion-item name="row_completion[{{ $vista->idvista }}][]" value="{{ $unitKey }}"
                                                            class="h-7 w-7" style="width: 28px !important; height: 28px !important; min-width: 28px !important; min-height: 28px !important; color: #c71010 !important; accent-color: #c71010 !important; border: 2px solid #c71010 !important; --tw-ring-color: rgba(180, 27, 41, 0.2) !important;"
                                                            aria-label="Marcar fila {{ $i + 1 }} como completada"
                                                            @checked($isPersistedUnit || in_array($unitKey, $rowCompletionSelected ?? [], true))
                                                            @disabled($isPersistedUnit || (($partialMode ?? false) && $isConfirmedRow))>
                                                    </td>
                                                    <td data-label="Producto" class="px-4 py-4 text-slate-900 vertical-align-middle">
                                                        <div class="w-full">
                                                            <div class="flex min-w-0 items-center gap-2">
                                                                <div class="min-w-0 truncate font-medium" title="{{ $item->producto }}">
                                                                    {{ $item->producto }}
                                                                </div>
                                                                @include('vistas._confirmation_status', ['confirmationStatus' => $confirmationStatus])
                                                            </div>
                                                        </div>
                                                    </td>
                                                    <td data-label="Mapa" class="px-4 py-4 text-center vertical-align-middle">
                                                        @foreach($vehicleProgrammingFields as $field => $value)
                                                            <input type="hidden"
                                                                name="vehiculo_programacion[{{ $item->iddetalleCotizacion }}][{{ $i }}][{{ $field }}]"
                                                                value="{{ $value }}" data-vehicle-programming-field="{{ $field }}">
                                                        @endforeach
                                                        <button type="button"
                                                            class="inline-flex flex-col items-center justify-center gap-1 rounded-md border border-slate-300 p-2 text-slate-600 transition hover:bg-slate-100 {{ collect($vehicleProgrammingFields)->filter(fn ($value) => trim((string) $value) !== '')->isNotEmpty() ? 'is-configured' : '' }}"
                                                            title="Personalizar programación" aria-label="Personalizar programación de {{ $item->producto }}" data-vehicle-programming-open
                                                            @disabled($isPersistedUnit || (($partialMode ?? false) && collect($vehicleProgrammingFields)->filter(fn ($value) => trim((string) $value) !== '')->isNotEmpty() && empty($canCorrectVista1Assignments)))>
                                                            <i data-lucide="map-pin" class="h-4 w-4" aria-hidden="true"></i>
                                                            <span class="text-[10px] leading-none" data-vehicle-programming-status>
                                                                {{ collect($vehicleProgrammingFields)->filter(fn ($value) => trim((string) $value) !== '')->isNotEmpty() ? 'Configurado' : 'Configurar' }}
                                                            </span>
                                                        </button>
                                                    </td>

                                                    <td data-label="Placa / Vehículo" class="px-4 py-4 vertical-align-middle">
                                                        @php
                                                            $placaGuardada = $item->placas_seleccionadas[$i] ?? null;
                                                            $selectedPlaca = $placaGuardada ?: old("placas.{$item->iddetalleCotizacion}.{$i}", '');
                                                        @endphp
                                                        <div class="w-full">
                                                            <select name="placas[{{ $item->iddetalleCotizacion }}][{{ $i }}]"
                                                                class="tom-select placa-select w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-primary focus:ring-1 focus:ring-primary"
                                                                data-refresh-list="vehicles"
                                                                data-placeholder="Selecciona placa" @if($isPersistedUnit || (($partialMode ?? false) && trim((string) $selectedPlaca) !== '' && empty($canCorrectVista1Assignments))) disabled @endif>
                                                                <option value="">Selecciona placa</option>
                                                                @if($selectedPlaca && !collect($vehiculos ?? [])->pluck('placa')->contains($selectedPlaca))
                                                                    <option value="{{ $selectedPlaca }}" selected>{{ $selectedPlaca }}</option>
                                                                @endif
                                                                @if(isset($vehiculos))
                                                                    @foreach($vehiculos as $veh)
                                                                        <option value="{{ $veh->placa }}" @if(trim((string) $selectedPlaca) === trim((string) $veh->placa)) selected @endif>{{ $veh->placa }}</option>
                                                                    @endforeach
                                                                @endif
                                                            </select>
                                                            <div class="placa-error text-danger text-xs mt-2 hidden">Placa duplicada.</div>
                                                        </div>
                                                    </td>

                                                    <td data-label="Operador" class="px-4 py-4 vertical-align-middle">
                                                        <div class="w-full">
                                                            <select name="operadores[{{ $item->iddetalleCotizacion }}][{{ $i }}]"
                                                                class="tom-select operator-select w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-primary focus:ring-1 focus:ring-primary"
                                                                data-refresh-list="operators"
                                                                data-placeholder="Selecciona operador" @if($isPersistedUnit || (($partialMode ?? false) && trim((string) $selectedOperator) !== '' && empty($canCorrectVista1Assignments))) disabled @endif>
                                                                <option value="">Selecciona operador</option>
                                                                @foreach($operadores ?? [] as $operador)
                                                                    <option value="{{ $operador->idoperador }}" @selected((string) $selectedOperator === (string) $operador->idoperador)>
                                                                        {{ $operador->nombre }}
                                                                    </option>
                                                                @endforeach
                                                            </select>
                                                            <div class="operator-error text-danger text-xs mt-2 hidden">Selecciona un operador.</div>
                                                        </div>
                                                    </td>

                                                    <td data-label="Plataforma" class="px-4 py-4 align-top">
                                                        <ul class="platform-summary m-0 w-full list-none space-y-1 p-0 text-xs text-slate-700" aria-live="polite">
                                                            <li class="text-slate-500">Sin plataforma</li>
                                                        </ul>
                                                    </td>

                                                    @foreach($categoriasAsignacion as $categoria => $categoriaLabel)
                                                        <td data-label="{{ $categoriaLabel }}" class="px-4 py-4 align-top" style="vertical-align: top !important;">
                                                            <div class="plan-category flex min-w-0 flex-col items-start gap-1"
                                                                data-category="{{ $categoria }}">
                                                                @if($loop->first)
                                                                    <div class="plan-hidden-input-holder hidden">
                                                                        @foreach($planesGuardados as $planId)
                                                                            <input type="hidden" name="planes[{{ $item->iddetalleCotizacion }}][{{ $i }}][]"
                                                                                value="{{ $planId }}" class="plan-hidden-input">
                                                                        @endforeach
                                                                    </div>
                                                                @endif
                                                                <ul class="plan-category-summary m-0 w-full list-none space-y-1 p-0 text-xs text-slate-700"
                                                                    aria-live="polite"></ul>
                                                                <button type="button"
                                                                    class="btn-add-plan inline-flex items-center justify-center rounded-md border border-slate-300 bg-slate-100 px-3 py-1.5 text-xs font-medium text-slate-600 shadow-sm transition hover:bg-slate-200"
                                                                    data-category="{{ $categoria }}"
                                                                    data-category-label="{{ $categoriaLabel }}" @if($isPersistedUnit || (($partialMode ?? false) && !empty($planesGuardados) && empty($canCorrectVista1Assignments))) disabled @endif>
                                                                    <i data-lucide="plus" class="w-3.5 h-3.5 mr-1 text-slate-500"></i>
                                                                    Agregar
                                                                </button>
                                                            </div>
                                                        </td>
                                                    @endforeach
                                                </tr>
                                            @endfor
                                        @endforeach
                                    </tbody>
                                    </table>
                                </div>
                            </div>
                            <style>
                                button[data-vehicle-programming-open].is-configured {
                                    border-color: #86d7bd !important;
                                    background: #ecfdf5 !important;
                                    color: #067a55 !important;
                                }

                                button[data-vehicle-programming-open].is-configured:hover {
                                    border-color: #5fc6a5 !important;
                                    background: #d9f8ec !important;
                                }

                                #modal-programacion-vehiculo {
                                    position: fixed !important;
                                    inset: 0 !important;
                                    z-index: 2147483647 !important;
                                    display: none !important;
                                    align-items: center !important;
                                    justify-content: center !important;
                                    padding: 20px !important;
                                    background: rgb(0 0 0 / 71%);
                                    backdrop-filter: blur(2px);
                                    color: #172033;
                                    font: 14px/1.45 "Inter", "Segoe UI", system-ui, sans-serif;
                                }

                                #modal-programacion-vehiculo.is-open {
                                    display: flex !important;
                                }

                                #modal-programacion-vehiculo,
                                #modal-programacion-vehiculo * {
                                    box-sizing: border-box;
                                }

                                #modal-programacion-vehiculo button,
                                #modal-programacion-vehiculo input,
                                #modal-programacion-vehiculo select {
                                    font: inherit;
                                }

                                #modal-programacion-vehiculo > section {
                                    display: flex;
                                    width: min(1040px, 100%);
                                    max-width: min(1040px, 100%);
                                    max-height: min(860px, calc(100vh - 40px));
                                    flex-direction: column;
                                    overflow: hidden;
                                    border: 1px solid #e1e5ea;
                                    border-radius: 16px;
                                    background: #fff;
                                    box-shadow: 0 24px 70px rgba(0, 0, 0, .35);
                                }

                                #modal-programacion-vehiculo header {
                                    display: flex;
                                    align-items: flex-start;
                                    justify-content: space-between;
                                    gap: 16px;
                                    flex: none;
                                    padding: 18px 22px;
                                    border-bottom: 1px solid #e5e7eb;
                                    background: #fff;
                                }

                                #modal-programacion-vehiculo header h2 {
                                    margin: 0;
                                    color: #172033;
                                    font-size: 17px;
                                    font-weight: 700;
                                }

                                #modal-programacion-vehiculo header p {
                                    margin: 4px 0 0;
                                    color: #64748b;
                                    font-size: 12px;
                                }

                                #modal-programacion-vehiculo header button {
                                    display: grid;
                                    width: 34px;
                                    height: 34px;
                                    flex: none;
                                    place-items: center;
                                    border: 1px solid #dbe1e8;
                                    border-radius: 8px;
                                    background: #fff;
                                    color: #64748b;
                                    cursor: pointer;
                                }

                                #modal-programacion-vehiculo header button:hover {
                                    background: #f1f5f9;
                                }

                                #modal-programacion-vehiculo .vehicle-programming-body {
                                    min-height: 0;
                                    flex: 1;
                                    overflow-y: auto;
                                    padding: 15px 15px;
                                }

                                #modal-programacion-vehiculo .vehicle-programming-columns {
                                    display: grid;
                                    grid-template-columns: repeat(2, minmax(0, 1fr));
                                    gap: 22px;
                                }

                                #modal-programacion-vehiculo .vehicle-programming-contact,
                                #modal-programacion-vehiculo .vehicle-programming-schedule {
                                    min-width: 0;
                                }

                                #modal-programacion-vehiculo .vehicle-programming-contact {
                                    padding-right: 20px;
                                    border-right: 1px solid #e8ebef;
                                }

                                #modal-programacion-vehiculo .vehicle-contact-toolbar,
                                #modal-programacion-vehiculo .vehicle-contact-search {
                                    display: flex;
                                    align-items: center;
                                    justify-content: space-between;
                                    gap: 8px;
                                }

                                #modal-programacion-vehiculo .vehicle-contact-search {
                                    position: relative;
                                    margin: 15px 0 12px;
                                }

                                #modal-programacion-vehiculo .vehicle-contact-search input {
                                    width: 100%;
                                    padding-left: 34px;
                                }

                                #modal-programacion-vehiculo .vehicle-contact-search svg {
                                    position: absolute;
                                    left: 11px;
                                    width: 15px;
                                    height: 15px;
                                    color: #94a3b8;
                                    pointer-events: none;
                                }

                                #modal-programacion-vehiculo [data-vehicle-contact-create] {
                                    min-height: 34px;
                                    flex: none;
                                    padding: 0 10px;
                                    border: 1px solid #d5dbe3;
                                    border-radius: 7px;
                                    background: #fff;
                                    color: #8f1722;
                                    cursor: pointer;
                                    font-size: 11px;
                                    font-weight: 650;
                                }

                                #modal-programacion-vehiculo .vehicle-contact-list {
                                    display: flex;
                                    max-height: 310px;
                                    flex-direction: column;
                                    gap: 8px;
                                    overflow-y: auto;
                                    padding: 1px 3px 1px 1px;
                                }

                                #modal-programacion-vehiculo .vehicle-contact-card {
                                    display: flex;
                                    min-width: 0;
                                    align-items: center;
                                    gap: 9px;
                                    padding: 10px;
                                    border: 1px solid #e0e5eb;
                                    border-radius: 9px;
                                    background: #fff;
                                    transition: border-color .15s ease, background .15s ease;
                                }

                                #modal-programacion-vehiculo .vehicle-contact-card.is-selected {
                                    border-color: #c71010;
                                    background: #fff8f8;
                                }

                                #modal-programacion-vehiculo .vehicle-contact-avatar {
                                    display: grid;
                                    width: 36px;
                                    height: 36px;
                                    flex: none;
                                    place-items: center;
                                    border: 1px solid #e2e8f0;
                                    border-radius: 50%;
                                    background: #f1f5f9;
                                    color: #475569;
                                    font-size: 11px;
                                    font-weight: 700;
                                }

                                #modal-programacion-vehiculo .vehicle-contact-info {
                                    min-width: 0;
                                    flex: 1;
                                }

                                #modal-programacion-vehiculo .vehicle-contact-name {
                                    overflow: hidden;
                                    margin: 0;
                                    color: #1e293b;
                                    font-size: 11px;
                                    font-weight: 700;
                                    text-overflow: ellipsis;
                                    white-space: nowrap;
                                }

                                #modal-programacion-vehiculo .vehicle-contact-meta {
                                    display: flex;
                                    flex-wrap: wrap;
                                    align-items: center;
                                    gap: 5px;
                                    margin-top: 3px;
                                    color: #64748b;
                                    font-size: 10px;
                                }

                                #modal-programacion-vehiculo .vehicle-contact-tag {
                                    padding: 2px 6px;
                                    border-radius: 999px;
                                    background: #f1f5f9;
                                }

                                #modal-programacion-vehiculo .vehicle-contact-select {
                                    min-height: 31px;
                                    flex: none;
                                    padding: 0 8px;
                                    border: 1px solid #d5dbe3;
                                    border-radius: 6px;
                                    background: #fff;
                                    color: #334155;
                                    cursor: pointer;
                                    font-size: 10px;
                                    font-weight: 650;
                                }

                                #modal-programacion-vehiculo .vehicle-contact-card.is-selected .vehicle-contact-select {
                                    border-color: #c71010;
                                    background: #c71010;
                                    color: #fff;
                                }

                                #modal-programacion-vehiculo .vehicle-contact-empty {
                                    padding: 22px 10px;
                                    color: #64748b;
                                    text-align: center;
                                    font-size: 12px;
                                }

                                #modal-programacion-vehiculo .vehicle-contact-clear {
                                    flex: none;
                                    margin-left: auto;
                                    text-align: right;
                                }

                                #modal-programacion-vehiculo .vehicle-programming-section {
                                    padding: 0 0 5px;
                                    margin: 0 0 5px;
                                    border-bottom: 1px solid #e8ebef;
                                }

                                #modal-programacion-vehiculo .vehicle-programming-contact .vehicle-programming-section {
                                    padding-bottom: 0;
                                    margin-bottom: 0;
                                    border-bottom: 0;
                                }

                                #modal-programacion-vehiculo .vehicle-programming-section:last-child {
                                    padding-bottom: 0;
                                    margin-bottom: 0;
                                    border-bottom: 0;
                                }

                                #modal-programacion-vehiculo .vehicle-programming-section h3 {
                                    margin: 0 0 11px;
                                    color: #334155;
                                    font-size: 13px;
                                    font-weight: 700;
                                }

                                #modal-programacion-vehiculo .vehicle-programming-dates-grid {
                                    display: grid;
                                    grid-template-columns: repeat(2, minmax(0, 1fr));
                                    gap: 12px;
                                }

                                #modal-programacion-vehiculo label {
                                    display: block;
                                    color: #475569;
                                    font-size: 12px;
                                    font-weight: 600;
                                }

                                #modal-programacion-vehiculo input,
                                #modal-programacion-vehiculo select {
                                    min-height: 38px;
                                    border: 1px solid #cbd5e1;
                                    border-radius: 7px;
                                    background-color: #fff;
                                    padding: 8px 10px;
                                    color: #172033;
                                    font-size: 13px;
                                }

                                #modal-programacion-vehiculo input:focus,
                                #modal-programacion-vehiculo select:focus {
                                    border-color: #c71010;
                                    outline: 2px solid rgba(199, 16, 16, .12);
                                }

                                #modal-programacion-vehiculo .vehicle-programming-hint {
                                    display: block;
                                    margin-top: 7px;
                                    color: #64748b;
                                    font-size: 11px;
                                    font-weight: 400;
                                }

                                #modal-programacion-vehiculo .ticket-reference-location-search {
                                    display: flex;
                                    gap: 8px;
                                    margin-top: 5px;
                                }

                                #modal-programacion-vehiculo [data-reference-location-search] {
                                    min-width: 0;
                                    flex: 1;
                                }

                                #modal-programacion-vehiculo [data-reference-location-search-button] {
                                    min-height: 38px;
                                    padding: 0 15px;
                                    border: 0;
                                    border-radius: 7px;
                                    background: #c71010;
                                    color: #fff;
                                    font-size: 12px;
                                    font-weight: 700;
                                    cursor: pointer;
                                }

                                #modal-programacion-vehiculo .ticket-reference-search-results {
                                    display: flex;
                                    max-height: 130px;
                                    flex-direction: column;
                                    overflow-y: auto;
                                    margin-top: 6px;
                                    border: 1px solid #cbd5e1;
                                    border-radius: 7px;
                                    background: #fff;
                                }

                                #modal-programacion-vehiculo .ticket-reference-search-results[hidden] {
                                    display: none;
                                }

                                #modal-programacion-vehiculo .ticket-reference-search-result {
                                    padding: 8px 10px;
                                    border: 0;
                                    border-bottom: 1px solid #e2e8f0;
                                    background: #fff;
                                    color: #334155;
                                    cursor: pointer;
                                    text-align: left;
                                    font-size: 12px;
                                }

                                #modal-programacion-vehiculo .ticket-reference-search-result:hover {
                                    background: #f1f5f9;
                                }

                                #modal-programacion-vehiculo .ticket-reference-map {
                                    height: 200px;
                                    overflow: hidden;
                                    margin-top: 8px;
                                    border: 1px solid #cbd5e1;
                                    border-radius: 8px;
                                    background: #f8fafc;
                                }

                                #modal-programacion-vehiculo [data-vehicle-programming-error]:not([hidden]) {
                                    display: block;
                                    margin: 0 22px 12px;
                                    padding: 9px 11px;
                                    border-radius: 7px;
                                    background: #fef2f2;
                                    color: #b91c1c;
                                    font-size: 12px;
                                }

                                #modal-programacion-vehiculo footer {
                                    display: flex;
                                    align-items: center;
                                    justify-content: flex-end;
                                    flex-wrap: wrap;
                                    gap: 8px;
                                    flex: none;
                                    padding: 10px 5px;
                                    border-top: 1px solid #e5e7eb;
                                    background: #fff;
                                }

                                #modal-programacion-vehiculo footer button {
                                    min-height: 38px;
                                    padding: 0 14px;
                                    border: 1px solid #cbd5e1;
                                    border-radius: 7px;
                                    background: #fff;
                                    color: #334155;
                                    cursor: pointer;
                                    font-size: 12px;
                                    font-weight: 650;
                                }

                                #modal-programacion-vehiculo footer [data-vehicle-programming-save] {
                                    border-color: #c71010;
                                    background: #c71010;
                                    color: #fff;
                                }

                                @media (max-width: 640px) {
                                    #modal-programacion-vehiculo {
                                        padding: 10px !important;
                                    }

                                    #modal-programacion-vehiculo > section {
                                        max-width: 100%;
                                        max-height: calc(100vh - 20px);
                                        border-radius: 12px;
                                    }

                                    #modal-programacion-vehiculo header,
                                    #modal-programacion-vehiculo .vehicle-programming-body {
                                        padding-right: 15px;
                                        padding-left: 15px;
                                    }

                                    #modal-programacion-vehiculo .ticket-reference-map {
                                        height: 190px;
                                    }

                                    #modal-programacion-vehiculo .vehicle-programming-columns {
                                        grid-template-columns: minmax(0, 1fr);
                                        gap: 16px;
                                    }

                                    #modal-programacion-vehiculo .vehicle-programming-contact {
                                        padding-right: 0;
                                        padding-bottom: 15px;
                                        border-right: 0;
                                        border-bottom: 1px solid #e8ebef;
                                    }

                                    #modal-programacion-vehiculo .vehicle-contact-list {
                                        max-height: 220px;
                                    }

                                    #modal-programacion-vehiculo footer {
                                        gap: 8px;
                                        padding-right: 15px;
                                        padding-left: 15px;
                                    }
                                }
                            </style>
                            <div id="modal-programacion-vehiculo"
                                data-default-start="{{ $fechaInicioPorDefecto }}"
                                data-default-end="{{ $fechaFinPorDefecto }}"
                                role="dialog" aria-modal="true" aria-labelledby="modal-programacion-vehiculo-title" aria-hidden="true">
                                <section class="flex max-h-[92vh] w-full max-w-3xl flex-col overflow-hidden rounded-xl bg-white shadow-2xl">
                                    <header class="flex items-start justify-between gap-4 border-b border-slate-200 px-5 py-4">
                                    <div>
                                        <h2 id="modal-programacion-vehiculo-title" class="text-lg font-semibold text-slate-900">Programación del vehículo</h2>
                                        <p class="mt-1 text-sm text-slate-600" data-vehicle-programming-description></p>
                                    </div>
                                    <button type="button" class="rounded-md px-2 text-2xl leading-none text-slate-500 hover:bg-slate-100" aria-label="Cerrar" data-vehicle-programming-close>&times;</button>
                                    </header>
                                    <div class="vehicle-programming-body">
                                    <div class="vehicle-programming-columns">
                                    <div class="vehicle-programming-contact">
                                    <section class="vehicle-programming-section" aria-labelledby="vehicle-programming-contact-title">
                                        <div class="vehicle-contact-toolbar">
                                            <h3 id="vehicle-programming-contact-title" class="mb-0 flex items-center gap-2 text-sm font-semibold text-slate-800">
                                                <i data-lucide="contact" class="h-4 w-4 text-slate-500" aria-hidden="true"></i>
                                                Contacto
                                            </h3>
                                            <button type="button" data-vehicle-contact-create>+ Crear contacto</button>
                                        </div>
                                        <label class="vehicle-contact-search" aria-label="Buscar contacto">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                                <circle cx="11" cy="11" r="7"></circle>
                                                <path d="m20 20-4-4"></path>
                                            </svg>
                                            <input type="search" data-vehicle-contact-search placeholder="Buscar por nombre o número..." autocomplete="off">
                                        </label>
                                        <div class="mb-2 flex items-center justify-between text-[11px] text-slate-500">
                                            <span>Contactos <span class="ml-1 rounded-full bg-slate-100 px-1.5 py-0.5" data-vehicle-contact-count>0</span></span>
                                            <button type="button" class="vehicle-contact-clear underline disabled:cursor-default disabled:no-underline disabled:opacity-50" data-vehicle-contact-clear>Quitar selección</button>
                                        </div>
                                        <input type="hidden" data-vehicle-programming-value="contacto_idcontacto">
                                        <div class="vehicle-contact-list" data-vehicle-contact-list></div>
                                    </section>
                                    </div>
                                    <div class="vehicle-programming-schedule">
                                    <section class="vehicle-programming-section" aria-labelledby="vehicle-programming-dates-title">
                                        <h3 id="vehicle-programming-dates-title" class="mb-3 flex items-center gap-2 text-sm font-semibold text-slate-800">
                                            <i data-lucide="calendar-clock" class="h-4 w-4 text-slate-500" aria-hidden="true"></i>
                                            Fechas y horario
                                        </h3>
                                        <div class="vehicle-programming-dates-grid">
                                            <label class="text-xs font-medium text-slate-600">
                                                Fecha y hora de Inicio
                                                <input type="datetime-local" data-vehicle-programming-value="fecha_inicio" class="form-control mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm text-slate-900">
                                            </label>
                                            <label class="text-xs font-medium text-slate-600">
                                                Fecha y hora de fin
                                                <input type="datetime-local" data-vehicle-programming-value="fecha_fin" class="form-control mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm text-slate-900">
                                            </label>
                                        </div>
                                        <p class="vehicle-programming-hint">
                                            Si dejas estos campos vacíos, se usarán las fechas generales:
                                            <span data-vehicle-programming-general-dates></span>
                                        </p>
                                    </section>
                                    <section class="vehicle-programming-section" aria-labelledby="vehicle-programming-location-title">
                                        <h3 id="vehicle-programming-location-title" class="mb-3 flex items-center gap-2 text-sm font-semibold text-slate-800">
                                            <i data-lucide="map-pin" class="h-4 w-4 text-slate-500" aria-hidden="true"></i>
                                            Ubicación del vehículo
                                        </h3>
                                        <div data-ticket-reference class="space-y-2">
                                            <label class="block text-xs font-medium text-slate-600">
                                                Dirección o punto en el mapa
                                                <span class="ticket-reference-location-search mt-1">
                                                    <input type="search" maxlength="200" placeholder="Busca una dirección" autocomplete="off"
                                                        data-reference-location-search class="form-control min-w-0 flex-1 rounded-md border border-slate-300 px-3 py-2 text-sm text-slate-900">
                                                    <button type="button" data-reference-location-search-button class="shrink-0 rounded-md bg-danger px-3 py-2 text-xs font-semibold text-white">Buscar</button>
                                                    <input type="hidden" data-reference-latitude>
                                                    <input type="hidden" data-reference-longitude>
                                                </span>
                                            </label>
                                            <span class="ticket-reference-search-results" data-reference-location-results hidden></span>
                                            <span class="block text-[11px] font-normal text-slate-500" data-reference-location-message>Selecciona una dirección sugerida o un punto del mapa.</span>
                                            <div class="ticket-reference-map" data-reference-map aria-label="Mapa para seleccionar ubicación del vehículo"></div>
                                        </div>
                                        <p class="vehicle-programming-hint">
                                            Si dejas la ubicación vacía, se usará la referencia general:
                                            <span data-vehicle-programming-general-location></span>
                                        </p>
                                    </section>
                                    </div>
                                    </div>
                                    <p class="mx-5 mb-0 rounded-md bg-red-50 px-3 py-2 text-xs text-danger" data-vehicle-programming-error role="alert" hidden></p>
                                    <footer class="flex flex-wrap justify-between gap-2 border-t border-slate-200 px-5 py-4">
                                    <div class="flex gap-2">
                                        <button type="button" class="rounded-md border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50" data-vehicle-programming-close>Cancelar</button>
                                        <button type="button" class="rounded-md bg-danger px-4 py-2 text-sm font-semibold text-white hover:opacity-90" data-vehicle-programming-save>Guardar</button>
                                    </div>
                                    </footer>
                                </section>
                            </div>
                        @else
                            <div class="text-slate-600 text-base font-semibold mb-6">
                                No hay equipamiento asignado previamente.
                            </div>
                        @endif

                        <div class="mt-6">
                            <label for="comentario" class="inline-block mb-2 text-slate-600 font-medium">Comentario / Observaciones *</label>
                            <textarea id="comentario" required @if(($partialMode ?? false) && trim((string) ($tempData['comentario_vista1'] ?? '')) !== '' && empty($canEditPartialCurrentData)) disabled @endif name="comentario" rows="3"
                                class="form-control w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 focus:border-primary focus:ring-1 focus:ring-primary"
                                placeholder="Añade un comentario sobre esta gestión...">{{ old('comentario', $tempData['comentario_vista1'] ?? '') }}</textarea>
                            @if(isset($errors) && $errors->has('comentario'))
                                <p class="mt-1 text-xs text-danger">{{ $errors->first('comentario') }}</p>
                            @endif
                        </div>

                        <div class="mt-6 flex flex-wrap items-center justify-end gap-3">
                            @include('vistas._actions')
                        </div>
                    </form>
                </div>
            @endif
        </div>
    </div>

    @if(!empty($clienteId))
        <style>
            #modal-contacto-vista1 {
                position: fixed !important;
                inset: 0 !important;
                z-index: 2147483647 !important;
                display: none !important;
                align-items: center;
                justify-content: center;
                padding: 16px;
                background: rgb(0 0 0 / 71%);
                font: 14px/1.45 "Inter", "Segoe UI", system-ui, sans-serif;
                color: #172033;
            }

            #modal-contacto-vista1.is-open {
                display: flex !important;
            }

            #modal-contacto-vista1,
            #modal-contacto-vista1 *,
            #modal-contacto-vista1 *::before,
            #modal-contacto-vista1 *::after {
                box-sizing: border-box;
            }

            #modal-contacto-vista1 button,
            #modal-contacto-vista1 input,
            #modal-contacto-vista1 select {
                font: inherit;
                color: inherit;
            }

            #modal-contacto-vista1 .contacto-modal {
                display: flex;
                flex-direction: column;
                width: min(960px, 100%);
                max-height: min(720px, 100%);
                overflow: hidden;
                border: 1px solid #e1e5ea;
                border-radius: 16px;
                background: #fff;
                box-shadow: 0 24px 60px rgba(20, 28, 45, .18);
            }

            #modal-contacto-vista1.is-create-only .contacto-modal {
                width: min(620px, 100%);
            }

            #modal-contacto-vista1.is-create-only .contacto-body {
                display: block;
                overflow: auto;
            }

            #modal-contacto-vista1.is-create-only .contacto-left {
                display: none;
            }

            #modal-contacto-vista1.is-create-only .contacto-right {
                min-height: 0;
            }

            #modal-contacto-vista1 .contacto-header {
                display: flex;
                flex: none;
                align-items: flex-start;
                justify-content: space-between;
                gap: 16px;
                padding: 22px 26px 18px;
                border-bottom: 1px solid #dfe3e8;
            }

            #modal-contacto-vista1 .contacto-header h2 {
                margin: 0 0 4px;
                color: #172033;
                font-size: 19px;
                font-weight: 700;
                line-height: 1.25;
                letter-spacing: -.02em;
            }

            #modal-contacto-vista1 .contacto-header p {
                margin: 0;
                color: #667085;
                font-size: 13.5px;
            }

            #modal-contacto-vista1 .contacto-close {
                display: grid;
                width: 36px;
                height: 36px;
                flex: none;
                place-items: center;
                border: 1px solid #dfe3e8;
                border-radius: 9px;
                background: #fff;
                color: #64748b;
                cursor: pointer;
                font-size: 19px;
            }

            #modal-contacto-vista1 .contacto-body {
                display: grid;
                grid-template-columns: minmax(0, 5fr) minmax(0, 6fr);
                flex: 1;
                min-height: 0;
            }

            #modal-contacto-vista1 .contacto-section {
                display: flex;
                min-width: 0;
                min-height: 0;
                flex-direction: column;
                padding: 22px 26px;
            }

            #modal-contacto-vista1 .contacto-left {
                border-right: 1px solid #dfe3e8;
                background: #f7f8fa;
            }

            #modal-contacto-vista1 .contacto-section-heading {
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 10px;
                margin-bottom: 14px;
            }

            #modal-contacto-vista1 .contacto-section-heading h3 {
                display: flex;
                align-items: center;
                gap: 8px;
                margin: 0;
                color: #172033;
                font-size: 14px;
                font-weight: 700;
            }

            #modal-contacto-vista1 .contacto-count {
                padding: 2px 8px;
                border-radius: 999px;
                background: #e9edf2;
                color: #64748b;
                font-size: 12px;
            }

            #modal-contacto-vista1 .contacto-clear {
                padding: 0;
                border: 0;
                background: none;
                color: #e31e2f;
                cursor: pointer;
                font-size: 12.5px;
                text-decoration: underline;
            }

            #modal-contacto-vista1 .contacto-clear:disabled {
                color: #98a2b3;
                cursor: not-allowed;
            }

            #modal-contacto-vista1 .contacto-search {
                position: relative;
                margin-bottom: 14px;
            }

            #modal-contacto-vista1 .contacto-search svg {
                position: absolute;
                top: 50%;
                left: 13px;
                width: 16px;
                height: 16px;
                transform: translateY(-50%);
                color: #7a8798;
            }

            #modal-contacto-vista1 .contacto-input {
                display: block;
                width: 100%;
                height: 42px;
                padding: 0 13px;
                border: 1px solid #d8dee6;
                border-radius: 9px;
                outline: none;
                background: #fff;
                color: #172033;
                font-size: 13px;
            }

            #modal-contacto-vista1 .contacto-search .contacto-input {
                padding-left: 40px;
            }

            #modal-contacto-vista1 .contacto-input:focus,
            #modal-contacto-vista1 .contacto-pick:focus-visible,
            #modal-contacto-vista1 .contacto-btn:focus-visible {
                border-color: #e31e2f;
                outline: none;
                box-shadow: 0 0 0 3px rgba(227, 30, 47, .1);
            }

            #modal-contacto-vista1 .contacto-input::placeholder {
                color: #8a94a6;
                opacity: 1;
            }

            #modal-contacto-vista1 .contacto-list {
                display: flex;
                min-height: 0;
                flex: 1;
                flex-direction: column;
                gap: 9px;
                overflow: auto;
            }

            #modal-contacto-vista1 .contacto-card {
                display: flex;
                align-items: center;
                gap: 12px;
                padding: 11px 12px;
                border: 1px solid #dfe4ea;
                border-radius: 10px;
                background: #fff;
                transition: border-color .15s ease, box-shadow .15s ease, background .15s ease;
            }

            #modal-contacto-vista1 .contacto-card:hover {
                border-color: #cbd3dd;
                box-shadow: 0 3px 10px rgba(15, 23, 42, .05);
            }

            #modal-contacto-vista1 .contacto-card.is-selected {
                border-color: #e31e2f;
                background: #fff1f2;
                box-shadow: 0 0 0 1px rgba(227, 30, 47, .05);
            }

            #modal-contacto-vista1 .contacto-avatar {
                display: grid;
                width: 39px;
                height: 39px;
                flex: none;
                place-items: center;
                border: 1px solid #dfe4ea;
                border-radius: 50%;
                background: #f0f2f5;
                color: #475467;
                font-size: 13px;
                font-weight: 700;
            }

            #modal-contacto-vista1 .is-selected .contacto-avatar {
                border-color: #e31e2f;
                background: #e31e2f;
                color: #fff;
            }

            #modal-contacto-vista1 .contacto-info {
                min-width: 0;
                flex: 1;
            }

            #modal-contacto-vista1 .contacto-name {
                overflow: hidden;
                color: #172033;
                font-size: 13px;
                font-weight: 700;
                text-overflow: ellipsis;
                white-space: nowrap;
            }

            #modal-contacto-vista1 .contacto-meta {
                display: flex;
                align-items: center;
                gap: 8px;
                margin-top: 3px;
                color: #667085;
                font-size: 12.5px;
            }

            #modal-contacto-vista1 .contacto-tag {
                padding: 2px 8px;
                border: 1px solid #e0e5eb;
                border-radius: 999px;
                background: #eef1f5;
                color: #667085;
                font-size: 11.5px;
                font-weight: 600;
            }

            #modal-contacto-vista1 .contacto-pick {
                height: 34px;
                flex: none;
                padding: 0 14px;
                border: 1px solid #d7dde5;
                border-radius: 8px;
                background: #fff;
                color: #334155;
                cursor: pointer;
                font-size: 12.5px;
                font-weight: 700;
            }

            #modal-contacto-vista1 .is-selected .contacto-pick {
                border-color: #e31e2f;
                background: #e31e2f;
                color: #fff;
            }

            #modal-contacto-vista1 .contacto-empty {
                padding: 28px 8px;
                color: #667085;
                text-align: center;
            }

            #modal-contacto-vista1 .contacto-right {
                background: #fff;
            }

            #modal-contacto-vista1 .contacto-form {
                display: flex;
                min-height: 0;
                flex: 1;
                flex-direction: column;
            }

            #modal-contacto-vista1 .contacto-fields {
                min-height: 0;
                flex: 1;
                overflow: auto;
                padding: 2px 4px 4px 2px;
                margin: 0 -4px 0 -2px;
            }

            #modal-contacto-vista1 fieldset {
                padding: 0;
                margin: 0 0 21px;
                border: 0;
            }

            #modal-contacto-vista1 legend {
                display: flex;
                width: 100%;
                align-items: center;
                gap: 10px;
                padding: 0;
                margin-bottom: 11px;
                color: #667085;
                font-size: 12.5px;
                font-weight: 700;
            }

            #modal-contacto-vista1 legend::after {
                height: 1px;
                flex: 1;
                background: #dfe3e8;
                content: "";
            }

            #modal-contacto-vista1 .contacto-grid {
                display: grid;
                grid-template-columns: 1fr 1fr;
                gap: 14px;
            }

            #modal-contacto-vista1 .contacto-full {
                grid-column: 1 / -1;
            }

            #modal-contacto-vista1 .contacto-field label {
                display: block;
                margin-bottom: 6px;
                color: #172033;
                font-size: 12.8px;
                font-weight: 650;
            }

            #modal-contacto-vista1 .contacto-required {
                color: #e31e2f;
            }

            #modal-contacto-vista1 .contacto-hint {
                margin-left: 4px;
                color: #7a8798;
                font-size: 11.5px;
                font-weight: 400;
            }

            #modal-contacto-vista1 select.contacto-input {
                appearance: none;
                padding-right: 40px;
                background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='8' fill='none' stroke='%23667085' stroke-width='2'%3E%3Cpath d='m1 1 5 5 5-5'/%3E%3C/svg%3E");
                background-repeat: no-repeat;
                background-position: right 13px center;
            }

            #modal-contacto-vista1 .contacto-type-picker {
                position: relative;
            }

            #modal-contacto-vista1 .contacto-type-native {
                position: absolute;
                width: 1px;
                height: 1px;
                padding: 0;
                overflow: hidden;
                clip: rect(0, 0, 0, 0);
                white-space: nowrap;
                border: 0;
            }

            #modal-contacto-vista1 .contacto-type-trigger {
                display: flex;
                align-items: center;
                justify-content: space-between;
                text-align: left;
                cursor: pointer;
            }

            #modal-contacto-vista1 .contacto-type-trigger svg {
                width: 16px;
                height: 16px;
                flex: none;
                color: #667085;
                transition: transform .15s ease;
            }

            #modal-contacto-vista1 .contacto-type-picker.is-open .contacto-type-trigger svg {
                transform: rotate(180deg);
            }

            #modal-contacto-vista1 .contacto-type-options {
                position: absolute;
                z-index: 20;
                top: calc(100% + 4px);
                right: 0;
                left: 0;
                display: none;
                max-height: 232px;
                overflow-y: auto;
                padding: 4px;
                border: 1px solid #d8dee6;
                border-radius: 9px;
                background: #fff;
                box-shadow: 0 8px 20px rgba(20, 28, 45, .14);
                overscroll-behavior: contain;
            }

            #modal-contacto-vista1 .contacto-type-picker.is-open .contacto-type-options {
                display: block;
            }

            #modal-contacto-vista1 .contacto-type-option {
                display: block;
                width: 100%;
                min-height: 32px;
                padding: 7px 10px;
                border: 0;
                border-radius: 6px;
                background: #fff;
                color: #172033;
                cursor: pointer;
                text-align: left;
                font-size: 13px;
            }

            #modal-contacto-vista1 .contacto-type-option:hover,
            #modal-contacto-vista1 .contacto-type-option:focus-visible {
                outline: none;
                background: #f1f5f9;
            }

            #modal-contacto-vista1 .contacto-type-option.is-selected {
                background: #e31e2f;
                color: #fff;
            }

            #modal-contacto-vista1 .contacto-feedback {
                padding: 8px 10px;
                margin: 0 0 10px;
                border-radius: 6px;
                font-size: 12px;
            }

            #modal-contacto-vista1 .contacto-feedback:empty {
                display: none;
            }

            #modal-contacto-vista1 .contacto-feedback.success {
                background: #ecfdf3;
                color: #117a4d;
            }

            #modal-contacto-vista1 .contacto-feedback.error {
                background: #fef3f2;
                color: #c0262d;
            }

            #modal-contacto-vista1 .contacto-footer {
                display: flex;
                align-items: center;
                justify-content: flex-end;
                gap: 12px;
                padding-top: 15px;
                margin-top: auto;
                border-top: 1px solid #dfe3e8;
            }

            #modal-contacto-vista1 .contacto-btn {
                height: 40px;
                padding: 0 18px;
                border: 1px solid #d7dde5;
                border-radius: 9px;
                background: #fff;
                cursor: pointer;
                font-size: 13px;
                font-weight: 700;
            }

            #modal-contacto-vista1 .contacto-btn-primary {
                min-width: 150px;
                border-color: #e31e2f;
                background: #e31e2f;
                color: #fff;
            }

            #modal-contacto-vista1 .contacto-btn-primary:hover {
                border-color: #c91828;
                background: #c91828;
            }

            @media (max-width: 760px) {
                #modal-contacto-vista1 {
                    align-items: stretch;
                    padding: 0;
                }

                #modal-contacto-vista1 .contacto-modal {
                    width: 100%;
                    max-height: 100vh;
                    border: 0;
                    border-radius: 0;
                }

                #modal-contacto-vista1 .contacto-body {
                    display: block;
                    overflow: auto;
                }

                #modal-contacto-vista1 .contacto-section {
                    overflow: visible;
                    padding: 18px;
                }

                #modal-contacto-vista1 .contacto-left {
                    border-right: 0;
                    border-bottom: 1px solid #dfe3e8;
                }

                #modal-contacto-vista1 .contacto-list,
                #modal-contacto-vista1 .contacto-fields {
                    overflow: visible;
                }

                #modal-contacto-vista1 .contacto-grid {
                    grid-template-columns: 1fr;
                }

                #modal-contacto-vista1 .contacto-full {
                    grid-column: auto;
                }

                #modal-contacto-vista1 .contacto-footer {
                    flex-direction: column;
                    align-items: stretch;
                }
            }

            @media (prefers-reduced-motion: reduce) {
                #modal-contacto-vista1 *,
                #modal-contacto-vista1 *::before,
                #modal-contacto-vista1 *::after {
                    transition: none !important;
                }
            }
        </style>
        <div id="modal-contacto-vista1" class="contacto-overlay"
            role="dialog" aria-modal="true" aria-labelledby="modal-contacto-title" aria-hidden="true">
            <div class="contacto-modal">
                <header class="contacto-header">
                    <div>
                        <h2 id="modal-contacto-title">Seleccionar o crear contacto</h2>
                        <p id="modal-contacto-description">Elige un contacto existente o créalo sin salir del formulario.</p>
                    </div>
                    <button type="button" id="cerrar-modal-contacto" aria-label="Cerrar"
                        class="contacto-close">
                        &times;
                    </button>
                </header>
                <div class="contacto-body">
                    <section class="contacto-section contacto-left" aria-label="Contactos existentes">
                        <div class="contacto-section-heading">
                            <h3>Contactos <span id="contacto-count" class="contacto-count">0</span></h3>
                            <button type="button" id="contacto-quitar-seleccion" class="contacto-clear">Quitar selección</button>
                        </div>
                        <div class="contacto-search">
                            <i data-lucide="search" aria-hidden="true"></i>
                            <input id="contacto-buscar" type="search" placeholder="Buscar por nombre o número"
                                aria-label="Buscar contacto" class="contacto-input">
                        </div>
                        <div id="contacto-lista" class="contacto-list"></div>
                    </section>
                    <section class="contacto-section contacto-right" aria-label="Crear contacto rápido">
                        <div class="contacto-section-heading">
                            <h3>Datos del contacto</h3>
                            <span class="contacto-hint"><span class="contacto-required">*</span> Obligatorio</span>
                        </div>
                        <form id="contacto-crear-form" class="contacto-form">
                            <div class="contacto-fields">
                                <fieldset>
                                    <legend>Datos del contacto</legend>
                                    <div class="contacto-grid">
                                        <div class="contacto-field contacto-full">
                                            <label for="contacto-tipo">Tipo de contacto <span class="contacto-required">*</span></label>
                                            <div id="contacto-type-picker" class="contacto-type-picker">
                                                <button type="button" id="contacto-type-trigger" class="contacto-input contacto-type-trigger"
                                                    aria-haspopup="listbox" aria-expanded="false" aria-controls="contacto-type-options">
                                                    <span id="contacto-type-value">Selecciona tipo</span>
                                                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                                                        <path d="m6 9 6 6 6-6"></path>
                                                    </svg>
                                                </button>
                                                <select id="contacto-tipo" name="tipoContacto_idtipoContacto" class="contacto-type-native" data-refresh-list="contactTypes" tabindex="-1" aria-hidden="true">
                                                    <option value="">Selecciona tipo</option>
                                                    @foreach($contactoTipos ?? [] as $tipo)
                                                        <option value="{{ $tipo['id'] }}">{{ $tipo['label'] }}</option>
                                                    @endforeach
                                                </select>
                                                <div id="contacto-type-options" class="contacto-type-options" role="listbox" aria-label="Tipo de contacto"></div>
                                            </div>
                                        </div>
                                        <div class="contacto-field">
                                            <label for="contacto-nombre">Nombre y apellido <span class="contacto-required">*</span><span class="contacto-hint">mín. 5 caracteres</span></label>
                                            <input id="contacto-nombre" name="nombreApellido" type="text" minlength="5" maxlength="100" required class="contacto-input">
                                        </div>
                                        <div class="contacto-field">
                                            <label for="contacto-cargo">Cargo</label>
                                            <input id="contacto-cargo" name="cargo" type="text" minlength="2" maxlength="50" class="contacto-input">
                                        </div>
                                    </div>
                                </fieldset>
                                <fieldset>
                                    <legend>Correo electrónico</legend>
                                    <div class="contacto-grid">
                                        <div class="contacto-field">
                                            <label for="contacto-correo">Correo <span class="contacto-required">*</span></label>
                                            <input id="contacto-correo" name="correo" type="email" maxlength="100" required placeholder="nombre@empresa.com" class="contacto-input">
                                        </div>
                                        <div class="contacto-field">
                                            <label for="contacto-correo2">Correo alterno</label>
                                            <input id="contacto-correo2" name="correo2" type="email" maxlength="100" class="contacto-input">
                                        </div>
                                    </div>
                                </fieldset>
                                <fieldset>
                                    <legend>Teléfono</legend>
                                    <div class="contacto-grid">
                                        <div class="contacto-field">
                                            <label for="contacto-numero">Número <span class="contacto-required">*</span><span class="contacto-hint">9 dígitos</span></label>
                                            <input id="contacto-numero" name="numero" type="tel" inputmode="numeric" pattern="[0-9]{9}" minlength="9" maxlength="9" required placeholder="999 999 999" class="contacto-input">
                                        </div>
                                        <div class="contacto-field">
                                            <label for="contacto-numero2">Número alterno</label>
                                            <input id="contacto-numero2" name="numero2" type="tel" inputmode="numeric" pattern="[0-9]{9}" minlength="9" maxlength="9" class="contacto-input">
                                        </div>
                                    </div>
                                </fieldset>
                            </div>
                            <p id="contacto-feedback" class="contacto-feedback" role="status" aria-live="polite"></p>
                            <footer class="contacto-footer">
                                <button type="button" id="cancelar-modal-contacto" class="contacto-btn">Cancelar</button>
                                <button type="submit" id="guardar-contacto-vista1" class="contacto-btn contacto-btn-primary">Guardar contacto</button>
                            </footer>
                        </form>
                    </section>
                </div>
            </div>
        </div>
    @endif

     <!-- Modal para Nueva Placa -->
    <div id="modalNuevaPlaca" class="fixed inset-0 hidden items-center justify-center px-4 py-6 backdrop-blur-sm"
        role="dialog" aria-modal="true"
        style="position: fixed !important; inset: 0 !important; width: 100vw !important; height: 100vh !important; z-index: 2147483647 !important; background-color: rgb(0 0 0 / 71%);">
        <div class="w-full rounded-lg bg-white shadow-2xl ring-1 ring-slate-900/10 border-t-4 border-red-600 overflow-hidden modal-dialog"
            style="max-width: 980px; max-height: calc(100vh - 3rem); position: relative; z-index: 2147483647 !important;">
            <div
                class="flex items-start justify-between border-b border-slate-200 bg-gradient-to-r from-slate-50 to-white px-6 py-5">
                <div>  
                    <h2 class="text-lg font-semibold text-slate-900">Añadir Nuevo Vehículo</h2>
                    <p class="mt-2 text-sm text-slate-600">Registra un vehículo nuevo y utilízalo en esta cotización.</p>
                </div>
                <button type="button"
                    class="ml-auto rounded-lg border-0 bg-white px-4 py-2 text-sm font-semibold text-slate-700 shadow-sm hover:bg-slate-100 hover:text-red-600 transition duration-200 flex-shrink-0"
                    onclick="cerrarModalPlaca()">
                    <i data-lucide="x" class="h-5 w-5"></i>
                </button>
            </div>
            <form id="nueva-placa-form">
                <div class="grid grid-cols-1 gap-4 bg-white p-7 md:grid-cols-2">
                <div>
                    <div class="mb-2 flex flex-wrap items-center gap-2">
                        <label for="nueva-placa-input" class="text-sm font-medium text-slate-700">Placa <span class="text-red-600">*</span></label>
                        <span class="text-xs text-slate-500">Identificador único del vehículo.</span>
                        <button type="button" id="consultar-placa-btn"
                            class="inline-flex items-center gap-1 rounded border border-danger px-2 py-1 text-xs font-semibold text-white transition hover:bg-red-700 disabled:cursor-not-allowed disabled:opacity-70 bg-danger" data-consult-label="Consultar">
                            <i data-lucide="search" class="h-3 w-3"></i>
                            <span id="consultar-placa-text">Consultar</span>
                        </button>
                    </div>
                    <input id="nueva-placa-input" name="placa" type="text" maxlength="20" required
                        class="w-full rounded-lg border border-slate-300 px-4 py-2.5 text-sm transition duration-200 focus:border-red-600 focus:ring-2 focus:ring-red-500/20"
                        placeholder="Ej: ABC-123">
                    <p id="consulta-placa-error" class="mt-1 hidden text-xs text-red-600" role="alert"></p>
                </div>
                <div>
                    <label for="nuevo-cliente-select"
                        class="mb-4 block text-sm font-medium text-slate-700">Cliente <span class="text-red-600">*</span></label>
                    <select id="nuevo-cliente-select" name="cliente_idcliente"
                        class="tom-select tom-select--compact w-full rounded-lg border border-slate-300 px-2 py-2 text-sm transition duration-200 focus:border-red-600 focus:ring-2 focus:ring-red-500/20"
                        data-placeholder="Selecciona cliente..." required>
                        <option value="">Selecciona cliente...</option>
                        @foreach($clientes as $cliente)
                            <option value="{{ $cliente->idcliente }}" @if(trim((string) ($cliente->idcliente ?? '')) === trim((string) ($clienteId ?? ''))) selected @endif>
                                {{ $cliente->cliente_label }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="nuevo-tipo-vehiculo-select" class="mb-2 block text-sm font-medium text-slate-700">Tipo de Vehículo <span class="text-red-600">*</span></label>
                    <select id="nuevo-tipo-vehiculo-select" name="tipoUnidad_idtable1"
                        class="tom-select tom-select--compact w-full rounded-lg border border-slate-300 px-2 py-2 text-sm transition duration-200 focus:border-red-600 focus:ring-2 focus:ring-red-500/20"
                        data-refresh-list="vehicleTypes"
                        data-placeholder="Selecciona tipo de vehículo..." required>
                        <option value="">Selecciona tipo de vehículo...</option>
                        @foreach($tipoVehiculos as $tipo)
                            @php
                                $nombreTipoVehiculo = mb_strtoupper(strtr(trim((string) $tipo->nombre), [
                                    'Á' => 'A',
                                    'É' => 'E',
                                    'Í' => 'I',
                                    'Ó' => 'O',
                                    'Ú' => 'U',
                                ]));
                            @endphp
                            <option value="{{ $tipo->idtipoVehiculo }}"
                                @if($nombreTipoVehiculo === 'CAMION') selected @endif>
                                {{ $tipo->nombre }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="nuevo-anio-input" class="mb-2 block text-sm font-medium text-slate-700">Año</label>
                    <input id="nuevo-anio-input" name="anio" type="number" min="1900" max="2100"
                        class="w-full rounded-lg border border-slate-300 px-4 py-2.5 text-sm transition duration-200 focus:border-red-600 focus:ring-2 focus:ring-red-500/20"
                        placeholder="Ej: 2024">
                </div>
                <div class="relative">
                    <label for="nuevo-color-input" class="mb-2 block text-sm font-medium text-slate-700">Color</label>
                    <input id="nuevo-color-input" name="color" type="text"
                        class="w-full rounded-lg border border-slate-300 px-4 py-2.5 text-sm transition duration-200 focus:border-red-600 focus:ring-2 focus:ring-red-500/20"
                        placeholder="Ej: Blanco" autocomplete="off">
                    <div id="color-suggestions" class="suggestion-list hidden"></div>
                </div>
                <div class="relative">
                    <label for="nuevo-marca-input" class="mb-2 block text-sm font-medium text-slate-700">Marca</label>
                    <input id="nuevo-marca-input" name="marca" type="text"
                        class="w-full rounded-lg border border-slate-300 px-4 py-2.5 text-sm transition duration-200 focus:border-red-600 focus:ring-2 focus:ring-red-500/20"
                        placeholder="Ej: Toyota" autocomplete="off">
                    <div id="marca-suggestions" class="suggestion-list hidden"></div>
                </div>
                <div class="relative">
                    <label for="nuevo-modelo-input" class="mb-2 block text-sm font-medium text-slate-700">Modelo</label>
                    <input id="nuevo-modelo-input" name="modelo" type="text"
                        class="w-full rounded-lg border border-slate-300 px-4 py-2.5 text-sm transition duration-200 focus:border-red-600 focus:ring-2 focus:ring-red-500/20"
                        placeholder="Ej: Hilux" autocomplete="off">
                    <div id="modelo-suggestions" class="suggestion-list hidden"></div>
                </div>
                <div>
                    <label for="nuevo-tracto-select" class="mb-2 block text-sm font-medium text-slate-700">Tracto</label>
                    <select id="nuevo-tracto-select" name="tracto"
                        class="w-full rounded-lg border border-slate-300 px-4 py-2.5 text-sm transition duration-200 focus:border-red-600 focus:ring-2 focus:ring-red-500/20"
                        data-placeholder="Selecciona tracto...">
                        <option value="">Selecciona tracto...</option>
                        <option value="Si">Si</option>
                        <option value="No" selected>No</option>
                    </select>
                </div>
            </div>
            <div class="flex flex-wrap items-center justify-end gap-3 border-t border-slate-200 bg-slate-50 px-6 py-4">
                <p id="nueva-placa-error" class="mr-auto hidden text-sm text-danger" role="alert"></p>
                <button type="button"
                    class="rounded-md border border-slate-300 bg-white px-4 py-2 text-xs font-medium text-slate-700 shadow-sm hover:bg-slate-100"
                    onclick="cerrarModalPlaca()">Cancelar</button>
                <button type="button"
                    class="rounded-md border-0 px-4 py-2 text-xs font-semibold text-white shadow-sm transition duration-200 bg-danger" onclick="guardarNuevaPlaca()">Guardar</button>
            </div>
            </form>
        </div>
    </div>

    <!-- Modal para Seleccionar Planes -->
    <div id="modalPlanes" class="fixed inset-0 hidden items-center justify-center px-4 py-6 backdrop-blur-sm" role="dialog"
        aria-modal="true"
        style="position: fixed !important; inset: 0 !important; width: 100vw !important; height: 100vh !important; z-index: 2147483647 !important; background-color: rgba(0, 0, 0, 0.82) !important;">
        <div class="w-full rounded-lg bg-white shadow-2xl ring-1 ring-slate-900/10 border-t-4 border-red-600 overflow-hidden modal-dialog"
            style="max-width: 500px; max-height: calc(100vh - 3rem); position: relative; z-index: 2147483647 !important;">
            <div
                class="flex items-start justify-between border-b border-slate-200 bg-gradient-to-r from-slate-50 to-white px-6 py-4">
                <div>
                    <h2 id="modalPlanesTitle" class="text-lg font-semibold text-slate-900">Agregar elemento</h2>
                    <p id="modalPlanesDescription" class="mt-1 text-xs text-slate-600">Selecciona elementos para este equipo.</p>
                </div>
                <button type="button"
                    class="ml-auto rounded-lg border-0 bg-white px-3 py-1.5 text-sm font-semibold text-slate-700 shadow-sm hover:bg-slate-100 hover:text-red-600 transition duration-200 flex-shrink-0"
                    onclick="cerrarModalPlanes()">
                    <i data-lucide="x" class="h-4 w-4"></i>
                </button>
            </div>
            <div class="bg-white p-5">
                <input type="hidden" id="currentPlanRowId" value="">
                <input type="hidden" id="currentPlanCategory" value="">
                <div id="planesListContainer" class="flex flex-col gap-3 max-h-64 overflow-y-auto pr-2">
                    <!-- Checkboxes dinámicos -->
                </div>
            </div>
            <div class="flex items-center justify-end gap-3 border-t border-slate-200 bg-slate-50 px-6 py-4">
                <button type="button"
                    class="rounded-md border border-slate-300 bg-white px-4 py-2 text-xs font-medium text-slate-700 shadow-sm hover:bg-slate-100 transition duration-200"
                    onclick="cerrarModalPlanes()">Cancelar</button>
                <button type="button"
                    class="rounded-md border-0 px-4 py-2 text-xs font-semibold text-white shadow-sm transition duration-200 bg-danger" onclick="guardarPlanesSeleccionados()">Confirmar Selección</button>
            </div>
        </div>
    </div>
    @if($readerMode ?? false)
        </fieldset>
    @endif
@endsection

@push('scripts')
    <script>
        window.ticketReferenceLocationConfig = {
            searchUrl: @json(route('modules.tickets.reference.location.search')),
            reverseUrl: @json(route('modules.tickets.reference.location.reverse')),
        };
    </script>
    @vite('resources/js/ticket-reference.js')
    <script>
        (function () {
            const modal = document.getElementById('modal-programacion-vehiculo');
            const form = document.getElementById('asignacion-form');
            const mapPanel = modal?.querySelector('[data-ticket-reference]');
            if (!modal || !form || !mapPanel) return;
            if (modal.parentElement !== document.body) document.body.appendChild(modal);

            const generalStart = form.querySelector('[name="referencia_cliente[fecha_inicio]"]');
            const generalEnd = form.querySelector('[name="referencia_cliente[fecha_fin]"]');
            const generalLocation = form.querySelector('[name="referencia_cliente[ubicacion]"]');
            const inputFor = field => modal.querySelector(`[data-vehicle-programming-value="${field}"]`);
            const rowField = (row, field) => row.querySelector(`[data-vehicle-programming-field="${field}"]`);
            const contactSearch = modal.querySelector('[data-vehicle-contact-search]');
            const contactList = modal.querySelector('[data-vehicle-contact-list]');
            const contactCount = modal.querySelector('[data-vehicle-contact-count]');
            const contactClear = modal.querySelector('[data-vehicle-contact-clear]');
            let vehicleContacts = @json($contactosCliente ?? []);
            let activeRow = null;

            const renderVehicleContacts = () => {
                const selectedId = String(inputFor('contacto_idcontacto').value || '');
                const term = String(contactSearch.value || '').trim().toLocaleLowerCase('es');
                const filtered = vehicleContacts.filter(contact =>
                    [contact.nombreApellido, contact.numero, contact.tipoDetalle, contact.label]
                        .some(value => String(value || '').toLocaleLowerCase('es').includes(term))
                );
                contactCount.textContent = String(vehicleContacts.length);
                contactClear.disabled = !selectedId;
                contactList.replaceChildren();

                if (!filtered.length) {
                    const empty = document.createElement('p');
                    empty.className = 'vehicle-contact-empty';
                    empty.textContent = vehicleContacts.length
                        ? 'No se encontraron contactos.'
                        : 'No hay contactos registrados.';
                    contactList.appendChild(empty);
                    return;
                }

                filtered.forEach(contact => {
                    const contactId = String(contact.id);
                    const isSelected = contactId === selectedId;
                    const card = document.createElement('div');
                    card.className = `vehicle-contact-card${isSelected ? ' is-selected' : ''}`;
                    const avatar = document.createElement('span');
                    avatar.className = 'vehicle-contact-avatar';
                    avatar.textContent = String(contact.nombreApellido || contact.label || '?')
                        .trim()
                        .split(/\s+/)
                        .slice(0, 2)
                        .map(part => part.charAt(0).toLocaleUpperCase('es'))
                        .join('') || '?';

                    const info = document.createElement('div');
                    info.className = 'vehicle-contact-info';
                    const name = document.createElement('p');
                    name.className = 'vehicle-contact-name';
                    name.textContent = contact.nombreApellido || contact.label || '';
                    info.appendChild(name);
                    const meta = document.createElement('div');
                    meta.className = 'vehicle-contact-meta';
                    if (contact.tipoDetalle) {
                        const type = document.createElement('span');
                        type.className = 'vehicle-contact-tag';
                        type.textContent = contact.tipoDetalle;
                        meta.appendChild(type);
                    }
                    if (contact.numero) {
                        const number = document.createElement('span');
                        number.textContent = contact.numero;
                        meta.appendChild(number);
                    }
                    info.appendChild(meta);

                    const select = document.createElement('button');
                    select.type = 'button';
                    select.className = 'vehicle-contact-select';
                    select.textContent = isSelected ? 'Seleccionado' : 'Seleccionar';
                    select.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
                    select.addEventListener('click', () => {
                        inputFor('contacto_idcontacto').value = contactId;
                        renderVehicleContacts();
                    });
                    card.append(avatar, info, select);
                    contactList.appendChild(card);
                });
            };

            const closeModal = () => {
                modal.classList.remove('is-open');
                modal.setAttribute('aria-hidden', 'true');
                document.body.style.overflow = '';
                activeRow = null;
            };

            const openModal = button => {
                activeRow = button.closest('.planes-container');
                if (!activeRow) return;
                const plate = activeRow.querySelector('.placa-select')?.selectedOptions[0]?.textContent?.trim();
                const product = activeRow.querySelector('[data-label="Producto"]')?.textContent?.trim();
                modal.querySelector('[data-vehicle-programming-description]').textContent =
                    [product, plate && plate !== 'Selecciona placa' ? plate : 'Vehículo aún no seleccionado'].filter(Boolean).join(' · ');
                inputFor('fecha_inicio').value = rowField(activeRow, 'fecha_inicio')?.value
                    || generalStart?.value
                    || modal.dataset.defaultStart;
                inputFor('fecha_fin').value = rowField(activeRow, 'fecha_fin')?.value
                    || generalEnd?.value
                    || modal.dataset.defaultEnd;
                inputFor('contacto_idcontacto').value = rowField(activeRow, 'contacto_idcontacto')?.value || '';
                contactSearch.value = '';
                renderVehicleContacts();
                mapPanel.__setReferenceLocation?.(
                    rowField(activeRow, 'ubicacion')?.value || '',
                    rowField(activeRow, 'latitud')?.value || '',
                    rowField(activeRow, 'longitud')?.value || ''
                );
                const formatDate = value => value
                    ? new Date(value).toLocaleString('es-PE', { dateStyle: 'short', timeStyle: 'short' })
                    : '';
                modal.querySelector('[data-vehicle-programming-general-dates]').textContent =
                    [formatDate(generalStart?.value), formatDate(generalEnd?.value)].filter(Boolean).join(' — ') || 'No configuradas';
                modal.querySelector('[data-vehicle-programming-general-location]').textContent =
                    generalLocation?.value || 'No configurada';
                modal.querySelector('[data-vehicle-programming-error]').hidden = true;
                modal.classList.add('is-open');
                modal.setAttribute('aria-hidden', 'false');
                document.body.style.overflow = 'hidden';
                window.requestAnimationFrame(() => window.requestAnimationFrame(() => {
                    mapPanel.querySelector('[data-reference-map]')?.__ticketReferenceMap?.invalidateSize({ pan: false });
                }));
                inputFor('fecha_inicio').focus();
            };

            document.addEventListener('click', event => {
                const openButton = event.target.closest('[data-vehicle-programming-open]');
                if (openButton) {
                    openModal(openButton);
                    return;
                }
                if (event.target.closest('[data-vehicle-programming-close]')) {
                    closeModal();
                    return;
                }
                if (event.target.closest('[data-vehicle-contact-create]')) {
                    window.dispatchEvent(new CustomEvent('ticket-contact-create-requested'));
                    return;
                }
                if (event.target.closest('[data-vehicle-contact-clear]')) {
                    inputFor('contacto_idcontacto').value = '';
                    renderVehicleContacts();
                    return;
                }
                if (event.target.closest('[data-vehicle-programming-inherit]')) {
                    ['fecha_inicio', 'fecha_fin', 'contacto_idcontacto'].forEach(field => {
                        inputFor(field).value = '';
                    });
                    mapPanel.__clearReferenceLocation?.();
                    modal.querySelector('[data-vehicle-programming-error]').hidden = true;
                    return;
                }
                if (!event.target.closest('[data-vehicle-programming-save]') || !activeRow) return;

                const error = modal.querySelector('[data-vehicle-programming-error]');
                const start = inputFor('fecha_inicio').value;
                const end = inputFor('fecha_fin').value;
                const location = mapPanel.querySelector('[data-reference-location-search]').value.trim();
                const latitude = mapPanel.querySelector('[data-reference-latitude]').value;
                const longitude = mapPanel.querySelector('[data-reference-longitude]').value;
                if (Boolean(start) !== Boolean(end)) {
                    error.textContent = 'Completa ambas fechas para definir el horario propio del vehículo.';
                    error.hidden = false;
                    return;
                }
                if (start && end <= start) {
                    error.textContent = 'La fecha y hora de fin debe ser posterior al inicio.';
                    error.hidden = false;
                    return;
                }
                if ((location || latitude || longitude) && (!location || !latitude || !longitude)) {
                    error.textContent = 'Selecciona la ubicación en el mapa o en las sugerencias para guardar sus coordenadas.';
                    error.hidden = false;
                    return;
                }
                if (!inputFor('contacto_idcontacto').value && (!location || !latitude || !longitude)) {
                    error.textContent = 'Selecciona un contacto individual o marca una ubicación en el mapa para guardar.';
                    error.hidden = false;
                    return;
                }

                ['fecha_inicio', 'fecha_fin', 'contacto_idcontacto'].forEach(field => {
                    const hidden = rowField(activeRow, field);
                    if (hidden) hidden.value = inputFor(field).value;
                });
                [['ubicacion', location], ['latitud', latitude], ['longitud', longitude]].forEach(([field, value]) => {
                    const hidden = rowField(activeRow, field);
                    if (hidden) hidden.value = value;
                });
                const hasOverrides = ['fecha_inicio', 'fecha_fin', 'ubicacion', 'contacto_idcontacto']
                    .some(field => (rowField(activeRow, field)?.value || '').trim() !== '');
                const status = activeRow.querySelector('[data-vehicle-programming-status]');
                if (status) status.textContent = hasOverrides ? 'Configurado' : 'Configurar';
                status?.closest('[data-vehicle-programming-open]')
                    ?.classList.toggle('is-configured', hasOverrides);
                closeModal();
            });

            contactSearch.addEventListener('input', renderVehicleContacts);
            window.addEventListener('ticket-contact-created', event => {
                const contact = event.detail;
                if (!contact || !contact.id) return;
                vehicleContacts = vehicleContacts.filter(item => String(item.id) !== String(contact.id));
                vehicleContacts.unshift(contact);
                renderVehicleContacts();
            });
        })();

        (function () {
            const modal = document.getElementById('modal-contacto-vista1');
            const openButton = document.getElementById('abrir-modal-contacto');
            const vehicleProgrammingModal = document.getElementById('modal-programacion-vehiculo');
            if (!modal || !openButton) return;
            if (modal.parentElement !== document.body) {
                document.body.appendChild(modal);
            }

            const list = document.getElementById('contacto-lista');
            const count = document.getElementById('contacto-count');
            const search = document.getElementById('contacto-buscar');
            const form = document.getElementById('contacto-crear-form');
            const feedback = document.getElementById('contacto-feedback');
            const submitButton = document.getElementById('guardar-contacto-vista1');
            const modalTitle = document.getElementById('modal-contacto-title');
            const modalDescription = document.getElementById('modal-contacto-description');
            const selectedInput = document.getElementById('contacto_idcontacto');
            const selectedLabel = document.getElementById('contacto-seleccionado-label');
            const clearSelectionButton = document.getElementById('contacto-quitar-seleccion');
            const typePicker = document.getElementById('contacto-type-picker');
            const typeSelect = document.getElementById('contacto-tipo');
            const typeTrigger = document.getElementById('contacto-type-trigger');
            const typeValue = document.getElementById('contacto-type-value');
            const typeOptions = document.getElementById('contacto-type-options');
            let contacts = @json($contactosCliente ?? []);
            let createOnlyMode = false;

            const closeTypeOptions = () => {
                typePicker.classList.remove('is-open');
                typeTrigger.setAttribute('aria-expanded', 'false');
            };

            const renderTypeOptions = () => {
                typeOptions.replaceChildren();
                Array.from(typeSelect.options).forEach(option => {
                    if (!option.value) return;
                    const item = document.createElement('button');
                    item.type = 'button';
                    item.className = 'contacto-type-option' +
                        (option.value === typeSelect.value ? ' is-selected' : '');
                    item.textContent = option.textContent;
                    item.setAttribute('role', 'option');
                    item.setAttribute('aria-selected', option.value === typeSelect.value ? 'true' : 'false');
                    item.addEventListener('click', () => {
                        typeSelect.value = option.value;
                        typeValue.textContent = option.textContent;
                        feedback.textContent = '';
                        feedback.className = 'contacto-feedback';
                        closeTypeOptions();
                        renderTypeOptions();
                    });
                    typeOptions.appendChild(item);
                });
            };

            typeTrigger.addEventListener('click', () => {
                if (typePicker.classList.contains('is-open')) {
                    closeTypeOptions();
                    return;
                }
                renderTypeOptions();
                typePicker.classList.add('is-open');
                typeTrigger.setAttribute('aria-expanded', 'true');
                refreshAssignmentOptions(typeSelect).then(() => renderTypeOptions());
            });

            document.addEventListener('click', event => {
                if (!typePicker.contains(event.target)) closeTypeOptions();
            });

            const renderContacts = () => {
                clearSelectionButton.disabled = !selectedInput.value;
                const term = String(search.value || '').trim().toLocaleLowerCase('es');
                const filtered = contacts.filter(contact =>
                    [contact.nombreApellido, contact.numero, contact.tipoDetalle, contact.label]
                        .some(value => String(value || '').toLocaleLowerCase('es').includes(term))
                );
                count.textContent = String(contacts.length);
                list.replaceChildren();

                if (filtered.length === 0) {
                    const empty = document.createElement('p');
                    empty.className = 'contacto-empty';
                    empty.textContent = contacts.length === 0
                        ? 'No hay contactos registrados.'
                        : 'No se encontraron contactos.';
                    list.appendChild(empty);
                    return;
                }

                filtered.forEach(contact => {
                    const row = document.createElement('div');
                    const isSelected = String(selectedInput.value) === String(contact.id);
                    row.className = 'contacto-card' + (isSelected ? ' is-selected' : '');
                    const initials = String(contact.nombreApellido || contact.label || '?')
                        .trim()
                        .split(/\s+/)
                        .slice(0, 2)
                        .map(part => part.charAt(0).toLocaleUpperCase('es'))
                        .join('');
                    const avatar = document.createElement('span');
                    avatar.className = 'contacto-avatar';
                    avatar.textContent = initials || '?';
                    const details = document.createElement('div');
                    details.className = 'contacto-info';
                    const name = document.createElement('p');
                    name.className = 'contacto-name';
                    name.textContent = String(contact.nombreApellido || contact.label || '');
                    details.appendChild(name);
                    const subline = document.createElement('div');
                    subline.className = 'contacto-meta';
                    if (contact.tipoDetalle) {
                        const type = document.createElement('span');
                        type.className = 'contacto-tag';
                        type.textContent = String(contact.tipoDetalle);
                        subline.appendChild(type);
                    }
                    if (contact.numero) {
                        const number = document.createElement('span');
                        number.className = 'contacto-number';
                        number.textContent = String(contact.numero);
                        subline.appendChild(number);
                    }
                    details.appendChild(subline);
                    const select = document.createElement('button');
                    select.type = 'button';
                    select.className = 'contacto-pick';
                    select.textContent = isSelected ? 'Seleccionado' : 'Seleccionar';
                    select.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
                    select.addEventListener('click', () => {
                        selectedInput.value = String(contact.id);
                        selectedLabel.textContent = String(contact.label || '');
                        renderContacts();
                        closeModal();
                    });
                    row.append(avatar, details, select);
                    list.appendChild(row);
                });
            };

            const closeModal = () => {
                modal.classList.remove('is-open');
                modal.classList.remove('is-create-only');
                modal.setAttribute('aria-hidden', 'true');
                modalTitle.textContent = 'Seleccionar o crear contacto';
                modalDescription.textContent = 'Elige un contacto existente o créalo sin salir del formulario.';
                createOnlyMode = false;
                document.body.style.overflow = vehicleProgrammingModal?.classList.contains('is-open') ? 'hidden' : '';
            };

            const openModal = createOnly => {
                if (openButton.disabled) return;
                createOnlyMode = createOnly;
                modal.classList.toggle('is-create-only', createOnly);
                modalTitle.textContent = createOnly ? 'Crear contacto' : 'Seleccionar o crear contacto';
                modalDescription.textContent = createOnly
                    ? 'Completa los datos para agregar un contacto al cliente.'
                    : 'Elige un contacto existente o créalo sin salir del formulario.';
                search.value = '';
                feedback.textContent = '';
                feedback.className = 'contacto-feedback';
                if (createOnly) {
                    form.reset();
                    typeSelect.value = '';
                    typeValue.textContent = 'Selecciona tipo';
                    closeTypeOptions();
                    renderTypeOptions();
                } else {
                    renderContacts();
                }
                modal.classList.add('is-open');
                modal.setAttribute('aria-hidden', 'false');
                document.body.style.overflow = 'hidden';
            };

            openButton.addEventListener('click', () => openModal(false));
            window.addEventListener('ticket-contact-create-requested', () => {
                if (openButton.disabled) {
                    const error = vehicleProgrammingModal?.querySelector('[data-vehicle-programming-error]');
                    if (error) {
                        error.textContent = 'No es posible crear contactos para esta gestión.';
                        error.hidden = false;
                    }
                    return;
                }
                openModal(true);
            });
            document.getElementById('cerrar-modal-contacto').addEventListener('click', closeModal);
            document.getElementById('cancelar-modal-contacto').addEventListener('click', closeModal);
            search.addEventListener('input', renderContacts);
            clearSelectionButton.addEventListener('click', () => {
                selectedInput.value = '';
                selectedLabel.textContent = 'Sin contacto seleccionado';
                renderContacts();
            });

            form.addEventListener('submit', async event => {
                event.preventDefault();
                if (!typeSelect.value) {
                    feedback.textContent = 'Selecciona un tipo de contacto.';
                    feedback.className = 'contacto-feedback error';
                    typeTrigger.focus();
                    return;
                }
                if (!form.reportValidity()) return;

                feedback.textContent = 'Guardando contacto...';
                feedback.className = 'contacto-feedback';
                submitButton.disabled = true;
                try {
                    const response = await fetch(@json(route('modules.tickets.contactos.store', ['ticketId' => $ticket->idticket])), {
                        method: 'POST',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': @json(csrf_token()),
                        },
                        body: JSON.stringify(Object.fromEntries(new FormData(form).entries())),
                    });
                    const payload = await response.json();
                    if (!response.ok || !payload.ok || !payload.data) {
                        const errors = payload.errors ? Object.values(payload.errors).flat().join(' ') : '';
                        throw new Error(errors || payload.message || 'No se pudo guardar el contacto.');
                    }

                    contacts = contacts.filter(contact => String(contact.id) !== String(payload.data.id));
                    contacts.unshift(payload.data);
                    window.dispatchEvent(new CustomEvent('ticket-contact-created', { detail: payload.data }));
                    form.reset();
                    typeSelect.value = '';
                    typeValue.textContent = 'Selecciona tipo';
                    closeTypeOptions();
                    renderTypeOptions();
                    renderContacts();
                    if (createOnlyMode) {
                        closeModal();
                        return;
                    }
                    feedback.textContent = payload.message || 'Contacto guardado temporalmente en la gestión. Se registrará al confirmar el avance correspondiente.';
                    feedback.className = 'contacto-feedback success';
                } catch (error) {
                    feedback.textContent = error.message || 'No se pudo guardar el contacto.';
                    feedback.className = 'contacto-feedback error';
                } finally {
                    submitButton.disabled = false;
                }
            });
        })();

        function submitRejectAction(button) {
            const formId = button.getAttribute('data-form-id') || 'asignacion-form';
            const form = document.getElementById(formId);
            if (!form) return;

            form.querySelectorAll('input[name="action"]').forEach((input) => {
                input.value = 'reject';
                input.setAttribute('value', 'reject');
            });

            form.submit();
        }

        // Referencias al DOM Modals
        const modalElement = document.getElementById('modalNuevaPlaca');
        const modalPlanesElement = document.getElementById('modalPlanes');
        let placaConsultaController = null;
        let placaSelectForAutoselect = null;

        document.addEventListener('DOMContentLoaded', function () {
            [modalElement, modalPlanesElement].forEach(modal => {
                if (modal && modal.parentElement !== document.body) {
                    document.body.appendChild(modal);
                }
                modal?.style?.setProperty('z-index', '2147483647', 'important');
                modal?.style?.setProperty('position', 'fixed', 'important');
                modal?.style?.setProperty('top', '0', 'important');
                modal?.style?.setProperty('left', '0', 'important');
                modal?.style?.setProperty('width', '100vw', 'important');
                modal?.style?.setProperty('height', '100vh', 'important');
            });
        });

        function abrirModalPlaca(placaSelect = null) {
            placaSelectForAutoselect = placaSelect;
            const tomInstance = placaSelect?.tomselect || placaSelect?.tomSelect || placaSelect?._tomselect;
            tomInstance?.close();
            modalElement.classList.remove('hidden');
            modalElement.classList.add('flex');
            document.body.style.overflow = 'hidden';
        }

        function cerrarModalPlaca() {
            placaConsultaController?.abort();
            placaConsultaController = null;
            const form = document.getElementById('nueva-placa-form');
            form?.reset();
            form?.querySelectorAll('select').forEach(select => {
                const tomSelect = select.tomselect || select.tomSelect || select._tomselect;
                if (tomSelect && typeof tomSelect.setValue === 'function') {
                    tomSelect.setValue(select.value);
                }
            });
            document.getElementById('consulta-placa-error').textContent = '';
            document.getElementById('consulta-placa-error').classList.add('hidden');
            document.getElementById('nueva-placa-error').textContent = '';
            document.getElementById('nueva-placa-error').classList.add('hidden');
            document.querySelectorAll('#modalNuevaPlaca .suggestion-list').forEach(list => list.classList.add('hidden'));
            const consultButton = document.getElementById('consultar-placa-btn');
            consultButton.disabled = false;
            document.getElementById('consultar-placa-text').textContent = consultButton.dataset.consultLabel;
            modalElement.classList.add('hidden');
            modalElement.classList.remove('flex');
            document.body.style.overflow = '';
            placaSelectForAutoselect = null;
        }

        async function consultarNuevaPlaca() {
            const button = document.getElementById('consultar-placa-btn');
            const placa = document.getElementById('nueva-placa-input').value.trim();
            const errorElement = document.getElementById('consulta-placa-error');
            errorElement.textContent = '';
            errorElement.classList.add('hidden');

            if (!placa) {
                document.getElementById('nueva-placa-input').reportValidity();
                return;
            }

            placaConsultaController?.abort();
            const controller = new AbortController();
            placaConsultaController = controller;
            button.disabled = true;
            document.getElementById('consultar-placa-text').textContent = 'Consultando...';

            try {
                const response = await fetch(`{{ route('api.consultar.placa') }}?placa=${encodeURIComponent(placa)}`, {
                    headers: { 'Accept': 'application/json' },
                    signal: controller.signal
                });
                const data = await response.json();

                if (response.ok && data?.status === 'success' && data?.data) {
                    const result = data.data;
                    ['anio', 'marca', 'modelo', 'color', 'tipoUnidad_idtable1'].forEach(fieldName => {
                        const field = document.getElementById(fieldName === 'tipoUnidad_idtable1'
                            ? 'nuevo-tipo-vehiculo-select'
                            : `nuevo-${fieldName}-input`);
                        if (!field) return;

                        const value = result[fieldName] ?? result[fieldName.toLowerCase()] ?? '';
                        const tomSelect = field.tomselect || field.tomSelect || field._tomselect;
                        if (tomSelect && typeof tomSelect.setValue === 'function') {
                            tomSelect.setValue(String(value));
                        } else {
                            field.value = value;
                        }
                        field.dispatchEvent(new Event('input', { bubbles: true }));
                        field.dispatchEvent(new Event('change', { bubbles: true }));
                    });
                } else {
                    errorElement.textContent = data?.message || 'No se pudo obtener información de la placa.';
                    errorElement.classList.remove('hidden');
                }
            } catch (error) {
                if (error.name !== 'AbortError') {
                    console.error('Error al consultar placa:', error);
                    errorElement.textContent = 'No se pudo obtener información de la placa.';
                    errorElement.classList.remove('hidden');
                }
            } finally {
                if (placaConsultaController === controller) {
                    button.disabled = false;
                    document.getElementById('consultar-placa-text').textContent = button.dataset.consultLabel;
                    placaConsultaController = null;
                }
            }
        }

        async function guardarNuevaPlaca() {
            const form = document.getElementById('nueva-placa-form');
            const errorElement = document.getElementById('nueva-placa-error');
            errorElement.textContent = '';
            errorElement.classList.add('hidden');
            if (!form.reportValidity()) return;

            const placa = document.getElementById('nueva-placa-input').value.trim().toUpperCase();
            const ticketId = @json((int) $ticket->idticket);
            const clienteId = document.getElementById('nuevo-cliente-select')?.value || '{{ $clienteId ?? "" }}';
            const tipoUnidad = document.getElementById('nuevo-tipo-vehiculo-select')?.value || null;
            const anio = document.getElementById('nuevo-anio-input')?.value || null;
            const marca = document.getElementById('nuevo-marca-input')?.value || null;
            const modelo = document.getElementById('nuevo-modelo-input')?.value || null;
            const color = document.getElementById('nuevo-color-input')?.value || null;
            const tracto = document.getElementById('nuevo-tracto-select')?.value || null;

            try {
                const response = await fetch('{{ route('modules.tickets.vehiculos.store') }}', {
                    method: 'POST',
                    headers: {
                        'Accept': 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': '{{ csrf_token() }}'
                    },
                    body: JSON.stringify({
                        ticket_id: ticketId,
                        placa,
                        cliente_idcliente: clienteId,
                        tipoUnidad_idtable1: tipoUnidad,
                        anio,
                        marca,
                        modelo,
                        color,
                        tracto
                    })
                });

                const responseText = await response.text();
                let data = null;

                if (responseText) {
                    try {
                        data = JSON.parse(responseText);
                    } catch (parseError) {
                        if (response.ok) {
                            data = {
                                success: false,
                                message: 'No se pudo completar la acción. El servidor respondió con una respuesta inesperada.'
                            };
                        } else {
                            data = {
                                success: false,
                                message: responseText.replace(/\s+/g, ' ').trim().slice(0, 240) || 'No se pudo guardar la placa. El servidor respondió con un error.'
                            };
                        }
                    }
                }

                if (!response.ok) {
                    const validationMessage = data?.errors
                        ? Object.values(data.errors).flat().join(' ')
                        : '';
                    errorElement.textContent = validationMessage || data?.message || 'No se pudo guardar la placa. El servidor respondió con un error.';
                    errorElement.classList.remove('hidden');
                    return;
                }

                if (data?.success) {
                    const placaValue = data.vehiculo?.placa;
                    if (placaValue) {
                        document.querySelectorAll('select.placa-select').forEach(select => {
                            const tomInstance = select.tomselect || select.tomSelect || select._tomselect;

                            if (tomInstance && typeof tomInstance.addOption === 'function') {
                                if (!tomInstance.options?.[placaValue]) {
                                    tomInstance.addOption({ value: placaValue, text: placaValue });
                                }
                                tomInstance.refreshOptions(false);
                                if (typeof tomInstance.close === 'function') {
                                    tomInstance.close();
                                }
                            } else if (select && select.options) {
                                const exists = Array.from(select.options).some(opt => opt.value === placaValue);
                                if (!exists) {
                                    const option = new Option(placaValue, placaValue, false, false);
                                    select.add(option);
                                }
                            }
                        });

                        if (placaSelectForAutoselect) {
                            const tomInstance = placaSelectForAutoselect.tomselect
                                || placaSelectForAutoselect.tomSelect
                                || placaSelectForAutoselect._tomselect;
                            if (tomInstance && typeof tomInstance.setValue === 'function') {
                                tomInstance.setValue(placaValue);
                                tomInstance.close();
                            } else {
                                placaSelectForAutoselect.value = placaValue;
                                placaSelectForAutoselect.dispatchEvent(new Event('change', { bubbles: true }));
                            }
                        }
                    }

                    cerrarModalPlaca();
                } else {
                    errorElement.textContent = data?.message || 'Error al guardar la placa.';
                    errorElement.classList.remove('hidden');
                }
            } catch (error) {
                console.error('Error:', error);
                errorElement.textContent = 'No se pudo guardar el vehículo. Inténtalo nuevamente.';
                errorElement.classList.remove('hidden');
            }
        }

        document.getElementById('consultar-placa-btn').addEventListener('click', consultarNuevaPlaca);

        // ==========================================
        // LÓGICA PARA EXCLUSIVIDAD DE PLACAS Y NÚMEROS
        // ==========================================
        function syncExclusiveSelects(selectorClass) {
            const selects = document.querySelectorAll(selectorClass);

            selects.forEach(select => {
                const ts = select.tomselect || select.tomSelect || select._tomselect;
                if (!ts) return;

                Object.values(ts.options).forEach(opt => {
                    if (!opt.value) return;
                    if (opt.disabled) {
                        ts.updateOption(opt.value, { ...opt, disabled: false });
                    }
                });
                ts.refreshOptions(false);
            });
        }

        // ==========================================
        // LÓGICA DEL MODAL DE PLANES Y SERVICIOS
        // ==========================================
        const availablePlanesGlobal = [
            @if(isset($servicios))
                @foreach($servicios as $srv)
                    @for($j = 1; $j <= (int) $srv->cantidad; $j++)
                        {
                            id: @json($srv->iddetalleCotizacion . '_' . $j),
                            nombre: @json($srv->producto),
                            tipo: @json($srv->tipo_nombre),
                            categoria: @json(\App\Support\TicketAssignmentCategory::forService(
                                $srv->tipo_nombre ?? null,
                                $srv->usaRedMovil ?? null
                            )),
                            operadorId: @json($srv->operador_idoperador),
                            plataforma: @json(trim((string) ($srv->plataforma ?? ''))),
                            periodo: @json(str_contains(mb_strtolower((string) ($srv->tipo_nombre ?? ''), 'UTF-8'), 'plan')
                                ? \App\Support\ServicePeriod::label($srv->periodo ?? null)
                                : '')
                        },
                    @endfor
                @endforeach
            @endif
        ];

        let planesSelections = {};

        function categoriaElemento(elemento) {
            return String(elemento && elemento.categoria || '');
        }

        function getAssignedPlanIds() {
            return Array.from(document.querySelectorAll('input[type="hidden"][name^="planes"]'))
                .map(input => (input.value || '').trim())
                .filter(value => value !== '');
        }

        function loadPlanesSelections() {
            document.querySelectorAll('.planes-container').forEach(container => {
                const rowId = container.dataset.rowId;
                const assigned = Array.from(container.querySelectorAll('input[type="hidden"][name^="planes"]'))
                    .map(input => (input.value || '').trim())
                    .filter(value => value !== '');
                planesSelections[rowId] = Array.from(new Set(assigned));
                actualizarResumenesPlanes(container);
            });
        }

        function actualizarResumenesPlanes(container) {
            const selectedIds = Array.from(container.querySelectorAll('.plan-hidden-input'))
                .map(input => (input.value || '').trim())
                .filter(value => value !== '');
            const platformSummary = container.querySelector('.platform-summary');
            if (platformSummary) {
                platformSummary.replaceChildren();
                const platforms = Array.from(new Set(selectedIds
                    .map(id => availablePlanesGlobal.find(option => option.id === id))
                    .filter(item => item && categoriaElemento(item) === 'plan')
                    .map(item => String(item.plataforma || '').trim())
                    .filter(platform => platform !== '')));

                if (platforms.length === 0) {
                    const emptyLabel = document.createElement('li');
                    emptyLabel.className = 'text-slate-500';
                    emptyLabel.textContent = 'Sin plataforma';
                    platformSummary.appendChild(emptyLabel);
                } else {
                    platforms.forEach(platform => {
                        const line = document.createElement('li');
                        line.className = 'break-words font-bold text-sm mb-1';
                        line.textContent = platform;
                        platformSummary.appendChild(line);
                    });
                }
            }

            container.querySelectorAll('.plan-category').forEach(categoryContainer => {
                const summary = categoryContainer.querySelector('.plan-category-summary');
                if (!summary) return;
                summary.replaceChildren();

                selectedIds.forEach(id => {
                    const item = availablePlanesGlobal.find(option => option.id === id);
                    if (!item || categoriaElemento(item) !== categoryContainer.dataset.category) return;
                    const line = document.createElement('li');
                    line.className = 'break-words mb-2';
                    line.textContent = item.periodo ? `${item.nombre} - ${item.periodo}` : item.nombre;
                    summary.appendChild(line);
                });

                if (summary.children.length === 0) {
                    const emptyLabel = {
                        servicio: 'Sin servicios',
                        plan: 'Sin planes',
                        producto: 'Sin productos',
                        sensor: 'Sin sensores',
                        accesorio: 'Sin accesorios'
                    }[categoryContainer.dataset.category];

                    if (emptyLabel) {
                        const line = document.createElement('li');
                        line.className = 'text-slate-500';
                        line.textContent = emptyLabel;
                        summary.appendChild(line);
                    }
                }
            });
        }

        document.addEventListener('DOMContentLoaded', () => {
            document.querySelectorAll('.planes-container').forEach(container => {
                planesSelections[container.dataset.rowId] = [];
            });

            loadPlanesSelections();

            document.querySelectorAll('.btn-add-plan').forEach(btn => {
                btn.addEventListener('click', function (e) {
                    e.preventDefault();
                    abrirModalPlanes(this.closest('.planes-container'), this.dataset.category, this.dataset.categoryLabel);
                });
            });
        });

        function abrirModalPlanes(container, category, categoryLabel) {
            const rowId = container.dataset.rowId;
            document.getElementById('currentPlanRowId').value = rowId;
            document.getElementById('currentPlanCategory').value = category;
            document.getElementById('modalPlanesTitle').textContent = `Agregar ${categoryLabel.toLowerCase()}`;
            document.getElementById('modalPlanesDescription').textContent = `Selecciona ${categoryLabel.toLowerCase()} que deseas agregar a este equipo.`;
            const listContainer = document.getElementById('planesListContainer');
            listContainer.innerHTML = '';

            loadPlanesSelections();
            const allAssigned = getAssignedPlanIds();
            const currentAssigned = Array.from(container.querySelectorAll('input[type="hidden"][name^="planes"]'))
                .map(input => (input.value || '').trim())
                .filter(value => value !== '');

            const selectedInOtherRows = allAssigned.filter(id => !currentAssigned.includes(id));
            const currentSelections = planesSelections[rowId] || [];
            let optionsCount = 0;

            availablePlanesGlobal.forEach(plan => {
                if (categoriaElemento(plan) !== category) return;
                if (selectedInOtherRows.includes(plan.id)) return;
                optionsCount++;

                const label = document.createElement('label');
                label.className = 'flex items-center gap-4 p-3 border border-slate-200 rounded-lg cursor-pointer hover:bg-slate-50 transition duration-200';
                const checkbox = document.createElement('input');
                checkbox.type = 'checkbox';
                checkbox.className = 'plan-checkbox w-4 h-4 text-primary rounded border-slate-300 focus:ring-primary';
                checkbox.value = plan.id;
                checkbox.checked = currentSelections.includes(plan.id);
                const name = document.createElement('span');
                name.className = 'text-sm font-medium text-slate-700 select-none';
                name.textContent = plan.periodo ? `${plan.nombre} - ${plan.periodo}` : plan.nombre;
                label.append(checkbox, name);
                listContainer.appendChild(label);
            });

            if (optionsCount === 0) {
                const emptyMessage = document.createElement('p');
                emptyMessage.className = 'text-sm text-slate-500 italic p-3 text-center';
                emptyMessage.textContent = `Todos los elementos de ${categoryLabel.toLowerCase()} ya han sido asignados.`;
                listContainer.appendChild(emptyMessage);
            }

            modalPlanesElement.classList.remove('hidden');
            modalPlanesElement.classList.add('flex');
            document.body.style.overflow = 'hidden';
        }

        function cerrarModalPlanes() {
            modalPlanesElement.classList.add('hidden');
            modalPlanesElement.classList.remove('flex');
            document.body.style.overflow = '';
        }

        function guardarPlanesSeleccionados() {
            const rowId = document.getElementById('currentPlanRowId').value;
            const category = document.getElementById('currentPlanCategory').value;
            const container = document.querySelector(`.planes-container[data-row-id="${rowId}"]`);
            const inputName = container.dataset.inputName;
            const inputHolder = container.querySelector('.plan-hidden-input-holder');
            const previousSelections = planesSelections[rowId] || [];

            const checkboxes = document.querySelectorAll('#planesListContainer .plan-checkbox:checked');
            const newCategorySelections = Array.from(checkboxes).map(checkbox => checkbox.value);
            const otherCategorySelections = (planesSelections[rowId] || []).filter(id => {
                const item = availablePlanesGlobal.find(option => option.id === id);
                return item && categoriaElemento(item) !== category;
            });
            const newSelections = [...otherCategorySelections, ...newCategorySelections];
            planesSelections[rowId] = newSelections;
            inputHolder.querySelectorAll('.plan-hidden-input').forEach(input => input.remove());

            newSelections.forEach(id => {
                const hiddenInput = document.createElement('input');
                hiddenInput.type = 'hidden';
                hiddenInput.name = inputName;
                hiddenInput.value = id;
                hiddenInput.className = 'plan-hidden-input';
                inputHolder.appendChild(hiddenInput);
            });

            const selectionsChanged = previousSelections.length !== newSelections.length
                || previousSelections.some((id, index) => id !== newSelections[index]);
            if (selectionsChanged) {
                const operatorSelect = container.querySelector('.operator-select');
                const planWithOperator = newSelections
                    .map(id => availablePlanesGlobal.find(option => option.id === id))
                    .find(option => option && categoriaElemento(option) === 'plan' && String(option.operadorId || '').trim() !== '');
                if (operatorSelect) {
                    const operatorId = planWithOperator ? String(planWithOperator.operadorId) : '';
                    if (operatorSelect.tomselect) {
                        operatorSelect.tomselect.setValue(operatorId, true);
                    } else {
                        operatorSelect.value = operatorId;
                    }
                }
            }

            actualizarResumenesPlanes(container);
            if (typeof lucide !== 'undefined') lucide.createIcons();
            cerrarModalPlanes();
        }

        let assignmentOptionsRequest = null;

        function reopenDropdownAfterRefresh(select, instance, wasOpen) {
            if (!wasOpen || instance.isOpen) return;
            select._skipAssignmentOptionsRefresh = true;
            instance.open();
            select._skipAssignmentOptionsRefresh = false;
        }

        function replaceSelectOptions(select, options, placeholder) {
            const instance = select.tomselect;
            const wasOpen = Boolean(instance?.isOpen);
            const currentValue = String(instance ? instance.getValue() : select.value);
            const currentOption = instance?.options[currentValue];
            const currentText = currentOption?.text || select.selectedOptions[0]?.textContent || currentValue;
            const normalizedOptions = options.map(option => ({
                value: String(option.value),
                text: String(option.text),
            }));

            if (currentValue && !normalizedOptions.some(option => option.value === currentValue)) {
                normalizedOptions.push({ value: currentValue, text: currentText });
            }

            if (instance) {
                instance.clearOptions();
                instance.addOption({ value: '', text: placeholder });
                normalizedOptions.forEach(option => instance.addOption(option));
                instance.refreshOptions(false);
                instance.setValue(currentValue, true);
                reopenDropdownAfterRefresh(select, instance, wasOpen);
                return;
            }

            select.replaceChildren(new Option(placeholder, ''));
            normalizedOptions.forEach(option => select.add(new Option(option.text, option.value)));
            select.value = currentValue;
        }

        function showOptionsRefreshError(select, error) {
            console.error('No se pudieron actualizar las opciones de asignación.', error);
            const container = select.closest('td') || select.parentElement;
            if (!container) return;

            let message = container.querySelector('.list-refresh-error');
            if (!message) {
                message = document.createElement('div');
                message.className = 'list-refresh-error mt-1 text-xs text-danger';
                message.setAttribute('role', 'status');
                container.appendChild(message);
            }
            message.textContent = 'No se pudo actualizar este listado. Intenta abrirlo nuevamente.';
        }

        function refreshAssignmentOptions(select) {
            const form = document.getElementById('asignacion-form');
            const url = form?.dataset.optionsRefreshUrl;
            if (!url) return Promise.resolve();
            if (assignmentOptionsRequest) return assignmentOptionsRequest;

            assignmentOptionsRequest = fetch(url, {
                cache: 'no-store',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            }).then(response => {
                if (!response.ok) throw new Error(`HTTP ${response.status}`);
                return response.json();
            }).then(data => {
                if (
                    !Array.isArray(data.vehicles)
                    || !Array.isArray(data.operators)
                    || !Array.isArray(data.contactTypes)
                    || !Array.isArray(data.vehicleTypes)
                ) {
                    throw new Error('La respuesta de opciones de asignación no tiene el formato esperado.');
                }

                document.querySelectorAll('select[data-refresh-list="vehicles"]').forEach(vehicleSelect => {
                    replaceSelectOptions(
                        vehicleSelect,
                        data.vehicles.map(plate => ({ value: plate, text: plate })),
                        vehicleSelect.dataset.placeholder || 'Selecciona placa'
                    );
                });
                document.querySelectorAll('select[data-refresh-list="operators"]').forEach(operatorSelect => {
                    replaceSelectOptions(
                        operatorSelect,
                        data.operators.map(operator => ({ value: operator.id, text: operator.name })),
                        operatorSelect.dataset.placeholder || 'Selecciona operador'
                    );
                });
                document.querySelectorAll('select[data-refresh-list="contactTypes"]').forEach(contactTypeSelect => {
                    replaceSelectOptions(
                        contactTypeSelect,
                        data.contactTypes.map(type => ({ value: type.id, text: type.label })),
                        'Selecciona tipo'
                    );
                });
                document.querySelectorAll('select[data-refresh-list="vehicleTypes"]').forEach(vehicleTypeSelect => {
                    replaceSelectOptions(
                        vehicleTypeSelect,
                        data.vehicleTypes.map(type => ({ value: type.id, text: type.name })),
                        vehicleTypeSelect.dataset.placeholder || 'Selecciona tipo de vehículo...'
                    );
                });
                document.querySelectorAll('.list-refresh-error').forEach(message => message.remove());
                syncExclusiveSelects('.placa-select');
            }).catch(error => {
                showOptionsRefreshError(select, error);
            }).finally(() => {
                assignmentOptionsRequest = null;
            });

            return assignmentOptionsRequest;
        }

        function initTomSelects() {
            if (typeof window.TomSelect !== 'function') {
                document.querySelectorAll('select[data-refresh-list]').forEach(select => {
                    select.addEventListener('focus', () => refreshAssignmentOptions(select));
                });
                return;
            }

            document.querySelectorAll('select.tom-select').forEach(select => {
                const isAssignmentTableSelect = Boolean(select.closest('.assignment-table-scroll'));
                const existingInstance = select.tomselect || select.tomSelect || select._tomselect;

                if (isAssignmentTableSelect && select.tomselect) {
                    [
                        select._assignmentTableDropdownPositionHandler,
                        select._assignmentTableDropdownCloseHandler
                    ].filter(Boolean).forEach(handler => {
                        window.removeEventListener('scroll', handler, true);
                        window.removeEventListener('resize', handler);
                    });
                    select.tomselect.destroy();
                    delete select._assignmentTableDropdownPositionHandler;
                    delete select._assignmentTableDropdownCloseHandler;
                } else if (existingInstance) {
                    return;
                }

                try {
                    const isMultiple = select.hasAttribute('multiple');
                    const plugins = [];
                    if (isAssignmentTableSelect) plugins.push('dropdown_input');
                    if (isMultiple) plugins.push('remove_button');

                    const settings = {
                        allowEmptyOption: true,
                        maxItems: isMultiple ? null : 1,
                        placeholder: select.dataset.placeholder || '',
                        hidePlaceholder: isAssignmentTableSelect,
                        plugins,
                        create: false,
                        closeAfterSelect: !isMultiple
                    };

                    if (isAssignmentTableSelect) settings.dropdownParent = 'body';

                    const instance = new TomSelect(select, settings);
                    if (select.matches(':disabled')) instance.disable();
                    if (select.classList.contains('placa-select')) {
                        const searchWrap = instance.dropdown.querySelector('.dropdown-input-wrap');
                        if (searchWrap) {
                            searchWrap.classList.add('plate-dropdown-search');

                            const addPlateButton = document.createElement('button');
                            addPlateButton.type = 'button';
                            addPlateButton.className = 'plate-dropdown-add';
                            addPlateButton.textContent = '+';
                            addPlateButton.title = 'Añadir nueva placa';
                            addPlateButton.setAttribute('aria-label', 'Añadir nueva placa');
                            addPlateButton.addEventListener('click', event => {
                                event.preventDefault();
                                event.stopPropagation();
                                abrirModalPlaca(select);
                            });
                            searchWrap.appendChild(addPlateButton);
                        }
                    }
                    if (select.dataset.refreshList) {
                        instance.on('dropdown_open', () => {
                            if (!select._skipAssignmentOptionsRefresh) refreshAssignmentOptions(select);
                        });
                    }

                    if (isAssignmentTableSelect) {
                        instance.dropdown.classList.add('assignment-table-dropdown');

                        const positionDropdown = () => {
                            const rect = instance.control.getBoundingClientRect();
                            const dropdownHeight = instance.dropdown.getBoundingClientRect().height;
                            const spaceBelow = window.innerHeight - rect.bottom;
                            const spaceAbove = rect.top;
                            const openAbove = dropdownHeight > spaceBelow && spaceAbove > spaceBelow;
                            const top = openAbove
                                ? rect.top - dropdownHeight
                                : rect.bottom;

                            instance.dropdown.style.setProperty('position', 'fixed', 'important');
                            instance.dropdown.style.top = `${Math.max(top, 0)}px`;
                            instance.dropdown.style.left = `${rect.left}px`;
                            instance.dropdown.style.width = `${rect.width}px`;
                            instance.dropdown.style.setProperty('z-index', '2147483647', 'important');
                        };

                        // TomSelect uses document coordinates for body portals, but this dropdown is fixed.
                        instance.positionDropdown = positionDropdown;
                        instance.on('dropdown_open', positionDropdown);
                        select._assignmentTableDropdownPositionHandler = positionDropdown;

                        const closeDropdown = event => {
                            if (
                                event.type === 'scroll' &&
                                event.target instanceof Node &&
                                instance.dropdown.contains(event.target)
                            ) return;
                            instance.close();
                        };
                        window.addEventListener('scroll', closeDropdown, true);
                        window.addEventListener('resize', closeDropdown);
                        select._assignmentTableDropdownCloseHandler = closeDropdown;
                    }

                    if (select.id && instance.control_input) {
                        instance.control_input.id = `${select.id}-ts-control`;
                    }

                    if (instance.wrapper) instance.wrapper.style.width = '100%';

                    instance.on('change', () => {
                        if (select.classList.contains('placa-select')) syncExclusiveSelects('.placa-select');
                    });

                } catch (error) {
                    console.warn('TomSelect initialization failed:', error);
                }
            });

            // Sincronizar estado inicial por si vienen con valores previos
            syncExclusiveSelects('.placa-select');
        }

        const vehiculoBrands = @json(VehiculoData::getBrands());
        const vehiculoModels = @json(VehiculoData::getModels());
        const vehiculoColors = @json(VehiculoData::getColors());

        function initVehiculoSuggestionInputs() {
            const suggestionFields = [
                { inputId: 'nuevo-marca-input', suggestionsId: 'marca-suggestions', items: vehiculoBrands },
                { inputId: 'nuevo-modelo-input', suggestionsId: 'modelo-suggestions', items: vehiculoModels },
                { inputId: 'nuevo-color-input', suggestionsId: 'color-suggestions', items: vehiculoColors },
            ];

            suggestionFields.forEach(({ inputId, suggestionsId, items }) => {
                const input = document.getElementById(inputId);
                const suggestions = document.getElementById(suggestionsId);
                if (!input || !suggestions) return;

                if (suggestions.parentElement !== document.body) {
                    document.body.appendChild(suggestions);
                }

                suggestions.style.position = 'fixed';
                suggestions.style.zIndex = '2147483650';
                suggestions.style.width = 'auto';
                suggestions.style.display = 'none';

                let focusedIndex = -1;

                const positionSuggestions = () => {
                    const rect = input.getBoundingClientRect();
                    suggestions.style.width = `${rect.width}px`;
                    suggestions.style.left = `${rect.left}px`;
                    suggestions.style.top = `${rect.bottom + 6}px`;
                    suggestions.style.maxHeight = `${Math.min(240, window.innerHeight - rect.bottom - 20)}px`;
                };

                const updateActiveSuggestion = () => {
                    const itemsNode = suggestions.querySelectorAll('.suggestion-item');
                    itemsNode.forEach((node, index) => {
                        node.classList.toggle('active', index === focusedIndex);
                        node.setAttribute('aria-selected', index === focusedIndex ? 'true' : 'false');
                        if (index === focusedIndex) {
                            node.scrollIntoView({ block: 'nearest' });
                        }
                    });
                };

                const renderSuggestions = (query) => {
                    const normalizedQuery = query.trim().toLowerCase();
                    const filtered = normalizedQuery === ''
                        ? items
                        : items.filter(item => item.toLowerCase().includes(normalizedQuery));

                    focusedIndex = -1;

                    if (filtered.length === 0) {
                        suggestions.classList.add('hidden');
                        suggestions.style.display = 'none';
                        suggestions.innerHTML = '';
                        return;
                    }

                    suggestions.innerHTML = filtered.map(item => `
                        <div class="suggestion-item" role="option" tabindex="-1">${item}</div>
                    `).join('');
                    suggestions.classList.remove('hidden');
                    suggestions.style.display = 'block';
                    positionSuggestions();
                };

                const chooseSuggestion = (item) => {
                    input.value = item.textContent.trim();
                    suggestions.classList.add('hidden');
                    suggestions.style.display = 'none';
                    input.focus();
                };

                input.addEventListener('input', () => renderSuggestions(input.value));
                input.addEventListener('focus', () => renderSuggestions(input.value));
                input.addEventListener('blur', () => {
                    setTimeout(() => {
                        suggestions.classList.add('hidden');
                        suggestions.style.display = 'none';
                    }, 120);
                });

                input.addEventListener('keydown', (event) => {
                    const itemsNode = suggestions.querySelectorAll('.suggestion-item');
                    if (itemsNode.length === 0) return;

                    if (event.key === 'ArrowDown') {
                        event.preventDefault();
                        focusedIndex = Math.min(focusedIndex + 1, itemsNode.length - 1);
                        updateActiveSuggestion();
                        return;
                    }

                    if (event.key === 'ArrowUp') {
                        event.preventDefault();
                        focusedIndex = Math.max(focusedIndex - 1, 0);
                        updateActiveSuggestion();
                        return;
                    }

                    if (event.key === 'Enter' && focusedIndex >= 0) {
                        event.preventDefault();
                        chooseSuggestion(itemsNode[focusedIndex]);
                    }
                });

                window.addEventListener('resize', () => {
                    if (!suggestions.classList.contains('hidden')) {
                        positionSuggestions();
                    }
                });

                window.addEventListener('scroll', () => {
                    if (!suggestions.classList.contains('hidden')) {
                        positionSuggestions();
                    }
                }, true);

                suggestions.addEventListener('click', event => {
                    const item = event.target.closest('.suggestion-item');
                    if (!item) return;
                    chooseSuggestion(item);
                });

                suggestions.addEventListener('keydown', event => {
                    if (event.key !== 'Enter') return;
                    const item = event.target.closest('.suggestion-item');
                    if (!item) return;
                    event.preventDefault();
                    chooseSuggestion(item);
                });
            });
        }

        document.addEventListener('DOMContentLoaded', function () {
            initTomSelects();
            initVehiculoSuggestionInputs();
            const form = document.getElementById('asignacion-form');
            if (!form) return;

            form.addEventListener('submit', function (e) {
                const actionInput = document.getElementById('form-action-input');
                const isRejectAction = actionInput && actionInput.value === 'reject';
                if (isRejectAction) {
                    return;
                }
                if (actionInput && actionInput.value === 'partial_save') {
                    const missingRequirements = [];
                    if (!String(document.getElementById('contacto_idcontacto')?.value || '').trim()) {
                        missingRequirements.push('contacto general');
                    }
                    if (!String(document.getElementById('comentario')?.value || '').trim()) {
                        missingRequirements.push('comentario / observación');
                    }
                    if (missingRequirements.length > 0) {
                        e.preventDefault();
                        const partialError = document.getElementById('form-validation-error');
                        if (partialError) {
                            partialError.textContent = 'Completa antes de guardar: ' + missingRequirements.join(' y ') + '.';
                            partialError.classList.remove('hidden');
                            partialError.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        }
                    }
                    return;
                }

                const isActionAdvance = (actionInput && actionInput.name !== '');

                // Si no es avanzar (es cancelar), dejamos que se envíe sin validaciones ni modales
                if (!isActionAdvance) {
                    return;
                }

                // Si ya fue confirmado, permitimos el envío real
                if (form.dataset.confirmed === 'true') {
                    return;
                }

                let hasErrors = false;
                let hasIncompleteData = false;
                const formError = document.getElementById('form-validation-error');
                const placaSelects = document.querySelectorAll('select.placa-select');
                const operatorSelects = document.querySelectorAll('select.operator-select');
                const placaValuesByProduct = new Map();
                const productKeyByDetailId = new Map(
                    Array.from(document.querySelectorAll('.planes-container'))
                        .map(row => [row.dataset.detailId, row.dataset.productKey])
                );
                const normalizePlaca = value => String(value || '').trim().toUpperCase();
                const getPlacaProductKey = element => {
                    const rowProductKey = element.closest('.planes-container')?.dataset.productKey;
                    if (rowProductKey) return rowProductKey;
                    const match = (element.name || '').match(/^placas\[([^\]]+)\]/);
                    return match ? productKeyByDetailId.get(match[1]) || match[1] : '';
                };
                const addPlacaValue = (element, value) => {
                    const normalizedValue = normalizePlaca(value);
                    if (normalizedValue === '') return;
                    const productKey = getPlacaProductKey(element);
                    if (!placaValuesByProduct.has(productKey)) {
                        placaValuesByProduct.set(productKey, []);
                    }
                    placaValuesByProduct.get(productKey).push(normalizedValue);
                };

                if (formError) {
                    formError.classList.add('hidden');
                    formError.textContent = '';
                }

                if (!String(document.getElementById('contacto_idcontacto')?.value || '').trim()) {
                    e.preventDefault();
                    if (formError) {
                        formError.textContent = 'Selecciona el contacto general antes de continuar.';
                        formError.classList.remove('hidden');
                        formError.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    }
                    return;
                }

                placaSelects.forEach(select => {
                    const value = (select.value || '').trim();
                    const errorDiv = select.closest('td')?.querySelector('.placa-error');
                    if (errorDiv) errorDiv.classList.add('hidden');
                    select.classList.remove('border-danger');
                    if (value !== '') {
                        addPlacaValue(select, value);
                    }
                });

                operatorSelects.forEach(select => {
                    const value = (select.value || '').trim();
                    const errorDiv = select.closest('td')?.querySelector('.operator-error');
                    if (errorDiv) errorDiv.classList.add('hidden');
                    select.classList.remove('border-danger');
                    if (value !== '') {
                        return;
                    } else {
                        hasIncompleteData = true;
                        if (errorDiv) errorDiv.classList.remove('hidden');
                        select.classList.add('border-danger');
                    }
                });

                // Include already saved hidden plate values in the duplicate check.
                document.querySelectorAll('input[type="hidden"][name^="placas"]').forEach(input => {
                    const val = (input.value || '').trim();
                    if (val !== '') addPlacaValue(input, val);
                });

                const duplicatePlacasByProduct = new Map();
                placaValuesByProduct.forEach((values, productKey) => {
                    duplicatePlacasByProduct.set(
                        productKey,
                        new Set(values.filter((value, index, array) => array.indexOf(value) !== index))
                    );
                });

                placaSelects.forEach(select => {
                    const value = (select.value || '').trim();
                    const duplicateValues = duplicatePlacasByProduct.get(getPlacaProductKey(select));
                    if (duplicateValues && duplicateValues.has(normalizePlaca(value))) {
                        const errorDiv = select.closest('td')?.querySelector('.placa-error');
                        if (errorDiv) errorDiv.classList.remove('hidden');
                        select.classList.add('border-danger');
                        hasErrors = true;
                    }
                });

                if (hasErrors) {
                    e.preventDefault();
                    
                    return;
                }

                e.preventDefault(); // Detenemos el submit real para mostrar modal

                const submitter = e.submitter; // Botón que disparó el evento
                const actionUrl = submitter ? submitter.getAttribute('formaction') : '';

                function onModalConfirm() {
                    form.dataset.confirmed = 'true';
                    if (actionUrl) form.action = actionUrl;
                    form.submit();
                }

                const actionLabel = submitter ? submitter.textContent.trim() : 'Confirmar';

                if (hasIncompleteData) {
                    showConfirmModal(
                        'Advertencia: Datos Incompletos',
                        'Faltan asignaciones de operador. ¿Estás seguro que deseas continuar con los datos incompletos?',
                        actionLabel,
                        onModalConfirm
                    );
                } else {
                    showConfirmModal(
                        'Confirmación',
                        '¿Estás seguro que deseas guardar y continuar con el proceso?',
                        actionLabel,
                        onModalConfirm
                    );
                }
            });
        });
        // Función utilitaria para crear el modal dinámico
        function showConfirmModal(title, text, confirmText, onConfirm) {
            const isWarning = title.toLowerCase().includes('advertencia') || title.toLowerCase().includes('incompleto');
            const iconColor = isWarning ? '#f59e0b' : '#3b82f6';
            const iconBg = isWarning ? '#fffbeb' : '#eff6ff';
            const iconSvg = isWarning
                ? `<svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>`
                : `<svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><path d="M12 17h.01"/></svg>`;

            const modalHtml = `
                <div id="custom-confirm-modal" style="display:flex;position:fixed;top:0;left:0;width:100vw;height:100vh;z-index:9999;background:rgba(0,0,0,0.8);align-items:center;justify-content:center;" role="dialog" aria-modal="true">
                    <div style="width:720px;max-width:92%;margin:0 auto;position:relative;border-radius:10px;background:#ffffff;box-shadow:0 20px 40px rgba(2,6,23,0.12);overflow:hidden;">
                        <button type="button" id="btn-close-icon-modal" style="position:absolute;right:16px;top:16px;height:44px;width:44px;border-radius:9999px;border:1px solid #e6e9ee;background:#fff;color:#6b7280;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
                        </button>
                        <div style="padding:40px 48px;text-align:center;">
                            <div style="margin:0 auto 24px;display:flex;height:64px;width:64px;align-items:center;justify-content:center;border-radius:9999px;border:1px solid ${iconColor};background:${iconBg};color:${iconColor};">
                                ${iconSvg}
                            </div>
                            <h2 style="font-size:22px;font-weight:600;margin:0;color:#111827;">${title}</h2>
                            <p style="margin-top:12px;color:#6b7280;font-size:15px;line-height:1.6;">${text}</p>
                            <div style="margin-top:32px;display:flex;gap:12px;justify-content:center;flex-wrap:wrap;align-items:center;">
                                <button type="button" id="btn-cancel-modal" style="min-width:120px;padding:10px 18px;border-radius:10px;border:1px solid #000000;background:#ffffff;color:#374151;font-weight:600;cursor:pointer;">Cancelar</button>
                                <button type="button" id="btn-confirm-modal" style="min-width:120px;padding:10px 18px;border-radius:10px;background:#c71010;color:#ffffff;font-weight:600;border:none;cursor:pointer;">${confirmText}</button>
                            </div>
                        </div>
                    </div>
                </div>
            `;
            document.body.insertAdjacentHTML('beforeend', modalHtml);
            const modal = document.getElementById('custom-confirm-modal');
            const removeModal = () => modal.remove();
            document.getElementById('btn-close-icon-modal').addEventListener('click', removeModal);
            document.getElementById('btn-cancel-modal').addEventListener('click', removeModal);
            document.getElementById('btn-confirm-modal').addEventListener('click', () => {
                const confirmButton = document.getElementById('btn-confirm-modal');
                const cancelButton = document.getElementById('btn-cancel-modal');

                if (confirmButton) {
                    const text = confirmButton.textContent.trim().toLowerCase();
                    if (text.includes('rechazar')) {
                        confirmButton.textContent = 'Rechazando...';
                    } else if (text.includes('guardar')) {
                        confirmButton.textContent = 'Guardando...';
                    } else if (text.includes('siguiente')) {
                        confirmButton.textContent = 'Siguiente...';
                    } else {
                        confirmButton.textContent = confirmButton.textContent.trim() + '...';
                    }
                    confirmButton.disabled = true;
                }
                if (cancelButton) {
                    cancelButton.disabled = true;
                }

                onConfirm();
            });
        }
    </script>
    <style>
        /* Modal centrado y overlay fijo */
        #modalNuevaPlaca {
            min-height: 100vh;
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }

        #modalNuevaPlaca .modal-dialog {
            max-height: min(90vh, calc(100vh - 3rem));
        }

        #modalNuevaPlaca input:focus,
        #modalNuevaPlaca select:focus,
        #modalNuevaPlaca {
            border-color: #dc2626 !important;
            box-shadow: 0 0 0 4px rgba(220, 38, 38, 0.12) !important;
        }

        #modalNuevaPlaca .tom-select--compact.ts-wrapper,
        #modalNuevaPlaca .tom-select--compact.ts-wrapper .ts-control {
            box-sizing: border-box !important;
            min-height: 38px !important;
            height: 38px !important;
        }

        #modalNuevaPlaca .tom-select--compact.ts-wrapper .ts-control {
            display: flex !important;
            align-items: start !important;
            overflow: hidden !important;
            padding: 0 25px 0 0 !important;
            line-height: 1.25rem !important;
        }

        #modalNuevaPlaca .tom-select--compact.ts-wrapper .ts-control .items {
            display: flex !important;
            min-width: 0 !important;
            max-width: 100% !important;
            align-items: center !important;
            overflow: hidden !important;
            white-space: nowrap !important;
        }

        #modalNuevaPlaca .tom-select--compact.ts-wrapper .ts-control .item {
            display: block !important;
            min-width: 0 !important;
            max-width: 100% !important;
            overflow: hidden !important;
            padding: 0 !important;
            text-overflow: ellipsis !important;
            white-space: nowrap !important;
        }

        .assignment-table-scroll .tom-select.ts-wrapper {
            min-height: 38px !important;
            height: 38px !important;
        }

        .assignment-table-scroll .tom-select.ts-wrapper .ts-control {
            box-sizing: border-box !important;
            display: flex !important;
            min-height: 38px !important;
            height: 38px !important;
            padding: 1px 10px 0 !important;
            line-height: 1.2rem !important;
            align-items: flex-start !important;
        }

        .assignment-table-scroll .tom-select.ts-wrapper .ts-control .items,
        .assignment-table-scroll .tom-select.ts-wrapper .ts-control .item {
            box-sizing: border-box !important;
            display: flex !important;
            align-items: flex-start !important;
            line-height: 1.2rem !important;
            margin: 0 !important;
        }

        .assignment-table-scroll .tom-select.ts-wrapper .ts-control .items {
            min-height: 0 !important;
            height: 100% !important;
        }

        .assignment-table-scroll .tom-select.ts-wrapper .ts-control .item {
            min-height: 0 !important;
            height: 100% !important;
            padding: 0 !important;
        }

        .assignment-table-scroll .tom-select.ts-wrapper .ts-control > input {
            align-self: flex-start !important;
            margin-top: 0 !important;
        }

        .assignment-table-scroll .tom-select.ts-wrapper .ts-control,
        .assignment-table-scroll .tom-select.ts-wrapper .ts-control .items,
        .assignment-table-scroll .tom-select.ts-wrapper .ts-control .item {
            overflow: hidden !important;
            text-overflow: ellipsis !important;
            white-space: nowrap !important;
            max-width: 100%;
        }

        .tom-select.ts-wrapper .ts-dropdown,
        .assignment-table-dropdown {
            max-height: none !important;
            overflow-y: visible !important;
            border-radius: 0.35rem;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
        }

        .tom-select.ts-wrapper .ts-dropdown {
            z-index: 99999 !important;
        }

        .assignment-table-dropdown {
            position: fixed !important;
            z-index: 2147483647 !important;
            margin: 0 !important;
        }

        .tom-select.ts-wrapper .ts-dropdown .ts-dropdown-content,
        .assignment-table-dropdown .ts-dropdown-content {
            max-height: 145px !important;
            overflow-y: auto !important;
        }

        .assignment-table-dropdown .dropdown-input-wrap {
            padding: 0.5rem;
        }

        .assignment-table-dropdown .plate-dropdown-search {
            display: flex;
            align-items: center;
            gap: 0.375rem;
        }

        .assignment-table-dropdown .dropdown-input {
            display: block;
            width: 100%;
            padding: 0.5rem;
            border: 1px solid #e2e8f0;
            border-radius: 0.25rem;
            background: #ffffff;
            outline: none;
        }

        .assignment-table-dropdown .plate-dropdown-search .dropdown-input {
            flex: 1 1 0%;
            min-width: 0;
            width: auto;
        }

        .assignment-table-dropdown .plate-dropdown-add {
            display: inline-flex;
            flex: 0 0 2rem;
            width: 2rem;
            height: 2rem;
            align-items: center;
            justify-content: center;
            border: 1px solid #b91c1c;
            border-radius: 0.25rem;
            background: #b91c1c;
            color: #ffffff;
            font-size: 1.25rem;
            font-weight: 600;
            line-height: 1;
            cursor: pointer;
        }

        .assignment-table-dropdown .plate-dropdown-add:hover {
            background: #991b1b;
        }

        .assignment-table-dropdown .plate-dropdown-add:focus-visible {
            outline: 2px solid #1d4ed8;
            outline-offset: 2px;
        }

        .assignment-table-dropdown .dropdown-input:focus {
            border-color: #b91c1c !important;
            box-shadow: 0 0 0 1px #b91c1c !important;
        }

        .tom-select.ts-wrapper .ts-dropdown .option:hover,
        .assignment-table-dropdown .option:hover {
            background-color: #f1f5f9 !important;
        }

        .tom-select.ts-wrapper .ts-dropdown .option.active,
        .assignment-table-dropdown .option.active,
        .assignment-table-dropdown .option:hover {
            background-color: #b91c1c !important;
            color: #ffffff !important;
        }

        .tom-select.ts-wrapper .ts-dropdown .option[data-selectable="false"],
        .tom-select.ts-wrapper .ts-dropdown .option.disabled,
        .assignment-table-dropdown .option[data-selectable="false"],
        .assignment-table-dropdown .option.disabled {
            display: none !important;
        }

        /* Sugerencias nativas de datalist más legibles */
        datalist,
        datalist option {
            background: #ffffff !important;
            color: #111827 !important;
        }

        .suggestion-list {
            position: absolute;
            top: calc(100% + 0.35rem);
            left: 0;
            right: 0;
            max-height: 240px;
            overflow-y: auto;
            background: #ffffff;
            border: 1px solid #e5e7eb;
            border-radius: 0.75rem;
            box-shadow: 0 15px 30px rgba(15, 23, 42, 0.08);
            z-index: 9999;
        }

        .suggestion-item {
            padding: 0.75rem 1rem;
            cursor: pointer;
            font-size: 0.95rem;
            color: #111827;
            transition: background-color 0.15s ease;
        }

        .suggestion-item:hover,
        .suggestion-item.active {
            background-color: #f8fafc;
        }

        .suggestion-item + .suggestion-item {
            border-top: 1px solid #e5e7eb;
        }

        .tom-select.ts-wrapper .dropdown-input:focus,
        .tom-select.ts-wrapper .dropdown-input {
            border-color: #b91c1c !important;
            box-shadow: 0 0 0 1px #b91c1c !important;
        }
    </style>
@endpush

@push('styles')
    <style>
        .cliente-nuevo-control {
            display: inline-flex;
            align-items: center;
            gap: 0.5rem;
            color: #64748b;
            font-size: 0.875rem;
        }

        .cliente-nuevo-switch {
            position: relative;
            display: inline-flex;
            width: 46px;
            height: 26px;
            flex-shrink: 0;
            cursor: pointer;
        }

        .cliente-nuevo-switch input {
            position: absolute;
            inset: 0;
            z-index: 1;
            width: 100%;
            height: 100%;
            margin: 0;
            opacity: 0;
            cursor: pointer;
        }

        .cliente-nuevo-switch-track {
            position: absolute;
            inset: 0;
            border-radius: 9999px;
            background-color: #e5e7eb;
            transition: background-color 0.2s ease;
        }

        .cliente-nuevo-switch-track::before {
            position: absolute;
            top: 3px;
            left: 3px;
            width: 20px;
            height: 20px;
            border-radius: 9999px;
            background-color: #ffffff;
            box-shadow: 0 4px 8px rgba(0, 0, 0, 0.12);
            content: '';
            transition: left 0.2s ease;
        }

        .cliente-nuevo-switch input:checked + .cliente-nuevo-switch-track {
            background-color: #dc2626;
        }

        .cliente-nuevo-switch input:checked + .cliente-nuevo-switch-track::before {
            left: calc(100% - 23px);
        }

        .cliente-nuevo-switch input:focus-visible + .cliente-nuevo-switch-track {
            box-shadow: 0 0 0 4px rgba(220, 38, 38, 0.15);
        }

        /* Modal 'Asignar Planes y Servicios' - tamaño fijo y contenido scrollable */
        #modalPlanes .modal-dialog {
            max-height: 560px; /* límite razonable del modal en pantallas grandes */
        }

        /* Mostrar máximo ~7 ítems (cada ítem aprox 56px). Ajustar si el diseño cambia */
        #planesListContainer {
            max-height: calc(7 * 56px);
            overflow-y: auto;
        }

        /* Asegurar que el contenedor interno tenga espacio para padding y no crezca el modal */
        #modalPlanes .bg-white.p-5 {
            padding: 1.25rem;
            box-sizing: border-box;
        }

        /* Table scroll wrapper only on mobile */
        .ticket-reference-location-search {
            display: flex;
            gap: 0.35rem;
        }

        .ticket-reference-search-results {
            display: flex;
            max-height: 9rem;
            flex-direction: column;
            overflow-y: auto;
            border: 1px solid #cbd5e1;
            border-radius: 0.5rem;
            background: #fff;
        }

        .ticket-reference-search-results[hidden] {
            display: none;
        }

        .ticket-reference-search-result {
            padding: 0.5rem 0.6rem;
            border: 0;
            border-bottom: 1px solid #e2e8f0;
            background: #fff;
            text-align: left;
            font-size: 0.7rem;
        }

        .ticket-reference-search-result:hover {
            background: #f1f5f9;
        }

        .ticket-reference-map {
            height: 110px;
            overflow: hidden;
            border: 1px solid #cbd5e1;
            border-radius: 0.5rem;
            background: #f8fafc;
        }

        .table-scroll-wrapper {
            overflow-x: visible;
            width: 100%;
        }

        .table-scroll-wrapper table {
            width: 100%;
            min-width: 0;
        }

        .assignment-table-scroll {
            overflow-x: auto !important;
            overflow-y: hidden;
            scrollbar-width: thin;
            -webkit-overflow-scrolling: touch;
        }

        .assignment-table-scroll::-webkit-scrollbar {
            height: 8px;
        }

        .assignment-table-scroll::-webkit-scrollbar-thumb {
            background: rgba(15, 23, 42, 0.3);
            border-radius: 9999px;
        }

        @media (max-width: 768px) {
            .table-scroll-wrapper {
                display: block;
                overflow-x: auto;
                -webkit-overflow-scrolling: touch;
                width: 100%;
                position: relative;
            }

            .table-scroll-wrapper::-webkit-scrollbar {
                height: 8px;
            }

            .table-scroll-wrapper::-webkit-scrollbar-thumb {
                background: rgba(15, 23, 42, 0.18);
                border-radius: 9999px;
            }

            .table-scroll-wrapper table {
                width: auto !important;
                min-width: 920px;
                max-width: none !important;
            }
        }
    </style>
@endpush