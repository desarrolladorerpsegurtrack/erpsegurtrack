<?php
// POST con la cabecera Authorization: Bearer <token que dio login.php> y el JSON
// {id, comentario, descripcion: {equipos, accesorio, sensores, general}, imagen: {igual}},
// donde cada grupo es una lista de {id, value}.
// Agrega una fila en `evidencia` y, si hay comentario, lo deja en `detalleoperacion.comentariotecnico`.
// La operación queda finalizada (estado 2) con su hora de fin, como las cierra el ERP.
require __DIR__ . '/_comun.php';

$db = conectar();
$tecnico = exigirTecnico($db);

$datos = json_decode((string) file_get_contents('php://input'), true);
$id = $datos['id'] ?? null;
$comentario = $datos['comentario'] ?? null;
if (!is_int($id) || !is_string($comentario)) {
    responder(400, ['ok' => false, 'error' => 'Faltan id o comentario']);
}

$json = [];
foreach (['descripcion', 'imagen'] as $campo) {
    $grupos = [];
    foreach (['equipos', 'accesorio', 'sensores', 'general'] as $grupo) {
        $lista = $datos[$campo][$grupo] ?? null;
        if (!is_array($lista) || !array_is_list($lista)
            || !array_all($lista, fn($e) => is_array($e) && is_string($e['id'] ?? null) && is_array($e['value'] ?? null))) {
            responder(400, ['ok' => false, 'error' => "$campo.$grupo debe ser una lista de {id, value}"]);
        }
        $grupos[$grupo] = array_map(fn($e) => ['id' => $e['id'], 'value' => $e['value']], $lista);
    }
    $json[$campo] = json_encode($grupos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (strlen($json[$campo]) > 65535) { // Lo que admite TEXT.
        responder(413, ['ok' => false, 'error' => "$campo es demasiado grande"]);
    }
}

$db->beginTransaction();
// Solo sus operaciones. La fila queda bloqueada: dos envíos iguales a la vez no se duplican.
$consulta = $db->prepare('SELECT 1 FROM detalleoperacion WHERE iddetalleOperacion = ? AND tecnico = ? FOR UPDATE');
$consulta->execute([$id, $tecnico['dni']]);
if (!$consulta->fetchColumn()) {
    responder(404, ['ok' => false, 'error' => 'La operación no existe o no es tuya']);
}
// La app reenvía si se cortó la respuesta.
$consulta = $db->prepare('
    SELECT descripcion, imagen FROM evidencia
    WHERE detalleOperacion_iddetalleOperacion = ?
    ORDER BY iddetTecnicoInstalacion DESC LIMIT 1');
$consulta->execute([$id]);
if ($consulta->fetch(PDO::FETCH_ASSOC) !== $json) {
    $db->prepare('
        INSERT INTO evidencia (detalleOperacion_iddetalleOperacion, descripcion, imagen)
        VALUES (?, ?, ?)')->execute([$id, $json['descripcion'], $json['imagen']]);
    if (trim($comentario) !== '') {
        $db->prepare('UPDATE detalleoperacion SET comentariotecnico = ? WHERE iddetalleOperacion = ?')
            ->execute([mb_substr(trim($comentario), 0, 200), $id]);
    }
}
$db->prepare("UPDATE detalleoperacion SET estado = '2', fechaHoraFin = COALESCE(fechaHoraFin, NOW()) WHERE iddetalleOperacion = ?")
    ->execute([$id]);
$db->commit();
responder(200, ['ok' => true]);
