<?php

namespace App\Http\Controllers;

use App\Enums\AplicaEquipamiento;
use App\Enums\TipoMovimientoEquipamiento;
use App\Enums\TipoVehiculo;
use App\Http\Requests\Almacen\AnularDocumentoRequest;
use App\Http\Requests\StoreConteoEquipamientoRequest;
use App\Http\Requests\StoreMovimientoEquipamientoRequest;
use App\Http\Requests\UpdateItemsEquipamientoRequest;
use App\Models\ConteoEquipamiento;
use App\Models\DetalleConteoEquipamiento;
use App\Models\ItemEquipamiento;
use App\Models\MovimientoEquipamiento;
use App\Models\PiezaEquipamiento;
use App\Models\Vehiculo;
use App\Models\VencimientoEquipamiento;
use App\Services\AcoplesDeUnidades;
use App\Services\ArticulosDeEquipamiento;
use App\Services\EquipamientoDeUnidades;
use App\Services\LevantamientoDeUnidad;
use App\Services\ReingresosDeEquipamiento;
use App\Services\RelojOperativo;
use App\Services\ReposicionesDeEquipamiento;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * El equipamiento de las unidades: las fajas de las carretas; el extintor, el
 * botiquín, los conos y las herramientas de los tractos.
 *
 * Lo que una unidad tiene lo dice `EquipamientoDeUnidades`: su saldo inicial,
 * lo que salió del almacén con vale a su nombre, lo que llegó o se fue en un
 * traslado y lo que se dio de baja. Acá se hace el levantamiento en base
 * (qué hay, con fotos), se pasa de una unidad a otra y se da de baja.
 *
 * @phpstan-import-type EstadoUnidadEquipada from EquipamientoDeUnidades
 */
class EquipamientoCarretaController extends Controller
{
    public function __construct(private readonly EquipamientoDeUnidades $equipamiento) {}

    /**
     * La flota por unidad: cada tracto con la carreta y el conductor con los
     * que anda hoy, y lo que le falta al conjunto. Las carretas que nadie
     * jala van aparte.
     */
    public function index(AcoplesDeUnidades $acoples): Response
    {
        $this->authorize('viewAny', ConteoEquipamiento::class);

        $vehiculos = Vehiculo::query()
            ->orderBy('placa')
            ->get(['id', 'placa', 'marca', 'tipo']);

        $estados = $this->equipamiento->paraFlota($vehiculos);
        $vigentes = $acoples->vigentes();
        $acopladas = $vigentes->pluck('carreta_id')->filter()->all();

        return Inertia::render('mantenimiento/equipamiento/index', [
            'unidades' => $this->ordenadas($vehiculos
                ->where('tipo', TipoVehiculo::Tracto)
                ->map(function (Vehiculo $tracto) use ($estados, $vigentes): array {
                    $acople = $vigentes->get($tracto->id);

                    return [
                        ...$this->tarjeta($tracto, $estados[$tracto->id]),
                        'carreta' => $acople?->carreta === null ? null : ['id' => $acople->carreta->id, 'placa' => $acople->carreta->placa],
                        'conductor' => $acople?->conductor?->nombre_completo,
                        'acoplada_desde' => $acople?->desde->toDateString(),
                        'pendiente' => $this->equipamiento->pendiente($estados[$tracto->id], $acople),
                    ];
                })),
            'sueltas' => $this->ordenadas($vehiculos
                ->where('tipo', TipoVehiculo::Carreta)
                ->reject(fn (Vehiculo $carreta): bool => in_array($carreta->id, $acopladas, true))
                ->map(fn (Vehiculo $carreta): array => $this->tarjeta($carreta, $estados[$carreta->id]))),
            'catalogo' => $this->catalogo(),
            'aplicaciones' => AplicaEquipamiento::options(),
        ]);
    }

