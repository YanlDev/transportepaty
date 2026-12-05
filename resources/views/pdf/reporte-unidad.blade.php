{{--
    El reporte de equipamiento de una unidad: lo que tiene hoy, con qué
    carretas y qué conductores anduvo, sus levantamientos y lo que no
    apareció en las entregas.

    El QR va dibujado como una tabla de celdas: dompdf no necesita ninguna
    extensión de imágenes para eso.
--}}
@php
    $celda = 3;
    $placa = fn (?string $valor): string => $valor === null ? '—' : str_replace('-', '', $valor);
    $dia = fn (?string $fecha): string => $fecha === null ? 'hoy' : \Illuminate\Support\Carbon::parse($fecha)->format('d/m/Y');
    $esTracto = $vehiculo->tipo->value === 'tracto';
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Equipamiento {{ $placa($vehiculo->placa) }}</title>
    <style>
        @page { margin: 34px 40px; }
        body { font-family: Helvetica, Arial, sans-serif; font-size: 10px; color: #222; line-height: 1.35; }
        p { margin: 0; }
        h1 { font-size: 17px; margin: 0; }
        h2 { font-size: 10px; margin: 16px 0 5px; text-transform: uppercase; letter-spacing: 0.5px; }
        table { border-collapse: collapse; }
        .ancho { width: 100%; }
        .gris { color: #666; }
        .caja { border: 1px solid #222; padding: 8px 10px; }
        .centro { text-align: center; }
        .codigo { font-family: Courier, monospace; font-size: 15px; font-weight: bold; letter-spacing: 1px; }
        table.qr td { width: {{ $celda }}px; height: {{ $celda }}px; padding: 0; line-height: 0; font-size: 0; }
        table.qr td.n { background: #000; }
        table.lista th { border: 1px solid #999; background: #eee; padding: 4px 6px; font-size: 8px; text-transform: uppercase; text-align: left; }
        table.lista td { border: 1px solid #999; padding: 4px 6px; vertical-align: top; }
        .num { text-align: center; width: 44px; }
        .mal { font-weight: bold; }
    </style>
</head>
<body>
    <table class="ancho">
        <tr>
            <td style="vertical-align: top;">
                <h1>Equipamiento de la unidad</h1>
                <p class="codigo">
                    {{ $placa($vehiculo->placa) }}@if ($esTracto && $acople && $acople['carreta']) + {{ $placa($acople['carreta']['placa']) }}@endif
                </p>
                <p class="gris">{{ $esTracto ? 'Tracto' : 'Carreta' }}@if ($vehiculo->marca) {{ $vehiculo->marca }}@endif</p>
                <p style="margin-top: 8px;">
                    @if ($acople === null)
                        {{ $esTracto ? 'Sin acoplar: no tiene carreta ni conductor asignados.' : 'Suelta: hoy no la jala ningún tracto.' }}
                    @else
                        @if (! $esTracto) Con el tracto <strong>{{ $placa($acople['tracto']['placa']) }}</strong> · @endif
                        Conductor: <strong>{{ $acople['conductor']['nombre'] ?? 'sin conductor' }}</strong>
                        · desde el {{ $dia($acople['desde']) }}
                    @endif
                </p>
                <p class="gris">Al {{ \App\Services\RelojOperativo::ahora()->format('d/m/Y') }} · {{ $estado['estado']->label() }}</p>
            </td>
            <td style="width: 140px; vertical-align: top;">
                <div class="caja centro">
                    <table class="qr" style="margin: 0 auto;">
                        @foreach ($qr as $fila)
                            <tr>@foreach ($fila as $negra)<td @if ($negra) class="n" @endif></td>@endforeach</tr>
                        @endforeach
                    </table>
                    <p style="margin-top: 5px; font-size: 8px;">Escanea para ver la unidad en el sistema</p>
                </div>
            </td>
        </tr>
    </table>

    <h2>Lo que tiene hoy</h2>
    <table class="ancho lista">
        <thead>
            <tr>
                <th>Ítem</th>
                <th class="num">Debe llevar</th>
                <th class="num">Tiene</th>
                @if ($estado['carreta_id'])
                    <th class="num">En la carreta</th>
                @endif
                <th class="num">Falta</th>
                <th>Códigos</th>
                <th>Vence</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($estado['items'] as $item)
                <tr>
                    <td>{{ $item['nombre'] }}</td>
                    <td class="num">{{ $item['minimo'] ?? '—' }}</td>
                    <td class="num">
                        {{ $item['asignado'] }}
                        @if ($item['sin_explicar'] > 0)<br><span class="mal">{{ $item['sin_explicar'] }} sin aparecer</span>@endif
                    </td>
                    @if ($estado['carreta_id'])
                        <td class="num">{{ $item['en_carreta'] ?: '' }}</td>
                    @endif
                    <td class="num @if ($item['faltan'] > 0) mal @endif">{{ $item['faltan'] ?: '' }}</td>
                    <td style="font-family: Courier, monospace;">{{ collect($item['piezas'])->pluck('codigo')->join(', ') }}</td>
                    <td @if ($item['vencido']) class="mal" @endif>
                        {{ $item['vence_el'] ? $dia($item['vence_el']).($item['vencido'] ? ' (vencido)' : '') : '' }}
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <h2>{{ $esTracto ? 'Con qué carreta y qué conductor anduvo' : 'Qué tractos la jalaron' }}</h2>
    @if ($historial === [])
        <p class="gris">Todavía no se acopló.</p>
    @else
        <table class="ancho lista">
            <thead>
                <tr>
                    <th style="width: 70px;">Desde</th>
                    <th style="width: 70px;">Hasta</th>
                    <th>{{ $esTracto ? 'Carreta' : 'Tracto' }}</th>
                    <th>Conductor</th>
                    <th>Nota</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($historial as $fila)
                    <tr>
                        <td>{{ $dia($fila['desde']) }}</td>
                        <td>{{ $dia($fila['hasta']) }}</td>
                        <td>{{ $esTracto ? ($fila['carreta'] ? $placa($fila['carreta']['placa']) : 'Sin carreta') : $placa($fila['tracto']['placa']) }}</td>
                        <td>{{ $fila['conductor']['nombre'] ?? 'Sin conductor' }}</td>
                        <td>{{ $fila['nota'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <h2>Levantamientos</h2>
    @if ($levantamientos === [])
        <p class="gris">Todavía no se hizo ninguno.</p>
    @else
        <table class="ancho lista">
            <thead>
                <tr>
                    <th style="width: 70px;">Fecha</th>
                    <th>Recibió</th>
                    <th>Entregó</th>
                    <th>Carreta</th>
                    <th class="num">No apareció</th>
                    <th>Levantó</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($levantamientos as $fila)
                    <tr>
                        <td>{{ $dia($fila['fecha']) }}</td>
                        <td>{{ $fila['recibio'] ?? '—' }}</td>
                        <td>{{ $fila['entrego'] ?? '' }}</td>
                        <td>{{ $fila['carreta'] ? $placa($fila['carreta']) : '' }}</td>
                        <td class="num @if ($fila['faltaron'] > 0) mal @endif">{{ $fila['faltaron'] ?: '' }}</td>
                        <td>{{ $fila['levanto'] ?? '' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if ($faltantes !== [])
        <h2>Lo que no apareció en las entregas</h2>
        <table class="ancho lista">
            <thead>
                <tr>
                    <th style="width: 70px;">Fecha</th>
                    <th>Ítem</th>
                    <th class="num">Cuántas</th>
                    <th>Estaba a cargo de</th>
                    <th>Recibió</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($faltantes as $fila)
                    <tr>
                        <td>{{ $dia($fila['fecha']) }}</td>
                        <td>{{ $fila['item'] }}</td>
                        <td class="num mal">{{ $fila['cantidad'] }}</td>
                        <td>{{ $fila['a_cargo_de'] ?? '—' }}</td>
                        <td>{{ $fila['recibio'] ?? '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</body>
</html>
