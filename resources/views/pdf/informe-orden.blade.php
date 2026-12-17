{{--
    El informe de mantenimiento de una unidad, a partir de su orden de
    trabajo. Sigue el orden del formato de taller: datos generales, datos de
    la unidad, tipo, incidencia y diagnóstico, actividades, repuestos,
    resultado, fotos fechadas y conformidad.

    El QR lleva a la orden en el sistema (pide iniciar sesión). Va dibujado
    como una tabla de celdas, igual que en el acta de equipamiento.
--}}
@php
    use Illuminate\Support\Carbon;

    $celda = 2;
    $sinGuion = fn (?string $placa): string => $placa === null ? '—' : str_replace('-', '', $placa);
    $numero = fn (float $valor): string => rtrim(rtrim(number_format($valor, 3, '.', ''), '0'), '.');
    $soles = fn (float $valor): string => 'S/ '.number_format($valor, 2);
    $responsable = collect($ejecucion['mecanicos'])->firstWhere('responsable', true);
    $esTracto = $orden->vehiculo->tipo->value === 'tracto';
    $duracion = $inicio && $termino && $termino->greaterThanOrEqualTo($inicio) ? $inicio->diff($termino) : null;
    $usados = collect($materiales)->filter(fn (array $linea): bool => $linea['cantidad'] - $linea['devuelto'] > 0)->values();
    $logo = 'data:image/png;base64,'.base64_encode(file_get_contents(public_path('marca/logo-horizontal.png')));
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Informe de mantenimiento {{ $orden->numero() }} {{ $sinGuion($orden->vehiculo->placa) }}</title>
    <style>
        @page { margin: 28px 34px; }
        body { font-family: Helvetica, Arial, sans-serif; font-size: 9.5px; color: #222; line-height: 1.3; }
        p { margin: 0; }
        table { border-collapse: collapse; }
        .ancho { width: 100%; }
        .gris { color: #666; }
        .centro { text-align: center; }
        .derecha { text-align: right; }
        .texto { white-space: pre-line; }
        .titulo { background: #2f4f8f; color: #fff; font-size: 15px; font-weight: bold; text-align: center; padding: 10px 6px; letter-spacing: 0.5px; }
        .barra { background: #2f4f8f; color: #fff; font-weight: bold; font-size: 9px; text-transform: uppercase; letter-spacing: 0.4px; padding: 3px 6px; text-align: center; }
        .seccion { margin-top: 8px; }
        table.campos td { border: 1px solid #2f4f8f; padding: 3px 6px; vertical-align: top; }
        table.campos td.rotulo { font-weight: bold; width: 44%; background: #f3f5fa; }
        table.lista th { border: 1px solid #2f4f8f; background: #dfe5f1; padding: 3px 5px; font-size: 8px; text-transform: uppercase; text-align: left; }
        table.lista td { border: 1px solid #2f4f8f; padding: 3px 5px; vertical-align: top; }
        .caja { border: 1px solid #2f4f8f; padding: 5px 7px; min-height: 34px; }
        .num { text-align: right; width: 52px; }
        .marca { display: inline-block; width: 9px; height: 9px; border: 1px solid #222; text-align: center; font-size: 8px; line-height: 9px; font-weight: bold; margin-right: 3px; }
        table.qr td { width: {{ $celda }}px; height: {{ $celda }}px; padding: 0; line-height: 0; font-size: 0; }
        table.qr td.n { background: #000; }
        .anulada { border: 2px solid #b00; color: #b00; padding: 5px 7px; font-weight: bold; margin-bottom: 6px; }
        .fotos td { width: 33.33%; padding: 0 6px 8px 0; vertical-align: top; }
        .foto { width: 168px; height: 126px; border: 1px solid #2f4f8f; }
        .pie-foto { font-size: 8px; color: #444; margin-top: 2px; }
        .firma td { width: 33.33%; padding: 0 8px; vertical-align: top; text-align: center; }
        .firma .cargo { font-weight: bold; }
        .firma .linea { border-top: 1px solid #222; margin-top: 34px; padding-top: 3px; }
    </style>
</head>
<body>
    @if ($orden->estaAnulado())
        <div class="anulada">
            ORDEN ANULADA el {{ Carbon::parse($orden->anulado_at)->timezone(config('app.business_timezone'))->format('d/m/Y H:i') }}@if ($orden->anuladoPor) por {{ $orden->anuladoPor->name }}@endif.
            @if ($orden->motivo_anulacion) Motivo: {{ $orden->motivo_anulacion }}@endif
        </div>
    @endif

    {{-- Cabecera --}}
    <table class="ancho">
        <tr>
            <td style="width: 150px; vertical-align: middle;">
                <img src="{{ $logo }}" alt="Empresa de Transportes Paty S.C.R.L." style="width: 140px;">
            </td>
            <td style="vertical-align: middle;">
                <div class="titulo">INFORME DE MANTENIMIENTO DE UNIDAD</div>
            </td>
            <td style="width: 70px; vertical-align: middle; text-align: right;">
                <table class="qr" style="margin-left: auto;">
                    @foreach ($qr as $fila)
                        <tr>@foreach ($fila as $negra)<td @if ($negra) class="n" @endif></td>@endforeach</tr>
                    @endforeach
                </table>
            </td>
        </tr>
    </table>

    {{-- 1 y 2: datos generales y de la unidad --}}
    <table class="ancho seccion">
        <tr>
            <td style="width: 50%; vertical-align: top; padding-right: 4px;">
                <div class="barra">1. Datos generales</div>
                <table class="ancho campos">
                    <tr><td class="rotulo">N° informe</td><td>{{ $orden->numero() }}</td></tr>
                    <tr><td class="rotulo">Fecha de atención</td><td>{{ $orden->fecha->format('d/m/Y') }}</td></tr>
                    <tr><td class="rotulo">Hora de inicio</td><td>{{ $inicio?->format('d/m/Y H:i') ?? '—' }}</td></tr>
                    <tr><td class="rotulo">Hora de término</td><td>{{ $termino?->format('d/m/Y H:i') ?? '—' }}</td></tr>
                    <tr>
                        <td class="rotulo">Tiempo de inmovilización</td>
                        <td>
                            @if ($duracion)
                                @if ($duracion->days > 0){{ $duracion->days }} d @endif{{ $duracion->h }} h {{ $duracion->i }} min
                            @else
                                —
                            @endif
                        </td>
                    </tr>
                    <tr><td class="rotulo">Lugar de atención</td><td>{{ $orden->ubicacion ?? 'Taller Paty (base)' }}</td></tr>
                    <tr><td class="rotulo">Mecánico responsable</td><td>{{ $responsable['nombre'] ?? $orden->tecnico ?? '—' }}</td></tr>
                    <tr>
                        <td class="rotulo">Mecánicos que realizaron</td>
                        <td>{{ collect($ejecucion['mecanicos'])->pluck('nombre')->join(', ') ?: ($orden->tecnico ?? '—') }}</td>
                    </tr>
                </table>
            </td>
            <td style="width: 50%; vertical-align: top; padding-left: 4px;">
                <div class="barra">2. Datos de la unidad</div>
                <table class="ancho campos">
                    <tr><td class="rotulo">Placa tracto</td><td>{{ $esTracto ? $sinGuion($orden->vehiculo->placa) : $sinGuion($acople?->tracto?->placa) }}</td></tr>
                    <tr><td class="rotulo">Placa semirremolque</td><td>{{ $esTracto ? $sinGuion($acople?->carreta?->placa) : $sinGuion($orden->vehiculo->placa) }}</td></tr>
                    <tr><td class="rotulo">Marca</td><td>{{ $orden->vehiculo->marca ?? '—' }}</td></tr>
                    <tr><td class="rotulo">Modelo</td><td>{{ $orden->vehiculo->modelo ?? '—' }}</td></tr>
                    <tr><td class="rotulo">Kilometraje</td><td>{{ $orden->kilometraje === null ? '—' : number_format($orden->kilometraje).' km' }}</td></tr>
                    <tr><td class="rotulo">Conductor</td><td>{{ $acople?->conductor?->nombre_completo ?? '—' }}</td></tr>
                    <tr><td class="rotulo">Operación / cliente</td><td>Empresa de Transportes Paty</td></tr>
                </table>
            </td>
        </tr>
    </table>

    {{-- 3: tipo --}}
    <div class="barra seccion">3. Tipo de mantenimiento</div>
    <div class="caja" style="min-height: 0;">
        <span class="marca">{{ $orden->tipo->value === 'preventiva' ? 'X' : '' }}</span> Preventivo
        @if ($orden->servicio) ({{ $orden->servicio->codigo }} · {{ $orden->servicio->nombre }})@endif
        &nbsp;&nbsp;&nbsp;&nbsp;
        <span class="marca">{{ $orden->tipo->value === 'correctiva' ? 'X' : '' }}</span> Correctivo
        &nbsp;&nbsp;&nbsp;&nbsp;
        <span class="gris">Prioridad: {{ mb_strtolower($orden->prioridad->label()) }} · Estado: {{ mb_strtolower($orden->estado->label()) }}</span>
    </div>

    {{-- 4 y 5: incidencia y diagnóstico --}}
    <table class="ancho seccion">
        <tr>
            <td style="width: 50%; vertical-align: top; padding-right: 4px;">
                <div class="barra">4. Descripción de la incidencia</div>
                <div class="caja texto">{{ $orden->trabajo }}</div>
            </td>
            <td style="width: 50%; vertical-align: top; padding-left: 4px;">
                <div class="barra">5. Diagnóstico realizado</div>
                <div class="caja texto">{{ $orden->diagnostico ?? '—' }}</div>
            </td>
        </tr>
    </table>

    {{-- 6: actividades --}}
    <div class="barra seccion">6. Actividades realizadas</div>
    @if ($ejecucion['tareas'] === [])
        <div class="caja gris" style="min-height: 0;">Sin actividades anotadas en la orden.</div>
    @else
        <table class="ancho lista">
            <thead>
                <tr>
                    <th style="width: 16px;">N°</th>
                    <th>Actividad</th>
                    <th style="width: 34px;" class="centro">Hecho</th>
                    <th style="width: 130px;">Por</th>
                    <th style="width: 72px;">Fecha y hora</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($ejecucion['tareas'] as $indice => $tarea)
                    <tr>
                        <td>{{ $indice + 1 }}</td>
                        <td>{{ $tarea['descripcion'] }}</td>
                        <td class="centro">{{ $tarea['hecha'] ? 'Sí' : 'No' }}</td>
                        <td>{{ $tarea['hecha'] ? ($tarea['hecha_por'] ?? '—') : '—' }}</td>
                        <td>{{ $tarea['hora'] ?? '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    {{-- 7: repuestos --}}
    <div class="barra seccion">7. Repuestos y materiales del almacén</div>
    @if ($usados->isEmpty())
        <div class="caja gris" style="min-height: 0;">No salió nada del almacén para esta orden.</div>
    @else
        <table class="ancho lista">
            <thead>
                <tr>
                    <th style="width: 16px;">N°</th>
                    <th style="width: 70px;">Código</th>
                    <th>Descripción</th>
                    <th class="num">Cant.</th>
                    <th style="width: 40px;">Unidad</th>
                    <th style="width: 120px;">Observaciones</th>
                    @if ($conCostos)
                        <th class="num">Costo</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @foreach ($usados as $indice => $linea)
                    <tr>
                        <td>{{ $indice + 1 }}</td>
                        <td>{{ $linea['codigo'] }}</td>
                        <td>{{ $linea['nombre'] }}</td>
                        <td class="num">{{ $numero($linea['cantidad'] - $linea['devuelto']) }}</td>
                        <td>{{ $linea['unidad'] }}</td>
                        <td>
                            {{ $linea['vale'] }} · {{ Carbon::parse($linea['fecha'])->format('d/m/Y') }}
                            @if ($linea['devuelto'] > 0)<br><span class="gris">volvió {{ $numero($linea['devuelto']) }} al almacén</span>@endif
                        </td>
                        @if ($conCostos)
                            <td class="num">{{ $soles($linea['costo']) }}</td>
                        @endif
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    {{-- 8: servicios contratados por pedido --}}
    <div class="barra seccion">8. Servicios contratados</div>
    @if ($terceros === [])
        <div class="caja gris" style="min-height: 0;">Sin pedidos de servicio para esta orden.</div>
    @else
        <table class="ancho lista">
            <thead>
                <tr>
                    <th style="width: 62px;">Pedido</th>
                    <th>Servicio</th>
                    <th style="width: 120px;">Proveedor</th>
                    <th style="width: 82px;">Factura</th>
                    <th style="width: 62px;">Estado</th>
                    @if ($conCostos)
                        <th class="num">Monto</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @foreach ($terceros as $servicio)
                    <tr>
                        <td>{{ $servicio['vale'] }}</td>
                        <td>{{ $servicio['descripcion'] }}</td>
                        <td>{{ $servicio['proveedor'] }}</td>
                        <td>{{ $servicio['numero_comprobante'] ?? ($servicio['atendido'] ? 'en el sistema' : '—') }}</td>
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
        <p class="derecha" style="margin-top: 4px;">
            <strong>Costo de la orden (almacén y servicios atendidos): {{ $soles($costo) }}</strong>
        </p>
    @endif

    {{-- 9: gastos manuales --}}
    @if ($gastos->isNotEmpty())
        <div class="barra seccion">9. Gastos adicionales (registro manual)</div>
        <table class="ancho lista">
            <thead>
                <tr>
                    <th style="width: 72px;">Fecha y hora</th>
                    <th>Descripción</th>
                    <th style="width: 120px;">Proveedor</th>
                    <th style="width: 82px;">Comprobante</th>
                    @if ($conCostos)
                        <th class="num">Monto</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @foreach ($gastos as $gasto)
                    <tr>
                        <td>{{ $gasto['hora'] ?? '—' }}</td>
                        <td>{{ $gasto['descripcion'] }}</td>
                        <td>{{ $gasto['proveedor'] ?? '—' }}</td>
                        <td>{{ $gasto['numero_comprobante'] ?? '—' }}</td>
                        @if ($conCostos)
                            <td class="num">{{ $soles($gasto['monto']) }}</td>
                        @endif
                    </tr>
                @endforeach
                @if ($totalGastos !== null)
                    <tr>
                        <td colspan="4" class="derecha"><strong>Total gastos manuales</strong></td>
                        <td class="num"><strong>{{ $soles($totalGastos) }}</strong></td>
                    </tr>
                @endif
            </tbody>
        </table>
        <p class="gris" style="font-size: 7.5px; margin-top: 2px;">Registrados a mano en la orden, sin pedido de servicio: no forman parte del almacén ni del costo de la orden.</p>
    @endif

    @if ($ejecucion['llantas'] !== [])
        <table class="ancho lista" style="margin-top: 4px;">
            <thead>
                <tr>
                    <th style="width: 56px;">Fecha</th>
                    <th style="width: 80px;">Llantas</th>
                    <th>Llanta</th>
                    <th style="width: 80px;">Posición</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($ejecucion['llantas'] as $movimiento)
                    <tr>
                        <td>{{ Carbon::parse($movimiento['fecha'])->format('d/m/Y') }}</td>
                        <td>{{ $movimiento['tipo'] }}</td>
                        <td>{{ $movimiento['llanta'] ?? '—' }}</td>
                        <td>{{ $movimiento['posicion'] }}@if ($movimiento['posicion_destino']) → {{ $movimiento['posicion_destino'] }}@endif</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    {{-- 8: resultado --}}
    <table class="ancho seccion">
        <tr>
            <td style="width: 66%; vertical-align: top; padding-right: 4px;">
                <div class="barra">10. Observaciones</div>
                <div class="caja texto">@if ($orden->observacion){{ $orden->observacion }}
@endif
@if ($orden->nota_mecanico)<strong>Mecánico:</strong> {{ $orden->nota_mecanico }}
@endif
@if ($orden->observacion_revision)<strong>Taller:</strong> {{ $orden->observacion_revision }}@endif
@if (! $orden->observacion && ! $orden->nota_mecanico && ! $orden->observacion_revision)—@endif</div>
            </td>
            <td style="width: 34%; vertical-align: top; padding-left: 4px;">
                <div class="barra">Próximo mantenimiento</div>
                <div class="caja centro">
                    @if ($proximoIndicado)
                        <strong class="texto">{{ $proximoIndicado }}</strong>
                        @if ($proximo)<br><span class="gris">Plan: {{ $proximo['codigo'] }}@if ($proximo['proximo_km']) a los {{ number_format($proximo['proximo_km']) }} km @endif</span>@endif
                    @elseif ($proximo)
                        <strong>{{ $proximo['codigo'] }} · {{ $proximo['nombre'] }}</strong><br>
                        @if ($proximo['proximo_km']) a los {{ number_format($proximo['proximo_km']) }} km @endif
                        @if ($proximo['vence_el'])<br>o el {{ Carbon::parse($proximo['vence_el'])->format('d/m/Y') }}@endif
                    @else
                        <span class="gris">No indicado</span>
                    @endif
                </div>
            </td>
        </tr>
    </table>

    {{-- 9: fotos --}}
    @if ($fotos['antes'] !== [] || $fotos['despues'] !== [])
        <div class="barra seccion">11. Evidencia fotográfica</div>
        @foreach (['antes' => 'Antes del mantenimiento', 'despues' => 'Después del mantenimiento'] as $coleccion => $titulo)
            @if ($fotos[$coleccion] !== [])
                <p style="font-weight: bold; margin: 5px 0 3px;">{{ $titulo }}</p>
                <table class="ancho fotos">
                    @foreach (array_chunk($fotos[$coleccion], 3) as $fila)
                        <tr>
                            @foreach ($fila as $foto)
                                <td>
                                    <img class="foto" src="{{ $foto['ruta'] }}" alt="">
                                    <p class="pie-foto">{{ $foto['hora'] }}</p>
                                </td>
                            @endforeach
                            @for ($vacia = count($fila); $vacia < 3; $vacia++)
                                <td></td>
                            @endfor
                        </tr>
                    @endforeach
                </table>
            @endif
        @endforeach
    @endif

    {{-- 12: comprobantes --}}
    @if ($comprobantes !== [])
        <div class="barra seccion">12. Comprobantes de servicios y gastos</div>
        <table class="ancho fotos" style="margin-top: 4px;">
            @foreach (array_chunk($comprobantes, 3) as $fila)
                <tr>
                    @foreach ($fila as $comprobante)
                        <td>
                            @if ($comprobante['ruta'])
                                <img class="foto" src="{{ $comprobante['ruta'] }}" alt="">
                            @else
                                <div class="caja gris centro" style="height: 60px;">PDF en el sistema<br>{{ $comprobante['archivo'] }}</div>
                            @endif
                            <p class="pie-foto">{{ $comprobante['de'] }}</p>
                        </td>
                    @endforeach
                    @for ($vacia = count($fila); $vacia < 3; $vacia++)
                        <td></td>
                    @endfor
                </tr>
            @endforeach
        </table>
    @endif

    {{-- 10: conformidad --}}
    <div style="page-break-inside: avoid;">
        <div class="barra seccion">13. Conformidad</div>
        <table class="ancho firma" style="margin-top: 6px;">
            <tr>
                <td>
                    <p class="gris">Elaborado por</p>
                    <p class="cargo">Técnico / Mecánico</p>
                    <p class="linea">{{ $responsable['nombre'] ?? $orden->tecnico ?? '' }}</p>
                    <p class="gris">{{ $termino?->format('d/m/Y H:i') ?? '' }}</p>
                </td>
                <td>
                    <p class="gris">Revisado por</p>
                    <p class="cargo">Jefe de Mantenimiento</p>
                    <p class="linea">{{ $orden->revisadoPor?->name ?? '' }}</p>
                    <p class="gris">{{ $revisado?->format('d/m/Y H:i') ?? '' }}</p>
                </td>
                <td>
                    <p class="gris">Aprobado por</p>
                    <p class="cargo">Jefe de Operaciones</p>
                    <p class="linea">&nbsp;</p>
                </td>
            </tr>
        </table>
        <p class="gris" style="margin-top: 10px; font-size: 7.5px;">
            Generado desde el sistema el {{ $generado->format('d/m/Y H:i') }}. Las fotos llevan la hora en que se subieron. Escanea el QR para ver la orden.
        </p>
    </div>
</body>
</html>