    public function show(Request $request, Vehiculo $vehiculo, ReposicionesDeEquipamiento $reposiciones, AcoplesDeUnidades $acoples): Response
    {
        $this->authorize('viewAny', ConteoEquipamiento::class);

        $estado = $this->equipamiento->paraVehiculo($vehiculo);

        abort_if($estado['items'] === [], 404);

        $acople = $acoples->vigenteDe($vehiculo);
        $puedeAcoplar = $vehiculo->tipo === TipoVehiculo::Tracto
            && ($request->user()?->can('create', ConteoEquipamiento::class) ?? false);

        return Inertia::render('mantenimiento/equipamiento/show', [
            'carreta' => [
                'id' => $vehiculo->id,
                'placa' => $vehiculo->placa,
                'marca' => $vehiculo->marca,
                'tipo' => $vehiculo->tipo->value,
                ...$this->estado($estado),
            ],
            // Cambió el conductor o la carreta y nadie repasó la unidad.
            'pendiente' => $this->equipamiento->pendiente($estado, $acople),
            // Con qué carreta y qué conductor anda hoy, y con cuáles anduvo.
            'acople' => $acople === null ? null : $acoples->presentar($acople),
            'historialAcoples' => $acoples->historialDe($vehiculo),
            // Solo desde el tracto se acopla: lo que se puede elegir y, si
            // nunca se acopló, lo que dice su último ticket.
            'acoplar' => $puedeAcoplar
                ? [...$acoples->opciones(), 'propuesta' => $acople === null ? $acoples->propuesta($vehiculo) : null]
                : null,
            'fotos' => $this->ultimasFotos($vehiculo, $estado['carreta_id']),
            // Lo que taller ya pidió reponer y el almacén todavía no entregó.
            'reposiciones' => collect($reposiciones->porAtender($vehiculo)[0]['lineas'] ?? [])
                ->mapWithKeys(fn (array $linea): array => [$linea['item_equipamiento_id'] => [
                    'id' => $linea['reposicion_id'],
                    'pendiente' => $linea['pendiente'],
                    'hay' => $linea['hay'],
                    'en_compra' => $linea['en_compra'],
                ]])
                ->all(),
            'conteos' => ConteoEquipamiento::query()
                ->where(fn ($query) => $query->where('vehiculo_id', $vehiculo->id)->orWhere('carreta_id', $vehiculo->id))
                ->with(['detalles.item:id,nombre', 'detalles.media', 'detalles.fotosDe.media', 'detalles.fotosDe.conteo:id,fecha', 'user:id,name', 'conductor:id,nombres,apellidos', 'conductorAnterior:id,nombres,apellidos', 'carreta:id,placa', 'media'])
                ->orderByDesc('fecha')
                ->orderByDesc('id')
                ->limit(30)
                ->get()
                ->map(fn (ConteoEquipamiento $conteo): array => [
                    'id' => $conteo->id,
                    'fecha' => $conteo->fecha->toDateString(),
                    'observacion' => $conteo->observacion,
                    'usuario' => $conteo->user?->name,
                    'conductor' => $conteo->conductor?->nombre_completo,
                    // Quien la tenía, cuando no es el mismo que la recibe.
                    'entrego' => $conteo->conductor_anterior_id === $conteo->conductor_id ? null : $conteo->conductorAnterior?->nombre_completo,
                    'carreta' => $conteo->carreta?->placa,
                    // Lo que la unidad debía tener y no apareció ese día.
                    'faltaron' => $conteo->detalles
                        ->where('faltaron', '>', 0)
                        ->map(fn (DetalleConteoEquipamiento $detalle): array => ['item' => $detalle->item->nombre, 'cantidad' => $detalle->faltaron])
                        ->values()
                        ->all(),
                    'acta_firmada' => $conteo->getFirstMediaUrl(ConteoEquipamiento::ACTA_FIRMADA) ?: null,
                    'detalles' => $conteo->detalles
                        // En la ficha de la carreta, solo lo que iba en ella.
                        ->filter(fn (DetalleConteoEquipamiento $detalle): bool => $vehiculo->tipo === TipoVehiculo::Tracto || $detalle->vehiculo_id === $vehiculo->id)
                        // Lo que no estaba en ese fierro no dice nada.
                        ->reject(fn (DetalleConteoEquipamiento $detalle): bool => $conteo->carreta_id !== null && $detalle->buenas + $detalle->danadas === 0
                            && $conteo->detalles->where('item_equipamiento_id', $detalle->item_equipamiento_id)->sum(fn (DetalleConteoEquipamiento $otro): int => $otro->buenas + $otro->danadas) > 0)
                        ->map(fn (DetalleConteoEquipamiento $detalle): array => [
                            'item' => $detalle->item->nombre,
                            'buenas' => $detalle->buenas,
                            'danadas' => $detalle->danadas,
                            'en_carreta' => $conteo->carreta_id !== null && $detalle->vehiculo_id === $conteo->carreta_id,
                            'nota' => $detalle->nota,
                            'fotos' => $this->fotos($detalle->fotosDe ?? $detalle),
                            // Estaba igual: valen las fotos de ese día.
                            'fotos_del' => $detalle->fotosDe?->conteo->fecha->toDateString(),
                        ])
                        ->values()
                        ->all(),
                ])
                ->all(),
            // Saldos iniciales, traslados (los que salen y los que llegan) y bajas.
            'piezasEnAlmacen' => app(ReingresosDeEquipamiento::class)->piezasEnAlmacen(),
            'movimientos' => MovimientoEquipamiento::query()
                ->where(fn ($query) => $query->where('vehiculo_id', $vehiculo->id)->orWhere('vehiculo_destino_id', $vehiculo->id))
                ->with(['item:id,nombre', 'pieza:id,codigo', 'vehiculo:id,placa', 'destino:id,placa', 'user:id,name'])
                ->orderByDesc('fecha')
                ->orderByDesc('id')
                ->limit(60)
                ->get()
                ->map(fn (MovimientoEquipamiento $movimiento): array => [
                    'id' => $movimiento->id,
                    'tipo' => $movimiento->tipo->value,
                    'tipo_label' => $movimiento->tipo->label(),
                    'item' => $movimiento->item->nombre,
                    'codigo' => $movimiento->pieza?->codigo,
                    'cantidad' => $movimiento->cantidad,
                    'fecha' => $movimiento->fecha->toDateString(),
                    // En un traslado: si esta unidad lo recibió o lo entregó.
                    'entra' => $movimiento->tipo === TipoMovimientoEquipamiento::SaldoInicial
                        || ($movimiento->tipo === TipoMovimientoEquipamiento::Traslado && $movimiento->vehiculo_destino_id === $vehiculo->id),
                    'otra_placa' => $movimiento->tipo !== TipoMovimientoEquipamiento::Traslado
                        ? null
                        : ($movimiento->vehiculo_destino_id === $vehiculo->id ? $movimiento->vehiculo->placa : $movimiento->destino?->placa),
                    'motivo' => $movimiento->motivo,
                    'usuario' => $movimiento->user?->name,
                    'anulado' => $movimiento->estaAnulado(),
                    'motivo_anulacion' => $movimiento->motivo_anulacion,
                ])
                ->all(),
            'unidades' => Vehiculo::query()
                ->whereKeyNot($vehiculo->id)
                ->orderBy('placa')
                ->get(['id', 'placa', 'tipo'])
                ->map(fn (Vehiculo $unidad): array => ['id' => $unidad->id, 'placa' => $unidad->placa, 'tipo' => $unidad->tipo->value])
                ->all(),
            'puedeAnular' => $request->user()?->can('anularMovimiento', ConteoEquipamiento::class) ?? false,
            'hoy' => RelojOperativo::hoy(),
        ]);
    }

