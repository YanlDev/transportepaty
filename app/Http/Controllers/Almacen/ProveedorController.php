<?php

namespace App\Http\Controllers\Almacen;

use App\Enums\EstadoValeCompra;
use App\Enums\Moneda;
use App\Enums\Permiso;
use App\Http\Controllers\Almacen\Concerns\CatalogosAlmacen;
use App\Http\Controllers\Controller;
use App\Http\Requests\Almacen\ProveedorRequest;
use App\Models\Proveedor;
use App\Models\User;
use App\Models\ValeCompra;
use App\Models\ValeGasto;
use App\Policies\ValeGastoPolicy;
use App\Services\FichaDeProveedor;
use App\Services\Sunat\ConsultaDeRuc;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * El padrón de proveedores, con cuánto se les compró, y la ficha de cada
 * uno: sus pedidos, sus pagos y lo que se le compra.
 */
class ProveedorController extends Controller
{
    use CatalogosAlmacen;

    public function index(Request $request, FichaDeProveedor $ficha): Response
    {
        $this->authorize('viewAny', Proveedor::class);

        $veCostos = $this->veCostos($request->user());
        $veCompras = $this->veCompras($request->user());
        $veGastos = $this->veGastos($request->user());
        $veLoPedido = $veCompras || $veGastos;
        $filtros = [
            'buscar' => $request->string('buscar')->trim()->value(),
            // «frecuentes» pone arriba a quien más pedidos y vales firmes tiene.
            'orden' => $veLoPedido && $request->string('orden')->value() === 'frecuentes' ? 'frecuentes' : null,
        ];

        $proveedores = Proveedor::query()
            ->when($filtros['buscar'] !== '', fn ($query) => $query->buscar($filtros['buscar']))
            ->when($filtros['orden'] === 'frecuentes', fn (Builder $query) => $this->primeroLosFrecuentes($query, $veCompras, $veGastos))
            ->withCount(['ingresos' => fn ($query) => $query->vigentes()])
            ->withSum(['ingresos' => fn ($query) => $query->vigentes()], 'costo_total')
            ->withMax(['ingresos' => fn ($query) => $query->vigentes()], 'fecha')
            ->withSum(['ingresos as comprado_usd' => fn ($query) => $query->vigentes()->where('moneda', Moneda::Dolares)], 'total')
            ->orderByDesc('activo')
            ->orderBy('razon_social')
            ->paginate(30)
            ->withQueryString();

        // Lo pedido y lo que se debe, solo de los proveedores de esta página.
        $resumenes = $veLoPedido ? $ficha->resumenes($proveedores->modelKeys(), $veCompras, $veGastos) : [];

        $proveedores->through(fn (Proveedor $proveedor): array => [
            'id' => $proveedor->id,
            'ruc' => $proveedor->ruc,
            'razon_social' => $proveedor->razon_social,
            'nombre_comercial' => $proveedor->nombre_comercial,
            'contacto' => $proveedor->contacto,
            'telefono' => $proveedor->telefono,
            'email' => $proveedor->email,
            'direccion' => $proveedor->direccion,
            'condicion_pago' => $proveedor->condicion_pago,
            'cuenta_pago' => $proveedor->cuenta_pago,
            'notas' => $proveedor->notas,
            'activo' => $proveedor->activo,
            'compras' => (int) $proveedor->getAttribute('ingresos_count'),
            'comprado' => $this->costo($veCostos, (float) $proveedor->getAttribute('ingresos_sum_costo_total')),
            'ultima_compra' => $proveedor->getAttribute('ingresos_max_fecha'),
            // Lo comprado en dólares, en dólares y con IGV: como dicen sus facturas.
            'comprado_usd' => $this->costo($veCostos, (float) $proveedor->getAttribute('comprado_usd')),
            // Por sus pedidos de compra y los vales de gasto con su RUC;
            // null si la persona no ve ni unos ni otros.
            'pedidos' => $veLoPedido ? ($resumenes[$proveedor->id] ?? ['documentos' => 0, 'ultimo' => null, 'montos' => []]) : null,
        ]);

        return Inertia::render('almacen/proveedores/index', [
            'proveedores' => $proveedores,
            'filtros' => $filtros,
            'veCompras' => $veLoPedido,
        ]);
    }

