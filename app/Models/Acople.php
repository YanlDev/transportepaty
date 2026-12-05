<?php

namespace App\Models;

use App\Models\Concerns\RegistraHistorial;
use Carbon\CarbonInterface;
use Database\Factories\AcopleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * La unidad como conjunto: con qué carreta y con qué conductor anda un
 * tracto, desde cuándo y hasta cuándo. Sin `hasta` es el que rige hoy.
 *
 * No se edita: cambiar la carreta o el conductor lo cierra y abre otro (ver
 * `AcoplesDeUnidades`), y así queda quién anduvo con qué y en qué fechas.
 *
 * @property int $id
 * @property int $tracto_id
 * @property int|null $carreta_id
 * @property int|null $conductor_id
 * @property CarbonInterface $desde
 * @property CarbonInterface|null $hasta
 * @property string|null $nota
 * @property int|null $user_id
 * @property-read Vehiculo $tracto
 * @property-read Vehiculo|null $carreta
 * @property-read Conductor|null $conductor
 * @property-read User|null $user
 */
#[Fillable(['tracto_id', 'carreta_id', 'conductor_id', 'desde', 'hasta', 'nota', 'user_id'])]
class Acople extends Model
{
    /** @use HasFactory<AcopleFactory> */
    use HasFactory, RegistraHistorial;

    protected $table = 'acoples';

    /**
     * @return BelongsTo<Vehiculo, $this>
     */
    public function tracto(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class, 'tracto_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Vehiculo, $this>
     */
    public function carreta(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class, 'carreta_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Conductor, $this>
     */
    public function conductor(): BelongsTo
    {
        return $this->belongsTo(Conductor::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Los que rigen hoy.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeVigentes(Builder $query): void
    {
        $query->whereNull('hasta');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'desde' => 'date',
            'hasta' => 'date',
        ];
    }
}
