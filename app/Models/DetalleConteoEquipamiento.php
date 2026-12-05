<?php

namespace App\Models;

use App\Models\Concerns\RegistraHistorial;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * Cuántas buenas y cuántas dañadas de un ítem en un conteo, con la nota y
 * las fotos de lo que se vio.
 *
 * @property int $id
 * @property int $conteo_equipamiento_id
 * @property int|null $vehiculo_id En cuál de los fierros de la unidad está: el tracto o la carreta.
 * @property int $item_equipamiento_id
 * @property int $buenas
 * @property int $danadas
 * @property int $faltaron Cuántas debía tener la unidad y no se encontraron ese día.
 * @property string|null $nota
 * @property int|null $fotos_de_id El detalle cuyas fotos siguen valiendo: estaba igual.
 * @property-read ItemEquipamiento $item
 * @property-read DetalleConteoEquipamiento|null $fotosDe
 * @property-read ConteoEquipamiento $conteo
 */
#[Fillable(['conteo_equipamiento_id', 'vehiculo_id', 'item_equipamiento_id', 'buenas', 'danadas', 'faltaron', 'nota', 'fotos_de_id'])]
class DetalleConteoEquipamiento extends Model implements HasMedia
{
    use InteractsWithMedia, RegistraHistorial;

    /** Cuántas fotos admite un ítem en un levantamiento. */
    public const MAXIMO_FOTOS = 3;

    protected $table = 'detalles_conteo_equipamiento';

    /**
     * @return BelongsTo<ItemEquipamiento, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(ItemEquipamiento::class, 'item_equipamiento_id');
    }

    /**
     * @return BelongsTo<ConteoEquipamiento, $this>
     */
    public function conteo(): BelongsTo
    {
        return $this->belongsTo(ConteoEquipamiento::class, 'conteo_equipamiento_id');
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function fotosDe(): BelongsTo
    {
        return $this->belongsTo(self::class, 'fotos_de_id');
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('fotos')
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp']);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'buenas' => 'integer',
            'danadas' => 'integer',
            'faltaron' => 'integer',
        ];
    }
}
