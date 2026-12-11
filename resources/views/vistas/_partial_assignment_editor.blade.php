@if(($partialMode ?? false) || (($readerMode ?? false) && ($canAddPartial ?? false)))
    @php
        $partialAssignmentComponents = array_merge(
            $componentAssignments['products'] ?? [],
            $componentAssignments['sensors'] ?? [],
            $componentAssignments['accessories'] ?? []
        );
    @endphp
    <section data-partial-assignment-editor @if(!($partialMode ?? false)) hidden @endif class="mt-6 rounded-xl border border-amber-200 bg-amber-50 p-4">
        <fieldset data-partial-editor-fieldset @disabled(!($partialMode ?? false))>
        <h2 class="text-base font-semibold text-slate-800">Completar o corregir asignaciones</h2>
        <p class="mt-1 text-sm text-slate-600">
            Puedes completar datos faltantes. Los datos confirmados se pueden corregir solo dentro de la regla de edición.
        </p>
        <div class="mt-4 space-y-4">
            @foreach($equipamiento ?? [] as $item)
                @for($unitIndex = 0; $unitIndex < (int) $item->cantidad; $unitIndex++)
                    @php
                        $detailId = (string) $item->iddetalleCotizacion;
                        $unitKey = $detailId . ':' . $unitIndex;
                        $isPersistedUnit = in_array($unitKey, $persistedUnits ?? [], true);
                        $plate = old("placas.{$detailId}.{$unitIndex}", $tempData['placas'][$detailId][$unitIndex] ?? '');
                        $operatorId = old("operadores.{$detailId}.{$unitIndex}", $tempData['operadores'][$detailId][$unitIndex] ?? '');
                        $number = old("numeros.{$detailId}.{$unitIndex}", $tempData['numeros'][$detailId][$unitIndex] ?? '');
                        $imei = old("imeis.{$detailId}.{$unitIndex}", $tempData['imeis'][$detailId][$unitIndex] ?? '');
                        $availableImeis = is_array($item->availableImeis ?? null) ? $item->availableImeis : [];
                        if (trim((string) $imei) !== '' && !in_array($imei, $availableImeis, true)) {
                            $availableImeis[] = $imei;
                        }
                        $availableNumbers = collect($numerosTelefonicos ?? [])->pluck('numeroTelefonico')->map('strval')->unique()->values()->all();
                        if (trim((string) $number) !== '' && !in_array($number, $availableNumbers, true)) {
                            $availableNumbers[] = $number;
                        }
                        $componentsForUnit = collect($partialAssignmentComponents)
                            ->filter(fn ($component) => (string) ($component['equipmentDetailId'] ?? '') === $detailId
                                && (int) ($component['equipmentIndex'] ?? -1) === $unitIndex)
                            ->values();
                    @endphp
                    @continue(isset($activeEquipmentUnitKeys) && !in_array($unitKey, $activeEquipmentUnitKeys, true))
                    <fieldset class="rounded-lg border border-slate-200 bg-white p-3" @disabled($isPersistedUnit)>
                        <legend class="px-1 text-sm font-semibold text-slate-700">
                            {{ $item->producto }} — unidad {{ $unitIndex + 1 }}
                            @if($isPersistedUnit)<span class="font-normal text-slate-500">(ya registrada; bloqueada)</span>@endif
                        </legend>
                        <div class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
                            <label class="text-xs font-medium text-slate-600">
                                Placa / vehículo
                                <select form="ticket-flow-form" name="placas[{{ $detailId }}][{{ $unitIndex }}]"
                                    class="tom-select mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900"
                                    @disabled($isPersistedUnit || (trim((string) $plate) !== '' && empty($canCorrectVista1Assignments)))>
                                    <option value="">Selecciona placa</option>
                                    @if(trim((string) $plate) !== '' && !collect($vehiculos ?? [])->pluck('placa')->contains($plate))
                                        <option value="{{ $plate }}" selected>{{ $plate }}</option>
                                    @endif
                                    @foreach($vehiculos ?? [] as $vehicle)
                                        <option value="{{ $vehicle->placa }}" @selected((string) $plate === (string) $vehicle->placa)>
                                            {{ $vehicle->placa }}
                                        </option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="text-xs font-medium text-slate-600">
                                Operador
                                <select form="ticket-flow-form" name="operadores[{{ $detailId }}][{{ $unitIndex }}]"
                                    class="tom-select mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900"
                                    @disabled($isPersistedUnit || (trim((string) $operatorId) !== '' && empty($canCorrectVista1Assignments) && empty($canCorrectVista2Assignments)))>
                                    <option value="">Selecciona operador</option>
                                    @foreach($operadores ?? [] as $operator)
                                        <option value="{{ $operator->idoperador }}" @selected((string) $operatorId === (string) $operator->idoperador)>
                                            {{ $operator->nombre }}
                                        </option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="text-xs font-medium text-slate-600">
                                Número telefónico
                                <select form="ticket-flow-form" name="numeros[{{ $detailId }}][{{ $unitIndex }}]"
                                    class="tom-select mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900"
                                    @disabled($isPersistedUnit || (trim((string) $number) !== '' && empty($canCorrectVista2Assignments)))>
                                    <option value="">Selecciona número</option>
                                    @foreach($availableNumbers as $availableNumber)
                                        <option value="{{ $availableNumber }}" @selected((string) $number === (string) $availableNumber)>
                                            {{ $availableNumber }}
                                        </option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="text-xs font-medium text-slate-600">
                                IMEI
                                <select form="ticket-flow-form" name="imeis[{{ $detailId }}][{{ $unitIndex }}]"
                                    class="imei-input tom-select mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900"
                                    @disabled($isPersistedUnit || (trim((string) $imei) !== '' && empty($canCorrectVista2Assignments)))>
                                    <option value="">Selecciona IMEI</option>
                                    @foreach($availableImeis as $availableImei)
                                        <option value="{{ $availableImei }}" @selected((string) $imei === (string) $availableImei)>
                                            {{ $availableImei }}
                                        </option>
                                    @endforeach
                                </select>
                            </label>
                            @foreach($componentsForUnit as $component)
                                @php
                                    $componentDetailId = (string) $component['detailId'];
                                    $componentUnitIndex = (string) $component['unitIndex'];
                                    $componentImei = old(
                                        "component_imeis.{$componentDetailId}.{$componentUnitIndex}",
                                        $component['selectedImei'] ?? ''
                                    );
                                    $componentImeis = is_array($component['availableImeis'] ?? null)
                                        ? $component['availableImeis']
                                        : [];
                                    if (trim((string) $componentImei) !== '' && !in_array($componentImei, $componentImeis, true)) {
                                        $componentImeis[] = $componentImei;
                                    }
                                @endphp
                                <label class="text-xs font-medium text-slate-600">
                                    IMEI — {{ $component['producto'] }}
                                    <select form="ticket-flow-form" name="component_imeis[{{ $componentDetailId }}][{{ $componentUnitIndex }}]"
                                        class="imei-input tom-select mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900"
                                        @disabled($isPersistedUnit || (trim((string) $componentImei) !== '' && empty($canCorrectVista2Assignments)))>
                                        <option value="">Selecciona IMEI</option>
                                        @foreach($componentImeis as $availableComponentImei)
                                            <option value="{{ $availableComponentImei }}" @selected((string) $componentImei === (string) $availableComponentImei)>
                                                {{ $availableComponentImei }}
                                            </option>
                                        @endforeach
                                    </select>
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                @endfor
            @endforeach
        </div>
        </fieldset>
    </section>
@endif
