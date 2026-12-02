<?php

namespace App\Models;

use App\Enums\EstadoDocumento;
use App\Enums\EstadoVehiculo;
use App\Enums\SemaforoDocumental;
use App\Enums\TipoCaja;
use App\Enums\TipoDocumento;
use App\Enums\TipoVehiculo;
use App\Models\Concerns\RegistraHistorial;
use App\Services\RelojOperativo;
use Database\Factories\VehiculoFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $placa
 * @property string|null $marca
 * @property string|null $modelo
 * @property int|null $anio
 * @property TipoVehiculo $tipo
 * @property EstadoVehiculo $estado
 * @property TipoCaja|null $caja
 * @property string|null $vin
 * @property string|null $numero_motor
 * @property string|null $color
 * @property int|null $ejes
 * @property int|null $peso_neto
 * @property int|null $peso_bruto
 * @property int|null $carga_util
 * @property Carbon|null $fecha_adquisicion
 * @property string|null $observaciones
 * @property string|null $tuc
 * @property bool $iqbf Figura en el Registro de Bienes Fiscalizados de SUNAT.
 */
#[Fillable([
    'placa',
    'tuc',
    'iqbf',
    'marca',
    'modelo',
    'anio',
    'tipo',
    'estado',
    'caja',
    'vin',
    'numero_motor',
    'color',
    'ejes',
    'peso_neto',
    'peso_bruto',
    'carga_util',
    'fecha_adquisicion',
    'observaciones',
])]
class Vehiculo extends Model
{
    /** @use HasFactory<VehiculoFactory> */
    use HasFactory, RegistraHistorial, SoftDeletes;

