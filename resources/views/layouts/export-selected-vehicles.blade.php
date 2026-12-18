<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Exportación de vehículos seleccionados</title>
    <style>
        body {
            font-family: DejaVu Sans, Arial, Helvetica, sans-serif;
            font-size: 10px;
            color: #222;
        }
        .vehicle-block {
            margin-bottom: 24px;
        }
        .pdf-header {
            padding: 8px 0 14px;
        }
        .pdf-logo {
            height: 42px;
            margin-right: 14px;
            vertical-align: middle;
        }
        h1 {
            display: inline-block;
            margin: 0;
            font-size: 21px;
            vertical-align: middle;
        }
        .section-title {
            margin: 10px 0 4px;
            font-weight: bold;
            font-size: 11px;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 8px;
        }
        th, td {
            border: 1px solid #444;
            padding: 5px;
            text-align: left;
            vertical-align: top;
            word-wrap: break-word;
        }
        th {
            background: #f2f2f2;
        }
    </style>
</head>
@php
    $logoPath = public_path('images/logo-main.png');
    $logo = file_exists($logoPath) ? base64_encode(file_get_contents($logoPath)) : '';
@endphp
<body>
    <div class="pdf-header">
        @if($logo)
            <img src="data:image/png;base64,{{ $logo }}" alt="Logo" class="pdf-logo">
        @endif
        <h1>Listado de Vehículos (Selección)</h1>
    </div>

    @foreach($groups as $group)
        @php $vehicle = $group['vehiculo'] ?? null; @endphp
        @if($vehicle)
            <div class="vehicle-block">
                <div class="section-title">Vehículo: {{ $vehicle->placa ?? '' }}</div>
                <table>
                    <thead>
                        <tr>
                            <th>Placa</th>
                            <th>Cliente</th>
                            <th>Tipo</th>
                            <th>Año</th>
                            <th>Marca</th>
                            <th>Modelo</th>
                            <th>Color</th>
                            <th>Tracto</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>{{ $vehicle->placa ?? '' }}</td>
                            <td>{{ $vehicle->cliente_nombre ?? '' }}</td>
                            <td>{{ $vehicle->tipo_vehiculo ?? '' }}</td>
                            <td>{{ $vehicle->anio ?? '' }}</td>
                            <td>{{ $vehicle->marca ?? '' }}</td>
                            <td>{{ $vehicle->modelo ?? '' }}</td>
                            <td>{{ $vehicle->color ?? '' }}</td>
                            <td>{{ $vehicle->tracto ?? '' }}</td>
                        </tr>
                    </tbody>
                </table>

                @if(!empty($group['dispositivos']))
                    <div class="section-title">Dispositivos cliente</div>
                    <table>
                        <thead>
                            <tr>
                                <th>ID Dispositivo</th>
                                <th>Número</th>
                                <th>Operador</th>
                                <th>Marca</th>
                                <th>Modelo</th>
                                <th>Fecha de instalación</th>
                                <th>Fecha de baja</th>
                                <th>Estado</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($group['dispositivos'] as $device)
                                <tr>
                                    <td>{{ $device['iddispositivoCliente'] ?? '' }}</td>
                                    <td>{{ $device['numero'] ?? '' }}</td>
                                    <td>{{ $device['operador'] ?? '' }}</td>
                                    <td>{{ $device['marcaDispositivo'] ?? '' }}</td>
                                    <td>{{ $device['modeloDispositivo'] ?? '' }}</td>
                                    <td>{{ $device['fechaInstalacion'] ?? '' }}</td>
                                    <td>{{ $device['fechaBaja'] ?? '' }}</td>
                                    <td>{{ $device['estado'] ?? '' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif

                @if(!empty($group['servicios']))
                    <div class="section-title">Servicios Cliente</div>
                    <table>
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Vehículo</th>
                                <th>Servicio</th>
                                <th>Plataforma</th>
                                <th>Fecha inicio</th>
                                <th>Fecha fin</th>
                                <th>Estado</th>
                                <th>Documento</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($group['servicios'] as $service)
                                <tr>
                                    <td>{{ $service['idservicioCliente'] ?? '' }}</td>
                                    <td>{{ $service['vehiculo_placa'] ?? '' }}</td>
                                    <td>{{ $service['almacen_detalle'] ?? '' }}</td>
                                    <td>{{ $service['plataforma'] ?? '' }}</td>
                                    <td>{{ $service['fechaInicio'] ?? '' }}</td>
                                    <td>{{ $service['fecheVencimiento'] ?? '' }}</td>
                                    <td>{{ $service['estado'] ?? '' }}</td>
                                    <td>{{ $service['docReferencia'] ?? '' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </div>
        @endif
    @endforeach
</body>
</html>
