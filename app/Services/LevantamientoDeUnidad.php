<?php

namespace App\Services;

use App\Enums\TipoMovimientoEquipamiento;
use App\Enums\TipoVehiculo;
use App\Models\ConteoEquipamiento;
use App\Models\DetalleConteoEquipamiento;
use App\Models\ItemEquipamiento;
use App\Models\MovimientoEquipamiento;
use App\Models\PiezaEquipamiento;
use App\Models\Vehiculo;
use App\Models\VencimientoEquipamiento;
use Illuminate\Support\Facades\DB;

/**
 * Guarda el levantamiento de una unidad: el tracto con la carreta que jala,
 * de una sola pasada y a nombre del conductor que la recibe.
 *
 * De cada cosa se dice cuántas hay y cuántas de esas van en la carreta. Con
 * eso el levantamiento deja las cuentas de los dos fierros como están en la
 * realidad, sin que nadie registre nada más:
 *
 * - lo que ya figuraba en un fierro y se encontró en el otro **se traslada**
 *   solo (el extintor que pasó del tracto a la carreta);
 * - lo que un fierro tenía antes de que se llevara su cuenta queda como su
 *   **saldo inicial**;
 * - lo que sobra en un fierro que ya tenía cuenta no entra: lo nuevo sale
 *   del almacén con vale.
 *
 * No toca el stock del almacén.
 *
 * @phpstan-import-type FilaEquipamiento from EquipamientoDeUnidades
 *
 * @phpstan-type Hallado array{vehiculo_id: int, buenas: int, danadas: int}
 * @phpstan-type PlanDeItem array{
 *     tracto: Hallado|null,
 *     carreta: Hallado|null,
 *     traslado: array{de: int, a: int, cantidad: int}|null,
 *     iniciales: array<int, int>,
 *     sobra: bool,
 * }
 */
class LevantamientoDeUnidad
{
    public function __construct(
        private readonly EquipamientoDeUnidades $equipamiento,
        private readonly AcoplesDeUnidades $acoples,
        private readonly PiezasDeEquipamiento $piezas,
        private readonly FileUploadService $subidas,
    ) {}

    /**
     * Qué hacer con lo que se contó de un ítem: cuánto queda anotado en cada
     * fierro, qué se traslada entre los dos y qué entra como saldo inicial.
     * `sobra` avisa que se contó más de lo que la unidad puede tener.
     *
     * @param  FilaEquipamiento  $fila
     * @return PlanDeItem
     */
    public function plan(array $fila, int $buenas, int $danadas, int $enCarreta): array
    {
        $tracto = $fila['partes']['tracto'];
        $carreta = $fila['partes']['carreta'];
        $total = $buenas + $danadas;

        // Con un solo fierro no hay qué repartir: todo está en ese.
        $enCarreta = match (true) {
            $carreta === null => 0,
            $tracto === null => $total,
            default => max(0, min($enCarreta, $total)),
        };

        // Las dañadas se anotan en el tracto mientras quepan ahí.
        $buenasEnCarreta = min($enCarreta, $buenas);
        $danadasEnCarreta = $enCarreta - $buenasEnCarreta;

        $hallado = [
            'tracto' => $tracto === null ? null : ['vehiculo_id' => $tracto['vehiculo_id'], 'buenas' => $buenas - $buenasEnCarreta, 'danadas' => $danadas - $danadasEnCarreta],
            'carreta' => $carreta === null ? null : ['vehiculo_id' => $carreta['vehiculo_id'], 'buenas' => $buenasEnCarreta, 'danadas' => $danadasEnCarreta],
        ];

        $asignado = ['tracto' => $tracto['asignado'] ?? 0, 'carreta' => $carreta['asignado'] ?? 0];
        $visto = ['tracto' => $total - $enCarreta, 'carreta' => $enCarreta];
        $traslado = null;

        if ($tracto !== null && $carreta !== null) {
            foreach ([['tracto', 'carreta'], ['carreta', 'tracto']] as [$de, $a]) {
                $cantidad = min(max(0, $asignado[$de] - $visto[$de]), max(0, $visto[$a] - $asignado[$a]));

                if ($cantidad > 0) {
                    $traslado = ['de' => $fila['partes'][$de]['vehiculo_id'], 'a' => $fila['partes'][$a]['vehiculo_id'], 'cantidad' => $cantidad];
                    $asignado[$de] -= $cantidad;
                    $asignado[$a] += $cantidad;
                }
            }
        }

        $iniciales = [];
        $sobra = false;

        foreach (['tracto' => $tracto, 'carreta' => $carreta] as $donde => $parte) {
            if ($parte === null || $visto[$donde] <= $asignado[$donde]) {
                continue;
            }

            if ($parte['con_historial']) {
                $sobra = true;
            } else {
                $iniciales[$parte['vehiculo_id']] = $visto[$donde] - $asignado[$donde];
            }
        }

        return [...$hallado, 'traslado' => $traslado, 'iniciales' => $iniciales, 'sobra' => $sobra];
    }

