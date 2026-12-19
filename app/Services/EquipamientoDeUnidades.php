<?php

namespace App\Services;

use App\Enums\AplicaEquipamiento;
use App\Enums\EstadoEquipamiento;
use App\Enums\TipoMovimientoEquipamiento;
use App\Enums\TipoVehiculo;
use App\Models\Acople;
use App\Models\ConteoEquipamiento;
use App\Models\DetalleIngreso;
use App\Models\DetalleSalida;
use App\Models\ItemEquipamiento;
use App\Models\MovimientoEquipamiento;
use App\Models\PiezaEquipamiento;
use App\Models\SalidaAlmacen;
use App\Models\Vehiculo;
use App\Models\VencimientoEquipamiento;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * El equipamiento que cada unidad tiene asignado: fajas, extintor, botiquín,
 * conos y herramientas.
 *
 * **La unidad es el conjunto**: el tracto con la carreta que jala hoy (ver
 * `AcoplesDeUnidades`). Lo que debe llevar se le exige al conjunto, esté la
 * cosa en el tracto o en la carreta: hay carros con los dos extintores en el
 * tracto, otros con uno y uno, otros con los dos en la carreta.
 *
 * Por debajo, cada cosa sigue siendo del fierro en el que está. Nada se
 * guarda como contador; lo asignado de un ítem a un fierro sale de:
 *
 * - su **saldo inicial**: lo que ya tenía en su primer levantamiento;
 * - lo que **salió del almacén** con un vale a su nombre (menos lo
 *   devuelto): no se anota otra vez, se lee de los vales;
 * - lo que **llegó o se fue** en un traslado;
 * - menos lo que se dio de **baja**.
 *
 * Por eso, cuando una carreta cambia de tracto se lleva lo suyo sin que
 * nadie traslade nada: la unidad nueva lo suma y la anterior lo deja de
 * tener.
 *
 * Qué se le exige a quién:
 *
 * - a un tracto con carreta, todo, contado entre los dos fierros;
 * - a un tracto sin carreta, lo que suele ir en el tracto;
 * - a una carreta suelta, lo que suele ir en la carreta;
 * - a una carreta acoplada, nada: lo suyo ya cuenta en su unidad.
 *
 * El levantamiento no dice cuánto tiene la unidad: lo comprueba. Si
 * encuentra dañadas, no cuentan para el mínimo hasta que se den de baja; si
 * encuentra menos de lo asignado, queda a la vista como «sin explicar».
 *
 * Lo que va pieza por pieza (extintor, botiquín) además dice cuál es cada
 * una: su código, y el vencimiento es el de la pieza que vence primero.
 *
 * @phpstan-type PiezaDeUnidad array{
 *     id: int,
 *     codigo: string,
 *     descripcion: string|null,
 *     serie: string|null,
 *     vence_el: string|null,
 *     vencido: bool,
 *     por_vencer: bool,
 *     vehiculo_id: int,
 *     en_carreta: bool,
 * }
 * @phpstan-type ParteDeFila array{vehiculo_id: int, asignado: int, con_historial: bool}
 * @phpstan-type FilaEquipamiento array{
 *     id: int,
 *     nombre: string,
 *     articulo_id: int|null,
 *     lleva_vencimiento: bool,
 *     por_pieza: bool,
 *     piezas: list<PiezaDeUnidad>,
 *     sin_codigo: int,
 *     minimo: int|null,
 *     asignado: int,
 *     en_tracto: int,
 *     en_carreta: int,
 *     va_en: string,
 *     partes: array{tracto: ParteDeFila|null, carreta: ParteDeFila|null},
 *     buenas: int|null,
 *     danadas: int|null,
 *     sin_explicar: int,
 *     faltan: int,
 *     con_historial: bool,
 *     vence_el: string|null,
 *     vencido: bool,
 *     por_vencer: bool,
 * }
 * @phpstan-type EstadoUnidadEquipada array{
 *     conteo: array{id: int, fecha: string, conductor_id: int|null, carreta_id: int|null}|null,
 *     carreta_id: int|null,
 *     acoplada: bool,
 *     items: list<FilaEquipamiento>,
 *     faltan: int,
 *     vencidos: int,
 *     estado: EstadoEquipamiento,
 * }
 * @phpstan-type FilaDeFierro array{
 *     vehiculo_id: int,
 *     asignado: int,
 *     con_historial: bool,
 *     contado: bool,
 *     danadas: int,
 *     sin_explicar: int,
 *     piezas: Collection<int, PiezaEquipamiento>,
 *     vence: CarbonInterface|null,
 * }
 * @phpstan-type Fierro array{conteo: ConteoEquipamiento|null, filas: array<int, FilaDeFierro>}
 */
