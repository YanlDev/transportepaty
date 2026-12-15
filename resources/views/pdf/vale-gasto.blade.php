{{--
    La hoja del vale de gasto aprobado, para imprimir o archivar.

    Lo que da fe no es este papel sino el vale en el sistema: el QR lleva a
    él (pide iniciar sesión), con su estado de hoy.

    El QR va dibujado como una tabla de celdas: dompdf no necesita ninguna
    extensión de imágenes para eso.
--}}
@php
    $celda = 3;
    $zona = \App\Services\RelojOperativo::ahora()->getTimezone();
    $destinos = $vale->destinos();
    $estado = $vale->estaPagado() ? 'PAGADO' : 'APROBADO · POR PAGAR';
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Vale de gasto {{ $vale->numero() }}</title>
    <style>
        @page { margin: 36px 44px; }
        body { font-family: Helvetica, Arial, sans-serif; font-size: 10px; color: #222; line-height: 1.35; }
        p { margin: 0; }
        h1 { font-size: 18px; margin: 0; }
        h2 { font-size: 10px; margin: 16px 0 5px; text-transform: uppercase; letter-spacing: 0.5px; }
        table { border-collapse: collapse; }
        .ancho { width: 100%; }
        .gris { color: #666; }
        .caja { border: 1px solid #222; padding: 8px 10px; }
        .centro { text-align: center; }
        .codigo { font-family: Courier, monospace; font-size: 15px; font-weight: bold; letter-spacing: 1px; }
        table.qr td { width: {{ $celda }}px; height: {{ $celda }}px; padding: 0; line-height: 0; font-size: 0; }
        table.qr td.n { background: #000; }
        table.datos td { border: 1px solid #999; padding: 7px 9px; vertical-align: top; }
        .rotulo { font-size: 8px; color: #666; text-transform: uppercase; letter-spacing: 0.5px; }
        .valor { font-size: 11px; font-weight: bold; }
        .monto { font-size: 20px; font-weight: bold; }
        .aviso { border: 1px solid #999; background: #f6f6f6; padding: 7px 9px; font-size: 9px; }
    </style>
</head>
<body>
    <table class="ancho">
        <tr>
            <td style="vertical-align: top;">
                <h1>Vale de gasto</h1>
                <p class="codigo">{{ $vale->numero() }}</p>
                <p class="gris">{{ $vale->area->label() }} · {{ $vale->categoria->nombre }}</p>
                <p style="margin-top: 10px;" class="rotulo">Monto</p>
                <p class="monto">S/ {{ number_format((float) $vale->monto, 2) }}</p>
                @if ($vale->monto_cotizado !== null)
                    <p class="gris">Cotizado S/ {{ number_format((float) $vale->monto_cotizado, 2) }} · rebaja acordada: {{ $vale->motivo_rebaja }}</p>
                @endif
                <p style="margin-top: 6px;"><strong>{{ $estado }}</strong></p>
            </td>
            <td style="width: 150px; vertical-align: top;">
                <div class="caja centro">
                    <table class="qr" style="margin: 0 auto;">
                        @foreach ($qr as $fila)
                            <tr>@foreach ($fila as $negra)<td @if ($negra) class="n" @endif></td>@endforeach</tr>
                        @endforeach
                    </table>
                    <p style="margin-top: 5px; font-size: 8px;">Escanea para ver el vale en el sistema</p>
                </div>
            </td>
        </tr>
    </table>

    <h2>Qué se paga</h2>
    <table class="ancho datos">
        <tr>
            <td style="width: 50%;">
                <p class="rotulo">Concepto</p>
                <p class="valor">{{ $vale->concepto }}</p>
            </td>
            <td>
                <p class="rotulo">Se le paga a</p>
                <p class="valor">{{ $vale->beneficiario }}@if ($vale->proveedor?->ruc) · RUC {{ $vale->proveedor->ruc }}@endif</p>
            </td>
        </tr>
        <tr>
            <td colspan="2">
                <p class="rotulo">Para qué</p>
                <p>{{ $vale->motivo }}</p>
            </td>
        </tr>
        <tr>
            <td colspan="2">
                <p class="rotulo">Unidades y conductores</p>
                @if ($destinos === [])
                    <p>Gasto general del área</p>
                @else
                    @foreach ($destinos as $destino)
                        <p class="valor">{{ $destino }}</p>
                    @endforeach
                @endif
            </td>
        </tr>
    </table>

    <h2>Quién pidió, quién aprobó y quién pagó</h2>
    <table class="ancho datos">
        <tr>
            <td style="width: 33.33%;">
                <p class="rotulo">Pidió</p>
                <p class="valor">{{ $vale->solicitante?->name ?? '—' }}</p>
                <p class="gris">{{ $vale->area->label() }}</p>
                <p class="gris">{{ $vale->created_at?->timezone($zona)->format('d/m/Y H:i') }}</p>
            </td>
            <td style="width: 33.33%;">
                <p class="rotulo">Aprobó</p>
                <p class="valor">{{ $vale->aprobador?->name ?? '—' }}</p>
                <p class="gris">{{ $vale->aprobado_at?->timezone($zona)->format('d/m/Y H:i') }}</p>
            </td>
            <td>
                <p class="rotulo">Pago</p>
                @if ($vale->estaPagado())
                    <p class="valor">{{ $vale->medio_pago?->label() }} · {{ $vale->fecha_pago?->format('d/m/Y') }}</p>
                    @if ($vale->numero_operacion)
                        <p>Operación {{ $vale->numero_operacion }}</p>
                    @endif
                    <p class="gris">Lo anotó {{ $vale->pagadoPor?->name ?? '—' }}</p>
                @else
                    <p class="valor">Pendiente</p>
                @endif
            </td>
        </tr>
    </table>

    <p class="aviso" style="margin-top: 16px;">
        Este papel es una copia. El estado real del vale es el que muestra el sistema al escanear el código:
        {{ $url }}
    </p>
</body>
</html>
