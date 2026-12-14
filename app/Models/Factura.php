<?php

namespace App\Models;

use App\Enums\EstadoCobranza;
use App\Enums\Moneda;
use App\Models\Concerns\RegistraHistorial;
use App\Services\DesgloseFactura;
use App\Services\ImportadorViaje;
use App\Services\RegistroDeCobros;
use App\Services\RelojOperativo;
use Carbon\CarbonInterface;
use Database\Factories\FacturaFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * Una factura emitida por el flete. Es la unidad de dinero y, de paso, la que
 * agrupa: un mismo viaje físico puede llegar con dos GR —dos filas en
 * `viajes`— y cobrarse una sola vez, y una factura quincenal puede juntar diez
 * viajes del mismo cliente. A la inversa, una GR puede tener varias facturas:
 * el flete por un lado y la estadía por otro, o un cobro partido. Quien
 * factura elige qué filas entran; no se deriva de `Viaje::claveGrupoViaje()`,
 * que es una heurística para contar viajes reales y equivocarse ahí sería
 * equivocarse en la cobranza.
 *
 * El flete se guarda descompuesto como lo imprime SUNAT: `monto` es el valor
 * sin IGV, y `igv`, `total`, `detraccion` y `neto` se recalculan solos al
 * guardar (ver `DesgloseFactura`). El cobro va en dos partes: el neto, que
 * entra a una cuenta de la empresa (`fecha_pago`), y la detracción, que el
 * cliente deposita en el Banco de la Nación (`fecha_detraccion`).
 *
 * La detracción puede escribirse a mano (`detraccion_manual`) cuando el
 * cálculo no coincide con lo que depositó el cliente: el neto sale de ella
 * hasta que se corrija el valor o el total, que la vuelven a calcular. En
 * una subida en PDF, quitarla devuelve la impresa (`detraccion_impresa`).
 *
 * Casi siempre es el cliente quien deposita la detracción en el Banco de la
 * Nación. Los clientes chicos le pagan a la empresa el total y es la empresa
 * la que la deposita (`detraccion_por_empresa`): entonces el neto que se le
 * cobra al cliente es el total, y la detracción ya no es una deuda del
 * cliente sino un pendiente de la empresa (`detraccionPorDepositar()`).
 *
 * La detracción se deposita siempre en soles, aunque la factura sea en
 * dólares: en una factura en dólares es la cifra en soles al tipo de cambio,
 * y el neto, en dólares, ya la descuenta convertida.
 *
 * Una factura subida en PDF (`desde_pdf`) guarda las cifras impresas sin
 * recalcularlas, trae el PDF en la colección `archivo` y recuerda las GR que
 * cita (`gr_citadas`) o el período que cobra, para asociarse a sus viajes.
 * Mientras no tenga ninguno, espera en la bandeja «Facturas por asociar».
 *
 * @property int $id
 * @property string $numero
 * @property Carbon $fecha_emision
 * @property string|null $monto
 * @property string $tasa_igv
 * @property string|null $igv
 * @property string|null $total
 * @property string $tasa_detraccion
 * @property string|null $detraccion
 * @property bool $detraccion_redondeada
 * @property bool $detraccion_manual
 * @property string|null $detraccion_impresa
 * @property bool $detraccion_por_empresa
 * @property string|null $neto
 * @property string $cobrado Lo que suman sus cobros vigentes; lo calcula `RegistroDeCobros`.
 * @property Moneda $moneda
 * @property Carbon|null $fecha_pago
 * @property int|null $cuenta_bancaria_id
 * @property string|null $numero_operacion
 * @property Carbon|null $fecha_detraccion
 * @property string|null $constancia_detraccion
 * @property string|null $observacion
 * @property string|null $cliente_ruc
 * @property string|null $cliente_razon_social
 * @property bool $desde_pdf
 * @property Carbon|null $fecha_vencimiento
 * @property list<string>|null $gr_citadas
 * @property Carbon|null $periodo_desde
 * @property Carbon|null $periodo_hasta
 * @property Carbon|null $anulada_at
 * @property int|null $anulada_por
 * @property string|null $motivo_anulacion
 * @property list<int>|null $viajes_al_anular Las GR que cobraba al anularse: con ellas se restaura.
 * @property-read User|null $anuladaPor
 * @property-read CuentaBancaria|null $cuentaBancaria
 * @property-read Collection<int, Viaje> $viajes
 * @property-read Collection<int, Cobro> $cobros Con `pivot.monto`: lo que cada cobro le pagó.
 * @property-read Pivot|null $pivot Cuando se carga desde un cobro: `monto` es lo que ese cobro le pagó.
 */