    /**
     * La pantalla del levantamiento, pensada para el celular: la lista de lo
     * que la unidad debe llevar, para marcar cada cosa y tomarle su foto.
     * Llega con lo del levantamiento anterior y sus fotos: solo se toca lo
     * que cambió.
     */
    public function levantamiento(Vehiculo $vehiculo, AcoplesDeUnidades $acoples, LevantamientoDeUnidad $levantamiento): Response|RedirectResponse
    {
        $this->authorize('create', ConteoEquipamiento::class);

        $estado = $this->equipamiento->paraVehiculo($vehiculo);
        $acople = $acoples->vigenteDe($vehiculo);

        // La carreta acoplada se levanta con su unidad, no sola.
        if ($estado['acoplada'] && $acople !== null) {
            return to_route('mantenimiento.equipamiento.levantamiento', $acople->tracto_id);
        }

        abort_if($estado['items'] === [], 404);

        return Inertia::render('mantenimiento/equipamiento/levantamiento', [
            'carreta' => [
                'id' => $vehiculo->id,
                'placa' => $vehiculo->placa,
                'marca' => $vehiculo->marca,
                'tipo' => $vehiculo->tipo->value,
                ...$this->estado($estado),
            ],
            // Con quién anda: la carreta que se levanta junto y quien recibe.
            'unidad' => [
                'carreta' => $acople?->carreta === null || $estado['carreta_id'] === null ? null : ['id' => $acople->carreta->id, 'placa' => $acople->carreta->placa],
                'conductor' => $acople?->conductor?->nombre_completo,
            ],
            'pendiente' => $this->equipamiento->pendiente($estado, $acople),
            // Las fotos que siguen valiendo si la cosa está igual.
            'anteriores' => collect($levantamiento->ultimosConFotos(array_values(array_filter([$vehiculo->id, $estado['carreta_id']]))))
                ->map(fn (DetalleConteoEquipamiento $detalle): array => [
                    'fecha' => $detalle->conteo->fecha->toDateString(),
                    'fotos' => $this->fotos($detalle),
                ])
                ->all(),
            'maximoFotos' => DetalleConteoEquipamiento::MAXIMO_FOTOS,
            'hoy' => RelojOperativo::hoy(),
        ]);
    }

