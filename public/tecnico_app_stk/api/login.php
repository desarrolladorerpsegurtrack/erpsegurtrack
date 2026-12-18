<?php
// POST con JSON {"usuario": "...", "clave": "..."}. Devuelve los datos del técnico y su token.
// shortcut: no limita los intentos fallidos, activarlo en Cloudflare antes de repartir la app.
require __DIR__ . '/_comun.php';

$datos = json_decode(file_get_contents('php://input'), true);
$usuario = $datos['usuario'] ?? null;
$clave = $datos['clave'] ?? null;
if (!is_string($usuario) || !is_string($clave)) {
    responder(400, ['ok' => false, 'error' => 'Faltan usuario y clave']);
}
$tecnico = buscarTecnico(conectar(), $usuario);
if (!$tecnico || !password_verify($clave, $tecnico['clave'])) {
    responder(401, ['ok' => false, 'error' => 'Usuario o contraseña incorrectos']);
}
$token = token($tecnico);
unset($tecnico['clave']);
responder(200, ['ok' => true, 'token' => $token, 'tecnico' => $tecnico]);
