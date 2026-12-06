<?php

namespace App\Http\Controllers\Almacen;

use App\Enums\EstadoValeCompra;
use App\Enums\Permiso;
use App\Enums\SituacionValeCompra;
use App\Enums\TipoValeCompra;
use App\Http\Controllers\Almacen\Concerns\CatalogosAlmacen;
use App\Http\Controllers\Controller;
use App\Models\Articulo;
use App\Models\CategoriaArticulo;
use App\Models\DetalleIngreso;
use App\Models\IngresoAlmacen;
use App\Models\SalidaAlmacen;
use App\Models\UbicacionAlmacen;
use App\Models\ValeCompra;
use App\Services\ExportadorAlmacen;
use App\Services\RecargasDeEquipamiento;
use App\Services\ReingresosDeEquipamiento;
use App\Services\RelojOperativo;
use App\Services\ReposicionesDeEquipamiento;
use App\Services\RepuestosDeOrden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * La portada del almacén: el stock de cada artículo, cuánto vale y qué está
 * por debajo del mínimo, con los accesos a ingresos, vales y conteos.
 */
class AlmacenController extends Controller
{
    use CatalogosAlmacen;

    public function __construct(
        private readonly RepuestosDeOrden $repuestos,
        private readonly ReposicionesDeEquipamiento $reposiciones,
    ) {}

    public function index(Request $request, ReingresosDeEquipamiento $reingresos, RecargasDeEquipamiento $recargas): Response
    {
        $this->authorize('viewAny', Articulo::class);

        $veCostos = $this->veCostos($request->user());
        $filtros = $this->filtros($request);

        $pagina = $this->consulta($filtros)
            ->with(['categoria', 'ubicacion'])
            ->orderBy('nombre')
            ->paginate(30)
            ->withQueryString();

        // Cuánto del stock de cada uno lo devolvió una unidad (segunda mano).
        $segundaMano = $reingresos->segundaMano(array_values($pagina->pluck('id')->all()));
        // Y cuánto no se puede entregar todavía: extintores que esperan recarga.
        $esperanRecarga = $recargas->noDisponibles();

        $articulos = $pagina
            ->through(fn (Articulo $articulo): array => [
                'id' => $articulo->id,
                'codigo' => $articulo->codigo,
                'nombre' => $articulo->nombre,
                'numero_parte' => $articulo->numero_parte,
                'marca' => $articulo->marca,
                'categoria' => $articulo->categoria?->nombre,
                'unidad' => $articulo->unidad->abreviatura(),
                'ubicacion' => $articulo->ubicacion?->nombre,
                'stock' => (float) $articulo->stock,
                'stock_minimo' => $articulo->stock_minimo === null ? null : (float) $articulo->stock_minimo,
                'segunda_mano' => $segundaMano[$articulo->id] ?? 0.0,
                'por_recargar' => $esperanRecarga[$articulo->id]['por_recargar'] ?? 0,
                'en_recarga' => $esperanRecarga[$articulo->id]['en_recarga'] ?? 0,
                'bajo_minimo' => $articulo->estaBajoMinimo(),
                'a_pedido' => $articulo->esAPedido(),
                'activo' => $articulo->activo,
                'costo_promedio' => $this->costo($veCostos, $articulo->costo_promedio),
                'valor' => $this->costo($veCostos, $articulo->valor),
            ]);

        $activos = Articulo::query()->where('activo', true);

        $usuario = $request->user();
        $entrega = $usuario?->can('create', SalidaAlmacen::class) ?? false;
        $pideCompras = $usuario?->can('create', ValeCompra::class) ?? false;
        $veCompras = $usuario?->can('viewAny', ValeCompra::class) ?? false;
        $recibe = $usuario?->can('create', IngresoAlmacen::class) ?? false;

        $pedidos = $veCompras
            ? ValeCompra::query()->vigentes()->with(['proveedor', 'detalles'])->whereIn('estado', [EstadoValeCompra::Solicitado, EstadoValeCompra::Aprobado])->orderBy('id')->get()
            : collect();
        $pedido = fn (ValeCompra $vale): array => [
            'id' => $vale->id,
            'numero' => $vale->numero(),
            'proveedor' => $vale->proveedor->nombre(),
            'total' => $veCostos ? (float) $vale->total : null,
            'moneda' => $vale->moneda->simbolo(),
            'emergencia' => $vale->tipo === TipoValeCompra::Emergencia,
            'puede_aprobar' => $usuario?->can('aprobar', $vale) ?? false,
        ];

        return Inertia::render('almacen/index', [
            // Lo que le toca hacer hoy a quien entra, según lo que puede
            // hacer: entregar a las órdenes, comprar lo que falta, aprobar
            // pedidos y recibir lo comprado.
            'porHacer' => [
                'entregas' => $entrega ? $this->repuestos->porEntregar() : null,
                'por_comprar' => $pideCompras ? $this->repuestos->porComprar() : null,
                // El equipamiento que taller pidió reponer en las unidades.
                'reposiciones' => $entrega || $pideCompras ? $this->reposiciones->porAtender() : null,
                'puede_entregar' => $entrega,
                'puede_pedir_compra' => $pideCompras,
                'por_aprobar' => $veCompras
                    ? $pedidos->filter(fn (ValeCompra $vale): bool => $vale->situacion() === SituacionValeCompra::PorAprobar)->map($pedido)->values()->all()
                    : null,
                'por_recibir' => $recibe
                    ? $pedidos->filter(fn (ValeCompra $vale): bool => in_array($vale->situacion(), [SituacionValeCompra::Vigente, SituacionValeCompra::Parcial], true))->map($pedido)->values()->all()
                    : null,
                // Lo que ya entró y todavía no tiene su comprobante.
                'sin_comprobante' => $recibe
                    ? IngresoAlmacen::query()->vigentes()->where('comprobante_pendiente', true)->with('proveedor')->orderBy('id')->get()
                        ->map(fn (IngresoAlmacen $ingreso): array => [
                            'id' => $ingreso->id,
                            'numero' => $ingreso->numero(),
                            'proveedor' => $ingreso->proveedor?->nombre() ?? '',
                            'fecha' => $ingreso->fecha->toDateString(),
                        ])->values()->all()
                    : null,
                'por_pagar' => ($usuario?->checkPermissionTo(Permiso::ComprasPagar) ?? false) ? ValeCompraController::porPagar() : null,
                'puede_catalogar' => $usuario?->can('create', Articulo::class) ?? false,
            ],
            'articulos' => $articulos,
            'filtros' => $filtros,
            'categorias' => CategoriaArticulo::query()->orderBy('nombre')->get(['id', 'nombre']),
            'ubicaciones' => UbicacionAlmacen::query()->orderBy('nombre')->get(['id', 'nombre']),
            // Lo que entró con fecha de vencimiento y vence en los próximos
            // 30 días (o ya venció), de artículos que todavía tienen stock. No
            // hay lotes: es un aviso para ir a mirar, no un saldo por fecha.
            'porVencer' => DetalleIngreso::query()
                ->whereNotNull('vence_el')
                ->whereDate('vence_el', '<=', RelojOperativo::fechaDeHoy()->addDays(30)->toDateString())
                ->whereIn('ingreso_almacen_id', IngresoAlmacen::query()->vigentes()->select('id'))
                ->whereIn('articulo_id', Articulo::query()->where('stock', '>', 0)->select('id'))
                ->with(['articulo:id,codigo,nombre', 'ingreso:id'])
                ->orderBy('vence_el')
                ->limit(20)
                ->get()
                ->map(fn (DetalleIngreso $detalle): array => [
                    'id' => $detalle->id,
                    'articulo_id' => $detalle->articulo_id,
                    'nombre' => $detalle->articulo->nombre,
                    'ingreso' => $detalle->ingreso->numero(),
                    'vence_el' => (string) $detalle->vence_el?->toDateString(),
                    'vencido' => $detalle->vence_el?->lt(RelojOperativo::fechaDeHoy()) ?? false,
                ])
                ->values()
                ->all(),
            'resumen' => [
                'articulos' => (clone $activos)->count(),
                'bajo_minimo' => (clone $activos)->bajoMinimo()->count(),
                'sin_stock' => (clone $activos)->agotados()->count(),
                // Todo lo que hay, aunque el artículo esté dado de baja: mientras
                // tenga stock, vale.
                'valor' => $this->costo($veCostos, Articulo::query()->sum('valor')),
                'baja_con_stock' => Articulo::query()->where('activo', false)->where('stock', '>', 0)->count(),
                'ingresos_mes' => IngresoAlmacen::query()->vigentes()->whereDate('fecha', '>=', RelojOperativo::inicioDelMes()->toDateString())->count(),
                'salidas_mes' => SalidaAlmacen::query()->vigentes()->whereDate('fecha', '>=', RelojOperativo::inicioDelMes()->toDateString())->count(),
            ],
        ]);
    }