    /**
     * @param  array<string, mixed>  $datos  lo validado por `StoreConteoEquipamientoRequest`
     * @return array{conteo: ConteoEquipamiento, codigos: list<string>}
     */
    public function registrar(Vehiculo $vehiculo, array $datos, ?int $userId): array
    {
        return DB::transaction(function () use ($vehiculo, $datos, $userId): array {
            $estado = $this->equipamiento->paraVehiculo($vehiculo);
            $filas = collect($estado['items'])->keyBy('id');
            $acople = $vehiculo->tipo === TipoVehiculo::Tracto ? $this->acoples->vigenteDe($vehiculo) : null;
            $anteriores = $this->ultimosConFotos(array_values(array_filter([$vehiculo->id, $estado['carreta_id']])));

            $conteo = ConteoEquipamiento::create([
                'vehiculo_id' => $vehiculo->id,
                'carreta_id' => $estado['carreta_id'],
                'conductor_id' => $acople?->conductor_id,
                // Quien la tenía: el que recibió en el levantamiento anterior.
                'conductor_anterior_id' => $estado['conteo']['conductor_id'] ?? null,
                'acople_id' => $acople?->id,
                'fecha' => $datos['fecha'],
                'observacion' => $datos['observacion'] ?? null,
                'user_id' => $userId,
            ]);

            $vencimientos = [];

            foreach ($datos['items'] as $indice => $item) {
                $fila = $filas[(int) $item['id']];
                $plan = $this->plan($fila, (int) $item['buenas'], (int) $item['danadas'], (int) ($item['en_carreta'] ?? 0));

                $this->anotar($conteo, $fila, $plan, $item, $indice, $anteriores[$fila['id']] ?? null);
                $this->mover($conteo, $fila, $plan, $userId);

                if ($fila['lleva_vencimiento'] && $fila['por_pieza']) {
                    $vencimientos[$fila['id']] = $item['vence_el'] ?? null;
                } elseif ($fila['lleva_vencimiento'] && ($item['vence_el'] ?? null) !== null) {
                    VencimientoEquipamiento::query()->updateOrCreate(
                        ['vehiculo_id' => $vehiculo->id, 'item_equipamiento_id' => $fila['id']],
                        ['vence_el' => $item['vence_el'], 'user_id' => $userId],
                    );
                }
            }

            return ['conteo' => $conteo, 'codigos' => $this->identificarPiezas($vehiculo, $conteo, $vencimientos, $userId)];
        });
    }

    /**
     * El detalle más reciente con fotos de cada ítem, entre los fierros de
     * la unidad: son las fotos que siguen valiendo si la cosa está igual.
     *
     * @param  list<int>  $fierros
     * @return array<int, DetalleConteoEquipamiento> por id de ítem
     */
    public function ultimosConFotos(array $fierros): array
    {
        return DetalleConteoEquipamiento::query()
            ->whereIn('vehiculo_id', $fierros)
            ->whereHas('media')
            ->with(['media', 'conteo:id,fecha'])
            ->orderByDesc('conteo_equipamiento_id')
            ->orderByDesc('id')
            ->get()
            ->unique('item_equipamiento_id')
            ->keyBy('item_equipamiento_id')
            ->all();
    }

    /**
     * Deja escrito lo que se vio de un ítem en cada fierro. La nota y las
     * fotos van en el fierro que tiene más: si la carreta se va, se las
     * lleva. Sin foto nueva, siguen valiendo las anteriores.
     *
     * @param  FilaEquipamiento  $fila
     * @param  PlanDeItem  $plan
     * @param  array<string, mixed>  $item
     */
    private function anotar(ConteoEquipamiento $conteo, array $fila, array $plan, array $item, int $indice, ?DetalleConteoEquipamiento $anterior): void
    {
        $enCarreta = ($plan['carreta']['buenas'] ?? 0) + ($plan['carreta']['danadas'] ?? 0);
        $enTracto = ($plan['tracto']['buenas'] ?? 0) + ($plan['tracto']['danadas'] ?? 0);
        $principal = $plan['tracto'] === null || $enCarreta > $enTracto ? 'carreta' : 'tracto';
        $fotos = $item['fotos'] ?? [];

        foreach (['tracto', 'carreta'] as $donde) {
            $hallado = $plan[$donde];

            if ($hallado === null) {
                continue;
            }

            $esPrincipal = $donde === $principal;

            $detalle = $conteo->detalles()->create([
                'vehiculo_id' => $hallado['vehiculo_id'],
                'item_equipamiento_id' => $fila['id'],
                'buenas' => $hallado['buenas'],
                'danadas' => $hallado['danadas'],
                // Lo que la unidad debía tener y no apareció (sin repetir lo
                // que el levantamiento anterior ya había dado por perdido).
                'faltaron' => $esPrincipal ? max(0, $fila['asignado'] - $fila['sin_explicar'] - $enCarreta - $enTracto) : 0,
                'nota' => $esPrincipal ? ($item['nota'] ?? null) : null,
                'fotos_de_id' => $esPrincipal && $fotos === [] && $enCarreta + $enTracto > 0 ? $anterior?->id : null,
            ]);

            if ($esPrincipal) {
                foreach ($fotos as $numero => $foto) {
                    $this->subidas->guardar($detalle, $foto, 'fotos', "items.{$indice}.fotos.{$numero}");
                }
            }
        }
    }

