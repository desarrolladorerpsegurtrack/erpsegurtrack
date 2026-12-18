<?php
// POST con la cabecera Authorization: Bearer <token que dio login.php>.
// Devuelve los datos del técnico y solo sus operaciones, sin las de tickets anulados.
require __DIR__ . '/_comun.php';
require __DIR__ . '/_equipos.php';

$db = conectar();
$tecnico = exigirTecnico($db);

// Primero las activas, por hora; al final las finalizadas, de la más reciente a la más antigua.
// El contacto es el asignado al vehículo en `ticket.temp_data`; si falta, el del ticket y luego
// el predeterminado del cliente. El vehículo también sale de ahí; lo que falte, de `vehiculo`.
// shortcut: trae como máximo 200, paginar cuando un técnico los supere.
$consulta = $db->prepare(<<<'SQL'
SELECT d.iddetalleOperacion, k.nombreApellido AS contacto,
       tc.detalle AS tipoContacto,
       COALESCE(NULLIF(TRIM(k.numero), ''), k.numero2) AS telefono,
       d.vehiculo_placa, d.locacion, d.coordenadas, d.estado,
       d.fechaHoraInicioProgramada, tp.detalle AS servicio,
       d.fechaHoraFinProgramada, d.fechaHoraInicio, d.fechaHoraFin,
       d.tecnico, d.ubicacionDispositivo, d.observacion,
       d.comentariotecnico, o.idoperacion, o.pedidoReferencia,
       o.coordinador, t.idticket, t.temp_data,
       COALESCE(NULLIF(j.anio, ''), v.anio) AS anio,
       COALESCE(NULLIF(j.color, ''), v.color) AS color,
       COALESCE(NULLIF(j.tracto, ''), v.tracto) AS tracto,
       COALESCE(NULLIF(c.nombreComercial, ''), c.razonSocial) AS cliente,
       tv.nombre AS tipo,
       CONCAT_WS(' ', COALESCE(NULLIF(j.marca, ''), v.marca),
                 COALESCE(NULLIF(j.modelo, ''), v.modelo)) AS modelo
FROM detalleoperacion d
INNER JOIN operacion o ON o.idoperacion = d.operacion_idoperacion
INNER JOIN ticket t ON t.idticket = o.ticket_idticket
INNER JOIN tipooperacion tp
  ON tp.idtipoOperacion = t.tipoOperacion_idtipoOperacion
LEFT JOIN detallecotizacion dc
  ON dc.iddetalleCotizacion = d.detalleCotizacion_iddetalleCotizacion
LEFT JOIN cotizacion co
  ON co.nroCotizacion = dc.cotizacion_nroCotizacion
LEFT JOIN cliente c ON c.idcliente = co.cliente_idcliente
LEFT JOIN vehiculo v ON v.placa = d.vehiculo_placa
LEFT JOIN LATERAL (
  SELECT x.tipo, x.marca, x.modelo, x.anio, x.color, x.tracto
  FROM JSON_TABLE(
    IF(JSON_VALID(t.temp_data), t.temp_data, '{}'),
    '$.vehiculos[*]' COLUMNS (
      placa VARCHAR(20) COLLATE utf8mb4_unicode_ci PATH '$.placa',
      tipo INT PATH '$.tipoUnidad_idtable1',
      marca VARCHAR(50) COLLATE utf8mb4_unicode_ci PATH '$.marca',
      modelo VARCHAR(50) COLLATE utf8mb4_unicode_ci PATH '$.modelo',
      anio VARCHAR(10) COLLATE utf8mb4_unicode_ci PATH '$.anio',
      color VARCHAR(20) COLLATE utf8mb4_unicode_ci PATH '$.color',
      tracto VARCHAR(20) COLLATE utf8mb4_unicode_ci PATH '$.tracto'
    )
  ) x
  WHERE x.placa = d.vehiculo_placa
  LIMIT 1
) j ON TRUE
LEFT JOIN tipovehiculo tv
  ON tv.idtipoVehiculo = COALESCE(j.tipo, v.tipoUnidad_idtable1)
LEFT JOIN LATERAL (
  -- Ruta de la placa, por ejemplo $."3440"[1]
  SELECT JSON_UNQUOTE(JSON_SEARCH(
           JSON_EXTRACT(t.temp_data, '$.placas'), 'one', d.vehiculo_placa
         )) AS placa,
         JSON_EXTRACT(t.temp_data, '$.vehiculo_programacion') AS programa
  FROM DUAL
  WHERE JSON_VALID(t.temp_data)
) r ON TRUE
LEFT JOIN contacto k ON k.idcontacto = COALESCE(
  -- El ERP guarda la programación como lista o como objeto con índices.
  NULLIF(CAST(JSON_UNQUOTE(JSON_EXTRACT(
    r.programa, CONCAT(r.placa, '.contacto_idcontacto')
  )) AS UNSIGNED), 0),
  NULLIF(CAST(JSON_UNQUOTE(JSON_EXTRACT(
    r.programa,
    CONCAT(REGEXP_REPLACE(r.placa, '\\[([0-9]+)\\]$', '."$1"'),
           '.contacto_idcontacto')
  )) AS UNSIGNED), 0),
  t.contacto_idcontacto,
  (SELECT p.idcontacto FROM contacto p
   WHERE p.cliente_idcliente = co.cliente_idcliente AND p.`default` = 1
   LIMIT 1)
)
LEFT JOIN tipocontacto tc
  ON tc.idtipoContacto = k.tipoContacto_idtipoContacto
WHERE d.tecnico = :dni
  AND d.estado IN ('0', '1', '2')
  AND t.estado <> 'Anulado'
ORDER BY FIELD(d.estado, '1', '0', '2'),
         IF(d.estado = '2', NULL, d.fechaHoraInicioProgramada),
         d.fechaHoraInicioProgramada DESC
LIMIT 200
SQL);
$consulta->execute(['dni' => $tecnico['dni']]);
$filas = $consulta->fetchAll(PDO::FETCH_ASSOC);

