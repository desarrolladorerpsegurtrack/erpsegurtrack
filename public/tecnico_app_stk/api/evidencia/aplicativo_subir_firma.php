<?php
// POST con la firma PNG en el campo "firma", el campo "operacion" y la cabecera
// Authorization: Bearer <API_TOKEN>. La guarda en escala de grises y devuelve su URL.
// La ruta no se anota en la base.
require dirname(__DIR__) . '/_comun.php';
require __DIR__ . '/_carpeta.php';

date_default_timezone_set('America/Lima'); // UTC-5: la carpeta usa la fecha local
$token = entorno()['API_TOKEN'] ?? throw new RuntimeException('API_TOKEN no está definido en .env');
if (!hash_equals("Bearer $token", $_SERVER['HTTP_AUTHORIZATION'] ?? '')) {
    responder(401, ['ok' => false, 'error' => 'Token inválido']);
}

$archivo = $_FILES['firma'] ?? null;
if (!$archivo || $archivo['error'] !== UPLOAD_ERR_OK || $archivo['size'] === 0) {
    responder(400, ['ok' => false, 'error' => "Falta el archivo 'firma', está vacío o supera el tamaño permitido"]);
}
$mime = (new finfo(FILEINFO_MIME_TYPE))->file($archivo['tmp_name']);
if ($mime !== 'image/png') {
    responder(415, ['ok' => false, 'error' => "Formato no permitido: $mime"]);
}

$raiz = dirname(__DIR__, 2);
$carpeta = carpetaOperacion('firma', 'firma');
$nombre = date('Ymd_His') . '_' . bin2hex(random_bytes(8));
$ruta = "$carpeta/$nombre.png";
if ((!is_dir("$raiz/$carpeta") && !@mkdir("$raiz/$carpeta", 0775, true) && !is_dir("$raiz/$carpeta"))
    || !move_uploaded_file($archivo['tmp_name'], "$raiz/$ruta")) {
    throw new RuntimeException("No se pudo escribir $raiz/$ruta");
}

// Escala de grises; la app ya la recorta a 600 px. Si falla o no reduce el peso, queda la original.
$rutaNueva = "$carpeta/{$nombre}_c.png";
$salida = [];
$codigo = 1;
if (function_exists('exec')) {
    exec('C:\\ffmpeg\\ffmpeg.exe -nostdin -v error -protocol_whitelist file -i ' . escapeshellarg("$raiz/$ruta")
        . ' -map_metadata -1 -frames:v 1 -pix_fmt gray -compression_level 9 ' . escapeshellarg("$raiz/$rutaNueva") . ' 2>&1', $salida, $codigo);
}
$peso = $codigo === 0 ? (int) @filesize("$raiz/$rutaNueva") : 0;
if ($codigo !== 0) {
    error_log("$ruta queda sin comprimir: " . implode(' ', $salida));
}
$comprimido = $peso > 0 && $peso < $archivo['size'];
@unlink($raiz . '/' . ($comprimido ? $ruta : $rutaNueva));
if ($comprimido) {
    $ruta = $rutaNueva;
}

$https = ($_SERVER['HTTPS'] ?? 'off') !== 'off' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
$base = str_replace('%2F', '/', rawurlencode(rtrim(dirname($_SERVER['SCRIPT_NAME'], 3), '/\\')));
responder(201, [
    'ok' => true,
    'url' => ($https ? 'https' : 'http') . "://{$_SERVER['HTTP_HOST']}$base/$ruta",
    'ruta' => $ruta,
    'bytes' => $comprimido ? $peso : $archivo['size'],
    'comprimido' => $comprimido,
]);
