@extends('dashboard.overview-1')
@section('title', $title ?? 'Resumen Final del Ticket')
@section('header', $title ?? 'Resumen Final del Ticket')
@section('breadcrumb')
    <nav aria-label="breadcrumb" class="flex hidden flex-1 xl:block">
        <ol class="flex items-center text-theme-1">
            <li><a href="{{ route('home') }}">Inicio</a></li>
            <li
                class="relative ml-5 pl-0.5 before:content-[''] before:w-[14px] before:h-[14px] before:bg-chevron-black before:transform before:rotate-[-90deg] before:bg-[length:100%] before:-ml-[1.125rem] before:absolute before:my-auto before:inset-y-0 text-slate-600 cursor-text">
                <span>{{ $title ?? 'Resumen Final del Ticket' }}</span>
            </li>
        </ol>
    </nav>
@endsection
@section('content')
    <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
        <h1 class="inline-flex min-w-0 flex-1 items-center gap-2 rounded-sm pr-2 text-2xl font-semibold text-slate-900">
            <span class="h-5 w-1.5 shrink-0 rounded-full bg-danger" aria-hidden="true"></span>
            <span class="truncate">{{ $title ?? 'Resumen Final del Ticket' }}</span>
        </h1>
        <span class="inline-flex shrink-0 items-center rounded-full border border-danger bg-danger px-2.5 py-1 text-xs font-medium text-white"
            aria-label="Paso {{ $currentStep }} de {{ $totalSteps }}">
            Fase {{ $currentStep }} de {{ $totalSteps }}
        </span>
        @include('vistas._reader_mode_action')
    </div>
    @if(session('error'))
        <div class="mb-4 rounded-md border border-danger/20 bg-danger/10 px-4 py-3 text-sm text-danger" role="alert">
            {{ session('error') }}
        </div>
    @endif
    @if($readerMode ?? false)
        <fieldset disabled class="contents">
    @endif
    <div class="box box--stacked grid grid-cols-12 gap-6">
        <div class="col-span-12 min-w-0">
            <div class="box min-w-0 max-w-full p-5">
            @if(isset($cotizaciones) && count($cotizaciones) > 0)
                @php
                    $cotizacionesToShow = collect($cotizaciones)->take(1);
                    $cotizacionesComentarios = $cotizacionesComentarios ?? collect([]);
                @endphp
                <h2 class="mb-3 flex items-center gap-2 border-b pb-2 text-base font-semibold text-slate-800">
                    <i data-lucide="file-text" class="h-4 w-4 shrink-0 text-slate-500" aria-hidden="true"></i>
                    Información de la Cotización
                    @include('vistas._client_status')
                </h2>
                <div class="mb-6 overflow-x-auto">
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
                    </div>
                </div>
                @include('vistas._ticket-contacto')

                <h2 class="mb-3 flex items-center gap-2 border-b pb-2 text-base font-semibold text-slate-800">
                    <i data-lucide="list-checks" class="h-4 w-4 shrink-0 text-slate-500" aria-hidden="true"></i>
                    Resumen de Asignaciones
                </h2>
                @if(isset($equipamiento) && count($equipamiento) > 0)
                    @php
                        $assignmentCategoryDefinitions = [
                            'plan' => ['label' => 'Planes', 'width' => 360],
                            'servicio' => ['label' => 'Servicios', 'width' => 380],
                            'producto' => ['label' => 'Productos / IMEI', 'width' => 420],
                            'sensor' => ['label' => 'Sensores / IMEI', 'width' => 420],
                            'accesorio' => ['label' => 'Accesorios / IMEI', 'width' => 420],
                        ];
                        $usedAssignmentCategories = [];
                        foreach ($equipamiento as $equipmentRow) {
                            for ($unitIndex = 0; $unitIndex < (int) $equipmentRow->cantidad; $unitIndex++) {
                                $selectedAssignments = $equipmentRow->planes_seleccionados[$unitIndex] ?? [];
                                foreach (is_array($selectedAssignments) ? $selectedAssignments : [] as $selectedId) {
                                    [$serviceId] = array_pad(explode('_', (string) $selectedId, 2), 2, '');
                                    $assignedService = collect($servicios ?? [])->firstWhere('iddetalleCotizacion', $serviceId);
                                    if (!$assignedService) continue;

                                    $assignedCategory = \App\Support\TicketAssignmentCategory::forService(
                                        $assignedService->tipo_nombre ?? null,
                                        $assignedService->usaRedMovil ?? null
                                    );
                                    $usedAssignmentCategories[$assignedCategory] = true;
                                }
                            }
                        }
                        $visibleAssignmentCategories = array_intersect_key(
                            $assignmentCategoryDefinitions,
                            $usedAssignmentCategories
                        );
                        $fuelCsvByEquipmentUnit = $fuelCsvByEquipmentUnit ?? [];
                        $hasFuelCsvColumn = $fuelCsvByEquipmentUnit !== [];
                        $summaryTableWidth = 980 + ($hasFuelCsvColumn ? 320 : 0);
                        foreach ($visibleAssignmentCategories as $categoryDefinition) {
                            $summaryTableWidth += $categoryDefinition['width'];
                        }
                    @endphp
                    <div class="mb-6 w-full min-w-0 max-w-full overflow-hidden rounded-3xl border border-slate-300 bg-slate-50 shadow-sm">
                        <div class="w-full min-w-0 max-w-full overflow-x-auto overscroll-x-contain">
                            <table class="w-full table-fixed text-left text-sm text-slate-600" style="min-width: {{ $summaryTableWidth }}px;">
                                <thead class="bg-slate-200 text-xs uppercase tracking-[0.16em] text-slate-700">
                                    <tr>
                                        <th class="whitespace-nowrap px-4 py-3" style="width: 300px;">Producto / IMEI</th>
                                        <th class="whitespace-nowrap px-4 py-3" style="width: 220px;">Placa / Vehículo</th>
                                        <th class="whitespace-nowrap px-4 py-3" style="width: 240px;">Número Telefónico</th>
                                        <th class="whitespace-nowrap px-4 py-3" style="width: 220px;">Plataforma</th>
                                        @foreach($visibleAssignmentCategories as $definition)
                                            <th class="whitespace-nowrap px-4 py-3" style="width: {{ $definition['width'] }}px;">{{ $definition['label'] }}</th>
                                        @endforeach
                                        @if($hasFuelCsvColumn)
                                            <th class="whitespace-nowrap px-4 py-3" style="width: 320px;">Tabla combustible (CSV)</th>
                                        @endif
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($equipamiento as $item)
                                        @for($i = 0; $i < (int) $item->cantidad; $i++)
                                            @php
                                                $unitKey = (string) $item->iddetalleCotizacion . ':' . $i;
                                                $fuelCsvComponents = $fuelCsvByEquipmentUnit[$unitKey] ?? [];
                                                $imeiRaw = trim((string) ($item->imeis_seleccionados[$i] ?? ''));
                                                $placaRaw = trim((string) ($item->placas_seleccionadas[$i] ?? ''));
                                                $numeroRaw = trim((string) ($item->numeros_seleccionados[$i] ?? ''));
                                                $planIds = $item->planes_seleccionados[$i] ?? [];
                                                $assignedByCategory = [
                                                    'plan' => [],
                                                    'servicio' => [],
                                                    'producto' => [],
                                                    'sensor' => [],
                                                    'accesorio' => [],
                                                ];

                                                foreach (is_array($planIds) ? $planIds : [] as $planId) {
                                                    [$detailId, $unitIndex] = array_pad(explode('_', (string) $planId, 2), 2, '');
                                                    $service = collect($servicios ?? [])->firstWhere('iddetalleCotizacion', $detailId);
                                                    if (!$service) continue;

                                                    $category = \App\Support\TicketAssignmentCategory::forService(
                                                        $service->tipo_nombre ?? null,
                                                        $service->usaRedMovil ?? null
                                                    );
                                                    $period = $category === 'plan'
                                                        ? \App\Support\ServicePeriod::label($service->periodo ?? null)
                                                        : '';
                                                    $assignment = [
                                                        'producto' => (string) $service->producto . ($period !== '' ? ' - ' . $period : ''),
                                                        'imei' => null,
                                                        'plataforma' => $category === 'plan' ? trim((string) ($service->plataforma ?? '')) : '',
                                                    ];

                                                    if (in_array($category, ['producto', 'sensor', 'accesorio'], true)) {
                                                        $componentKey = $detailId . '_' . (int) $unitIndex;
                                                        $componentList = $category === 'producto'
                                                            ? ($componentAssignments['products'] ?? [])
                                                            : ($category === 'sensor'
                                                                ? ($componentAssignments['sensors'] ?? [])
                                                                : ($componentAssignments['accessories'] ?? []));
                                                        $component = collect($componentList)->first(function ($entry) use ($componentKey, $item, $i) {
                                                            return $entry['key'] === $componentKey
                                                                && $entry['equipmentDetailId'] === (string) $item->iddetalleCotizacion
                                                                && $entry['equipmentIndex'] === $i;
                                                        });
                                                        $assignment['imei'] = trim((string) ($component['selectedImei'] ?? '')) ?: 'No asignado';
                                                    }

                                                    $assignedByCategory[$category][] = $assignment;
                                                }

                                                $platforms = collect($assignedByCategory['plan'])
                                                    ->pluck('plataforma')
                                                    ->filter()
                                                    ->unique()
                                                    ->values();
                                            @endphp
                                            @continue(isset($activeEquipmentUnitKeys)
                                                && !in_array($unitKey, $activeEquipmentUnitKeys, true))
                                            <tr class="border-t border-slate-300 bg-white">
                                                <td class="px-2 py-2 text-slate-900">
                                                    <div class="font-semibold">{{ $item->producto }}</div>
                                                    <div class="mt-1 inline-flex max-w-full flex-wrap items-center gap-1 text-sm text-slate-900">
                                                        <span>IMEI: {{ $imeiRaw !== '' ? $imeiRaw : 'No asignado' }}</span>
                                                        <span role="button" tabindex="0" class="inline-flex cursor-pointer rounded p-1 text-slate-500 hover:bg-slate-200 hover:text-slate-800 focus:outline-none focus:ring-2 focus:ring-primary" data-copy-value="{{ $imeiRaw !== '' ? $imeiRaw : 'No asignado' }}" aria-label="Copiar IMEI" title="Copiar IMEI">
                                                            <i data-lucide="copy" class="h-4 w-4" aria-hidden="true"></i>
                                                        </span>
                                                        <span class="text-xs text-green-700" data-copy-feedback aria-live="polite"></span>
                                                    </div>
                                                </td>
                                                <td class="px-2 py-2 text-slate-900">
                                                    <div class="inline-flex max-w-full flex-wrap items-center gap-1">
                                                        <span>{{ $placaRaw !== '' ? $placaRaw : 'Falta placa' }}</span>
                                                        <span role="button" tabindex="0" class="inline-flex cursor-pointer rounded p-1 text-slate-500 hover:bg-slate-200 hover:text-slate-800 focus:outline-none focus:ring-2 focus:ring-primary" data-copy-value="{{ $placaRaw !== '' ? $placaRaw : 'Falta placa' }}" aria-label="Copiar placa" title="Copiar placa">
                                                            <i data-lucide="copy" class="h-4 w-4" aria-hidden="true"></i>
                                                        </span>
                                                        <span class="text-xs text-green-700" data-copy-feedback aria-live="polite"></span>
                                                    </div>
                                                </td>
                                                <td class="px-2 py-2 text-slate-900">
                                                    <div class="inline-flex max-w-full flex-wrap items-center gap-1">
                                                        <span>{{ $numeroRaw !== '' ? $numeroRaw : 'Sin número' }}</span>
                                                        <span role="button" tabindex="0" class="inline-flex cursor-pointer rounded p-1 text-slate-500 hover:bg-slate-200 hover:text-slate-800 focus:outline-none focus:ring-2 focus:ring-primary" data-copy-value="{{ $numeroRaw !== '' ? $numeroRaw : 'Sin número' }}" aria-label="Copiar número" title="Copiar número">
                                                            <i data-lucide="copy" class="h-4 w-4" aria-hidden="true"></i>
                                                        </span>
                                                        <span class="text-xs text-green-700" data-copy-feedback aria-live="polite"></span>
                                                    </div>
                                                </td>
                                                <td class="px-2 py-2 align-top text-slate-900">
                                                    @if($platforms->isEmpty())
                                                        <span class="text-slate-500">Sin plataforma</span>
                                                    @else
                                                        <ul class="m-0 list-none space-y-1 p-0">
                                                            @foreach($platforms as $platform)
                                                                <li class="break-words font-bold mb-1">{{ $platform }}</li>
                                                            @endforeach
                                                        </ul>
                                                    @endif
                                                </td>
                                                @foreach($visibleAssignmentCategories as $category => $definition)
                                                    <td class="px-2 py-2 align-top">
                                                        @if($assignedByCategory[$category] === [])
                                                            <span class="text-slate-500">Sin {{ mb_strtolower($definition['label'], 'UTF-8') }}</span>
                                                        @else
                                                            <ul class="m-0 list-none space-y-1 p-0">
                                                                @foreach($assignedByCategory[$category] as $assignment)
                                                                    <li class="mb-2 break-words text-slate-700">
                                                                        <div class="font-semibold">{{ $assignment['producto'] }}</div>
                                                                        @if($assignment['imei'] !== null)
                                                                            <div class="inline-flex max-w-full flex-wrap items-center gap-1 text-sm text-slate-900">
                                                                                <span>IMEI: {{ $assignment['imei'] }}</span>
                                                                                <span role="button" tabindex="0" class="inline-flex cursor-pointer rounded p-1 text-slate-500 hover:bg-slate-200 hover:text-slate-800 focus:outline-none focus:ring-2 focus:ring-primary" data-copy-value="{{ $assignment['imei'] }}" aria-label="Copiar IMEI" title="Copiar IMEI">
                                                                                    <i data-lucide="copy" class="h-4 w-4" aria-hidden="true"></i>
                                                                                </span>
                                                                                <span class="text-xs text-green-700" data-copy-feedback aria-live="polite"></span>
                                                                            </div>
                                                                        @endif
                                                                    </li>
                                                                @endforeach
                                                            </ul>
                                                        @endif
                                                    </td>
                                                @endforeach
                                                @if($hasFuelCsvColumn)
                                                    <td class="px-2 py-2 align-top">
                                                        @forelse($fuelCsvComponents as $fuelCsvComponent)
                                                            <div class="mb-2">
                                                                <div class="font-normal text-slate-800 text-xs">{{ $fuelCsvComponent['label'] }}</div>
                                                                @if(!empty($fuelCsvComponent['downloadUrl']))
                                                                    <a href="{{ $fuelCsvComponent['downloadUrl'] }}"
                                                                        class="inline-flex items-center gap-1 font-medium text-primary underline"
                                                                        aria-label="Descargar tabla CSV de combustible: {{ $fuelCsvComponent['label'] }}"
                                                                        download>
                                                                        <i data-lucide="download" class="h-4 w-4" aria-hidden="true"></i>
                                                                        Descargar {{ $fuelCsvComponent['fileName'] }}
                                                                    </a>
                                                                @else
                                                                    <span class="text-xs font-medium text-danger">CSV pendiente</span>
                                                                @endif
                                                            </div>
                                                        @empty
                                                            <span class="text-slate-500">No aplica</span>
                                                        @endforelse
                                                    </td>
                                                @endif
                                            </tr>
                                        @endfor
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @else
                    <div class="mb-6 text-base font-semibold text-slate-600">No hay equipamiento para confirmar.</div>
                @endif
                {{-- Formulario de Finalización --}}
                @include('vistas._previous_comments')
                @php
                    $tempData = $tempData ?? [];
                    $credentialRows = collect($credentialServices ?? [])
                        ->map(function ($credentialService) use ($tempData) {
                            $credentialDetailId = (string) $credentialService['detailId'];
                            $storedCredential = (array) data_get($tempData, "credenciales.{$credentialDetailId}", []);

                            return [
                                'detailId' => $credentialDetailId,
                                'label' => (string) ($credentialService['label'] ?? ''),
                                'platform' => (string) ($credentialService['platform'] ?? 'No especificada'),
                                'usuario' => trim((string) ($storedCredential['usuario'] ?? '')),
                                'clave' => trim((string) ($storedCredential['clave'] ?? '')),
                            ];
                        })
                        ->filter(fn ($credential) => $credential['usuario'] !== '' || $credential['clave'] !== '')
                        ->values();
                @endphp
                @if($credentialRows->isNotEmpty())
                    <h2 class="mb-3 mt-6 flex items-center gap-2 border-b pb-2 text-base font-semibold text-slate-800">
                        <i data-lucide="key-round" class="h-4 w-4 shrink-0 text-slate-500" aria-hidden="true"></i>
                        Credenciales
                    </h2>
                    <div class="space-y-4">
                        @foreach($credentialRows as $credential)
                            <section class="rounded-xl border border-slate-200 bg-slate-50 p-4">
                                <div class="grid grid-cols-4 gap-4 md:grid-cols-4 mb-3">
                                    <div>
                                        <label for="credencial-usuario-{{ $credential['detailId'] }}" class="mb-1 block text-sm font-medium text-slate-700">Usuario</label>
                                        <div class="relative">
                                            <input
                                                id="credencial-usuario-{{ $credential['detailId'] }}"
                                                type="text"
                                                value="{{ $credential['usuario'] !== '' ? $credential['usuario'] : 'No registrado' }}"
                                                readonly
                                                class="form-control w-full rounded-lg border border-slate-300 px-3 py-2 pr-10 text-sm text-slate-900 focus:border-primary focus:ring-1 focus:ring-primary">
                                            <button
                                                type="button"
                                                class="absolute inset-y-0 right-0 flex items-center px-3 text-slate-500 hover:text-slate-700"
                                                data-copy-value="{{ $credential['usuario'] !== '' ? $credential['usuario'] : 'No registrado' }}"
                                                aria-label="Copiar usuario"
                                                title="Copiar usuario">
                                                <i data-lucide="copy" class="h-4 w-4" aria-hidden="true"></i>
                                            </button>
                                            <span class="hidden absolute -bottom-5 right-0 text-xs text-green-700" data-copy-feedback aria-live="polite"></span>
                                        </div>
                                    </div>
                                    <div>
                                        <label for="credencial-clave-{{ $credential['detailId'] }}" class="mb-1 block text-sm font-medium text-slate-700">Clave</label>
                                        <div class="relative">
                                            <input
                                                id="credencial-clave-{{ $credential['detailId'] }}"
                                                type="text"
                                                value="{{ $credential['clave'] }}"
                                                readonly
                                                class="form-control w-full rounded-lg border border-slate-300 px-3 py-2 pr-10 text-sm text-slate-900 focus:border-primary focus:ring-1 focus:ring-primary">
                                            <button
                                                type="button"
                                                class="absolute inset-y-0 right-0 flex items-center px-3 text-slate-500 hover:text-slate-700"
                                                data-copy-value="{{ $credential['clave'] }}"
                                                aria-label="Copiar clave"
                                                title="Copiar clave">
                                                <i data-lucide="copy" class="h-4 w-4" aria-hidden="true"></i>
                                            </button>
                                            <span class="hidden absolute -bottom-5 right-0 text-xs text-green-700" data-copy-feedback aria-live="polite"></span>
                                        </div>
                                    </div>
                                    <div>
                                        <span class="mb-1 block text-sm font-medium text-slate-700">Plataforma</span>
                                        <p class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm font-bold text-slate-900">{{ $credential['platform'] }}</p>
                                    </div>
                                    <div>
                                        <span class="mb-1 block text-sm font-medium text-slate-700">Informe</span>
                                        @if($credential['usuario'] !== '' && $credential['clave'] !== '')
                                            <a
                                                href="{{ route('modules.tickets.credential-report.download', [
                                                    'ticketId' => $ticket->idticket ?? 0,
                                                    'detailId' => $credential['detailId'],
                                                ]) }}"
                                                class="credential-report-download inline-flex w-full items-center justify-center gap-2 rounded-lg border border-danger bg-white px-3 py-2 text-sm font-medium text-danger transition duration-200 hover:bg-danger hover:text-white"
                                                aria-label="Descargar informe de credenciales"
                                                data-report-download>
                                                <i data-lucide="download" class="credential-report-icon h-4 w-4" aria-hidden="true"></i>
                                                <span class="credential-report-label">Descargar</span>
                                            </a>
                                        @else
                                            <button
                                                type="button"
                                                disabled
                                                class="inline-flex w-full cursor-not-allowed items-center justify-center gap-2 rounded-lg border border-slate-300 bg-slate-100 px-3 py-2 text-sm font-medium text-slate-400"
                                                title="Falta registrar usuario y clave">
                                                <i data-lucide="download" class="h-4 w-4" aria-hidden="true"></i>
                                                Descargar
                                            </button>
                                        @endif
                                    </div>
                                </div>
                            </section>
                        @endforeach
                    </div>
                @endif
                <form id="ticket-flow-form" method="POST" action="{{ $advanceUrl ?? '#' }}" data-lock-action="ticket.vista">
                    @csrf
                    <input type="hidden" name="current_vista_id" value="{{ $vista->idvista ?? '' }}">
                    <input type="hidden" id="erp-lock-resource" value="{{ $lockResource ?? 'ticket.vista' }}">
                    <input type="hidden" id="erp-lock-id" value="{{ $lockId ?? ($ticket->idticket ?? '') }}">

                    @unless($canAdvance ?? false)
                        <div class="alert alert-warning mt-5 rounded-md p-4" role="status">
                            No se puede cerrar la gestión todavía. Deben estar completas y guardadas todas las unidades, y todos sus servicios deben figurar como finalizados en Operaciones.
                        </div>
                    @endunless
                    <div class="mt-6 flex flex-wrap items-center justify-end gap-3">
                        @include('vistas._actions')
                    </div>
                </form>

            @else
                <p class="text-slate-500">No hay datos para mostrar. Vuelve a los pasos anteriores.</p>
            @endif
            </div>
        </div>
    </div>
    @if($readerMode ?? false)
        </fieldset>
    @endif
