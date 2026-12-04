@extends('layouts.crud-form')

@push('scripts')
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const typeSelect = document.getElementById('select-tipoElemento_idtipoElemento');
            const operatorSelect = document.getElementById('select-operador_idoperador');
            const planOnlyFields = document.querySelectorAll('[data-plan-only-field]');
            const quantityInput = document.querySelector('[name="cantidad_datos_cantidad"]');
            const quantityUnits = document.querySelectorAll('[name="cantidad_datos_unidad"]');
            const formIsReadOnly = @json($readOnly ?? false);

            if (!typeSelect || planOnlyFields.length === 0) {
                return;
            }

            const updatePlanFields = function () {
                const selectedOption = typeSelect.options[typeSelect.selectedIndex];
                const isPlan = selectedOption && /^plan(?:\s*[-–—]|\b)/i.test(selectedOption.textContent.trim());
                const canEdit = !formIsReadOnly || window.crudFormEditUnlocked === true;

                planOnlyFields.forEach(function (field) {
                    field.hidden = !isPlan;
                });

                if (operatorSelect) {
                    operatorSelect.required = Boolean(isPlan);
                    if (!isPlan) {
                        const instance = operatorSelect.tomselect;
                        if (instance) {
                            instance.clear(true);
                            instance.disable();
                        } else {
                            operatorSelect.value = '';
                            operatorSelect.disabled = true;
                        }
                    } else if (canEdit) {
                        const instance = operatorSelect.tomselect;
                        if (instance) {
                            instance.enable();
                        } else {
                            operatorSelect.disabled = false;
                        }
                    }
                }

                if (!isPlan) {
                    if (quantityInput) {
                        quantityInput.value = '';
                        quantityInput.required = false;
                        quantityInput.disabled = true;
                    }
                    quantityUnits.forEach(function (unit) {
                        unit.checked = false;
                        unit.required = false;
                        unit.disabled = true;
                    });
                } else if (canEdit) {
                    if (quantityInput) {
                        quantityInput.required = true;
                        quantityInput.disabled = false;
                    }
                    quantityUnits.forEach(function (unit) {
                        unit.required = true;
                        unit.disabled = false;
                    });
                }
            };

            typeSelect.addEventListener('change', updatePlanFields);
            if (typeSelect.tomselect) {
                typeSelect.tomselect.on('change', updatePlanFields);
            }
            window.addEventListener('crudFormEditUnlockedChange', updatePlanFields);
            updatePlanFields();
        });
    </script>
@endpush
