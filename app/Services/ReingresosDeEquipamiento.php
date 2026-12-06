<?php

namespace App\Services;

use App\Enums\EstadoPiezaEnAlmacen;
use App\Enums\TipoIngreso;
use App\Enums\TipoMovimientoAlmacen;
use App\Enums\TipoMovimientoEquipamiento;
use App\Models\IngresoAlmacen;
use App\Models\ItemEquipamiento;
use App\Models\MovimientoAlmacen;
use App\Models\MovimientoEquipamiento;
use App\Models\PiezaEquipamiento;
use App\Models\Vehiculo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * El equipamiento que una unidad devuelve al almacén porque todavía sirve:
 * la «segunda mano». Sale de lo que la unidad tiene y entra al stock del
 * mismo artículo, para que el almacén sepa que lo tiene antes de comprar
 * otro.
 *
 * Entra sin costo: ya se pagó cuando se compró (o nunca pasó por el
 * almacén, si la unidad lo tenía desde su primer levantamiento). Lo que ya
 * no sirve no vuelve: se da de baja.
 *
 * La pieza con código lo conserva: queda «en almacén» —sin unidad y sin
 * baja— hasta que se le entregue a otra. El extintor vencido también
 * vuelve, pero «por recargar»: no se entrega hasta que lo recarguen.
 *
 * @phpstan-type PiezaEnAlmacen array{id: int, codigo: string, item_id: int, item: string, descripcion: string|null, vence_el: string|null, vino_de: string|null}
 */
class ReingresosDeEquipamiento
{
    public function __construct(
        private readonly Kardex $kardex,
        private readonly ArticulosDeEquipamiento $articulos,
    ) {}

    /**
     * @param  array{item_equipamiento_id: int, cantidad: int, fecha: string, pieza_equipamiento_id?: int|null, motivo?: string|null, para_recargar?: bool|null}  $datos
     */
    public function registrar(Vehiculo $vehiculo, array $datos, ?int $userId): MovimientoEquipamiento
    {
        return DB::transaction(function () use ($vehiculo, $datos, $userId): MovimientoEquipamiento {
            $item = ItemEquipamiento::query()->findOrFail($datos['item_equipamiento_id']);

            // El ítem que todavía no tiene artículo de almacén lo recibe acá.
            if ($item->articulo_id === null) {
                $this->articulos->asegurar();
                $item->refresh();
            }

            $pieza = PiezaEquipamiento::query()
                ->enUso()
                ->where('vehiculo_id', $vehiculo->id)
                ->where('item_equipamiento_id', $item->id)
                ->whereKey($datos['pieza_equipamiento_id'] ?? null)
                ->first();

            $ingreso = IngresoAlmacen::create([
                'tipo' => TipoIngreso::Reingreso,
                'fecha' => $datos['fecha'],
                'vehiculo_id' => $vehiculo->id,
                'observacion' => $datos['motivo'] ?? null,
                'user_id' => $userId,
            ]);

            $ingreso->detalles()->create([
                'articulo_id' => $item->articulo_id,
                'cantidad' => $datos['cantidad'],
                'factor' => 1,
                'cantidad_base' => $datos['cantidad'],
                'costo_unitario' => 0,
                'costo_total' => 0,
            ]);

            $this->kardex->registrarIngreso($ingreso, $userId);

            // La pieza conserva su código: queda en el almacén, sin unidad.
            // La que va a recarga no se puede entregar hasta que vuelva.
            $pieza?->update([
                'vehiculo_id' => null,
                'en_almacen' => ($datos['para_recargar'] ?? false) && $item->se_recarga
                    ? EstadoPiezaEnAlmacen::PorRecargar
                    : EstadoPiezaEnAlmacen::Lista,
            ]);

            return MovimientoEquipamiento::create([
                'vehiculo_id' => $vehiculo->id,
                'item_equipamiento_id' => $item->id,
                'pieza_equipamiento_id' => $pieza?->id,
                'tipo' => TipoMovimientoEquipamiento::Reingreso,
                'cantidad' => $datos['cantidad'],
                'fecha' => $datos['fecha'],
                'ingreso_almacen_id' => $ingreso->id,
                'motivo' => $datos['motivo'] ?? null,
                'user_id' => $userId,
            ])->load('item');
        });
    }

