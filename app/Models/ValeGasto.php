<?php

namespace App\Models;

use App\Enums\AreaGasto;
use App\Enums\EstadoValeCompra;
use App\Enums\MedioPago;
use App\Models\Concerns\RegistraHistorial;
use App\Models\Concerns\SeAnula;
use Database\Factories\ValeGastoFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * Un vale de gasto: un área pide plata para algo que no pasa por el almacén,
 * gerencia lo aprueba (o lo rechaza) y recién entonces se gasta. Dice qué
 * área pide, en qué categoría cae y para qué es, que es lo que después
 * permite ver los egresos de la empresa por área.
 *
 * No se borra: se anula con su motivo.
 *
 * @property int $id
 * @property EstadoValeCompra $estado
 * @property AreaGasto $area
 * @property int $categoria_gasto_id
 * @property string $concepto Qué se va a pagar.
 * @property string $motivo Para qué.
 * @property string $monto En soles.
 * @property string $beneficiario A quién se le paga.
 * @property int|null $proveedor_id El proveedor que factura, si se dio su RUC.
 * @property int|null $solicitado_por
 * @property int|null $aprobado_por
 * @property Carbon|null $aprobado_at
 * @property int|null $rechazado_por
 * @property Carbon|null $rechazado_at
 * @property string|null $motivo_rechazo
 * @property Carbon|null $anulado_at
 * @property int|null $anulado_por
 * @property string|null $motivo_anulacion
 * @property Carbon|null $created_at
 * @property-read CategoriaGasto $categoria
 * @property-read Proveedor|null $proveedor
 * @property-read Collection<int, Vehiculo> $vehiculos Las unidades del gasto; vacío si no es de una unidad.
 * @property-read Collection<int, Conductor> $conductores Los conductores del gasto.
 * @property-read User|null $solicitante
 * @property-read User|null $aprobador
 * @property-read User|null $rebajadoPor
 * @property string|null $monto_cotizado Lo cotizado antes de la rebaja acordada; null si no hubo.
 * @property string|null $motivo_rebaja
 * @property int|null $rebajado_por
 * @property Carbon|null $rebajado_at
 * @property-read User|null $rechazadoPor
 */
#[Fillable([
    'estado', 'area', 'categoria_gasto_id', 'concepto', 'motivo', 'monto', 'beneficiario', 'proveedor_id',
    'solicitado_por', 'aprobado_por', 'aprobado_at', 'rechazado_por', 'rechazado_at', 'motivo_rechazo',
    'anulado_at', 'anulado_por', 'motivo_anulacion',
    'fecha_pago', 'medio_pago', 'numero_operacion', 'pagado_at', 'pagado_por',
    'monto_cotizado', 'motivo_rebaja', 'rebajado_por', 'rebajado_at',
])]
class ValeGasto extends Model implements HasMedia
{
    /** @use HasFactory<ValeGastoFactory> */
    use HasFactory, RegistraHistorial, SeAnula;

    use InteractsWithMedia;

    protected $table = 'vales_gasto';

    public function numero(): string
    {
        return sprintf('VG-%06d', $this->id);
    }

    /**
     * Cómo se lee el estado: anulado manda sobre lo demás.
     */
    public function situacion(): string
    {
        return match (true) {
            $this->estaAnulado() => 'Anulado',
            $this->estaPagado() => 'Pagado',
            $this->estado === EstadoValeCompra::Aprobado => 'Aprobado · por pagar',
            default => $this->estado->label(),
        };
    }

    /**
     * Si ya se anotó su pago: con eso el vale queda cerrado.
     */
    public function estaPagado(): bool
    {
        return $this->pagado_at !== null;
    }

    /**
     * Los aprobados que todavía no se pagaron.
     *
     * @param  Builder<self>  $query
     */
    public function scopePorPagar(Builder $query): void
    {
        $query->vigentes()->where('estado', EstadoValeCompra::Aprobado)->whereNull('pagado_at');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function pagadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pagado_por');
    }

    /**
     * El proveedor al que se le paga, cuando se dio su RUC. Sin él, el vale
     * solo dice a quién con `beneficiario`.
     *
     * @return BelongsTo<Proveedor, $this>
     */
    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class);
    }

    /**
     * @return BelongsTo<CategoriaGasto, $this>
     */
    public function categoria(): BelongsTo
    {
        return $this->belongsTo(CategoriaGasto::class, 'categoria_gasto_id');
    }

    /**
     * Las unidades del gasto: tractos y carretas, las que hagan falta.
     *
     * @return BelongsToMany<Vehiculo, $this>
     */
    public function vehiculos(): BelongsToMany
    {
        return $this->belongsToMany(Vehiculo::class, 'vale_gasto_vehiculo')->withTrashed()->orderBy('tipo', 'desc')->orderBy('placa');
    }

    /**
     * Los conductores del gasto.
     *
     * @return BelongsToMany<Conductor, $this>
     */
    public function conductores(): BelongsToMany
    {
        return $this->belongsToMany(Conductor::class, 'conductor_vale_gasto')->orderBy('apellidos')->orderBy('nombres');
    }

    /**
     * Para qué es el gasto, cada cosa en su renglón: «Tracto VEP-897»,
     * «Carreta BCX-988», «Conductor Juan Pérez». Vacío si es general del área.
     *
     * @return list<string>
     */
    public function destinos(): array
    {
        return [
            ...$this->vehiculos->map(fn (Vehiculo $vehiculo): string => "{$vehiculo->tipo->label()} {$vehiculo->placa}")->all(),
            ...$this->conductores->map(fn (Conductor $conductor): string => "Conductor {$conductor->nombre_completo}")->all(),
        ];
    }

    /**
     * Lo mismo en una línea, o null si es general del área.
     */
    public function para(): ?string
    {
        return $this->destinos() === [] ? null : implode(', ', $this->destinos());
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function solicitante(): BelongsTo
    {
        return $this->belongsTo(User::class, 'solicitado_por');
    }

    /**
     * Quien anotó la rebaja acordada con el proveedor.
     *
     * @return BelongsTo<User, $this>
     */
    public function rebajadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rebajado_por');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function aprobador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aprobado_por');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function rechazadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rechazado_por');
    }

    /**
     * El sustento (una cotización, una foto), en el disco privado: solo se
     * abre con sesión y permiso.
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('sustento')
            ->useDisk('local')
            ->acceptsMimeTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp']);

        // El voucher del pago: uno solo, el que se subió al anotarlo.
        $this->addMediaCollection('voucher')
            ->useDisk('local')
            ->singleFile()
            ->acceptsMimeTypes(['application/pdf', 'image/jpeg', 'image/png', 'image/webp']);
    }

    public function etiquetaHistorial(): ?string
    {
        return $this->numero();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'estado' => EstadoValeCompra::class,
            'area' => AreaGasto::class,
            'monto' => 'decimal:2',
            'monto_cotizado' => 'decimal:2',
            'rebajado_at' => 'datetime',
            'aprobado_at' => 'datetime',
            'rechazado_at' => 'datetime',
            'anulado_at' => 'datetime',
            'fecha_pago' => 'date',
            'medio_pago' => MedioPago::class,
            'pagado_at' => 'datetime',
        ];
    }
}