// Líneas de cotización que nombran los tickets: las claves de `placas` y lo que va antes de «_» en `planes`.
$ids = [0];
$numeros = [''];
$tipos = $db->query('SELECT idtipoContacto, detalle FROM tipocontacto')->fetchAll(PDO::FETCH_KEY_PAIR);
foreach ($filas as &$fila) {
    $ticket = json_decode($fila['temp_data'] ?? '', true) ?? [];
    $fila['temp_data'] = $ticket;
    if ($c = contactoTemporal($ticket, (string) $fila['vehiculo_placa'])) {
        $fila['contacto'] = $c['nombreApellido'] ?? null;
        $fila['tipoContacto'] = $tipos[$c['tipoContacto_idtipoContacto'] ?? ''] ?? null;
        $fila['telefono'] = ($c['numero'] ?? '') ?: ($c['numero2'] ?? null);
    }
    preg_match_all('/"(\d+)(?:_\d+)?"/', json_encode([$ticket['placas'] ?? null, $ticket['planes'] ?? null]), $m);
    array_push($ids, ...array_map(intval(...), $m[1]));
    $lista = (array) ($ticket['numeros'] ?? []);
    array_walk_recursive($lista, function ($numero) use (&$numeros) {
        $numeros[] = trim((string) $numero);
    });
}
unset($fila);