    /**
     * Deshace el reingreso: sale del stock y vuelve a la unidad. Si el
     * almacén ya entregó lo que recibió, el kardex lo rechaza; si la pieza
     * ya está en otra unidad, también.
     */
    public function anular(MovimientoEquipamiento $movimiento, ?int $userId, string $motivo): void
    {
        $pieza = $movimiento->pieza;

        if ($pieza !== null && ($pieza->vehiculo_id !== null || $pieza->baja_at !== null)) {
            throw ValidationException::withMessages([
                'motivo' => "{$pieza->codigo} ya se entregó a otra unidad o se dio de baja: no se puede deshacer la devolución.",
            ]);
        }

        if ($pieza?->en_almacen === EstadoPiezaEnAlmacen::EnRecarga) {
            throw ValidationException::withMessages([
                'motivo' => "{$pieza->codigo} está en recarga: recíbelo primero.",
            ]);
        }

        $ingreso = $movimiento->ingreso;

        if ($ingreso !== null) {
            PeriodoAlmacen::exigirAbierto($ingreso->fecha);
        }

        DB::transaction(function () use ($movimiento, $ingreso, $pieza, $userId, $motivo): void {
            $anulacion = ['anulado_at' => now(), 'anulado_por' => $userId, 'motivo_anulacion' => $motivo];

            $movimiento->update($anulacion);

            if ($ingreso !== null && ! $ingreso->estaAnulado()) {
                $ingreso->update($anulacion);
                $this->kardex->anular($ingreso);
            }

            $pieza?->update(['vehiculo_id' => $movimiento->vehiculo_id, 'en_almacen' => null]);
        });
    }

    /**
     * El reingreso que dejó ese ingreso en el almacén, si sigue vigente.
     */
    public function delIngreso(IngresoAlmacen $ingreso): ?MovimientoEquipamiento
    {
        return MovimientoEquipamiento::query()
            ->vigentes()
            ->where('tipo', TipoMovimientoEquipamiento::Reingreso)
            ->where('ingreso_almacen_id', $ingreso->id)
            ->first();
    }

    /**
     * Las piezas con código que están en el almacén en ese estado, por id de
     * ítem. Por defecto las listas: las que se pueden entregar a una unidad.
     *
     * @return array<int, list<PiezaEnAlmacen>>
     */
    public function piezasEnAlmacen(EstadoPiezaEnAlmacen $estado = EstadoPiezaEnAlmacen::Lista): array
    {
        $piezas = PiezaEquipamiento::query()
            ->enAlmacen()
            ->where('en_almacen', $estado)
            ->with('item:id,nombre')
            ->orderBy('codigo')
            ->get();

        if ($piezas->isEmpty()) {
            return [];
        }

        // De qué unidad volvió cada una: su último reingreso vigente.
        $origen = MovimientoEquipamiento::query()
            ->vigentes()
            ->where('tipo', TipoMovimientoEquipamiento::Reingreso)
            ->whereIn('pieza_equipamiento_id', $piezas->modelKeys())
            ->with('vehiculo:id,placa')
            ->orderBy('id')
            ->get()
            ->keyBy('pieza_equipamiento_id');

        return $piezas
            ->groupBy('item_equipamiento_id')
            ->map(fn (Collection $delItem): array => array_values($delItem->map(fn (PiezaEquipamiento $pieza): array => [
                'id' => $pieza->id,
                'codigo' => $pieza->codigo,
                'item_id' => $pieza->item_equipamiento_id,
                'item' => $pieza->item->nombre,
                'descripcion' => $pieza->descripcion,
                'vence_el' => $pieza->vence_el?->toDateString(),
                'vino_de' => $origen->get($pieza->id)?->vehiculo->placa,
            ])->all()))
            ->all();
    }

    /**
     * Cuánto del stock de cada artículo es de segunda mano: lo que
     * devolvieron las unidades y todavía no volvió a salir. Lo usado sale
     * primero, así que cada salida posterior lo descuenta.
     *
     * @param  list<int>|null  $articuloIds  null = todos los que alguna vez tuvieron un reingreso
     * @return array<int, float> por id de artículo; los que no tienen nada usado no aparecen
     */
    public function segundaMano(?array $articuloIds = null): array
    {
        $conReingreso = MovimientoAlmacen::query()
            ->where('tipo', TipoMovimientoAlmacen::Reingreso)
            ->when($articuloIds !== null, fn ($query) => $query->whereIn('articulo_id', $articuloIds))
            ->distinct()
            ->pluck('articulo_id');

        if ($conReingreso->isEmpty()) {
            return [];
        }

        $usado = [];

        MovimientoAlmacen::query()
            ->whereIn('articulo_id', $conReingreso)
            ->orderBy('fecha')
            ->orderBy('id')
            ->get(['articulo_id', 'tipo', 'entrada', 'salida', 'saldo_cantidad'])
            ->each(function (MovimientoAlmacen $movimiento) use (&$usado): void {
                $antes = $usado[$movimiento->articulo_id] ?? 0.0;

                $ahora = match (true) {
                    $movimiento->tipo === TipoMovimientoAlmacen::Reingreso => $antes + (float) $movimiento->entrada,
                    $movimiento->tipo->esEntrada() => $antes,
                    default => max(0.0, $antes - (float) $movimiento->salida),
                };

                // Nunca más de lo que hay.
                $usado[$movimiento->articulo_id] = min($ahora, (float) $movimiento->saldo_cantidad);
            });

        return array_filter($usado, fn (float $cantidad): bool => $cantidad > 0);
    }
}
