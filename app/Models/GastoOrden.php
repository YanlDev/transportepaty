<?php

namespace App\Models;

use Database\Factories\GastoOrdenFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * Un gasto o servicio de la orden que no pasó por el almacén: lo pagado en
 * ruta o una urgencia sin pedido de servicio. Es la contingencia; lo normal
 * es el pedido de servicio ligado a la orden.
 *
 * Solo documenta el trabajo: no toca stock, kardex, pedidos ni el costo de
 * la orden. En el informe sale aparte, como registro manual, con la foto de
 * su comprobante.
 *
 * @property int $id
 * @property int $orden_trabajo_id
 * @property string $descripcion
 * @property string|null $proveedor
 * @property string|null $numero_comprobante
 * @property string|null $monto En soles.
 * @property Carbon|null $fecha Cuándo se pagó, con su hora.
 * @property int|null $user_id
 * @property-read OrdenTrabajo $orden
 * @property-read User|null $user
 */
#[Fillable(['orden_trabajo_id', 'descripcion', 'proveedor', 'numero_comprobante', 'monto', 'fecha', 'user_id'])]
class GastoOrden extends Model implements HasMedia
{
    /** @use HasFactory<GastoOrdenFactory> */
    use HasFactory, InteractsWithMedia;

    protected $table = 'gastos_orden_trabajo';

    /** Cuántas fotos o PDF de comprobante admite un gasto. */
    public const MAXIMO_COMPROBANTES = 4;

    /**
     * @return BelongsTo<OrdenTrabajo, $this>
     */
    public function orden(): BelongsTo
    {
        return $this->belongsTo(OrdenTrabajo::class, 'orden_trabajo_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('comprobantes')
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp', 'application/pdf']);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'monto' => 'decimal:2',
            'fecha' => 'datetime',
        ];
    }
}
