<?php
// POST. La última versión publicada del APK, para que la app avise que hay que actualizar.
require dirname(__DIR__) . '/_comun.php';

$archivo = dirname(__DIR__, 2) . '/apk/version.json';
$version = is_file($archivo) ? json_decode((string) file_get_contents($archivo), true) : null;
responder(200, ['ok' => true] + ($version ?: ['build' => 0]));
