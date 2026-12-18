<?php
// Los equipos, líneas y servicios de una placa según `ticket.temp_data`. Cada lista del ticket
// guarda los vehículos en el mismo orden que `placas`.
// Si la operación anota un equipo del mismo modelo, vale el de la operación.
// `usaRedMovil` es 'S' en los equipos de transmisión, y entonces llevan su línea; los demás son accesorios o sensores.
// El contacto creado en el mismo ticket, aún sin fila en `contacto`: el ERP lo nombra «tmp_…».
// Vale el programado para la placa y, si no hay, el general del ticket.
function contactoTemporal(array $ticket, string $placa): ?array
{
    $id = $ticket['contacto_general_id'] ?? null;
    foreach ((array) ($ticket['placas'] ?? []) as $grupo => $placas) {
        $i = array_search($placa, (array) $placas, true);
        if ($i !== false) {
            $id = $ticket['vehiculo_programacion'][$grupo][$i]['contacto_idcontacto'] ?? $id;
        }
    }
    return $id === null ? null
        : array_find((array) ($ticket['contactos_temporales'] ?? []), fn($c) => ($c['tempId'] ?? null) === $id);
}

function equiposDe(string $placa, array $ticket, array $productos, array $operadores, array $chips, array $anotados): array
{
    $texto = fn($valor): ?string => ($t = trim((string) $valor)) === '' ? null : $t;
    $equipos = $lineas = $servicios = [];

    $agregar = function (int $id, ?string $codigo, array $linea = []) use (&$equipos, &$anotados, $productos): void {
        if (!$p = $productos[$id] ?? null) {
            return;
        }
        $i = array_find_key($anotados, fn($e) => $e['codigo'] === $codigo)
            ?? array_find_key($anotados, fn($e) => $e['marcaModelo'] === $p['marcaModelo']);
        $equipos[] = [
            'tipo' => $p['tipo'],
            'nombre' => $p['nombre'],
            'codigo' => $anotados[$i ?? '']['codigo'] ?? $codigo,
            'usaRedMovil' => $p['usaRedMovil'],
            'imagen' => $p['imagen'],
            'modelo' => $p['modelo'],
            ...$p['usaRedMovil'] === 'S' ? $linea : [],
        ];
        unset($anotados[$i ?? '']);
    };

    foreach ($ticket['placas'] ?? [] as $grupo => $placas) {
        $i = array_search($placa, (array) $placas, true);
        if ($i === false) {
            continue;
        }
        $delVehiculo = fn(string $lista) => $ticket[$lista][$grupo][$i] ?? null;

        $numero = $texto($delVehiculo('numeros'));
        $linea = ['numero' => $numero, 'operador' => $operadores[$delVehiculo('operadores') ?? ''] ?? null];
        $lineas[] = $linea;
        $agregar((int) $grupo, $texto($delVehiculo('imeis')), [...$linea, 'iccid' => $chips[$numero ?? ''] ?? null]);
        foreach ((array) $delVehiculo('planes') as $plan) {
            // «3441_2»: línea de la cotización y número de unidad.
            [$producto, $unidad] = explode('_', "{$plan}_");
            $tipo = $productos[$producto]['tipo'] ?? null;
            if ($tipo === 'Plan' || $tipo === 'Servicio') {
                $servicios[$producto] = ($servicios[$producto] ?? 0) + 1;
            } else {
                $agregar((int) $producto, $texto($ticket['component_imeis'][$producto][$unidad] ?? null));
            }
        }
    }

    return [
        'equipos' => [...$equipos, ...array_values($anotados)],
        'lineas' => $lineas,
        'servicios' => array_map(
            fn($id, $cantidad) => ['tipo' => $productos[$id]['tipo'], 'nombre' => $productos[$id]['nombre'], 'cantidad' => $cantidad],
            array_keys($servicios),
            $servicios,
        ),
    ];
}