    /**
     * Guarda el levantamiento. No toca el almacén: lo que la unidad ya tenía
     * queda como su saldo inicial.
     */
    public function store(StoreConteoEquipamientoRequest $request, Vehiculo $vehiculo, LevantamientoDeUnidad $levantamiento): RedirectResponse
    {
        $this->authorize('create', ConteoEquipamiento::class);

        ['codigos' => $codigos] = $levantamiento->registrar($vehiculo, $request->validated(), $request->user()?->id);

        $estado = $this->equipamiento->paraVehiculo($vehiculo);

        return to_route('mantenimiento.equipamiento.show', $vehiculo)->with('toast', [
            'type' => $estado['faltan'] > 0 ? 'warning' : 'success',
            'message' => "Levantamiento de {$vehiculo->placa} registrado."
                .($estado['faltan'] > 0 ? " Le faltan {$estado['faltan']}." : '')
                .($codigos === [] ? '' : ' Códigos nuevos: '.implode(', ', $codigos).'. Márcalos en cada pieza.'),
        ]);
    }

    /**
     * Un conteo mal digitado. Si fue el que fijó el saldo inicial y después
     * ya hubo traslados o bajas, no se elimina: esos movimientos salieron de
     * ese saldo.
     */
    public function destroy(ConteoEquipamiento $conteo): RedirectResponse
    {
        $this->authorize('delete', $conteo);

        $iniciales = MovimientoEquipamiento::query()->where('conteo_equipamiento_id', $conteo->id)->pluck('item_equipamiento_id');

        $huboDespues = $iniciales->isNotEmpty() && MovimientoEquipamiento::query()
            ->vigentes()
            ->where('vehiculo_id', $conteo->vehiculo_id)
            ->whereIn('item_equipamiento_id', $iniciales)
            ->where('tipo', '!=', TipoMovimientoEquipamiento::SaldoInicial)
            ->exists();

        if ($huboDespues) {
            throw ValidationException::withMessages([
                'conteo' => 'Este conteo fijó el saldo inicial de la unidad y después hubo traslados o bajas: anula primero esos movimientos.',
            ]);
        }

        $conteo->delete();

        return back()->with('toast', [
            'type' => 'success',
            'message' => 'Levantamiento eliminado: la unidad vuelve al anterior.',
        ]);
    }

    /**
     * Lo que pasa de una unidad a otra sin volver al almacén. Queda en el
     * historial de las dos.
     */
    public function trasladar(StoreMovimientoEquipamientoRequest $request, Vehiculo $vehiculo): RedirectResponse
    {
        $this->authorize('create', ConteoEquipamiento::class);

        $movimiento = $this->registrar($request, $vehiculo, TipoMovimientoEquipamiento::Traslado);

        return back()->with('toast', [
            'type' => 'success',
            'message' => "{$movimiento->cantidad} de {$movimiento->item->nombre} pasaron a {$movimiento->destino?->placa}.",
        ]);
    }