class EquipamientoDeUnidades
{
    /** Con cuántos días de anticipación se avisa un vencimiento. */
    public const AVISO_DIAS = 30;

    /**
     * @return EstadoUnidadEquipada
     */
    public function paraVehiculo(Vehiculo $vehiculo): array
    {
        return $this->paraFlota(collect([$vehiculo]))[$vehiculo->id];
    }

    /**
     * Cuánto tiene asignado ese fierro —no la unidad— de ese ítem: de ahí
     * sale lo que se traslada o se da de baja.
     */
    public function asignado(Vehiculo $vehiculo, ItemEquipamiento $item): int
    {
        return $this->porFierro([$vehiculo->id], ItemEquipamiento::query()->whereKey($item->id)->get())[$vehiculo->id]['filas'][$item->id]['asignado'] ?? 0;
    }

    /**
     * Con un puñado de consultas en total, no por unidad. Un tracto sale
     * como unidad (con lo de la carreta que jala); una carreta, sola.
     *
     * @param  Collection<int, Vehiculo>  $vehiculos
     * @return array<int, EstadoUnidadEquipada>
     */
    public function paraFlota(Collection $vehiculos): array
    {
        $ids = array_values($vehiculos->map(fn (Vehiculo $vehiculo): int => $vehiculo->id)->all());
        $items = ItemEquipamiento::query()->vigentes()->get();

        $acoples = Acople::query()
            ->vigentes()
            ->whereNotNull('carreta_id')
            ->where(fn ($query) => $query->whereIn('tracto_id', $ids)->orWhereIn('carreta_id', $ids))
            ->get(['tracto_id', 'carreta_id']);

        $carretaDe = $acoples->pluck('carreta_id', 'tracto_id');
        $acopladas = $acoples->pluck('carreta_id')->all();

        $fierros = $this->porFierro(array_values(array_unique([...$ids, ...$carretaDe->values()->all()])), $items);
        $resultado = [];

        foreach ($vehiculos as $vehiculo) {
            $esTracto = $vehiculo->tipo === TipoVehiculo::Tracto;
            $carretaId = $esTracto ? $carretaDe->get($vehiculo->id) : null;

            $resultado[$vehiculo->id] = $this->componer(
                $items,
                $esTracto ? $fierros[$vehiculo->id] : null,
                $esTracto ? ($carretaId === null ? null : $fierros[$carretaId]) : $fierros[$vehiculo->id],
                $carretaId,
                ! $esTracto && in_array($vehiculo->id, $acopladas, true),
            );
        }

        return $resultado;
    }

    /**
     * Qué cambió en la unidad desde su último levantamiento sin que nadie
     * la repasara: el conductor (falta entregarle), la carreta (falta
     * revisar la nueva) o los dos. Null si está al día o nunca se levantó.
     *
     * @param  EstadoUnidadEquipada  $estado
     * @return 'ambos'|'carreta'|'conductor'|null
     */
    public function pendiente(array $estado, ?Acople $acople): ?string
    {
        if ($estado['conteo'] === null || $estado['acoplada']) {
            return null;
        }

        $conductor = $acople?->conductor_id !== null && $estado['conteo']['conductor_id'] !== $acople->conductor_id;
        $carreta = $estado['carreta_id'] !== null && $estado['conteo']['carreta_id'] !== $estado['carreta_id'];

        return match (true) {
            $conductor && $carreta => 'ambos',
            $conductor => 'conductor',
            $carreta => 'carreta',
            default => null,
        };
    }

