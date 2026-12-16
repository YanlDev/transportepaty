{{--
    El informe de una orden de trabajo: qué se hizo en la unidad, quién y
    cuándo, con qué repuestos y su panel fotográfico de antes y después.

    El QR lleva a la orden en el sistema (pide iniciar sesión). Va dibujado
    como una tabla de celdas, igual que en el acta de equipamiento.
--}}
@php
    use Illuminate\Support\Carbon;

    $celda = 3;
    $placa = str_replace('-', '', $orden->vehiculo->placa);
    $zona = config('app.business_timezone');
    $hora = fn (\Carbon\CarbonInterface|string|null $instante): string => $instante === null ? '—' : Carbon::parse($instante)->timezone($zona)->format('d/m/Y H:i');
    $numero = fn (float $valor): string => rtrim(rtrim(number_format($valor, 3, '.', ''), '0'), '.');
    $soles = fn (float $valor): string => 'S/ '.number_format($valor, 2);
    $responsable = collect($ejecucion['mecanicos'])->firstWhere('responsable', true);
    $duracion = $inicio && $termino && $termino->greaterThanOrEqualTo($inicio) ? $inicio->diff($termino) : null;
    $usados = collect($materiales)->filter(fn (array $linea): bool => $linea['cantidad'] - $linea['devuelto'] > 0);
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Informe {{ $orden->numero() }} {{ $placa }}</title>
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
        .derecha { text-align: right; }
        .codigo { font-family: Courier, monospace; font-size: 15px; font-weight: bold; letter-spacing: 1px; }
        table.qr td { width: {{ $celda }}px; height: {{ $celda }}px; padding: 0; line-height: 0; font-size: 0; }
        table.qr td.n { background: #000; }
        table.datos td { border: 1px solid #999; padding: 6px 8px; vertical-align: top; }
        table.lista th { border: 1px solid #999; background: #eee; padding: 4px 6px; font-size: 8px; text-transform: uppercase; text-align: left; }
        table.lista td { border: 1px solid #999; padding: 4px 6px; vertical-align: top; }
        .rotulo { font-size: 8px; color: #666; text-transform: uppercase; letter-spacing: 0.5px; }
        .valor { font-size: 11px; font-weight: bold; }
        .num { text-align: right; width: 54px; }
        .aviso { border: 1px solid #999; background: #f6f6f6; padding: 6px 8px; font-size: 9px; }
        .anulada { border: 2px solid #b00; color: #b00; padding: 6px 8px; font-weight: bold; margin-bottom: 8px; }
        .texto { white-space: pre-line; }
        .fotos td { width: 33.33%; padding: 0 6px 6px 0; vertical-align: top; }
        .foto { width: 165px; height: 124px; }
        .firma { border-top: 1px solid #222; padding-top: 4px; text-align: center; }
    </style>
</head>
<body>
    @if ($orden->estaAnulado())
        <div class="anulada">
            ORDEN ANULADA el {{ $hora($orden->anulado_at) }}@if ($orden->anuladoPor) por {{ $orden->anuladoPor->name }}@endif.
            @if ($orden->motivo_anulacion) Motivo: {{ $orden->motivo_anulacion }}@endif
        </div>
    @endif

    <table class="ancho">
        <tr>
            <td style="vertical-align: top;">
                <h1>Informe de trabajo · {{ $orden->numero() }}</h1>
                <p class="codigo">{{ $placa }}</p>
                <p class="gris">
                    {{ $orden->vehiculo->tipo->value === 'tracto' ? 'Tracto' : 'Carreta' }}
                    @if ($orden->vehiculo->marca) {{ $orden->vehiculo->marca }}@endif
                    @if ($orden->vehiculo->modelo) {{ $orden->vehiculo->modelo }}@endif
                </p>
                <p style="margin-top: 8px;">
                    <strong>{{ $orden->tipo->label() }}</strong>
                    @if ($orden->servicio) · {{ $orden->servicio->codigo }} {{ $orden->servicio->nombre }}@endif
                    · {{ $orden->estado->label() }}
                </p>
            </td>
            <td style="width: 140px; vertical-align: top;">
                <div class="caja centro">
                    <table class="qr" style="margin: 0 auto;">
                        @foreach ($qr as $fila)
                            <tr>@foreach ($fila as $negra)<td @if ($negra) class="n" @endif></td>@endforeach</tr>
                        @endforeach
                    </table>
                    <p style="margin-top: 5px; font-size: 8px;">Escanea para ver la orden en el sistema</p>
                </div>
            </td>
        </tr>
    </table>

    <h2>Datos de la orden</h2>
    <table class="ancho datos">
        <tr>
            <td style="width: 25%;">
                <p class="rotulo">Fecha</p>
                <p class="valor">{{ $orden->fecha->format('d/m/Y') }}</p>
            </td>
            <td style="width: 25%;">
                <p class="rotulo">Kilometraje</p>
                <p class="valor">{{ $orden->kilometraje === null ? '—' : number_format($orden->kilometraje).' km' }}</p>
            </td>
            <td style="width: 25%;">
                <p class="rotulo">Prioridad</p>
                <p class="valor">{{ $orden->prioridad->label() }}</p>
            </td>
            <td>
                <p class="rotulo">Dónde</p>
                <p class="valor">{{ $orden->ubicacion ?? 'En la base' }}</p>
            </td>
        </tr>
        <tr>
            <td>
                <p class="rotulo">Inicio</p>
                <p class="valor">{{ $inicio?->format('d/m/Y H:i') ?? '—' }}</p>
            </td>
            <td>
                <p class="rotulo">Término</p>
                <p class="valor">{{ $termino?->format('d/m/Y H:i') ?? '—' }}</p>
            </td>
            <td>
                <p class="rotulo">Duración</p>
                <p class="valor">
                    @if ($duracion)
                        @if ($duracion->days > 0){{ $duracion->days }} d @endif{{ $duracion->h }} h {{ $duracion->i }} min
                    @else
                        —
                    @endif
                </p>
            </td>
            <td>
                <p class="rotulo">Responsable</p>
                <p class="valor">{{ $responsable['nombre'] ?? $orden->tecnico ?? '—' }}</p>
            </td>
        </tr>
        @if (count($ejecucion['mecanicos']) > 1)
            <tr>
                <td colspan="4">
                    <p class="rotulo">Mecánicos</p>
                    <p>{{ collect($ejecucion['mecanicos'])->pluck('nombre')->join(', ') }}</p>
                </td>
            </tr>
        @endif
    </table>

    <h2>Trabajo solicitado</h2>
    <div class="aviso texto">{{ $orden->trabajo }}</div>
    @if ($orden->observacion)
        <p class="texto" style="margin-top: 4px;"><span class="rotulo">Observación:</span> {{ $orden->observacion }}</p>
    @endif

    @if ($ejecucion['tareas'] !== [])
        <h2>Trabajos realizados</h2>
        <table class="ancho lista">
            <thead>
                <tr>
                    <th style="width: 18px;">#</th>
                    <th>Tarea</th>
                    <th style="width: 130px;">Hecha por</th>
                    <th style="width: 82px;">Fecha y hora</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($ejecucion['tareas'] as $indice => $tarea)
                    <tr>
                        <td>{{ $indice + 1 }}</td>
                        <td>{{ $tarea['descripcion'] }}</td>
                        <td>
                            @if ($tarea['hecha'])
                                {{ $tarea['hecha_por'] ?? '—' }}
                                @if ($tarea['registrada_por'] && $tarea['registrada_por'] !== $tarea['hecha_por'])
                                    <br><span class="gris">anotó {{ $tarea['registrada_por'] }}</span>
                                @endif
                            @else
                                <span class="gris">No se marcó como hecha</span>
                            @endif
                        </td>
                        <td>{{ $tarea['hecha'] ? $hora($tarea['hecha_at']) : '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if ($orden->nota_mecanico)
        <h2>Nota del mecánico al terminar</h2>
        <div class="aviso texto">{{ $orden->nota_mecanico }}</div>
    @endif

    @if ($usados->isNotEmpty())
        <h2>Repuestos y materiales usados (salidas del almacén)</h2>
        <table class="ancho lista">
            <thead>
                <tr>
                    <th style="width: 62px;">Vale</th>
                    <th style="width: 56px;">Fecha</th>
                    <th>Artículo</th>
                    <th class="num">Cantidad</th>
                    @if ($conCostos)
                        <th class="num">Costo</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @foreach ($usados as $linea)
                    <tr>
                        <td>{{ $linea['vale'] }}</td>
                        <td>{{ Carbon::parse($linea['fecha'])->format('d/m/Y') }}</td>
                        <td>
                            {{ $linea['nombre'] }} <span class="gris">{{ $linea['codigo'] }}</span>
                            @if ($linea['devuelto'] > 0)
                                <br><span class="gris">salió {{ $numero($linea['cantidad']) }}, volvió {{ $numero($linea['devuelto']) }} al almacén</span>
                            @endif
                        </td>
                        <td class="num">{{ $numero($linea['cantidad'] - $linea['devuelto']) }} {{ $linea['unidad'] }}</td>
                        @if ($conCostos)
                            <td class="num">{{ $soles($linea['costo']) }}</td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if ($ejecucion['repuestos'] !== [])
        <h2>Repuestos que pidió el mecánico</h2>
        <table class="ancho lista">
            <thead>
                <tr>
                    <th>Repuesto</th>
                    <th class="num">Pidió</th>
                    <th class="num">Entregado</th>
                    <th style="width: 120px;">Pedido por</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($ejecucion['repuestos'] as $repuesto)
                    <tr>
                        <td>
                            {{ $repuesto['descripcion'] }}
                            @if ($repuesto['adicional']) <span class="gris">· adicional</span>@endif
                            @if (! $repuesto['aprobado']) <span class="gris">· sin aprobar</span>@endif
                        </td>
                        <td class="num">{{ $numero($repuesto['cantidad']) }} {{ $repuesto['unidad'] }}</td>
                        <td class="num">{{ $repuesto['entregado'] === null ? '—' : $numero($repuesto['entregado']) }}</td>
                        <td>{{ $repuesto['pedido_por'] ?? '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if ($terceros !== [])
        <h2>Servicios de terceros</h2>
        <table class="ancho lista">
            <thead>
                <tr>
                    <th style="width: 62px;">Pedido</th>
                    <th>Servicio</th>
                    <th style="width: 140px;">Proveedor</th>
                    <th style="width: 60px;">Estado</th>
                    @if ($conCostos)
                        <th class="num">Total</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @foreach ($terceros as $servicio)
                    <tr>
                        <td>{{ $servicio['vale'] }}</td>
                        <td>{{ $servicio['descripcion'] }}</td>
                        <td>{{ $servicio['proveedor'] }}</td>
                        <td>{{ $servicio['atendido'] ? 'Atendido' : 'Por atender' }}</td>
                        @if ($conCostos)
                            <td class="num">{{ $soles($servicio['total']) }}</td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if ($costo !== null && ($usados->isNotEmpty() || $terceros !== []))
        <p class="derecha" style="margin-top: 6px;">
            <span class="rotulo">Costo de la orden</span>
            <span class="valor">{{ $soles($costo) }}</span>
        </p>
    @endif

    @if ($ejecucion['llantas'] !== [])
        <h2>Llantas movidas mientras estuvo abierta</h2>
        <table class="ancho lista">
            <thead>
                <tr>
                    <th style="width: 56px;">Fecha</th>
                    <th style="width: 80px;">Movimiento</th>
                    <th>Llanta</th>
                    <th style="width: 80px;">Posición</th>
                    <th style="width: 110px;">Registró</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($ejecucion['llantas'] as $movimiento)
                    <tr>
                        <td>{{ Carbon::parse($movimiento['fecha'])->format('d/m/Y') }}</td>
                        <td>{{ $movimiento['tipo'] }}</td>
                        <td>{{ $movimiento['llanta'] ?? '—' }}</td>
                        <td>{{ $movimiento['posicion'] }}@if ($movimiento['posicion_destino']) → {{ $movimiento['posicion_destino'] }}@endif</td>
                        <td>{{ $movimiento['usuario'] ?? '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <h2>Línea de tiempo</h2>
    <table class="ancho lista">
        <thead>
            <tr>
                <th style="width: 82px;">Fecha y hora</th>
                <th>Paso</th>
                <th style="width: 150px;">Quién</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($ejecucion['pasos'] as $paso)
                <tr>
                    <td>{{ $paso['hora'] ?? '—' }}</td>
                    <td>
                        {{ $paso['paso'] }}
                        @if ($paso['nota'])
                            <br><span class="gris texto">{{ $paso['nota'] }}</span>
                        @endif
                    </td>
                    <td>
                        {{ $paso['usuario'] ?? '—' }}
                        @if ($paso['registrado_por'])
                            <br><span class="gris">anotó {{ $paso['registrado_por'] }}</span>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @foreach (['antes' => 'Antes', 'despues' => 'Después'] as $coleccion => $titulo)
        @if ($fotos[$coleccion] !== [])
            <h2>Fotos · {{ $titulo }}</h2>
            <table class="ancho fotos">
                @foreach (array_chunk($fotos[$coleccion], 3) as $fila)
                    <tr>
                        @foreach ($fila as $ruta)
                            <td><img class="foto" src="{{ $ruta }}" alt=""></td>
                        @endforeach
                        @for ($vacia = count($fila); $vacia < 3; $vacia++)
                            <td></td>
                        @endfor
                    </tr>
                @endforeach
            </table>
        @endif
    @endforeach

    <table class="ancho" style="margin-top: 48px;">
        <tr>
            <td style="width: 30%;" class="firma">Mecánico responsable<br><span class="gris">{{ $responsable['nombre'] ?? '' }}</span></td>
            <td style="width: 5%;"></td>
            <td style="width: 30%;" class="firma">Jefe de taller<br><span class="gris">{{ $orden->revisadoPor?->name ?? '' }}</span></td>
            <td style="width: 5%;"></td>
            <td style="width: 30%;" class="firma">Recibe la unidad</td>
        </tr>
    </table>

    <p class="gris" style="margin-top: 14px; font-size: 8px;">Generado el {{ $hora(now()) }}</p>
</body>
</html>