    /**
     * Lo que ya no sirve: sale de lo asignado a la unidad, con su motivo.
     */
    public function darDeBaja(StoreMovimientoEquipamientoRequest $request, Vehiculo $vehiculo): RedirectResponse
    {
        $this->authorize('create', ConteoEquipamiento::class);

        $movimiento = $this->registrar($request, $vehiculo, TipoMovimientoEquipamiento::Baja);

        return back()->with('toast', [
            'type' => 'success',
            'message' => "{$movimiento->cantidad} de {$movimiento->item->nombre} dadas de baja en {$vehiculo->placa}.",
        ]);
    }

    /**
     * Lo que todavía sirve y la unidad ya no va a llevar vuelve al almacén:
     * sale de lo asignado y entra al stock como segunda mano, para no
     * comprar otro teniendo uno.
     */
    public function reingresar(StoreMovimientoEquipamientoRequest $request, Vehiculo $vehiculo, ReingresosDeEquipamiento $reingresos): RedirectResponse
    {
        $this->authorize('create', ConteoEquipamiento::class);

        /** @var array{item_equipamiento_id: int, cantidad: int, fecha: string, pieza_equipamiento_id?: int|null, motivo?: string|null} $datos */
        $datos = $request->safe()->except('para_recargar');
        $movimiento = $reingresos->registrar($vehiculo, [...$datos, 'para_recargar' => $request->boolean('para_recargar')], $request->user()?->id);

        return back()->with('toast', [
            'type' => 'success',
            'message' => "{$movimiento->cantidad} de {$movimiento->item->nombre} volvieron al almacén desde {$vehiculo->placa}.",
        ]);
    }

    /**
     * Un traslado, una baja o una devolución al almacén mal registrados no
     * se borran: se anulan. Si con eso alguna unidad quedara debiendo (ya
     * trasladó lo que recibió) o el almacén ya entregó lo devuelto, no se
     * puede.
     */
    public function anularMovimiento(AnularDocumentoRequest $request, MovimientoEquipamiento $movimiento, ReingresosDeEquipamiento $reingresos): RedirectResponse
    {
        $this->authorize('anularMovimiento', ConteoEquipamiento::class);

        abort_if($movimiento->estaAnulado() || $movimiento->tipo === TipoMovimientoEquipamiento::SaldoInicial, 404);

        if ($movimiento->tipo === TipoMovimientoEquipamiento::Reingreso) {
            $reingresos->anular($movimiento, $request->user()?->id, (string) $request->validated('motivo'));

            return back()->with('toast', ['type' => 'success', 'message' => 'Devolución al almacén anulada: volvió a la unidad.']);
        }

        $pieza = $movimiento->pieza;

        // La pieza ya siguió su camino: deshacer esto la traería de donde no está.
        if ($pieza !== null && ($movimiento->tipo === TipoMovimientoEquipamiento::Traslado
            ? $pieza->vehiculo_id !== $movimiento->vehiculo_destino_id || $pieza->baja_at !== null
            : $pieza->baja_at === null)) {
            throw ValidationException::withMessages([
                'motivo' => "{$pieza->codigo} ya tuvo otro movimiento después: anula primero el más reciente.",
            ]);
        }

        if ($movimiento->tipo === TipoMovimientoEquipamiento::Traslado && $movimiento->destino !== null
            && $this->equipamiento->asignado($movimiento->destino, $movimiento->item) < $movimiento->cantidad) {
            throw ValidationException::withMessages([
                'motivo' => "{$movimiento->destino->placa} ya no tiene lo que recibió: no se puede deshacer el traslado.",
            ]);
        }

        $movimiento->update([
            'anulado_at' => now(),
            'anulado_por' => $request->user()?->id,
            'motivo_anulacion' => $request->validated('motivo'),
        ]);

        // La pieza vuelve a la unidad de la que salió.
        $pieza?->update(['vehiculo_id' => $movimiento->vehiculo_id, 'baja_at' => null]);

        return back()->with('toast', ['type' => 'success', 'message' => "{$movimiento->tipo->label()} anulado."]);
    }