    /**
     * Arma el estado de una unidad con lo de sus fierros: el tracto y la
     * carreta que jala, o uno solo de los dos.
     *
     * @param  Collection<int, ItemEquipamiento>  $items
     * @param  Fierro|null  $tracto
     * @param  Fierro|null  $carreta
     * @return EstadoUnidadEquipada
     */
    private function componer(Collection $items, ?array $tracto, ?array $carreta, ?int $carretaId, bool $acoplada): array
    {
        $hoy = RelojOperativo::fechaDeHoy();
        $limite = $hoy->addDays(self::AVISO_DIAS);
        $conjunto = $tracto !== null && $carreta !== null;
        $hayConteo = ($tracto['conteo'] ?? null) !== null || ($carreta['conteo'] ?? null) !== null;
        $filas = [];

        foreach ($items as $item) {
            $deTracto = $tracto['filas'][$item->id] ?? null;
            $deCarreta = $carreta['filas'][$item->id] ?? null;
            $partes = array_values(array_filter([$deTracto, $deCarreta]));

            $asignado = array_sum(array_column($partes, 'asignado'));
            $contado = in_array(true, array_column($partes, 'contado'), true);
            $leToca = $conjunto || $item->aplica_a->incluye($tracto !== null ? TipoVehiculo::Tracto : TipoVehiculo::Carreta);

            // Lo que no le toca solo se muestra si igual lo tiene.
            if (! $leToca && $asignado === 0 && ! $contado) {
                continue;
            }

            $conHistorial = in_array(true, array_column($partes, 'con_historial'), true);
            $danadas = array_sum(array_column($partes, 'danadas'));
            $buenas = $asignado - $danadas;
            // A la carreta acoplada no se le exige nada: lo suyo cuenta en su unidad.
            $minimo = $leToca && ! $acoplada ? $item->minimo : null;

            $piezas = collect($partes)->flatMap(fn (array $parte): Collection => $parte['piezas'])->sortBy('codigo')->values();
            $vence = collect($partes)->pluck('vence')->filter()->min();

            $filas[] = [
                'id' => $item->id,
                'nombre' => $item->nombre,
                'articulo_id' => $item->articulo_id,
                'lleva_vencimiento' => $item->lleva_vencimiento,
                'por_pieza' => $item->por_pieza,
                'se_recarga' => $item->se_recarga,
                'piezas' => array_values($piezas->map(fn (PiezaEquipamiento $pieza): array => [
                    'id' => $pieza->id,
                    'codigo' => $pieza->codigo,
                    'descripcion' => $pieza->descripcion,
                    'serie' => $pieza->serie,
                    'vence_el' => $pieza->vence_el?->toDateString(),
                    'vencido' => $pieza->vence_el !== null && $pieza->vence_el->lt($hoy),
                    'por_vencer' => $pieza->vence_el !== null && $pieza->vence_el->gte($hoy) && $pieza->vence_el->lte($limite),
                    'vehiculo_id' => (int) $pieza->vehiculo_id,
                    'en_carreta' => $deCarreta !== null && $pieza->vehiculo_id === $deCarreta['vehiculo_id'],
                ])->all()),
                'sin_codigo' => $item->por_pieza ? max(0, $asignado - $piezas->count()) : 0,
                'minimo' => $minimo,
                'asignado' => $asignado,
                'en_tracto' => $deTracto['asignado'] ?? 0,
                'en_carreta' => $deCarreta['asignado'] ?? 0,
                'va_en' => $item->aplica_a === AplicaEquipamiento::Carreta ? 'carreta' : 'tracto',
                'partes' => [
                    'tracto' => $deTracto === null ? null : ['vehiculo_id' => $deTracto['vehiculo_id'], 'asignado' => $deTracto['asignado'], 'con_historial' => $deTracto['con_historial']],
                    'carreta' => $deCarreta === null ? null : ['vehiculo_id' => $deCarreta['vehiculo_id'], 'asignado' => $deCarreta['asignado'], 'con_historial' => $deCarreta['con_historial']],
                ],
                'buenas' => $conHistorial || $hayConteo ? $buenas : null,
                'danadas' => $conHistorial || $hayConteo ? $danadas : null,
                // Lo que el último levantamiento no encontró y nadie explicó.
                'sin_explicar' => array_sum(array_column($partes, 'sin_explicar')),
                'faltan' => $minimo === null || (! $conHistorial && ! $hayConteo) ? 0 : max(0, $minimo - $buenas),
                'con_historial' => $conHistorial,
                'vence_el' => $vence?->toDateString(),
                'vencido' => $vence !== null && $asignado > 0 && $vence->lt($hoy),
                'por_vencer' => $vence !== null && $asignado > 0 && $vence->gte($hoy) && $vence->lte($limite),
            ];
        }

        $faltan = array_sum(array_column($filas, 'faltan'));
        // Lo vencido de la carreta acoplada ya se cuenta en su unidad.
        $vencidos = $acoplada ? 0 : count(array_filter($filas, fn (array $fila): bool => $fila['vencido']));
        $sinNada = ! $hayConteo && array_filter($filas, fn (array $fila): bool => $fila['con_historial']) === [];
        // El de la unidad es el del tracto; el de la carreta sola, el suyo.
        $conteo = ($tracto ?? $carreta)['conteo'] ?? null;

        return [
            'conteo' => $conteo === null ? null : [
                'id' => $conteo->id,
                'fecha' => $conteo->fecha->toDateString(),
                'conductor_id' => $conteo->conductor_id,
                'carreta_id' => $conteo->carreta_id,
            ],
            'carreta_id' => $carretaId,
            'acoplada' => $acoplada,
            'items' => $filas,
            'faltan' => $faltan,
            'vencidos' => $vencidos,
            'estado' => match (true) {
                $sinNada => EstadoEquipamiento::SinContar,
                $faltan > 0 || $vencidos > 0 => EstadoEquipamiento::Falta,
                collect($filas)->whereNotNull('minimo')->isNotEmpty() => EstadoEquipamiento::Completo,
                default => EstadoEquipamiento::Contado,
            },
        ];
    }