#[Fillable([
    'numero',
    'fecha_emision',
    'monto',
    'tasa_igv',
    'total',
    'tasa_detraccion',
    'detraccion_redondeada',
    'detraccion_manual',
    'detraccion_por_empresa',
    'moneda',
    'fecha_pago',
    'cuenta_bancaria_id',
    'numero_operacion',
    'fecha_detraccion',
    'constancia_detraccion',
    'observacion',
    'cliente_ruc',
    'cliente_razon_social',
    'fecha_vencimiento',
    'gr_citadas',
    'periodo_desde',
    'periodo_hasta',
])]
class Factura extends Model implements HasMedia
{
    /** @use HasFactory<FacturaFactory> */
    use HasFactory, RegistraHistorial;

    public function etiquetaHistorial(): ?string
    {
        return 'Factura '.$this->numero;
    }

    use InteractsWithMedia;

    /**
     * El próximo guardado trae las cifras impresas en el PDF y no se
     * recalculan. Lo pone `guardarCifrasImpresas()`; no es una columna.
     */
    private bool $guardandoCifrasImpresas = false;

    /**
     * Fija las cifras tal como las imprimió SUNAT, sin recalcularlas: la
     * detracción impresa puede no ser el 4% del total y es la que vale.
     *
     * @param  array{monto: float, igv: float|null, total: float, detraccion: float, neto: float|null}  $cifras
     */
    public function guardarCifrasImpresas(array $cifras): void
    {
        $this->forceFill([
            ...$cifras,
            'detraccion_impresa' => $cifras['detraccion'],
            'detraccion_manual' => false,
            'desde_pdf' => true,
        ]);
        $this->guardandoCifrasImpresas = true;
    }

    /**
     * Las tasas con que nace una factura, tomadas de la configuración. Se
     * copian en la fila para que una factura ya emitida no cambie si cambia
     * la tasa.
     */
    public const SIN_ANULADAS = 'sin-anuladas';

    /**
     * Lo que se le agrega al número de una anulada cuando otra factura se
     * registra de nuevo con ese número.
     */
    public const MARCA_NUMERO_LIBERADO = ' · anulada #';

    protected static function booted(): void
    {
        // Una factura anulada no es plata: no cuenta en la cobranza ni cubre
        // ningún viaje. Se excluye acá, una sola vez, igual que las GR
        // anuladas en `Viaje`.
        static::addGlobalScope(self::SIN_ANULADAS, function (Builder $query): void {
            $query->whereNull($query->qualifyColumn('anulada_at'));
        });

        static::creating(function (Factura $factura): void {
            $factura->tasa_igv ??= (string) config('transpaty.igv');
            $factura->tasa_detraccion ??= (string) config('transpaty.facturacion.detraccion');
        });

        static::saving(function (Factura $factura): void {
            // Con el mes cerrado, la factura no se crea ni se corrige. Lo que
            // llega después —la constancia de la detracción, una nota— sí.
            if (array_diff(array_keys($factura->getDirty()), ['fecha_detraccion', 'constancia_detraccion', 'observacion']) !== []) {
                CierreDeMes::exigirAbierto("Factura {$factura->numero}", $factura->getOriginal('fecha_emision'), $factura->fecha_emision);
            }

            // Quién deposita la detracción lo dice el cliente, salvo que la
            // factura nueva ya lo traiga dicho.
            if (! $factura->exists && ! $factura->detraccion_por_empresa && filled($factura->cliente_ruc)) {
                $factura->detraccion_por_empresa = Cliente::query()
                    ->where('ruc', $factura->cliente_ruc)
                    ->value('detraccion_por_empresa') ?? false;
            }

            $factura->desglosar();
            $factura->aplicarQuienDepositaLaDetraccion();
        });

        // Si cambia el neto de una factura con cobros, lo cobrado se mide de
        // nuevo contra él: puede dejar de estar pagada, o pasar a estarlo.
        static::saved(function (Factura $factura): void {
            if ($factura->wasChanged('neto') && $factura->cobros()->exists()) {
                app(RegistroDeCobros::class)->sincronizar($factura);
            }
        });
    }