    public function etiquetaHistorial(): ?string
    {
        return $this->placa;
    }

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'tipo' => TipoVehiculo::Tracto->value,
        'estado' => EstadoVehiculo::Activo->value,
    ];

    /**
     * Años que un vehículo nuevo circula sin revisión técnica: a los de carga
     * les toca la primera inspección al tercer año contado desde el de
     * fabricación, así que un 2025 recién la debe en 2027.
     */
    public const ANIOS_SIN_REVISION_TECNICA = 2;

    /**
     * Las carretas no tienen transmisión, así que se descarta cualquier caja
     * que llegue del formulario cuando el tipo no es tracto.
     */
    protected static function booted(): void
    {
        static::saving(function (Vehiculo $vehiculo): void {
            if (! $vehiculo->tipo->tieneCaja()) {
                $vehiculo->caja = null;
            }
        });
    }

    /**
     * @return HasMany<VehiculoDocumento, $this>
     */
    public function documentos(): HasMany
    {
        return $this->hasMany(VehiculoDocumento::class)->latest();
    }

    /**
     * Busca por placa aceptando el término con o sin guion. Los listados
     * muestran las placas sin separador (`BJF934`), así que lo que el usuario
     * copia de la tabla tiene que encontrar la placa guardada (`BJF-934`).
     *
     * @param  Builder<$this>  $query
     */
    public function scopeWherePlacaLike(Builder $query, string $buscar): void
    {
        $sinSeparadores = preg_replace('/[^A-Za-z0-9]/', '', $buscar) ?? '';

        $query->whereLike('placa', "%{$buscar}%", caseSensitive: false);

        if ($sinSeparadores !== '') {
            // `lower`, `replace` y `like` se comportan igual en PostgreSQL y en
            // SQLite, así que la misma expresión sirve en producción y en tests.
            $query->orWhereRaw(
                "lower(replace(placa, '-', '')) like ?",
                ['%'.mb_strtolower($sinSeparadores).'%'],
            );
        }
    }

    /**
     * El documento del tipo indicado, o null si el vehículo no lo tiene. Cada
     * vehículo guarda como máximo uno de cada tipo (índice único), así que basta
     * con buscarlo en la relación `documentos` ya precargada: evita una segunda
     * consulta por cada tipo que quiera leerse en un listado.
     */
    public function documentoDe(TipoDocumento $tipo): ?VehiculoDocumento
    {
        return $this->documentos->firstWhere('tipo', $tipo);
    }

    /**
     * La habilitación del MTC, conocida como TUC.
     */
    public function tuc(): ?VehiculoDocumento
    {
        return $this->documentoDe(TipoDocumento::HabilitacionMtc);
    }

    /**
     * El año desde el que a la unidad se le exige la revisión técnica, o null
     * si no se conoce su año: sin ese dato no hay cómo saber que es nueva, y se
     * le exige como a cualquiera.
     */
    public function primeraRevisionTecnicaEn(): ?int
    {
        return $this->anio === null ? null : $this->anio + self::ANIOS_SIN_REVISION_TECNICA;
    }

    /**
     * Indica si a esta unidad ya se le exige el documento. Hoy la única
     * excepción es la revisión técnica de un vehículo nuevo.
     */
    public function exige(TipoDocumento $tipo): bool
    {
        if ($tipo !== TipoDocumento::RevisionTecnicaCarga) {
            return true;
        }

        $desde = $this->primeraRevisionTecnicaEn();

        return $desde === null || RelojOperativo::fechaDeHoy()->year >= $desde;
    }

    /**
     * Los vehículos a los que todavía no les toca la revisión técnica. Es el
     * mismo corte de `exige()`, en SQL, para los conteos y avisos que no
     * hidratan cada unidad.
     *
     * @param  Builder<$this>  $query
     */
    public function scopeAunSinRevisionTecnica(Builder $query): void
    {
        $query->where('anio', '>', RelojOperativo::fechaDeHoy()->year - self::ANIOS_SIN_REVISION_TECNICA);
    }

    /**
     * Situación de un documento obligatorio de esta unidad. Lo que falta o
     * venció pero todavía no se le exige queda como «aún no le toca»; si lo
     * tiene cargado y vigente, se muestra vigente como cualquier otro.
     *
     * Requiere la relación `documentos` precargada para no caer en N+1.
     */
    public function estadoDe(TipoDocumento $tipo): EstadoDocumento
    {
        $estado = $this->documentoDe($tipo)?->estado() ?? EstadoDocumento::Faltante;

        if ($estado !== EstadoDocumento::Vigente && ! $this->exige($tipo)) {
            return EstadoDocumento::NoExigible;
        }

        return $estado;
    }

    /**
     * Estado de la documentación obligatoria del vehículo. Rojo si falta algún
     * documento o si alguno ya venció; ámbar si alguno vence dentro del plazo
     * de aviso; verde si está todo en regla.
     *
     * Los documentos sin fecha de vencimiento —como la tarjeta de propiedad—
     * cuentan como vigentes: basta con tenerlos cargados. Lo que a la unidad
     * todavía no se le exige (ver `exige()`) no cuenta como problema, y lleva
     * una `nota` que dice desde cuándo le toca.
     *
     * Requiere la relación `documentos` precargada para no caer en N+1.
     *
     * @return array{
     *     semaforo: string,
     *     faltantes: list<string>,
     *     vencidos: list<string>,
     *     por_vencer: list<string>,
     *     documentos: list<array{tipo: string, abreviatura: string, label: string, estado: string, estado_label: string, vence: string|null, nota: string|null}>
     * }
     */
    public function estadoDocumental(): array
    {
        $faltantes = [];
        $vencidos = [];
        $porVencer = [];
        $detalle = [];

        foreach ($this->tipo->documentosObligatorios() as $tipo) {
            $documento = $this->documentoDe($tipo);
            $vence = $documento?->fecha_vencimiento;
            $estado = $this->estadoDe($tipo);

            match ($estado) {
                EstadoDocumento::Faltante => $faltantes[] = $tipo->label(),
                EstadoDocumento::Vencido => $vencidos[] = $tipo->label(),
                EstadoDocumento::PorVencer => $porVencer[] = $tipo->label(),
                EstadoDocumento::Vigente, EstadoDocumento::NoExigible => null,
            };

            $detalle[] = [
                'tipo' => $tipo->value,
                'abreviatura' => $tipo->abreviatura(),
                'label' => $tipo->label(),
                'estado' => $estado->value,
                'estado_label' => $estado->label(),
                'vence' => $vence?->toDateString(),
                'nota' => $estado === EstadoDocumento::NoExigible
                    ? 'Unidad nueva: se le exige desde '.$this->primeraRevisionTecnicaEn()
                    : null,
            ];
        }

        $semaforo = match (true) {
            $faltantes !== [] || $vencidos !== [] => SemaforoDocumental::Rojo,
            $porVencer !== [] => SemaforoDocumental::Ambar,
            default => SemaforoDocumental::Verde,
        };

        return [
            'semaforo' => $semaforo->value,
            'faltantes' => $faltantes,
            'vencidos' => $vencidos,
            'por_vencer' => $porVencer,
            'documentos' => $detalle,
        ];
    }

    /**
     * El expediente del vehículo en orden fijo: una ranura por cada documento
     * obligatorio, cargada o vacía, y al final los papeles sueltos. Al no
     * depender de qué se haya subido, cada documento ocupa siempre la misma
     * posición y el que falta deja su hueco a la vista en vez de que otro le
     * corra el lugar.
     *
     * @return list<array{tipo: string, abreviatura: string, label: string, estado: string, estado_label: string, nota?: string|null, obligatorio: bool, documento: array<string, mixed>|null}>
     */
    public function ranurasDocumentales(): array
    {
        $obligatorias = array_map(
            function (array $detalle): array {
                $documento = $this->documentoDe(TipoDocumento::from($detalle['tipo']));

                return [
                    ...$detalle,
                    'obligatorio' => true,
                    'documento' => $documento?->toFrontArray(),
                ];
            },
            $this->estadoDocumental()['documentos'],
        );

        $sueltas = $this->documentos
            ->reject(fn (VehiculoDocumento $documento): bool => $documento->tipo->esObligatorio())
            ->map(fn (VehiculoDocumento $documento): array => [
                'tipo' => $documento->tipo->value,
                'abreviatura' => $documento->tipo->abreviatura(),
                'label' => $documento->nombre ?: $documento->tipo->label(),
                'estado' => $documento->estado()->value,
                'estado_label' => $documento->estado()->label(),
                'vence' => $documento->fecha_vencimiento?->toDateString(),
                'obligatorio' => false,
                'documento' => $documento->toFrontArray(),
            ])
            ->values()
            ->all();

        return [...$obligatorias, ...$sueltas];
    }

    /**
     * Con qué va enganchada hoy la unidad, deducido de la última GR: la
     * carreta que jala el tracto o, vista desde la carreta, el tracto que la
     * jala. No hay una asignación guardada aparte: lo que manda es el papel
     * del último traslado.
     *
     * Una carreta solo sigue con un tracto mientras la última GR de ese tracto
     * la siga nombrando: si el tracto salió después con otra, quedó suelta.
     *
     * Devuelve null si no hay GR de la que deducirlo o si la carreta quedó
     * suelta. `placa` en null es un tracto cuya última GR salió sin carreta.
     * `vehiculo` en null con `placa` es una pareja que la GR nombra pero que
     * no está —o ya no está— en el padrón: se muestra, pero no hay ficha que
     * abrir.
     *
     * @return array{vehiculo: array{id: int, placa: string}|null, placa: string|null, gr: array{numero: string, fecha: string}}|null
     */
    public function engancheActual(): ?array
    {
        $esTracto = $this->tipo === TipoVehiculo::Tracto;

        $ultima = $this->ultimaGrPor($esTracto ? 'tracto_id' : 'carreta_id', $this->id);

        if (! $esTracto && $ultima?->tracto_id !== null) {
            $ultima = $this->ultimaGrPor('tracto_id', $ultima->tracto_id);

            if ($ultima?->carreta_id !== $this->id) {
                return null;
            }
        }

        if ($ultima === null) {
            return null;
        }

        $pareja = $esTracto ? $ultima->carreta : $ultima->tracto;

        return [
            'vehiculo' => $pareja === null || $pareja->trashed()
                ? null
                : ['id' => $pareja->id, 'placa' => $pareja->placa],
            'placa' => $pareja?->placa ?? ($esTracto ? $ultima->placa_carreta : $ultima->placa_tracto),
            'gr' => [
                'numero' => $ultima->numero_gr,
                'fecha' => $ultima->fecha_traslado->toDateString(),
            ],
        ];
    }

    /**
     * La placa con la que va enganchada hoy cada unidad de la flota, por id de
     * vehículo: la misma regla de `engancheActual()`, resuelta para todas de
     * una sola lectura de las GR. Es para los listados y reportes, donde
     * preguntarle a cada unidad sería una consulta por fila.
     *
     * La unidad que no figura va suelta: un tracto sin GR o cuya última GR
     * salió sin carreta, o una carreta que su tracto ya dejó.
     *
     * @return array<int, string>
     */
    public static function parejasActuales(): array
    {
        $guias = Viaje::query()
            ->orderByDesc('fecha_traslado')
            ->orderByDesc('id')
            ->toBase()
            ->get(['tracto_id', 'carreta_id', 'placa_tracto', 'placa_carreta']);

        // Vienen de la más reciente a la más antigua: la primera de cada
        // vehículo es su última GR.
        $delTracto = $guias->whereNotNull('tracto_id')->unique('tracto_id')->keyBy('tracto_id');
        $deLaCarreta = $guias->whereNotNull('carreta_id')->unique('carreta_id')->keyBy('carreta_id');

        // Con las dadas de baja: la GR puede nombrar una unidad que ya salió.
        $placas = self::withTrashed()->pluck('placa', 'id');
        $parejas = [];

        foreach ($delTracto as $tractoId => $guia) {
            $placa = $placas->get($guia->carreta_id) ?? $guia->placa_carreta;

            if ($placa !== null) {
                $parejas[$tractoId] = $placa;
            }
        }

        foreach ($deLaCarreta as $carretaId => $guia) {
            if ($guia->tracto_id === null) {
                $parejas[$carretaId] = $guia->placa_tracto;

                continue;
            }

            // Sigue con ese tracto solo si él no salió después con otra.
            if ($delTracto->get($guia->tracto_id)?->carreta_id === $carretaId) {
                $parejas[$carretaId] = $placas->get($guia->tracto_id) ?? $guia->placa_tracto;
            }
        }

        return $parejas;
    }

    /**
     * La última GR en que figura el vehículo indicado. Manda la fecha de
     * traslado, no el orden de carga: una GR importada tarde no le gana a la
     * más reciente. Las anuladas ya vienen excluidas por el filtro global de
     * `Viaje`.
     */
    private function ultimaGrPor(string $columna, int $vehiculoId): ?Viaje
    {
        return Viaje::query()
            ->where($columna, $vehiculoId)
            ->orderByDesc('fecha_traslado')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Descripción corta para listados: marca y modelo, o la placa si el
     * vehículo aún no tiene esos datos cargados (caso típico de las carretas).
     */
    public function descripcion(): string
    {
        $partes = array_filter([$this->marca, $this->modelo]);

        return $partes === [] ? $this->placa : implode(' ', $partes);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tipo' => TipoVehiculo::class,
            'estado' => EstadoVehiculo::class,
            'caja' => TipoCaja::class,
            'anio' => 'integer',
            'ejes' => 'integer',
            'peso_neto' => 'integer',
            'peso_bruto' => 'integer',
            'carga_util' => 'integer',
            'fecha_adquisicion' => 'date:Y-m-d',
            'iqbf' => 'boolean',
        ];
    }
}