    /**
     * Hasta cuándo vale el extintor o el botiquín de la unidad.
     */
    public function vencimiento(Request $request, Vehiculo $vehiculo): RedirectResponse
    {
        $this->authorize('create', ConteoEquipamiento::class);

        $datos = $request->validate([
            'item_equipamiento_id' => ['required', 'integer', Rule::exists('items_equipamiento', 'id')->where('activo', true)->where('lleva_vencimiento', true)],
            'vence_el' => ['required', 'date'],
        ], [
            'item_equipamiento_id.exists' => 'Ese ítem no lleva fecha de vencimiento.',
            'vence_el.required' => 'Anota la fecha de vencimiento.',
        ]);

        // Lo que va pieza por pieza lleva la fecha en cada pieza.
        if (ItemEquipamiento::query()->whereKey($datos['item_equipamiento_id'])->value('por_pieza')) {
            PiezaEquipamiento::query()
                ->enUso()
                // Las de la unidad: también las que van en la carreta que jala.
                ->whereIn('vehiculo_id', array_filter([$vehiculo->id, $this->equipamiento->paraVehiculo($vehiculo)['carreta_id']]))
                ->where('item_equipamiento_id', $datos['item_equipamiento_id'])
                ->update(['vence_el' => $datos['vence_el']]);
        } else {
            VencimientoEquipamiento::query()->updateOrCreate(
                ['vehiculo_id' => $vehiculo->id, 'item_equipamiento_id' => $datos['item_equipamiento_id']],
                ['vence_el' => $datos['vence_el'], 'user_id' => $request->user()?->id],
            );
        }

        return back()->with('toast', ['type' => 'success', 'message' => 'Vencimiento guardado.']);
    }

    /**
     * El catálogo con sus mínimos. Un ítem quitado deja de contarse, pero no
     * se borra: sus conteos anteriores lo siguen nombrando. Cada ítem queda
     * con su artículo en el almacén.
     */
    public function actualizarCatalogo(UpdateItemsEquipamientoRequest $request, ArticulosDeEquipamiento $articulos): RedirectResponse
    {
        $this->authorize('configurar', ConteoEquipamiento::class);

        $items = $request->items();

        DB::transaction(function () use ($items, $articulos): void {
            $quedan = [];

            foreach ($items as $orden => $datos) {
                $item = ItemEquipamiento::query()->updateOrCreate(
                    ['id' => $datos['id']],
                    [
                        'nombre' => $datos['nombre'],
                        'minimo' => $datos['minimo'],
                        'orden' => $orden + 1,
                        'activo' => true,
                        // Lo que no llega se queda como estaba (o por defecto).
                        ...($datos['aplica_a'] === null ? [] : ['aplica_a' => $datos['aplica_a']]),
                        ...($datos['lleva_vencimiento'] === null ? [] : ['lleva_vencimiento' => $datos['lleva_vencimiento']]),
                        ...($datos['por_pieza'] === null ? [] : ['por_pieza' => $datos['por_pieza']]),
                    ],
                );

                $quedan[] = $item->id;
            }

            ItemEquipamiento::query()->whereNotIn('id', $quedan)->update(['activo' => false]);

            $articulos->asegurar();
        });

        return back()->with('toast', ['type' => 'success', 'message' => 'Dotación guardada.']);
    }

    private function registrar(StoreMovimientoEquipamientoRequest $request, Vehiculo $vehiculo, TipoMovimientoEquipamiento $tipo): MovimientoEquipamiento
    {
        $datos = $request->validated();

        $pieza = PiezaEquipamiento::query()
            ->enUso()
            ->where('vehiculo_id', $vehiculo->id)
            ->where('item_equipamiento_id', $datos['item_equipamiento_id'])
            ->whereKey($datos['pieza_equipamiento_id'] ?? null)
            ->first();

        return DB::transaction(function () use ($request, $vehiculo, $tipo, $datos, $pieza): MovimientoEquipamiento {
            // La pieza sigue al movimiento: cambia de unidad o queda de baja.
            $pieza?->update($tipo === TipoMovimientoEquipamiento::Traslado
                ? ['vehiculo_id' => $datos['vehiculo_destino_id']]
                : ['baja_at' => now()]);

            return MovimientoEquipamiento::create([
                'vehiculo_id' => $vehiculo->id,
                'item_equipamiento_id' => $datos['item_equipamiento_id'],
                'pieza_equipamiento_id' => $pieza?->id,
                'tipo' => $tipo,
                'cantidad' => $datos['cantidad'],
                'fecha' => $datos['fecha'],
                'vehiculo_destino_id' => $datos['vehiculo_destino_id'] ?? null,
                'motivo' => $datos['motivo'] ?? null,
                'user_id' => $request->user()?->id,
            ])->load(['item', 'destino']);
        });
    }