    /**
     * Si la detracción la deposita la empresa, el cliente paga el total y ese
     * es el neto. Si se desmarca en una factura ya guardada, el neto vuelve a
     * descontarla. Solo en una ya guardada: una factura nueva en dólares trae
     * la detracción en soles y su neto impreso no se toca.
     */
    private function aplicarQuienDepositaLaDetraccion(): void
    {
        if ($this->total === null) {
            return;
        }

        if ($this->detraccion_por_empresa) {
            $this->neto = $this->total;

            return;
        }

        if ($this->exists && $this->isDirty('detraccion_por_empresa')) {
            $this->neto = (string) round((float) $this->total - (float) $this->detraccion, 2);
        }
    }

    /**
     * Recalcula IGV, total, detracción y neto a partir de lo que se tocó: el
     * total si se escribió el total (flete pactado con IGV), y si no el valor.
     * Sin valor ni total no hay nada que calcular y las cifras quedan vacías.
     */
    private function desglosar(): void
    {
        // Las cifras impresas se respetan tal cual —la detracción puede no
        // ser el 4% del total—, salvo que alguien corrija el valor o el total
        // a mano: entonces vuelve a calcularse y deja de ser «la del PDF».
        if ($this->guardandoCifrasImpresas) {
            $this->guardandoCifrasImpresas = false;

            return;
        }

        // La detracción escrita a mano manda y el neto sale de ella, hasta que
        // se corrija el valor, el total o una tasa: entonces vuelve el cálculo.
        if ($this->detraccion_manual) {
            if (! $this->isDirty(['monto', 'total', 'tasa_igv', 'tasa_detraccion', 'detraccion_redondeada'])) {
                $this->neto = (string) round((float) $this->total - (float) $this->detraccion, 2);

                return;
            }

            $this->detraccion_manual = false;
        }

        if ($this->desde_pdf) {
            if (! $this->isDirty(['monto', 'total', 'tasa_igv', 'tasa_detraccion', 'detraccion_redondeada'])) {
                // Se quitó la detracción a mano: vuelve la impresa.
                if ($this->isDirty('detraccion_manual') && $this->detraccion_impresa !== null) {
                    $this->detraccion = $this->detraccion_impresa;
                    $this->neto = (string) round((float) $this->total - (float) $this->detraccion_impresa, 2);
                }

                return;
            }

            $this->desde_pdf = false;
        }

        $tasaIgv = (float) ($this->tasa_igv ?? config('transpaty.igv'));
        $tasaDetraccion = (float) ($this->tasa_detraccion ?? config('transpaty.facturacion.detraccion'));
        $umbral = (float) config('transpaty.facturacion.umbral_detraccion');
        $redondear = $this->detraccion_redondeada ?? true;

        // El total manda cuando es lo que se escribió y no vino a la vez un
        // valor (en una factura nueva, `monto` vacío también cuenta como tocado).
        $desdeTotal = $this->total !== null
            && $this->isDirty('total')
            && ($this->monto === null || ! $this->isDirty('monto'));

        if ($desdeTotal) {
            $this->forceFill(DesgloseFactura::desdeTotal((float) $this->total, $tasaIgv, $tasaDetraccion, $umbral, $redondear));

            return;
        }

        if ($this->monto === null) {
            $this->monto = null;
            $this->igv = null;
            $this->total = null;
            $this->detraccion = null;
            $this->neto = null;

            return;
        }

        // Con el total ya fijado y solo la detracción en juego, se respeta el
        // total: es el que dice la factura impresa.
        $cifras = $this->isDirty(['monto', 'tasa_igv']) || $this->total === null
            ? DesgloseFactura::desdeValor((float) $this->monto, $tasaIgv, $tasaDetraccion, $umbral, $redondear)
            : DesgloseFactura::desdeTotal((float) $this->total, $tasaIgv, $tasaDetraccion, $umbral, $redondear);

        $this->forceFill($cifras);
    }

