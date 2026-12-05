{{--
    El acta de un levantamiento de equipamiento: lo que la unidad tenía ese
    día y quién la recibió, para imprimir y firmar.

    Lo que da fe de cómo está hoy no es este papel sino la ficha de la
    unidad: el QR lleva a ella (pide iniciar sesión).

    El QR va dibujado como una tabla de celdas: dompdf no necesita ninguna
    extensión de imágenes para eso.
--}}
@php
    $celda = 3;
    $placa = fn (?string $valor): string => $valor === null ? '—' : str_replace('-', '', $valor);
    $faltaron = collect($lineas)->where('faltaron', '>', 0);
    $conFotos = collect($lineas)->filter(fn (array $linea): bool => $linea['fotos'] !== []);
    $entrega = $conteo->conductor_anterior_id !== null && $conteo->conductor_anterior_id !== $conteo->conductor_id
        ? $conteo->conductorAnterior
        : null;
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ $titulo }} {{ $placa($conteo->vehiculo->placa) }}</title>
    <style>
        @page { margin: 34px 40px; }
        body { font-family: Helvetica, Arial, sans-serif; font-size: 10px; color: #222; line-height: 1.35; }
        p { margin: 0; }
        h1 { font-size: 17px; margin: 0; }
        h2 { font-size: 10px; margin: 14px 0 5px; text-transform: uppercase; letter-spacing: 0.5px; }
        table { border-collapse: collapse; }
        .ancho { width: 100%; }
        .gris { color: #666; }
        .caja { border: 1px solid #222; padding: 8px 10px; }
        .centro { text-align: center; }
        .codigo { font-family: Courier, monospace; font-size: 15px; font-weight: bold; letter-spacing: 1px; }
        table.qr td { width: {{ $celda }}px; height: {{ $celda }}px; padding: 0; line-height: 0; font-size: 0; }
        table.qr td.n { background: #000; }
        table.datos td { border: 1px solid #999; padding: 6px 8px; vertical-align: top; }
        table.lista th { border: 1px solid #999; background: #eee; padding: 4px 6px; font-size: 8px; text-transform: uppercase; text-align: left; }
        table.lista td { border: 1px solid #999; padding: 4px 6px; vertical-align: top; }
        .rotulo { font-size: 8px; color: #666; text-transform: uppercase; letter-spacing: 0.5px; }
        .valor { font-size: 11px; font-weight: bold; }
        .num { text-align: center; width: 44px; }
        .mal { font-weight: bold; }
        .aviso { border: 1px solid #999; background: #f6f6f6; padding: 6px 8px; font-size: 9px; }
        .firma { border-top: 1px solid #222; padding-top: 4px; text-align: center; }
        .foto { width: 112px; height: 84px; margin: 0 4px 4px 0; }
    </style>
</head>
<body>
    <table class="ancho">
        <tr>
            <td style="vertical-align: top;">
                <h1>{{ $titulo }}</h1>
                <p class="codigo">
                    {{ $placa($conteo->vehiculo->placa) }}@if ($conteo->carreta) + {{ $placa($conteo->carreta->placa) }}@endif
                </p>
                <p class="gris">
                    {{ $conteo->vehiculo->tipo->value === 'tracto' ? 'Tracto' : 'Carreta' }}@if ($conteo->vehiculo->marca) {{ $conteo->vehiculo->marca }}@endif
                    @if ($conteo->carreta) · con la carreta {{ $placa($conteo->carreta->placa) }}@endif
                </p>
                <p style="margin-top: 8px;"><strong>{{ $conteo->fecha->format('d/m/Y') }}</strong></p>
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

    <h2>Quién entrega y quién recibe</h2>
    <table class="ancho datos">
        <tr>
            <td style="width: 33.33%;">
                <p class="rotulo">Recibe</p>
                <p class="valor">{{ $conteo->conductor?->nombre_completo ?? 'Sin conductor asignado' }}</p>
                @if ($conteo->conductor)
                    <p class="gris">DNI {{ $conteo->conductor->documento }}@if ($conteo->conductor->licencia) · Lic. {{ $conteo->conductor->licencia }}@endif</p>
                @endif
            </td>
            <td style="width: 33.33%;">
                <p class="rotulo">Entrega</p>
                <p class="valor">{{ $entrega?->nombre_completo ?? 'Taller' }}</p>
                @if ($entrega)
                    <p class="gris">DNI {{ $entrega->documento }}</p>
                @endif
            </td>
            <td>
                <p class="rotulo">Levantó</p>
                <p class="valor">{{ $conteo->user?->name ?? '—' }}</p>
            </td>
        </tr>
    </table>

    <h2>Lo que lleva la unidad</h2>
    <table class="ancho lista">
        <thead>
            <tr>
                <th>Ítem</th>
                <th class="num">Debe llevar</th>
                <th class="num">Buenas</th>
                <th class="num">Dañadas</th>
                @if ($conteo->carreta)
                    <th class="num">En la carreta</th>
                @endif
                <th class="num">Falta</th>
                <th>Código y nota</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($lineas as $linea)
                @php $falta = $linea['minimo'] === null ? 0 : max(0, $linea['minimo'] - $linea['buenas']); @endphp
                <tr>
                    <td>{{ $linea['item'] }}</td>
                    <td class="num">{{ $linea['minimo'] ?? '—' }}</td>
                    <td class="num">{{ $linea['buenas'] }}</td>
                    <td class="num">{{ $linea['danadas'] ?: '' }}</td>
                    @if ($conteo->carreta)
                        <td class="num">{{ $linea['en_carreta'] ?: '' }}</td>
                    @endif
                    <td class="num @if ($falta > 0) mal @endif">{{ $falta ?: '' }}</td>
                    <td>
                        @if ($linea['codigos'] !== [])<span style="font-family: Courier, monospace;">{{ implode(', ', $linea['codigos']) }}</span>@endif
                        @if ($linea['nota']) {{ $linea['nota'] }}@endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if ($faltaron->isNotEmpty())
        <h2>No apareció en esta entrega</h2>
        <p class="aviso">
            La unidad debía tener y no se encontró:
            <strong>{{ $faltaron->map(fn (array $linea): string => "{$linea['faltaron']} de {$linea['item']}")->join(', ') }}</strong>.
            @if ($conteo->conductorAnterior)
                Estaba a cargo de {{ $conteo->conductorAnterior->nombre_completo }}.
            @endif
        </p>
    @endif

    @if ($conteo->observacion)
        <h2>Observación</h2>
        <p>{{ $conteo->observacion }}</p>
    @endif

    <table class="ancho" style="margin-top: 56px;">
        <tr>
            <td style="width: 30%;"><p class="firma">Entrega<br><span class="gris">{{ $entrega?->nombre_completo ?? 'Taller' }}</span></p></td>
            <td style="width: 5%;"></td>
            <td style="width: 30%;"><p class="firma">Recibe<br><span class="gris">{{ $conteo->conductor?->nombre_completo ?? '' }}</span></p></td>
            <td style="width: 5%;"></td>
            <td style="width: 30%;"><p class="firma">Taller<br><span class="gris">{{ $conteo->user?->name ?? '' }}</span></p></td>
        </tr>
    </table>

    <p class="aviso" style="margin-top: 16px;">
        Este papel es una copia de lo que se levantó ese día. Cómo está hoy la unidad lo dice el sistema: {{ $url }}
    </p>

    @if ($conFotos->isNotEmpty())
        <div style="page-break-before: always;">
            <h2>Fotos</h2>
            @foreach ($conFotos as $linea)
                <p style="margin: 8px 0 4px;">
                    <strong>{{ $linea['item'] }}</strong>
                    @if ($linea['fotos_del'])
                        <span class="gris">· foto del {{ \Illuminate\Support\Carbon::parse($linea['fotos_del'])->format('d/m/Y') }}: estaba igual</span>
                    @endif
                </p>
                @foreach ($linea['fotos'] as $ruta)
                    <img class="foto" src="{{ $ruta }}" alt="">
                @endforeach
            @endforeach
        </div>
    @endif
</body>
</html>
