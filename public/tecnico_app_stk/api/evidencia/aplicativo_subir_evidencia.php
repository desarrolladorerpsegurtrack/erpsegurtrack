<?php
// POST con la foto en el campo "imagen" y la cabecera Authorization: Bearer <API_TOKEN>.
// Con el campo "operacion" la guarda en la carpeta de la operación (ver _carpeta.php).
// Guarda la foto comprimida y devuelve su URL.

function responder(int $codigo, array $datos): never
{
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function error(int $codigo, string $mensaje): never
{
    responder($codigo, ['ok' => false, 'error' => $mensaje]);
}

date_default_timezone_set('America/Lima'); // UTC-5: la carpeta usa la fecha local
$raiz = dirname(__DIR__, 2);
require __DIR__ . '/_carpeta.php';

// --- Token ---
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    error(405, 'Usa POST');
}
if (!preg_match('/^API_TOKEN=(\S+)/m', (string) @file_get_contents("$raiz/.env"), $m)) {
    error_log('API_TOKEN no está definido en .env');
    error(500, 'Servidor mal configurado');
}
if (!hash_equals("Bearer $m[1]", $_SERVER['HTTP_AUTHORIZATION'] ?? '')) {
    error(401, 'Token inválido');
}

// --- Validación ---
$archivo = $_FILES['imagen'] ?? null;
// Si se supera post_max_size, PHP deja $_FILES vacío: se ve igual que un campo ausente.
if (!$archivo || is_array($archivo['error'])) {
    error(400, "Falta el archivo 'imagen' o supera el tamaño permitido");
}
if ($archivo['error'] === UPLOAD_ERR_INI_SIZE) {
    error(413, 'La imagen supera el tamaño permitido');
}
if ($archivo['error'] !== UPLOAD_ERR_OK || $archivo['size'] === 0) {
    error_log("Subida de imagen: error {$archivo['error']}");
    error(400, 'La imagen llegó vacía o incompleta');
}

// El tipo se lee del contenido: el nombre y el MIME que envía el cliente no son confiables.
$tipos = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/webp' => 'webp',
    'image/heic' => 'heic',
    'image/heif' => 'heif',
];
$mime = (new finfo(FILEINFO_MIME_TYPE))->file($archivo['tmp_name']);
$extension = $tipos[$mime] ?? error(415, "Formato no permitido: $mime");

// --- Guardado ---
$carpeta = carpetaOperacion('fotos', 'imagen');
$nombre = date('Ymd_His') . '_' . bin2hex(random_bytes(8));
$ruta = "$carpeta/$nombre.$extension";
if ((!is_dir("$raiz/$carpeta") && !@mkdir("$raiz/$carpeta", 0775, true) && !is_dir("$raiz/$carpeta"))
    || !move_uploaded_file($archivo['tmp_name'], "$raiz/$ruta")) {
    error_log("No se pudo escribir $raiz/$ruta");
    error(500, 'No se pudo guardar la imagen');
}

// --- Compresión: JPG de 1600 px de lado mayor. Si falla o no reduce el peso, queda el original ---
$peso = 0;
$rutaNueva = "$carpeta/{$nombre}_c.jpg";
// WebP y HEIC ya son livianos y se guardan tal cual.
if (in_array($extension, ['jpg', 'png'], true)) {
    $salida = ['exec() está deshabilitado'];
    $codigo = 1;
    if (function_exists('exec')) {
        $salida = [];
        exec('C:\\ffmpeg\\ffmpeg.exe -nostdin -v error -protocol_whitelist file -i ' . escapeshellarg("$raiz/$ruta")
            . ' -map_metadata -1 -frames:v 1 -vf '
            . escapeshellarg("scale=w='min(1600,iw)':h='min(1600,ih)':force_original_aspect_ratio=decrease")
            . ' -pix_fmt yuvj420p -q:v 4 ' . escapeshellarg("$raiz/$rutaNueva") . ' 2>&1', $salida, $codigo);
    }
    if ($codigo !== 0) {
        error_log("$ruta queda sin comprimir: " . implode(' ', $salida));
    } else {
        $peso = (int) @filesize("$raiz/$rutaNueva");
    }
}
$comprimido = $peso > 0 && $peso < $archivo['size'];
@unlink($raiz . '/' . ($comprimido ? $ruta : $rutaNueva));
if ($comprimido) {
    $ruta = $rutaNueva;
}

// --- Respuesta ---
$https = ($_SERVER['HTTPS'] ?? 'off') !== 'off' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
$base = str_replace('%2F', '/', rawurlencode(rtrim(dirname($_SERVER['SCRIPT_NAME'], 3), '/\\')));
responder(201, [
    'ok' => true,
    'url' => ($https ? 'https' : 'http') . "://{$_SERVER['HTTP_HOST']}$base/$ruta",
    'ruta' => $ruta,
    'bytes' => $comprimido ? $peso : $archivo['size'],
    'comprimido' => $comprimido,
]);
