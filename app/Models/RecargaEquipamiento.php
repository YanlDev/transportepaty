<?php

namespace App\Models;

use App\Models\Concerns\RegistraHistorial;
use Database\Factories\RecargaEquipamientoFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Un envío a recargar: los extintores que se le llevaron a un proveedor un
 * día. Mientras no vuelven están «en recarga»; al recibirlos cada uno queda
 * con su vencimiento nuevo, listo para entregar. El gasto se pide con un
 * vale de gasto, como cualquier otro servicio.
 *
 * @property int $id
 * @property string $proveedor
 * @property Carbon $enviado_el
 * @property Carbon|null $recibido_el
 * @property string|null $costo
 * @property int|null $vale_gasto_id
 * @property string|null $observacion
 * @property int|null $user_id
 * @property int|null $recibido_por
 * @property Carbon|null $created_at
 * @property-read Collection<int, PiezaRecargada> $piezas
 * @property-read ValeGasto|null $vale
 * @property-read User|null $user
 */
#[Fillable(['proveedor', 'enviado_el', 'recibido_el', 'costo', 'vale_gasto_id', 'observacion', 'user_id', 'recibido_por'])]
class RecargaEquipamiento extends Model
{
    /** @use HasFactory<RecargaEquipamientoFactory> */
    use HasFactory, RegistraHistorial;

    protected $table = 'recargas_equipamiento';

    /**
     * «RE-000012»: el número del envío.
     */
    public function numero(): string
    {
        return sprintf('RE-%06d', $this->id);
    }

    public function estaRecibida(): bool
    {
        return $this->recibido_el !== null;
    }

    /**
     * @return HasMany<PiezaRecargada, $this>
     */
    public function piezas(): HasMany
    {
        return $this->hasMany(PiezaRecargada::class);
    }

    /**
     * @return BelongsTo<ValeGasto, $this>
     */
    public function vale(): BelongsTo
    {
        return $this->belongsTo(ValeGasto::class, 'vale_gasto_id');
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
            'enviado_el' => 'date',
            'recibido_el' => 'date',
            'costo' => 'decimal:2',
        ];
    }
}