    /**
     * Las fotos más recientes de cada ítem de la unidad: las del último
     * levantamiento en que se le tomó alguna, en el tracto o en la carreta
     * que jala.
     *
     * @return array<int, list<array{id: int, url: string}>>
     */
    private function ultimasFotos(Vehiculo $vehiculo, ?int $carretaId): array
    {
        return collect(app(LevantamientoDeUnidad::class)->ultimosConFotos(array_values(array_filter([$vehiculo->id, $carretaId]))))
            ->map(fn (DetalleConteoEquipamiento $detalle): array => $this->fotos($detalle))
            ->all();
    }

    /**
     * @return list<array{id: int, url: string}>
     */
    private function fotos(DetalleConteoEquipamiento $detalle): array
    {
        return array_values($detalle->getMedia('fotos')
            ->map(fn (Media $foto): array => ['id' => $foto->id, 'url' => $foto->getUrl()])
            ->all());
    }

    /**
     * @param  EstadoUnidadEquipada  $estado
     * @return non-empty-array<string, mixed>
     */
    private function tarjeta(Vehiculo $unidad, array $estado): array
    {
        return [
            'id' => $unidad->id,
            'placa' => $unidad->placa,
            'marca' => $unidad->marca,
            'tipo' => $unidad->tipo->value,
            ...$this->estado($estado),
        ];
    }

    /**
     * Primero a las que les falta algo, y entre esas la que más.
     *
     * @param  Collection<int, non-empty-array<string, mixed>>  $tarjetas
     * @return list<non-empty-array<string, mixed>>
     */
    private function ordenadas(Collection $tarjetas): array
    {
        return array_values($tarjetas
            // Una unidad sin ningún ítem que le aplique no tiene qué mostrar.
            ->filter(fn (array $tarjeta): bool => $tarjeta['items'] !== [])
            ->sortBy([
                fn (array $a, array $b): int => $a['prioridad'] <=> $b['prioridad'],
                fn (array $a, array $b): int => $b['faltan'] <=> $a['faltan'],
                fn (array $a, array $b): int => $a['placa'] <=> $b['placa'],
            ])
            ->all());
    }

    /**
     * @param  EstadoUnidadEquipada  $estado
     * @return array<string, mixed>
     */
    private function estado(array $estado): array
    {
        return [
            'conteo_fecha' => $estado['conteo']['fecha'] ?? null,
            'items' => $estado['items'],
            'faltan' => $estado['faltan'],
            'vencidos' => $estado['vencidos'],
            'estado' => $estado['estado']->value,
            'estado_label' => $estado['estado']->label(),
            'prioridad' => $estado['estado']->prioridad(),
        ];
    }

    /**
     * @return list<array{id: int, nombre: string, minimo: int|null, aplica_a: string, lleva_vencimiento: bool, por_pieza: bool, articulo: string|null}>
     */
    private function catalogo(): array
    {
        return array_values(ItemEquipamiento::query()
            ->vigentes()
            ->with('articulo:id,codigo')
            ->get()
            ->map(fn (ItemEquipamiento $item): array => [
                'id' => $item->id,
                'nombre' => $item->nombre,
                'minimo' => $item->minimo,
                'aplica_a' => $item->aplica_a->value,
                'lleva_vencimiento' => $item->lleva_vencimiento,
                'por_pieza' => $item->por_pieza,
                'articulo' => $item->articulo?->codigo,
            ])
            ->all());
    }
}