    /**
     * El stock valorizado en Excel, con los mismos filtros de la pantalla.
     */
    public function exportar(Request $request, ExportadorAlmacen $exportador): BinaryFileResponse
    {
        $this->authorize('viewAny', Articulo::class);

        $ruta = tempnam(sys_get_temp_dir(), 'stock');

        $exportador->stock(
            $this->consulta($this->filtros($request))->with(['categoria', 'ubicacion'])->orderBy('nombre')->get(),
            $this->veCostos($request->user()),
            $ruta,
        );

        return response()
            ->download($ruta, 'stock-almacen-'.now()->format('Y-m-d').'.xlsx')
            ->deleteFileAfterSend();
    }

    /**
     * @return array{buscar: string, categoria: string, ubicacion: string, estado: string}
     */
    private function filtros(Request $request): array
    {
        return [
            'buscar' => $request->string('buscar')->trim()->value(),
            'categoria' => $request->string('categoria')->value(),
            'ubicacion' => $request->string('ubicacion')->value(),
            'estado' => $request->string('estado')->value(),
        ];
    }

    /**
     * @param  array{buscar: string, categoria: string, ubicacion: string, estado: string}  $filtros
     * @return Builder<Articulo>
     */
    private function consulta(array $filtros): Builder
    {
        return Articulo::query()
            ->where('activo', $filtros['estado'] !== 'inactivos')
            ->when($filtros['buscar'] !== '', fn (Builder $query) => $query->buscar($filtros['buscar']))
            ->when($filtros['categoria'] !== '', fn (Builder $query) => $query->where('categoria_articulo_id', (int) $filtros['categoria']))
            ->when($filtros['ubicacion'] !== '', fn (Builder $query) => $query->where('ubicacion_almacen_id', (int) $filtros['ubicacion']))
            ->when($filtros['estado'] === 'bajo_minimo', fn (Builder $query) => $query->bajoMinimo())
            ->when($filtros['estado'] === 'sin_stock', fn (Builder $query) => $query->agotados())
            ->when($filtros['estado'] === 'con_stock', fn (Builder $query) => $query->where('stock', '>', 0));
    }
}