    /**
     * El número sin lo que cambia según quién lo escribe: mayúsculas, espacios,
     * el guion y los ceros a la izquierda del correlativo. `E001-14393`,
     * `e001 - 014393` y `E00114393` son la misma factura. Un número que no
     * tiene la forma serie-correlativo queda tal cual, sin espacios.
     */
    public static function claveDeNumero(string $numero): string
    {
        $compacto = mb_strtoupper((string) preg_replace('/\s+/u', '', $numero));

        return preg_match('/^([A-Z][A-Z0-9]{3})-?0*(\d+)$/', $compacto, $partes) === 1
            ? "{$partes[1]}-{$partes[2]}"
            : $compacto;
    }

    /**
     * La factura ya registrada con ese número, aunque se haya escrito de otra
     * forma. Registrar la misma factura dos veces es contar su plata dos veces.
     *
     * Se compara en PHP y no en SQL: no hay una expresión portable entre el
     * Postgres de producción y el SQLite de los tests. Solo se traen los
     * números de la misma serie.
     */
    public static function conMismoNumero(string $numero, ?int $exceptoId = null): ?self
    {
        $clave = self::claveDeNumero($numero);
        $serie = mb_substr($clave, 0, 4);

        // Las anuladas también: su número ya se usó y no se registra otra vez.
        return self::query()
            ->conAnuladas()
            ->when($exceptoId !== null, fn ($query) => $query->whereKeyNot($exceptoId))
            ->whereLike('numero', "%{$serie}%", caseSensitive: false)
            ->get(['id', 'numero', 'anulada_at'])
            ->first(fn (self $factura): bool => self::claveDeNumero($factura->numero) === $clave);
    }

    /**
     * Incluye las anuladas: para listarlas, restaurarlas y no repetir su
     * número.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeConAnuladas(Builder $query): Builder
    {
        return $query->withoutGlobalScope(self::SIN_ANULADAS);
    }

    /**
     * Las rutas encuentran también las anuladas: sin esto no habría cómo
     * restaurar una.
     *
     * @param  Builder<self>  $query
     * @param  mixed  $value
     * @param  string|null  $field
     * @return \Illuminate\Contracts\Database\Eloquent\Builder
     */
    public function resolveRouteBindingQuery($query, $value, $field = null)
    {
        return parent::resolveRouteBindingQuery($query->withoutGlobalScope(self::SIN_ANULADAS), $value, $field);
    }

    public function estaAnulada(): bool
    {
        return $this->anulada_at !== null;
    }

    /**
     * Le cede su número a la factura que se registra de nuevo, bien hecha:
     * la anulada queda como «E001-14819 · anulada #448», con su motivo y sus
     * GR, y el número limpio pasa a la nueva. Se escribe directo, sin los
     * eventos del modelo: no se corrige nada de la factura, solo se aparta.
     */
    public function liberarNumero(): void
    {
        $numero = $this->numero.self::MARCA_NUMERO_LIBERADO.$this->id;

        self::query()->conAnuladas()->whereKey($this->id)->update(['numero' => $numero]);
        $this->setRawAttributes([...$this->getAttributes(), 'numero' => $numero], sync: true);
    }

    /**
     * Si ya cedió su número a otra: entonces no se restaura, la que cobra es
     * la nueva.
     */
    public function cedioSuNumero(): bool
    {
        return str_contains($this->numero, self::MARCA_NUMERO_LIBERADO);
    }

    /**
     * Si ya se registró el pago del neto o el depósito de la detracción.
     */
    public function tieneCobro(): bool
    {
        return $this->fecha_pago !== null || $this->fecha_detraccion !== null;
    }