    /**
     * Lo que cada fierro tiene de cada ítem, sin mirar con quién anda.
     *
     * @param  list<int>  $ids
     * @param  Collection<int, ItemEquipamiento>  $items
     * @return array<int, Fierro>
     */
    private function porFierro(array $ids, Collection $items): array
    {
        // El último levantamiento que cubrió a cada fierro: el suyo, o el de
        // la unidad en la que iba de carreta.
        $conteos = ConteoEquipamiento::query()
            ->where(fn ($query) => $query->whereIn('vehiculo_id', $ids)->orWhereIn('carreta_id', $ids))
            ->orderByDesc('fecha')
            ->orderByDesc('id')
            ->get();

        $ultimos = [];

        foreach ($ids as $id) {
            $ultimos[$id] = $conteos->first(fn (ConteoEquipamiento $conteo): bool => $conteo->vehiculo_id === $id || $conteo->carreta_id === $id);
        }

        (new EloquentCollection(array_values(array_filter($ultimos))))->unique('id')->load('detalles');

        $movimientos = MovimientoEquipamiento::query()
            ->vigentes()
            ->where(fn ($query) => $query->whereIn('vehiculo_id', $ids)->orWhereIn('vehiculo_destino_id', $ids))
            ->get();

        // Indexados una sola vez: recorrerlos por cada fierro e ítem volvía
        // la portada de Mantenimiento de varios segundos.
        $salenPor = $movimientos->groupBy(fn (MovimientoEquipamiento $movimiento): string => "{$movimiento->vehiculo_id}-{$movimiento->item_equipamiento_id}");
        $lleganPor = $movimientos
            ->filter(fn (MovimientoEquipamiento $movimiento): bool => $movimiento->vehiculo_destino_id !== null && $movimiento->tipo === TipoMovimientoEquipamiento::Traslado)
            ->groupBy(fn (MovimientoEquipamiento $movimiento): string => "{$movimiento->vehiculo_destino_id}-{$movimiento->item_equipamiento_id}");

        $detallesPor = [];

        foreach (array_filter($ultimos) as $conteo) {
            if (isset($detallesPor[$conteo->id])) {
                continue;
            }

            $detallesPor[$conteo->id] = [];

            foreach ($conteo->detalles as $detalle) {
                $detallesPor[$conteo->id]["{$detalle->vehiculo_id}-{$detalle->item_equipamiento_id}"] ??= $detalle;
            }
        }

        $delAlmacen = $this->delAlmacen($ids, $items);

        $vencimientos = VencimientoEquipamiento::query()
            ->whereIn('vehiculo_id', $ids)
            ->get()
            ->keyBy(fn (VencimientoEquipamiento $vencimiento): string => "{$vencimiento->vehiculo_id}-{$vencimiento->item_equipamiento_id}");

        $piezas = PiezaEquipamiento::query()
            ->enUso()
            ->whereIn('vehiculo_id', $ids)
            ->orderBy('codigo')
            ->get()
            ->groupBy(fn (PiezaEquipamiento $pieza): string => "{$pieza->vehiculo_id}-{$pieza->item_equipamiento_id}");

        $resultado = [];

        foreach ($ids as $id) {
            $conteo = $ultimos[$id];
            $filas = [];

            foreach ($items as $item) {
                $salen = $salenPor->get("{$id}-{$item->id}") ?? collect();
                $llegan = $lleganPor->get("{$id}-{$item->id}") ?? collect();
                $vales = $delAlmacen["{$id}-{$item->articulo_id}"] ?? ['cantidad' => 0, 'ultimo' => null];

                $asignado = max(0, (int) $salen->where('tipo', TipoMovimientoEquipamiento::SaldoInicial)->sum('cantidad')
                    + $vales['cantidad']
                    + (int) $llegan->sum('cantidad')
                    - (int) $salen->where('tipo', TipoMovimientoEquipamiento::Traslado)->sum('cantidad')
                    - (int) $salen->where('tipo', TipoMovimientoEquipamiento::Baja)->sum('cantidad')
                    - (int) $salen->where('tipo', TipoMovimientoEquipamiento::Reingreso)->sum('cantidad'));

                $detalle = $conteo === null ? null : ($detallesPor[$conteo->id]["{$id}-{$item->id}"] ?? null);
                $contado = $conteo !== null && $detalle !== null;

                $ultimaBaja = $salen->where('tipo', TipoMovimientoEquipamiento::Baja)->max('created_at');
                $ultimoCambio = collect([$salen->max('created_at'), $llegan->max('created_at'), $vales['ultimo']])->filter()->max();

                $delItem = $item->por_pieza ? ($piezas->get("{$id}-{$item->id}") ?? collect()) : collect();

                $filas[$item->id] = [
                    'vehiculo_id' => $id,
                    'asignado' => $asignado,
                    'con_historial' => $salen->isNotEmpty() || $llegan->isNotEmpty() || $vales['ultimo'] !== null,
                    'contado' => $contado,
                    // Las dañadas que vio el último levantamiento siguen ahí
                    // hasta que se den de baja; después de una baja ya no se sabe.
                    'danadas' => $contado && ($ultimaBaja === null || $conteo->created_at > $ultimaBaja)
                        ? min($detalle->danadas, $asignado)
                        : 0,
                    'sin_explicar' => $contado && ($ultimoCambio === null || $conteo->created_at >= $ultimoCambio)
                        ? max(0, $asignado - $detalle->buenas - $detalle->danadas)
                        : 0,
                    'piezas' => $delItem,
                    // Por pieza, manda la que vence primero; si no, la fecha del fierro.
                    'vence' => match (true) {
                        ! $item->lleva_vencimiento => null,
                        $item->por_pieza => $delItem->pluck('vence_el')->filter()->min(),
                        default => $vencimientos->get("{$id}-{$item->id}")?->vence_el,
                    },
                ];
            }

            $resultado[$id] = ['conteo' => $conteo, 'filas' => $filas];
        }

        return $resultado;
    }

