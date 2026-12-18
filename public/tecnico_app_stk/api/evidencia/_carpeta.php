<?php
// Carpeta de cada archivo: storage/<fecha>/operacion_<id>_<placa>/<tipo>.
// Si la app no envía la operación (versiones anteriores), queda la carpeta de antes.

function carpetaOperacion(string $tipo, string $anterior): string
{
    $id = filter_var($_POST['operacion'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($id === false) {
        return "storage/$anterior/" . date('d-m-Y');
    }
    preg_match_all('/^(\w+)=(\S+)/m', (string) @file_get_contents(dirname(__DIR__, 2) . '/.env'), $m);
    $env = array_combine($m[1], $m[2]);
    $db = new PDO(
        "mysql:host={$env['DB_HOST']};port={$env['DB_PORT']};dbname={$env['DB_NAME']};charset=utf8mb4",
        $env['DB_USER'],
        $env['DB_PASSWORD'],
    );
    $consulta = $db->prepare('SELECT vehiculo_placa FROM detalleoperacion WHERE iddetalleOperacion = ?');
    $consulta->execute([$id]);
    // Solo letras y números: la placa no puede salir de la carpeta ni romper la URL.
    $placa = preg_replace('/[^A-Za-z0-9]/', '', strtr((string) $consulta->fetchColumn(), ['Ñ' => 'N', 'ñ' => 'n']));
    return 'storage/' . date('d-m-Y') . "/operacion_$id" . ($placa === '' ? '' : "_$placa") . "/$tipo";
}