    /**
     * Anula la factura: suelta sus GR (quedan por facturar de nuevo) y las
     * recuerda para poder restaurarla. No se borra nada, ni el PDF.
     */
    public function anular(string $motivo, User $usuario): void
    {
        DB::transaction(function () use ($motivo, $usuario): void {
            $viajes = $this->viajes()->pluck('viajes.id')->map(fn ($id): int => (int) $id)->all();

            $this->viajes()->detach();
            $this->forceFill([
                'anulada_at' => now(),
                'anulada_por' => $usuario->id,
                'motivo_anulacion' => $motivo,
                'viajes_al_anular' => $viajes,
            ])->save();
        });
    }

    /**
     * Deshace la anulación y le devuelve las GR que cobraba y siguen
     * vigentes. Devuelve cuántas no volvieron (se anularon entretanto).
     */
    public function restaurar(): int
    {
        return DB::transaction(function (): int {
            $anteriores = $this->viajes_al_anular ?? [];
            $vigentes = Viaje::query()->whereKey($anteriores)->pluck('id')->all();

            $this->forceFill([
                'anulada_at' => null,
                'anulada_por' => null,
                'motivo_anulacion' => null,
                'viajes_al_anular' => null,
            ])->save();
            $this->viajes()->syncWithoutDetaching($vigentes);

            return count($anteriores) - count($vigentes);
        });
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function anuladaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anulada_por');
    }

    /**
     * Los retornos vacíos que cobra: se facturan juntos, aparte del flete.
     *
     * @return HasMany<RetornoVacio, $this>
     */
    public function retornosVacios(): HasMany
    {
        return $this->hasMany(RetornoVacio::class);
    }

    /**
     * @return BelongsToMany<Viaje, $this>
     */
    public function viajes(): BelongsToMany
    {
        return $this->belongsToMany(Viaje::class)->withTimestamps();
    }

    /**
     * @return BelongsTo<CuentaBancaria, $this>
     */
    public function cuentaBancaria(): BelongsTo
    {
        return $this->belongsTo(CuentaBancaria::class);
    }