    /**
     * Pone al día la cuenta de cada fierro: lo que cambió de lugar dentro
     * de la unidad y lo que entra como saldo inicial. Llevan la hora del
     * levantamiento, que es el que los explica.
     *
     * @param  FilaEquipamiento  $fila
     * @param  PlanDeItem  $plan
     */
    private function mover(ConteoEquipamiento $conteo, array $fila, array $plan, ?int $userId): void
    {
        $base = [
            'item_equipamiento_id' => $fila['id'],
            'fecha' => $conteo->fecha->toDateString(),
            'conteo_equipamiento_id' => $conteo->id,
            'user_id' => $userId,
        ];

        if ($plan['traslado'] !== null) {
            ['de' => $de, 'a' => $a, 'cantidad' => $cantidad] = $plan['traslado'];
            $traslado = [...$base, 'vehiculo_id' => $de, 'vehiculo_destino_id' => $a, 'tipo' => TipoMovimientoEquipamiento::Traslado, 'motivo' => 'Se encontró ahí en el levantamiento'];

            // Lo que va por pieza se mueve con su código, de a una.
            $conCodigo = $fila['por_pieza']
                ? PiezaEquipamiento::query()->enUso()->where('vehiculo_id', $de)->where('item_equipamiento_id', $fila['id'])->orderByDesc('codigo')->limit($cantidad)->get()
                : collect();

            foreach ($conCodigo as $pieza) {
                $pieza->update(['vehiculo_id' => $a]);
                $this->movimiento($conteo, [...$traslado, 'cantidad' => 1, 'pieza_equipamiento_id' => $pieza->id]);
            }

            if ($cantidad > $conCodigo->count()) {
                $this->movimiento($conteo, [...$traslado, 'cantidad' => $cantidad - $conCodigo->count()]);
            }
        }

        foreach ($plan['iniciales'] as $vehiculoId => $cantidad) {
            $this->movimiento($conteo, [...$base, 'vehiculo_id' => $vehiculoId, 'tipo' => TipoMovimientoEquipamiento::SaldoInicial, 'cantidad' => $cantidad]);
        }
    }

    /**
     * @param  array<string, mixed>  $datos
     */
    private function movimiento(ConteoEquipamiento $conteo, array $datos): void
    {
        $movimiento = new MovimientoEquipamiento($datos);
        $movimiento->created_at = $conteo->created_at;
        $movimiento->save();
    }

    /**
     * Le pone código a cada pieza que la unidad tiene y todavía no lo
     * lleva, en el fierro en que está, y anota el vencimiento que se leyó
     * cuando la unidad lleva una sola de ese ítem.
     *
     * @param  array<int, string|null>  $vencimientos  por id de ítem
     * @return list<string> los códigos nuevos
     */
    private function identificarPiezas(Vehiculo $vehiculo, ConteoEquipamiento $conteo, array $vencimientos, ?int $userId): array
    {
        $estado = $this->equipamiento->paraVehiculo($vehiculo);
        $fierros = Vehiculo::query()->whereKey(array_filter([$vehiculo->id, $estado['carreta_id']]))->get()->keyBy('id');
        $codigos = [];

        foreach ($estado['items'] as $fila) {
            if (! $fila['por_pieza']) {
                continue;
            }

            $item = ItemEquipamiento::query()->findOrFail($fila['id']);
            $vence = $vencimientos[$fila['id']] ?? null;

            foreach (array_filter($fila['partes']) as $parte) {
                foreach ($this->piezas->identificar($fierros[$parte['vehiculo_id']], $item, $parte['asignado'], $conteo, $vence, $userId) as $nueva) {
                    $codigos[] = $nueva->codigo;
                }
            }

            if ($vence !== null && $fila['asignado'] === 1) {
                PiezaEquipamiento::query()
                    ->enUso()
                    ->whereIn('vehiculo_id', $fierros->keys())
                    ->where('item_equipamiento_id', $item->id)
                    ->update(['vence_el' => $vence]);
            }
        }

        return $codigos;
    }
}
