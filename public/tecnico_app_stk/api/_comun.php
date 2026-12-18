<?php
// Lo que comparten las API de esta carpeta. Todas reciben POST y responden JSON.

function responder(int $codigo, array $datos): never
{
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}

set_exception_handler(function (Throwable $e): never {
    error_log("tecnico_app_stk: {$e->getMessage()}");
    responder(500, ['ok' => false, 'error' => 'Error del servidor']);
});

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    responder(405, ['ok' => false, 'error' => 'Usa POST']);
}

function entorno(): array
{
    preg_match_all('/^(\w+)=(\S+)/m', (string) @file_get_contents(dirname(__DIR__) . '/.env'), $m);
    return array_combine($m[1], $m[2]);
}

function conectar(): PDO
{
    $env = entorno();
    return new PDO(
        "mysql:host={$env['DB_HOST']};port={$env['DB_PORT']};dbname={$env['DB_NAME']};charset=utf8mb4",
        $env['DB_USER'],
        $env['DB_PASSWORD'],
    );
}

// Técnico con acceso vigente, con su clave cifrada, o null.
function buscarTecnico(PDO $db, string $usuario): ?array
{
    $consulta = $db->prepare("
        SELECT u.usuario, u.clave, p.dniPersonal AS dni, p.nombre, p.apellido, p.correo, p.foto
        FROM usuario u
        INNER JOIN personal p ON p.dniPersonal = u.personal_dniPersonal
        INNER JOIN cargopersonal cp ON cp.idcargoPersonal = p.cargoPersonal_idcargoPersonal
        WHERE u.usuario = :usuario
          AND u.clave <> ''
          AND u.estado = '1'
          AND p.estado = '1'
          AND cp.descripcion = 'Area tecnica'");
    $consulta->execute(['usuario' => $usuario]);
    return $consulta->fetch(PDO::FETCH_ASSOC) ?: null;
}

// Firmado con la clave cifrada del usuario: no vence, pero deja de valer si cambia su clave.
function token(array $tecnico): string
{
    return bin2hex($tecnico['usuario']) . '.' . hash_hmac('sha256', $tecnico['usuario'], $tecnico['clave']);
}

// El técnico dueño del token de la cabecera Authorization, sin su clave. Si no es válido, responde 401.
function exigirTecnico(PDO $db): array
{
    $recibido = substr($_SERVER['HTTP_AUTHORIZATION'] ?? '', strlen('Bearer '));
    $usuario = strstr($recibido, '.', true);
    $tecnico = $usuario && ctype_xdigit($usuario) && strlen($usuario) % 2 === 0
        ? buscarTecnico($db, hex2bin($usuario))
        : null;
    if (!$tecnico || !hash_equals(token($tecnico), $recibido)) {
        responder(401, ['ok' => false, 'error' => 'Sesión inválida o sin acceso']);
    }
    unset($tecnico['clave']);
    return $tecnico;
}