    /**
     * Lo que salió del almacén para cada unidad, por artículo: lo de los
     * vales vigentes menos lo devuelto, y cuándo fue el último vale.
     *
     * @param  list<int>  $vehiculoIds
     * @param  Collection<int, ItemEquipamiento>  $items
     * @return array<string, array{cantidad: int, ultimo: CarbonInterface|null}>
     */
    private function delAlmacen(array $vehiculoIds, Collection $items): array
    {
        $articulos = $items->pluck('articulo_id')->filter()->values()->all();

        if ($articulos === []) {
            return [];
        }

        $lineas = DetalleSalida::query()
            ->whereIn('articulo_id', $articulos)
            ->whereIn('salida_almacen_id', SalidaAlmacen::query()->vigentes()->whereIn('vehiculo_id', $vehiculoIds)->select('id'))
            ->with(['salida', 'devoluciones.ingreso'])
            ->get();

        $resultado = [];

        foreach ($lineas as $linea) {
            $clave = "{$linea->salida->vehiculo_id}-{$linea->articulo_id}";
            $devuelto = (float) $linea->devoluciones
                ->filter(fn (DetalleIngreso $devolucion): bool => ! $devolucion->ingreso->estaAnulado())
                ->sum('cantidad_base');

            $previo = $resultado[$clave] ?? ['cantidad' => 0, 'ultimo' => null];

            $resultado[$clave] = [
                'cantidad' => $previo['cantidad'] + (int) floor((float) $linea->cantidad - $devuelto),
                'ultimo' => collect([$previo['ultimo'], $linea->salida->created_at])->filter()->max(),
            ];
        }

        return $resultado;
    }
}
