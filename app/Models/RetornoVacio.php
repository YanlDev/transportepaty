<?php

namespace App\Models;

use App\Enums\ZonaRuta;
use App\Models\Concerns\RegistraHistorial;
use Database\Factories\RetornoVacioFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un retorno vacío que se cobra: la unidad vuelve sin carga porque el cliente
 * la manda a cargar otra vez. No tiene GR, así que se cuelga de la próxima GR
 * de la unidad —la carga que fue a buscar— y se factura aparte del flete,
 * junto con los demás retornos vacíos.
 *
 * Nace en el ticket, al marcar «Regresa vacía»: ahí entra su ruta con los
 * galones y la parada vacía. Mientras no llega esa GR, espera.
 *
 * @property int $id
 * @property int $vuelta_id
 * @property int|null $ruta_vuelta_id La ruta que sumó al ticket (su combustible).
 * @property int $tracto_id
 * @property ZonaRuta $zona_origen
 * @property ZonaRuta $zona_destino Donde va a cargar: de ahí sale la GR de la que se cuelga.
 * @property Carbon $fecha El día que liberaron la unidad sin carga.
 * @property string|null $nota
 * @property list<int>|null $paradas_creadas Las paradas que sumó al ticket.
 * @property int|null $viaje_id La GR de la que cuelga.
 * @property Carbon|null $colgado_at
 * @property int|null $factura_id
 * @property int|null $user_id
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read Vuelta $vuelta
 * @property-read RutaVuelta|null $rutaVuelta
 * @property-read Vehiculo $tracto
 * @property-read Viaje|null $viaje
 * @property-read Factura|null $factura
 * @property-read User|null $usuario
 */
#[Fillable([
    'vuelta_id', 'ruta_vuelta_id', 'tracto_id', 'zona_origen', 'zona_destino', 'fecha', 'nota',
    'paradas_creadas', 'viaje_id', 'colgado_at', 'factura_id', 'user_id',
])]
class RetornoVacio extends Model
{
    /** @use HasFactory<RetornoVacioFactory> */
    use HasFactory, RegistraHistorial;

    protected $table = 'retornos_vacios';

    public function etiquetaHistorial(): ?string
    {
        return 'Retorno vacío '.$this->trayecto().' · '.Vuelta::query()->whereKey($this->vuelta_id)->value('codigo');
    }

    /**
     * «Pisco → Mina San Rafael», «Callao → Pisco». De la zona de Lima se
     * regresa vacío desde el puerto, así que se dice Callao.
     */
    public function trayecto(): string
    {
        $origen = $this->zona_origen === ZonaRuta::Lima ? 'Callao' : $this->zona_origen->label();

        return $origen.' → '.$this->zona_destino->label();
    }

    /**
     * Las zonas de donde puede salir la GR que paga este retorno. Si vuelve
     * vacía a Juliaca, la carga igual sale de la mina: de Juliaca sube.
     *
     * @return list<ZonaRuta>
     */
    public function zonasDeCarga(): array
    {
        return self::zonasQueCarganPara($this->zona_destino);
    }

    /**
     * @return list<ZonaRuta>
     */
    public static function zonasQueCarganPara(ZonaRuta $destino): array
    {
        return $destino === ZonaRuta::Juliaca ? [ZonaRuta::Juliaca, ZonaRuta::Mina] : [$destino];
    }

    /**
     * Los destinos de retorno que se pagan con una GR que sale de esta zona:
     * la de la mina paga el vacío a la mina y el vacío a Juliaca.
     *
     * @return list<string>
     */
    public static function destinosPagadosDesde(ZonaRuta $origen): array
    {
        return collect(ZonaRuta::cases())
            ->filter(fn (ZonaRuta $destino): bool => in_array($origen, self::zonasQueCarganPara($destino), true))
            ->map(fn (ZonaRuta $destino): string => $destino->value)
            ->values()
            ->all();
    }

    public function estaColgado(): bool
    {
        return $this->viaje_id !== null;
    }

    /**
     * Facturado solo con una factura vigente: la anulada no cuenta (la
     * relación ya la deja fuera).
     */
    public function estaFacturado(): bool
    {
        return $this->factura !== null;
    }

    /**
     * Los que todavía esperan la GR de la que colgarse.
     *
     * @param  Builder<RetornoVacio>  $query
     */
    public function scopeEsperandoGuia(Builder $query): void
    {
        $query->whereNull('viaje_id');
    }

    /**
     * @param  Builder<RetornoVacio>  $query
     */
    public function scopePorFacturar(Builder $query): void
    {
        $query->whereDoesntHave('factura');
    }

    /**
     * @return BelongsTo<Vuelta, $this>
     */
    public function vuelta(): BelongsTo
    {
        return $this->belongsTo(Vuelta::class);
    }

    /**
     * @return BelongsTo<RutaVuelta, $this>
     */
    public function rutaVuelta(): BelongsTo
    {
        return $this->belongsTo(RutaVuelta::class);
    }

    /**
     * @return BelongsTo<Vehiculo, $this>
     */
    public function tracto(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class, 'tracto_id');
    }

    /**
     * @return BelongsTo<Viaje, $this>
     */
    public function viaje(): BelongsTo
    {
        return $this->belongsTo(Viaje::class);
    }

    /**
     * @return BelongsTo<Factura, $this>
     */
    public function factura(): BelongsTo
    {
        return $this->belongsTo(Factura::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'zona_origen' => ZonaRuta::class,
            'zona_destino' => ZonaRuta::class,
            'fecha' => 'date',
            'paradas_creadas' => 'array',
            'colgado_at' => 'datetime',
        ];
    }
}
