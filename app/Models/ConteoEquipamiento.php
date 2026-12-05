<?php

namespace App\Models;

use App\Models\Concerns\RegistraHistorial;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Un levantamiento del equipamiento de una unidad en base: el tracto con la
 * carreta que jalaba ese día, a nombre del conductor que la recibió. El de
 * una carreta suelta es solo de ella.
 *
 * @property int $id
 * @property int $vehiculo_id El tracto de la unidad, o la carreta suelta.
 * @property int|null $carreta_id La carreta que la unidad jalaba ese día.
 * @property int|null $conductor_id Quien la recibió.
 * @property int|null $acople_id
 * @property Carbon|null $created_at
 * @property-read Conductor|null $conductor
 * @property-read Vehiculo|null $carreta
 * @property Carbon $fecha
 * @property string|null $observacion
 * @property int|null $user_id
 * @property-read Collection<int, DetalleConteoEquipamiento> $detalles
 * @property-read User|null $user
 */
#[Fillable(['vehiculo_id', 'carreta_id', 'conductor_id', 'acople_id', 'fecha', 'observacion', 'user_id'])]
class ConteoEquipamiento extends Model
{
    use RegistraHistorial;

    protected $table = 'conteos_equipamiento';

    /**
     * @return HasMany<DetalleConteoEquipamiento, $this>
     */
    public function detalles(): HasMany
    {
        return $this->hasMany(DetalleConteoEquipamiento::class)->orderBy('id');
    }

    /**
     * @return BelongsTo<Conductor, $this>
     */
    public function conductor(): BelongsTo
    {
        return $this->belongsTo(Conductor::class);
    }

    /**
     * @return BelongsTo<Vehiculo, $this>
     */
    public function carreta(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class, 'carreta_id')->withTrashed();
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
            'fecha' => 'date',
        ];
    }
}
