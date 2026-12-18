<?php
// POST. Dónde puede quedar el equipo en el vehículo: la lista que elige el técnico.
// Para cambiarla basta editar este arreglo; la app la guarda para usarla sin internet.
require __DIR__ . '/_comun.php';

responder(200, ['ok' => true, 'ubicaciones' => [
    'A1', 'A2', 'A3',
    'B1', 'B2', 'B3',
    'C1', 'C2', 'C3',
    'LADO PILOTO', 'LADO COPILOTO',
    'TECHO', 'TECHO IZQUIERDA', 'TECHO DERECHA',
    'CHASIS', 'CARRETA',
]]);
