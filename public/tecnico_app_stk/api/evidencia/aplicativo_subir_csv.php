<?php
// POST con el archivo en el campo "csv" y la cabecera Authorization: Bearer <API_TOKEN>.
// Con el campo "operacion" lo guarda en la carpeta de la operación (ver _carpeta.php).
require dirname(__DIR__) . '/_comun.php';
require __DIR__ . '/_carpeta.php';

date_default_timezone_set('America/Lima'); // UTC-5: la carpeta usa la fecha local
$token = entorno()['API_TOKEN'] ?? throw new RuntimeException('API_TOKEN no está definido en .env');
if (!hash_equals("Bearer $token", $_SERVER['HTTP_AUTHORIZATION'] ?? '')) {
    responder(401, ['ok' => false, 'error' => 'Token inválido']);
}

$archivo = $_FILES['csv'] ?? null;
if (!$archivo || $archivo['error'] !== UPLOAD_ERR_OK || $archivo['size'] === 0) {
    responder(400, ['ok' => false, 'error' => "Falta el archivo 'csv', está vacío o supera el tamaño permitido"]);
}
// El contenido debe ser texto: un Excel renombrado a .csv no lo es.
$mime = (new finfo(FILEINFO_MIME_TYPE))->file($archivo['tmp_name']);
if (!str_ends_with(strtolower($archivo['name']), '.csv') || !preg_match('~^(text/|application/csv$)~', $mime)) {
    responder(415, ['ok' => false, 'error' => "Formato no permitido: $mime"]);
}

$raiz = dirname(__DIR__, 2);
$carpeta = carpetaOperacion('csv', 'csv');
$ruta = "$carpeta/" . date('Ymd_His') . '_' . bin2hex(random_bytes(8)) . '.csv';
if ((!is_dir("$raiz/$carpeta") && !@mkdir("$raiz/$carpeta", 0775, true) && !is_dir("$raiz/$carpeta"))
    || !move_uploaded_file($archivo['tmp_name'], "$raiz/$ruta")) {
    throw new RuntimeException("No se pudo escribir $raiz/$ruta");
}

$https = ($_SERVER['HTTPS'] ?? 'off') !== 'off' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
$base = str_replace('%2F', '/', rawurlencode(rtrim(dirname($_SERVER['SCRIPT_NAME'], 3), '/\\')));
responder(201, [
    'ok' => true,
    'url' => ($https ? 'https' : 'http') . "://{$_SERVER['HTTP_HOST']}$base/$ruta",
    'ruta' => $ruta,
    'bytes' => $archivo['size'],
]);