@endsection
@push('scripts')
    <script>
        function submitRejectAction(button) {
            const formId = button.getAttribute('data-form-id') || 'ticket-flow-form';
            const form = document.getElementById(formId);
            if (!form) return;

            form.querySelectorAll('input[name="action"]').forEach((input) => {
                input.value = 'reject';
                input.setAttribute('value', 'reject');
            });

            form.submit();
        }

        document.addEventListener('DOMContentLoaded', function () {
            document.querySelectorAll('[data-report-download]').forEach(function (downloadLink) {
                downloadLink.addEventListener('click', async function (event) {
                    event.preventDefault();

                    if (downloadLink.dataset.loading === 'true') {
                        return;
                    }

                    const label = downloadLink.querySelector('.credential-report-label');
                    const icon = downloadLink.querySelector('.credential-report-icon');
                    const originalIcon = icon ? icon.outerHTML : '';

                    downloadLink.dataset.loading = 'true';
                    downloadLink.setAttribute('aria-disabled', 'true');
                    downloadLink.classList.add('credential-report-loading');
                    downloadLink.classList.remove('credential-report-success');
                    if (icon) {
                        icon.outerHTML = '<span class="credential-report-spinner" aria-hidden="true"></span>';
                    }
                    if (label) {
                        label.textContent = 'Generando informe...';
                    }

                    try {
                        const response = await fetch(downloadLink.href, {
                            method: 'GET',
                            headers: {
                                'X-Requested-With': 'XMLHttpRequest',
                            },
                            credentials: 'same-origin',
                        });

                        if (!response.ok) {
                            throw new Error('No se pudo generar el informe.');
                        }

                        const blob = await response.blob();
                        const disposition = response.headers.get('Content-Disposition') || '';
                        const utf8Match = disposition.match(/filename\*=UTF-8''([^;]+)/i);
                        const plainMatch = disposition.match(/filename="?([^";]+)"?/i);
                        let filename = utf8Match
                            ? decodeURIComponent(utf8Match[1])
                            : (plainMatch ? plainMatch[1] : 'informe.pdf');
                        filename = filename.replace(/[<>:"/\\|?*\u0000-\u001F]/g, '_');

                        const objectUrl = URL.createObjectURL(blob);
                        const download = document.createElement('a');
                        download.href = objectUrl;
                        download.download = filename;
                        document.body.appendChild(download);
                        download.click();
                        download.remove();
                        window.setTimeout(() => URL.revokeObjectURL(objectUrl), 1000);

                        downloadLink.classList.remove('credential-report-loading');
                        downloadLink.classList.add('credential-report-success');
                        const spinner = downloadLink.querySelector('.credential-report-spinner');
                        if (spinner) {
                            spinner.outerHTML = '<svg class="credential-report-check h-4 w-4" xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>';
                        }
                        if (label) {
                            label.textContent = '¡Listo!';
                        }

                        window.setTimeout(function () {
                            downloadLink.classList.remove('credential-report-success');
                            downloadLink.removeAttribute('aria-disabled');
                            delete downloadLink.dataset.loading;
                            const check = downloadLink.querySelector('.credential-report-check');
                            if (check) {
                                check.outerHTML = originalIcon;
                            }
                            if (label) {
                                label.textContent = 'Descargar';
                            }
                            if (window.lucide) {
                                window.lucide.createIcons();
                            }
                        }, 2200);
                    } catch (error) {
                        downloadLink.classList.remove('credential-report-loading');
                        downloadLink.removeAttribute('aria-disabled');
                        delete downloadLink.dataset.loading;
                        const spinner = downloadLink.querySelector('.credential-report-spinner');
                        if (spinner) {
                            spinner.outerHTML = originalIcon;
                        }
                        if (label) {
                            label.textContent = 'Descargar';
                        }
                        window.alert(error.message || 'No se pudo descargar el informe.');
                        if (window.lucide) {
                            window.lucide.createIcons();
                        }
                    }
                });
            });

            const form = document.getElementById('ticket-flow-form');
            if (!form) return;

            form.addEventListener('submit', function (e) {
                const actionInput = document.getElementById('form-action-input');
                const isRejectAction = actionInput && actionInput.value === 'reject';
                if (isRejectAction) {
                    return;
                }

                const isActionAdvance = (actionInput && actionInput.name !== '');

                // Si no es avanzar (es cancelar), dejamos que se envíe
                if (!isActionAdvance) {
                    return;
                }

                // Si ya fue confirmado, permitimos el envío real
                if (form.dataset.confirmed === 'true') {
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

                showConfirmModal(
                    'Confirmación',
                    '¿Estás seguro que deseas guardar y continuar con el proceso?',
                    actionLabel,
                    onModalConfirm
                );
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
        // Función para abrir el modal de Rechazar usando el mismo estilo del modal de confirmación general
        function abrirModalRechazar() {
            const form = document.getElementById('rechazar-form');
            showConfirmModal(
                'Confirmación',
                '¿Estás seguro que deseas rechazar y regresar a la vista anterior?',
                'Rechazar',
                () => {
                    if (form) {
                        form.submit();
                    } else if (window.history && typeof window.history.back === 'function') {
                        window.history.back();
                    } else {
                        window.location.href = document.referrer || '/';
                    }
                }
            );
        }
    </script>
@endpush

@push('styles')
    <style>
        .credential-report-download {
            height: 42px;
        }

        .credential-report-download:hover {
            border-color: #c71010;
            background-color: #c71010;
            color: #ffffff;
        }

        .credential-report-loading,
        .credential-report-loading:hover {
            cursor: wait;
            border-color: #ef4444;
            background-color: #ffffff;
            color: #ef4444;
        }

        .credential-report-success,
        .credential-report-success:hover {
            border-color: #22c55e;
            background-color: #ffffff;
            color: #16a34a;
        }

        .credential-report-spinner {
            width: 16px;
            height: 16px;
            flex-shrink: 0;
            border: 2px solid #fecaca;
            border-top-color: #ef4444;
            border-radius: 9999px;
            animation: credential-report-spin 0.75s linear infinite;
        }

        @keyframes credential-report-spin {
            to {
                transform: rotate(360deg);
            }
        }

        .table-scroll-wrapper {
            overflow-x: visible;
            width: 100%;
        }

        .table-scroll-wrapper table {
            width: 100%;
            min-width: 0;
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