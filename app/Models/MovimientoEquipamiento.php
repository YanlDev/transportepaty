<?php

namespace App\Models;

use App\Enums\TipoMovimientoEquipamiento;
use App\Models\Concerns\RegistraHistorial;
use App\Models\Concerns\SeAnula;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un cambio en el equipamiento de una unidad que no es una entrega del
 * almacén: su saldo inicial, un traslado a otra unidad, una baja o lo que
 * devuelve al almacén. No se borra: se anula.
 *
 * @property int $id
 * @property int $vehiculo_id
 * @property int $item_equipamiento_id
 * @property int|null $pieza_equipamiento_id La pieza que se movió, si el ítem va por pieza.
 * @property TipoMovimientoEquipamiento $tipo
 * @property int $cantidad
 * @property Carbon $fecha
 * @property int|null $vehiculo_destino_id
 * @property int|null $conteo_equipamiento_id
 * @property int|null $ingreso_almacen_id El ingreso con que el almacén recibió lo devuelto.
 * @property string|null $motivo
 * @property int|null $user_id
 * @property Carbon|null $anulado_at
 * @property Carbon|null $created_at
 * @property-read ItemEquipamiento $item
 * @property-read PiezaEquipamiento|null $pieza
 * @property-read Vehiculo $vehiculo
 * @property-read Vehiculo|null $destino
 * @property-read User|null $user
 * @property-read IngresoAlmacen|null $ingreso
 */
#[Fillable([
    'vehiculo_id', 'item_equipamiento_id', 'pieza_equipamiento_id', 'tipo', 'cantidad', 'fecha', 'vehiculo_destino_id',
    'conteo_equipamiento_id', 'ingreso_almacen_id', 'motivo', 'user_id', 'anulado_at', 'anulado_por', 'motivo_anulacion',
])]
class MovimientoEquipamiento extends Model
{
    use RegistraHistorial, SeAnula;

    protected $table = 'movimientos_equipamiento';

    /**
     * @return BelongsTo<ItemEquipamiento, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(ItemEquipamiento::class, 'item_equipamiento_id');
    }

    /**
     * @return BelongsTo<PiezaEquipamiento, $this>
     */
    public function pieza(): BelongsTo
    {
        return $this->belongsTo(PiezaEquipamiento::class, 'pieza_equipamiento_id');
    }

    /**
     * @return BelongsTo<Vehiculo, $this>
     */
    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Vehiculo, $this>
     */
    public function destino(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class, 'vehiculo_destino_id')->withTrashed();
    }

    /**
     * @return BelongsTo<IngresoAlmacen, $this>
     */
    public function ingreso(): BelongsTo
    {
        return $this->belongsTo(IngresoAlmacen::class, 'ingreso_almacen_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tipo' => TipoMovimientoEquipamiento::class,
            'cantidad' => 'integer',
            'fecha' => 'date:Y-m-d',
            'anulado_at' => 'datetime',
        ];
    }
}