    /**
     * La ficha de un proveedor. Sus datos los ve quien entra al almacén; lo
     * que se le pidió y se le pagó, quien ve las compras o los gastos, cada
     * quien lo suyo.
     */
    public function show(Request $request, Proveedor $proveedor, FichaDeProveedor $ficha): Response
    {
        $this->authorize('view', $proveedor);

        $veCompras = $this->veCompras($request->user());
        $veGastos = $this->veGastos($request->user());

        return Inertia::render('almacen/proveedores/show', [
            'proveedor' => [
                'id' => $proveedor->id,
                'ruc' => $proveedor->ruc,
                'razon_social' => $proveedor->razon_social,
                'nombre_comercial' => $proveedor->nombre_comercial,
                'contacto' => $proveedor->contacto,
                'telefono' => $proveedor->telefono,
                'email' => $proveedor->email,
                'direccion' => $proveedor->direccion,
                'condicion_pago' => $proveedor->condicion_pago,
                'cuenta_pago' => $proveedor->cuenta_pago,
                'notas' => $proveedor->notas,
                'activo' => $proveedor->activo,
                'recepciones' => $proveedor->ingresos()->vigentes()->count(),
            ],
            'compras' => $veCompras || $veGastos ? $ficha->de($proveedor, $veCompras, $veGastos) : null,
        ]);
    }

    public function store(ProveedorRequest $request): RedirectResponse
    {
        $this->authorize('create', Proveedor::class);

        $proveedor = Proveedor::create($request->validated());

        // Quien lo creó desde una compra lo encuentra ya elegido.
        Inertia::flash('proveedor_creado', ['id' => $proveedor->id]);

        return back()->with('toast', ['type' => 'success', 'message' => "Proveedor {$proveedor->nombre()} registrado."]);
    }

    public function update(ProveedorRequest $request, Proveedor $proveedor): RedirectResponse
    {
        $this->authorize('update', $proveedor);

        $proveedor->update($request->validated());

        return back()->with('toast', ['type' => 'success', 'message' => 'Proveedor actualizado.']);
    }

    /**
     * Los datos de un RUC según SUNAT, para llenar el formulario sin
     * escribirlos. Sale por la sesión SOL de la empresa (la misma que emite
     * las guías): la consulta pública de RUC no deja pasar a un programa.
     *
     * Responde siempre 200 y dice si lo encontró: que SUNAT no conteste no es
     * un error de la pantalla, el proveedor se llena a mano como siempre.
     */
    public function consultarRuc(string $ruc, ConsultaDeRuc $sunat): JsonResponse
    {
        $this->authorize('create', Proveedor::class);

        return response()->json($sunat->de($ruc));
    }

    private function veCompras(?User $usuario): bool
    {
        return $usuario?->checkPermissionTo(Permiso::ComprasVer) ?? false;
    }

    /**
     * Los vales de gasto de todas las áreas los ve gerencia, no quien solo
     * pide los suyos.
     */
    private function veGastos(?User $usuario): bool
    {
        return $usuario !== null && app(ValeGastoPolicy::class)->veTodos($usuario);
    }

    /**
     * Arriba, quien más pedidos de compra y vales de gasto firmes tiene,
     * contando solo lo que la persona puede ver.
     *
     * @param  Builder<Proveedor>  $query
     */
    private function primeroLosFrecuentes(Builder $query, bool $veCompras, bool $veGastos): void
    {
        $conteos = collect([$veCompras ? ValeCompra::query() : null, $veGastos ? ValeGasto::query() : null])
            ->filter()
            ->map(fn (Builder $documentos) => $documentos
                ->vigentes()
                ->where('estado', EstadoValeCompra::Aprobado)
                ->whereColumn('proveedor_id', 'proveedores.id')
                ->selectRaw('count(*)'));

        $query->orderByRaw(
            $conteos->map(fn (Builder $conteo): string => "({$conteo->toSql()})")->implode(' + ').' desc',
            $conteos->flatMap(fn (Builder $conteo): array => $conteo->getBindings())->all(),
        );
    }
}
