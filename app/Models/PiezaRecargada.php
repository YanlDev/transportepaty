<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Una pieza en un envío a recargar: cuándo vencía al irse y con qué
 * vencimiento volvió. Juntas son el historial de recargas de la pieza.
 *
 * @property int $id
 * @property int $recarga_equipamiento_id
 * @property int $pieza_equipamiento_id
 * @property int|null $vehiculo_id La unidad que la tenía, si se recargó sin pasar por el almacén.
 * @property Carbon|null $vencia_el
 * @property Carbon|null $vence_el
 * @property-read RecargaEquipamiento $recarga
 * @property-read PiezaEquipamiento $pieza
 */
#[Fillable(['recarga_equipamiento_id', 'pieza_equipamiento_id', 'vehiculo_id', 'vencia_el', 'vence_el'])]
class PiezaRecargada extends Model
{
    protected $table = 'piezas_recargadas';

    /**
     * @return BelongsTo<RecargaEquipamiento, $this>
     */
    public function recarga(): BelongsTo
    {
        return $this->belongsTo(RecargaEquipamiento::class, 'recarga_equipamiento_id');
    }

    /**
     * @return BelongsTo<PiezaEquipamiento, $this>
     */
    public function pieza(): BelongsTo
    {
        return $this->belongsTo(PiezaEquipamiento::class, 'pieza_equipamiento_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'vencia_el' => 'date',
            'vence_el' => 'date',
        ];
    }
}