    /**
     * El cliente facturado en el padrón, por RUC.
     *
     * @return BelongsTo<Cliente, $this>
     */
    public function clienteDelPadron(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'cliente_ruc', 'ruc');
    }

    /**
     * A quién se facturó, como se muestra: el alias del padrón si el RUC está
     * dado de alta, y si no la razón social impresa. Null si la factura no
     * dice a quién.
     *
     * Requiere `clienteDelPadron` precargada para no caer en N+1.
     */
    public function nombreCliente(): ?string
    {
        return $this->clienteDelPadron->alias
            ?? ($this->cliente_razon_social === null ? null : ImportadorViaje::normalizarRazonSocial($this->cliente_razon_social));
    }

    /**
     * Por cobrar, cobrada solo en parte o cobrada del todo. Nunca devuelve
     * `SinFacturar`: si hay factura, algo se facturó — ese caso es el del
     * viaje sin facturas, y lo resuelve `Viaje::estadoCobranza()`.
     *
     * El neto manda: mientras no entre, la factura está por cobrar. Con el
     * neto adentro, falta la detracción si la factura lleva y todavía no se
     * depositó.
     */
    public function estado(): EstadoCobranza
    {
        if ($this->fecha_pago === null) {
            return (float) $this->cobrado > 0 ? EstadoCobranza::Parcial : EstadoCobranza::Facturado;
        }

        return $this->faltaDetraccion()
            ? EstadoCobranza::FaltaDetraccion
            : EstadoCobranza::Pagado;
    }

    /**
     * Lo que ya entró del neto: todo si está pagada, y si no lo que suman
     * sus cobros parciales.
     */
    public function montoCobrado(): float
    {
        return $this->fecha_pago !== null ? (float) $this->neto : (float) $this->cobrado;
    }

    /**
     * Lo que todavía falta cobrar del neto.
     */
    public function saldo(): float
    {
        return $this->fecha_pago !== null ? 0.0 : max(round((float) $this->neto - (float) $this->cobrado, 2), 0.0);
    }

    /**
     * Los cobros vigentes que le pagaron algo.
     *
     * @return BelongsToMany<Cobro, $this>
     */
    public function cobros(): BelongsToMany
    {
        return $this->belongsToMany(Cobro::class)->withPivot('monto')->withTimestamps();
    }

    /**
     * Lo que le pagó el cobro desde el que se cargó esta factura
     * (`$cobro->facturas`). Cero si no vino por esa relación.
     */
    public function montoDelCobro(): float
    {
        return (float) $this->getRelationValue('pivot')?->getAttribute('monto');
    }

    /**
     * Lleva detracción, la deposita el cliente y todavía no se registró. Solo
     * cuenta si la empresa controla esa constancia; si no, con el neto
     * adentro la factura está pagada y esto es siempre falso.
     */
    public function faltaDetraccion(): bool
    {
        return (bool) config('transpaty.facturacion.controlar_detraccion_del_cliente')
            && ! $this->detraccion_por_empresa
            && (float) $this->detraccion > 0
            && $this->fecha_detraccion === null;
    }

    /**
     * Lleva detracción, la deposita la empresa y todavía no lo hizo. No es
     * plata por cobrar: es plata de la empresa que tiene que pasar de su
     * cuenta al Banco de la Nación.
     */
    public function detraccionPorDepositar(): bool
    {
        return $this->detraccion_por_empresa
            && (float) $this->detraccion > 0
            && $this->fecha_detraccion === null;
    }

    /**
     * Lo que el cliente ya depositó de la detracción. Cero si la deposita la
     * empresa: ese depósito es plata de la empresa, no un cobro.
     */
    public function detraccionCobrada(): float
    {
        return ! $this->detraccion_por_empresa && $this->fecha_detraccion !== null
            ? (float) $this->detraccion
            : 0.0;
    }

    /**
     * Cuándo vence: la fecha de la cuota impresa, si la factura se subió en
     * PDF; si no, la emisión más el plazo de crédito, que es el mismo para
     * todos los clientes.
     */
    public function fechaVencimiento(): CarbonInterface
    {
        return $this->fecha_vencimiento?->copy()->startOfDay()
            ?? $this->fecha_emision->copy()->startOfDay()
                ->addDays((int) config('transpaty.facturacion.plazo_credito_dias'));
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('archivo')
            ->singleFile()
            ->acceptsMimeTypes(['application/pdf']);
    }

    /**
     * Días pasados del vencimiento: positivo si ya venció, cero el día que
     * vence y negativo mientras falte. Null cuando ya se cobró todo: de una
     * factura pagada interesa la fecha, no el atraso.
     */
    public function diasVencida(): ?int
    {
        if ($this->estado() === EstadoCobranza::Pagado) {
            return null;
        }

        return (int) $this->fechaVencimiento()->diffInDays(RelojOperativo::fechaDeHoy(), absolute: false);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecha_emision' => 'date:Y-m-d',
            'fecha_pago' => 'date:Y-m-d',
            'fecha_detraccion' => 'date:Y-m-d',
            'fecha_vencimiento' => 'date:Y-m-d',
            'periodo_desde' => 'date:Y-m-d',
            'periodo_hasta' => 'date:Y-m-d',
            'gr_citadas' => 'array',
            'anulada_at' => 'datetime',
            'viajes_al_anular' => 'array',
            'desde_pdf' => 'boolean',
            'detraccion_redondeada' => 'boolean',
            'detraccion_manual' => 'boolean',
            'detraccion_por_empresa' => 'boolean',
            'monto' => 'decimal:2',
            'tasa_igv' => 'decimal:4',
            'igv' => 'decimal:2',
            'total' => 'decimal:2',
            'tasa_detraccion' => 'decimal:4',
            'detraccion' => 'decimal:2',
            'detraccion_impresa' => 'decimal:2',
            'neto' => 'decimal:2',
            'cobrado' => 'decimal:2',
            'moneda' => Moneda::class,
        ];
    }
}