$productos = array_column($db->query("
    SELECT dc.iddetalleCotizacion AS id, COALESCE(TRIM(te.nombre), 'Equipo') AS tipo,
           COALESCE(NULLIF(TRIM(a.detalle), ''), 'Sin registrar') AS nombre,
           -- Solo para reconocer los equipos anotados en la operación.
           CONCAT_WS(' ', ma.nombreMarca, m.nombreModelo) AS marcaModelo,
           m.nombreModelo AS modelo, a.usaRedMovil, a.imagen
    FROM detallecotizacion dc
    INNER JOIN almacen a ON a.idalmacen = dc.almacen_idalmacen
    LEFT JOIN tipoelemento te ON te.idtipoElemento = a.tipoElemento_idtipoElemento
    LEFT JOIN modelo m ON m.idmodelo = a.modelo_idmodelo
    LEFT JOIN marca ma ON ma.idmarca = m.marca_idmarca
    WHERE dc.iddetalleCotizacion IN (" . implode(',', array_unique($ids)) . ')')->fetchAll(PDO::FETCH_ASSOC), null, 'id');
// El chip vigente (estado 0) de cada número.
$numeros = array_values(array_unique($numeros));
$consulta = $db->prepare('
    SELECT numeroTelefonico_numeroTelefonico, simCard_idsimCard FROM detallesimcard
    WHERE estado = 0 AND numeroTelefonico_numeroTelefonico IN (' . implode(',', array_fill(0, count($numeros), '?')) . ')');
$consulta->execute($numeros);
$chips = $consulta->fetchAll(PDO::FETCH_KEY_PAIR);
$operadores = $db->query('SELECT idoperador, nombre FROM operador')->fetchAll(PDO::FETCH_KEY_PAIR);

$consulta = $db->prepare("
    SELECT c.detalleOperacion_iddetalleOperacion, COALESCE(TRIM(te.nombre), 'Equipo') AS tipo,
           COALESCE(NULLIF(TRIM(a.detalle), ''), CONCAT_WS(' ', c.marca, c.modelo)) AS nombre,
           CONCAT_WS(' ', c.marca, c.modelo) AS marcaModelo, c.modelo,
           c.identificador AS codigo, a.usaRedMovil, a.imagen
    FROM complementooperacion c
    INNER JOIN detalleoperacion d ON d.iddetalleOperacion = c.detalleOperacion_iddetalleOperacion
    LEFT JOIN elementoalmacen e ON e.imei = c.identificador
    LEFT JOIN almacen a ON a.idalmacen = e.dispositivo_iddispositivo
    LEFT JOIN tipoelemento te ON te.idtipoElemento = a.tipoElemento_idtipoElemento
    WHERE d.tecnico = :dni
    ORDER BY c.idcomplementoOperacion");
$consulta->execute(['dni' => $tecnico['dni']]);
$anotados = $consulta->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_ASSOC);

responder(200, ['ok' => true, 'tecnico' => $tecnico, 'operaciones' => array_map(fn(array $f): array => [
    'id' => $f['iddetalleOperacion'],
    'estado' => ['0' => 'PROGRAMADO', '1' => 'EN PROCESO', '2' => 'FINALIZADO'][$f['estado']],
    'servicio' => $f['servicio'],
    'cliente' => $f['cliente'],
    'contacto' => [
        'nombre' => $f['contacto'],
        'tipo' => $f['tipoContacto'],
        // Algunos contactos tienen dos números en el mismo campo.
        'telefono' => preg_split('~\s{2,}|[/,;]~', trim($f['telefono'] ?? ''))[0] ?: null,
    ],
    'vehiculo' => [
        'placa' => $f['vehiculo_placa'],
        'tipo' => $f['tipo'],
        'modelo' => $f['modelo'],
        'anio' => $f['anio'],
        'color' => $f['color'],
        'tracto' => $f['tracto'],
    ],
    'ubicacion' => [
        'direccion' => $f['locacion'],
        'coordenadas' => $f['coordenadas'],
        'equipo' => $f['ubicacionDispositivo'],
    ],
    'fechas' => [
        'inicio_programado' => $f['fechaHoraInicioProgramada'],
        'fin_programado' => $f['fechaHoraFinProgramada'],
        'inicio_real' => $f['fechaHoraInicio'],
        'fin_real' => $f['fechaHoraFin'],
    ],
    ...equiposDe(
        (string) $f['vehiculo_placa'],
        $f['temp_data'],
        $productos,
        $operadores,
        $chips,
        $anotados[$f['iddetalleOperacion']] ?? [],
    ),
    'observacion' => $f['observacion'],
    'comentario_tecnico' => $f['comentariotecnico'],
    'pedido' => $f['pedidoReferencia'],
    'ticket' => $f['idticket'],
    'operacion' => $f['idoperacion'],
    'coordinador' => $f['coordinador'],
    'tecnico' => $f['tecnico'],
    'temp_data' => $f['temp_data'],
], $filas)]);
