<?php
// POST multipart: "apk" (el archivo), "version" (1.0.3) y "build" (4), con la cabecera
// Authorization: Bearer <APK_TOKEN>. Lo usa tool/publicar_apk.dart al compilar.
// Guarda el APK en apk/ y reemplaza apk/version.json.
require dirname(__DIR__) . '/_comun.php';

date_default_timezone_set('America/Lima');
// Token aparte: el de las subidas va dentro de la app y cualquiera podría leerlo.
$token = entorno()['APK_TOKEN'] ?? throw new RuntimeException('APK_TOKEN no está definido en .env');
if (!hash_equals("Bearer $token", $_SERVER['HTTP_AUTHORIZATION'] ?? '')) {
    responder(401, ['ok' => false, 'error' => 'Token inválido']);
}

$version = $_POST['version'] ?? '';
$build = filter_var($_POST['build'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,3}$/', $version) || $build === false) {
    responder(400, ['ok' => false, 'error' => 'Versión o build inválidos']);
}

$carpeta = dirname(__DIR__, 2) . '/apk';
$json = "$carpeta/version.json";
$anterior = is_file($json) ? json_decode((string) file_get_contents($json), true) : null;
// Un build igual o menor haría que los teléfonos ya actualizados no vean nada nuevo.
if ($build <= ($anterior['build'] ?? 0)) {
    responder(409, ['ok' => false, 'error' => "El build debe ser mayor que {$anterior['build']}"]);
}

$archivo = $_FILES['apk'] ?? null;
if (!$archivo || $archivo['error'] !== UPLOAD_ERR_OK || $archivo['size'] === 0) {
    responder(400, ['ok' => false, 'error' => "Falta el archivo 'apk', está vacío o supera el tamaño permitido"]);
}
// Un APK es un zip con AndroidManifest.xml.
$zip = new ZipArchive();
if ($zip->open($archivo['tmp_name']) !== true || $zip->locateName('AndroidManifest.xml') === false) {
    responder(415, ['ok' => false, 'error' => 'El archivo no es un APK']);
}
$zip->close();

if (!is_dir($carpeta) && !mkdir($carpeta, 0775, true) && !is_dir($carpeta)) {
    throw new RuntimeException("No se pudo crear $carpeta");
}
$nombre = "erp-tecnico-stk-$version.apk";
if (!move_uploaded_file($archivo['tmp_name'], "$carpeta/$nombre")) {
    throw new RuntimeException("No se pudo guardar $carpeta/$nombre");
}

$https = ($_SERVER['HTTPS'] ?? 'off') !== 'off' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
$base = str_replace('%2F', '/', rawurlencode(rtrim(dirname($_SERVER['SCRIPT_NAME'], 3), '/\\')));
$datos = [
    'version' => $version,
    'build' => $build,
    'url' => ($https ? 'https' : 'http') . "://{$_SERVER['HTTP_HOST']}$base/apk/$nombre",
    'descripcion' => "APK $version ACTUALIZADO " . date('d/m/Y H:i:s'),
];
// Primero completo en otro archivo: un teléfono nunca lee un JSON a medias.
file_put_contents("$json.tmp", json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
rename("$json.tmp", $json);

// Solo queda el último APK publicado.
foreach (glob("$carpeta/erp-tecnico-stk-*.apk") as $viejo) {
    if (basename($viejo) !== $nombre) {
        unlink($viejo);
    }
}
responder(201, ['ok' => true] + $datos);
