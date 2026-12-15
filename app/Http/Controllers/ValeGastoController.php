<?php

namespace App\Http\Controllers;

use App\Enums\AreaGasto;
use App\Enums\EstadoValeCompra;
use App\Enums\MedioPago;
use App\Enums\Permiso;
use App\Http\Requests\Almacen\AnularDocumentoRequest;
use App\Http\Requests\PagarValeGastoRequest;
use App\Http\Requests\PonerProveedorAlValeRequest;
use App\Http\Requests\RebajaAcordadaRequest;
use App\Http\Requests\ValeGastoRequest;
use App\Models\CategoriaGasto;
use App\Models\Conductor;
use App\Models\RecargaEquipamiento;
use App\Models\User;
use App\Models\ValeGasto;
use App\Models\Vehiculo;
use App\Policies\ValeGastoPolicy;
use App\Services\AlertasDeGastos;
use App\Services\FileUploadService;
use App\Services\PadronDeProveedores;
use App\Services\PdfDelValeDeGasto;
use App\Services\RelojOperativo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Los vales de gasto: cualquier área pide plata para algo que no pasa por el
 * almacén, diciendo en qué categoría cae y para qué es; gerencia lo aprueba
 * o lo rechaza. Quien pide ve los suyos; gerencia, todos.
 */
class ValeGastoController extends Controller
{
    public function __construct(
        private readonly FileUploadService $subidas,
        private readonly AlertasDeGastos $alertas,
        private readonly ValeGastoPolicy $policy,
        private readonly PadronDeProveedores $padron,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', ValeGasto::class);

        /** @var User $usuario */
        $usuario = $request->user();
        $veTodos = $this->policy->veTodos($usuario);

        $estado = EstadoValeCompra::tryFrom($request->string('estado')->value());
        $area = AreaGasto::tryFrom($request->string('area')->value());
        $categoria = $request->integer('categoria') ?: null;

        $propios = fn ($query) => $query->when(! $veTodos, fn ($query) => $query->where('solicitado_por', $usuario->id));

        $vales = ValeGasto::query()
            ->with(['categoria:id,nombre', 'proveedor:id,ruc,razon_social,nombre_comercial', 'solicitante:id,name', 'vehiculos:id,placa,tipo', 'conductores:id,nombres,apellidos'])
            ->tap($propios)
            ->when($estado !== null, fn ($query) => $query->vigentes()->where('estado', $estado))
            ->when($area !== null, fn ($query) => $query->where('area', $area))
            ->when($categoria !== null, fn ($query) => $query->where('categoria_gasto_id', $categoria))
            ->orderByDesc('id')
            ->paginate(30)
            ->withQueryString()
            ->through(fn (ValeGasto $vale): array => $this->cabecera($vale));

        $puedeCategorias = $usuario->can('administrar', CategoriaGasto::class);

        return Inertia::render('gastos/index', [
            'vales' => $vales,
            'filtros' => ['estado' => $estado?->value, 'area' => $area?->value, 'categoria' => $categoria],
            'estados' => EstadoValeCompra::options(),
            'areas' => AreaGasto::options(),
            'categorias' => CategoriaGasto::query()->activas()->get(['id', 'nombre']),
            // Con las desactivadas y cuántos vales tiene cada una, para quien las administra.
            'todasLasCategorias' => $puedeCategorias
                ? CategoriaGasto::query()->withCount('vales')->orderByDesc('activa')->orderBy('nombre')->get()
                    ->map(fn (CategoriaGasto $categoria): array => [
                        'id' => $categoria->id,
                        'nombre' => $categoria->nombre,
                        'activa' => $categoria->activa,
                        'vales' => $categoria->vales_count,
                    ])->all()
                : null,
            // Para decir de qué es el gasto: un tracto, una carreta o un conductor.
            'vehiculos' => Vehiculo::query()->orderBy('placa')->get(['id', 'placa', 'tipo'])
                ->map(fn (Vehiculo $vehiculo): array => ['id' => $vehiculo->id, 'placa' => $vehiculo->placa, 'tipo' => $vehiculo->tipo->value])->all(),
            'conductores' => Conductor::query()->orderBy('apellidos')->orderBy('nombres')->get(['id', 'nombres', 'apellidos'])
                ->map(fn (Conductor $conductor): array => ['id' => $conductor->id, 'nombre' => $conductor->nombre_completo])->all(),
            'areaDelUsuario' => AreaGasto::deUsuario($usuario)->value,
            'porAprobar' => ValeGasto::query()->vigentes()->tap($propios)->where('estado', EstadoValeCompra::Solicitado)->count(),
            'porPagar' => ValeGasto::query()->porPagar()->tap($propios)->count(),
            'veTodos' => $veTodos,
            'puedeSolicitar' => $usuario->can('create', ValeGasto::class),
            'maximoKb' => (int) config('uploads.imagenes.max_kb'),
        ]);
    }

    public function store(ValeGastoRequest $request): RedirectResponse
    {
        $this->authorize('create', ValeGasto::class);

        /** @var User $usuario */
        $usuario = $request->user();
        $datos = $request->validated();

        // Con RUC, el gasto queda a nombre de su proveedor: el del padrón
        // o, si es nuevo, el que se registra con lo que dice SUNAT.
        $proveedor = isset($datos['ruc']) ? $this->padron->conRuc($datos['ruc']) : null;

        $vale = DB::transaction(function () use ($request, $usuario, $datos, $proveedor): ValeGasto {
            $loAprueba = $usuario->checkPermissionTo(Permiso::GastosAprobar);

            $vale = ValeGasto::create([
                'estado' => $loAprueba ? EstadoValeCompra::Aprobado : EstadoValeCompra::Solicitado,
                'aprobado_por' => $loAprueba ? $usuario->id : null,
                'aprobado_at' => $loAprueba ? now() : null,
                'area' => $datos['area'] ?? AreaGasto::deUsuario($usuario)->value,
                'categoria_gasto_id' => $datos['categoria_gasto_id'],
                'concepto' => $datos['concepto'],
                'motivo' => $datos['motivo'],
                'monto' => $datos['monto'],
                'beneficiario' => $datos['beneficiario'],
                'proveedor_id' => $proveedor?->id,
                'solicitado_por' => $usuario->id,
            ]);

            $vale->vehiculos()->sync($datos['vehiculos'] ?? []);
            $vale->conductores()->sync($datos['conductores'] ?? []);

            // Pedido desde un envío a recargar: el envío queda con su vale.
            if (isset($datos['recarga_equipamiento_id'])) {
                RecargaEquipamiento::query()->whereKey($datos['recarga_equipamiento_id'])->update(['vale_gasto_id' => $vale->id]);
            }

            foreach ($request->file('sustento', []) as $indice => $archivo) {
                $this->subidas->guardar($vale, $archivo, 'sustento', "sustento.{$indice}");
            }

            return $vale;
        });

        // Gerencia no espera a nadie para lo suyo: su vale nace aprobado.
        if ($vale->estado === EstadoValeCompra::Aprobado) {
            return to_route('gastos.show', $vale)
                ->with('toast', ['type' => 'success', 'message' => "{$vale->numero()} pedido y aprobado: ya se puede hacer el gasto."]);
        }

        $this->alertas->porAprobar($vale, $usuario);

        return to_route('gastos.show', $vale)
            ->with('toast', ['type' => 'success', 'message' => "{$vale->numero()} pedido: queda por aprobar."]);
    }

    public function show(Request $request, ValeGasto $vale): Response
    {
        $this->authorize('view', $vale);

        $vale->load(['categoria:id,nombre', 'proveedor:id,ruc,razon_social,nombre_comercial', 'solicitante:id,name', 'aprobador:id,name', 'rechazadoPor:id,name', 'anuladoPor:id,name', 'pagadoPor:id,name', 'rebajadoPor:id,name', 'vehiculos:id,placa,tipo', 'conductores:id,nombres,apellidos', 'media']);

        $usuario = $request->user();
        $puedeCorregir = $usuario?->can('corregir', $vale) ?? false;

        return Inertia::render('gastos/show', [
            'vale' => [
                ...$this->cabecera($vale),
                'motivo' => $vale->motivo,
                'aprobado_por' => $vale->aprobador?->name,
                'aprobado_at' => $vale->aprobado_at?->toIso8601String(),
                'rechazado_por' => $vale->rechazadoPor?->name,
                'rechazado_at' => $vale->rechazado_at?->toIso8601String(),
                'motivo_rechazo' => $vale->motivo_rechazo,
                'anulado_por' => $vale->anuladoPor?->name,
                'anulado_at' => $vale->anulado_at?->toIso8601String(),
                'motivo_anulacion' => $vale->motivo_anulacion,
                'sustento' => $vale->getMedia('sustento')->map(fn (Media $archivo): array => [
                    'id' => $archivo->id,
                    'nombre' => $archivo->name,
                    'url' => route('gastos.archivo', [$vale, $archivo]),
                ])->values()->all(),
                // Cómo se pagó; null mientras no se anote el pago.
                'pago' => $vale->estaPagado() ? [
                    'fecha' => $vale->fecha_pago?->toDateString(),
                    'medio' => $vale->medio_pago?->label(),
                    'numero_operacion' => $vale->numero_operacion,
                    'voucher' => ($voucher = $vale->getFirstMedia('voucher')) ? route('gastos.archivo', [$vale, $voucher]) : null,
                    'por' => $vale->pagadoPor?->name,
                    'at' => $vale->pagado_at?->toIso8601String(),
                ] : null,
                // Lo que se cotizó y la rebaja que dio el proveedor; null si no hubo.
                'rebaja' => $vale->monto_cotizado === null ? null : [
                    'cotizado' => (float) $vale->monto_cotizado,
                    'motivo' => $vale->motivo_rebaja,
                    'por' => $vale->rebajadoPor?->name,
                    'at' => $vale->rebajado_at?->toIso8601String(),
                ],
                // La hoja con el QR: desde que está aprobado.
                'pdf' => $vale->estado === EstadoValeCompra::Aprobado && ! $vale->estaAnulado() ? route('gastos.pdf', $vale) : null,
            ],
            'puede' => [
                'aprobar' => $usuario?->can('aprobar', $vale) ?? false,
                'pagar' => $usuario?->can('pagar', $vale) ?? false,
                'ponerProveedor' => $usuario?->can('ponerProveedor', $vale) ?? false,
                // La ficha del proveedor es del almacén: el enlace, solo a quien entra.
                'verProveedor' => $vale->proveedor !== null && ($usuario?->can('view', $vale->proveedor) ?? false),
                'anular' => $usuario?->can('anular', $vale) ?? false,
                'corregir' => $puedeCorregir,
                'rebajar' => $usuario?->can('rebajar', $vale) ?? false,
            ],
            // Lo que necesita el formulario de corrección, solo a quien corrige.
            'correccion' => $puedeCorregir ? [
                'valores' => [
                    'area' => $vale->area->value,
                    'categoria_gasto_id' => (string) $vale->categoria_gasto_id,
                    'concepto' => $vale->concepto,
                    'motivo' => $vale->motivo,
                    'monto' => number_format((float) $vale->monto, 2, '.', ''),
                    'beneficiario' => $vale->beneficiario,
                    'ruc' => $vale->proveedor?->ruc ?? '',
                    'vehiculos' => $vale->vehiculos->pluck('id')->all(),
                    'conductores' => $vale->conductores->pluck('id')->all(),
                ],
                'sustentoActual' => $vale->getMedia('sustento')->count(),
                'vuelveAAprobacion' => $vale->estado === EstadoValeCompra::Aprobado && ! $usuario->checkPermissionTo(Permiso::GastosAprobar),
                'areas' => AreaGasto::options(),
                'categorias' => CategoriaGasto::query()->activas()->get(['id', 'nombre']),
                'vehiculos' => Vehiculo::query()->orderBy('placa')->get(['id', 'placa', 'tipo'])
                    ->map(fn (Vehiculo $vehiculo): array => ['id' => $vehiculo->id, 'placa' => $vehiculo->placa, 'tipo' => $vehiculo->tipo->value])->all(),
                'conductores' => Conductor::query()->orderBy('apellidos')->orderBy('nombres')->get(['id', 'nombres', 'apellidos'])
                    ->map(fn (Conductor $conductor): array => ['id' => $conductor->id, 'nombre' => $conductor->nombre_completo])->all(),
            ] : null,
            'medios' => MedioPago::options(),
            'hoy' => RelojOperativo::hoy(),
            'maximoKb' => (int) config('uploads.imagenes.max_kb'),
        ]);
    }

    /**
     * Todos los vales los aprueba gerencia, también los suyos.
     */
    public function aprobar(Request $request, ValeGasto $vale): RedirectResponse
    {
        $this->authorize('aprobar', $vale);

        $vale->update([
            'estado' => EstadoValeCompra::Aprobado,
            'aprobado_por' => $request->user()?->id,
            'aprobado_at' => now(),
        ]);

        $this->alertas->resuelto($vale, $request->user());

        return back()->with('toast', ['type' => 'success', 'message' => "{$vale->numero()} aprobado: ya se puede hacer el gasto."]);
    }

    public function rechazar(AnularDocumentoRequest $request, ValeGasto $vale): RedirectResponse
    {
        $this->authorize('aprobar', $vale);

        $vale->update([
            'estado' => EstadoValeCompra::Rechazado,
            'rechazado_por' => $request->user()?->id,
            'rechazado_at' => now(),
            'motivo_rechazo' => $request->validated('motivo'),
        ]);

        $this->alertas->resuelto($vale, $request->user());

        return back()->with('toast', ['type' => 'success', 'message' => "{$vale->numero()} rechazado."]);
    }

    /**
     * Corrige el vale entero. Si ya estaba aprobado y lo corrige quien no
     * aprueba, vuelve a aprobación: lo aprobado era otra cosa. Cambiar el
     * monto borra la rebaja que tuviera: el monto nuevo es el que vale.
     */
    public function corregir(ValeGastoRequest $request, ValeGasto $vale): RedirectResponse
    {
        $this->authorize('corregir', $vale);

        /** @var User $usuario */
        $usuario = $request->user();
        $datos = $request->validated();
        $nuevos = count($request->file('sustento', []));

        if ($nuevos > 0 && $vale->getMedia('sustento')->count() + $nuevos > 3) {
            throw ValidationException::withMessages(['sustento' => 'Hasta 3 archivos de sustento por vale: este ya tiene '.$vale->getMedia('sustento')->count().'.']);
        }

        $proveedor = isset($datos['ruc']) ? $this->padron->conRuc($datos['ruc']) : null;
        $vuelveAAprobacion = $vale->estado === EstadoValeCompra::Aprobado && ! $usuario->checkPermissionTo(Permiso::GastosAprobar);
        $cambiaElMonto = abs((float) $vale->monto - (float) $datos['monto']) >= 0.005;

        DB::transaction(function () use ($request, $vale, $datos, $proveedor, $vuelveAAprobacion, $cambiaElMonto): void {
            $vale->update([
                'area' => $datos['area'] ?? $vale->area->value,
                'categoria_gasto_id' => $datos['categoria_gasto_id'],
                'concepto' => $datos['concepto'],
                'motivo' => $datos['motivo'],
                'monto' => $datos['monto'],
                'beneficiario' => $datos['beneficiario'],
                'proveedor_id' => $proveedor?->id,
                ...($cambiaElMonto ? ['monto_cotizado' => null, 'motivo_rebaja' => null, 'rebajado_por' => null, 'rebajado_at' => null] : []),
                ...($vuelveAAprobacion ? ['estado' => EstadoValeCompra::Solicitado, 'aprobado_por' => null, 'aprobado_at' => null] : []),
            ]);

            $vale->vehiculos()->sync($datos['vehiculos'] ?? []);
            $vale->conductores()->sync($datos['conductores'] ?? []);

            foreach ($request->file('sustento', []) as $indice => $archivo) {
                $this->subidas->guardar($vale, $archivo, 'sustento', "sustento.{$indice}");
            }
        });

        if ($vuelveAAprobacion) {
            $this->alertas->porAprobar($vale, $usuario);

            return back()->with('toast', ['type' => 'success', 'message' => "{$vale->numero()} corregido: vuelve a gerencia para aprobarlo."]);
        }

        return back()->with('toast', ['type' => 'success', 'message' => "{$vale->numero()} corregido."]);
    }

    /**
     * La rebaja que dio el proveedor después de aprobado: el monto baja, se
     * guarda lo cotizado y por qué, y el vale sigue aprobado.
     */
    public function rebajar(RebajaAcordadaRequest $request, ValeGasto $vale): RedirectResponse
    {
        $this->authorize('rebajar', $vale);

        $monto = round((float) $request->validated('monto'), 2);

        if ($monto >= (float) $vale->monto) {
            throw ValidationException::withMessages(['monto' => 'La rebaja tiene que bajar el monto: hoy es S/ '.number_format((float) $vale->monto, 2).'.']);
        }

        $vale->update([
            'monto_cotizado' => $vale->monto_cotizado ?? $vale->monto,
            'monto' => $monto,
            'motivo_rebaja' => $request->validated('motivo'),
            'rebajado_por' => $request->user()?->id,
            'rebajado_at' => now(),
        ]);

        return back()->with('toast', ['type' => 'success', 'message' => "{$vale->numero()}: rebaja acordada, ahora es S/ ".number_format($monto, 2).'.']);
    }

    /**
     * El vale aprobado se cierra al anotar su pago: cuándo, por qué medio y,
     * si pasó por el banco, con qué operación y su voucher.
     */
    public function pagar(PagarValeGastoRequest $request, ValeGasto $vale): RedirectResponse
    {
        $this->authorize('pagar', $vale);

        DB::transaction(function () use ($request, $vale): void {
            $vale->update([
                'fecha_pago' => $request->date('fecha'),
                'medio_pago' => $request->validated('medio'),
                'numero_operacion' => $request->validated('numero_operacion'),
                'pagado_at' => now(),
                'pagado_por' => $request->user()?->id,
            ]);

            if ($request->hasFile('voucher')) {
                $this->subidas->guardar($vale, $request->file('voucher'), 'voucher', 'voucher');
            }
        });

        $this->alertas->pagado($vale, $request->user());

        return back()->with('toast', ['type' => 'success', 'message' => "{$vale->numero()} pagado: el vale quedó cerrado."]);
    }

    /**
     * Lo que se sabe de un RUC, para quien pide un vale: si ya es proveedor
     * o qué dice SUNAT. Responde siempre 200 y dice si lo encontró.
     */
    public function consultarRuc(Request $request, string $ruc): JsonResponse
    {
        abort_unless(
            ($request->user()?->checkPermissionTo(Permiso::GastosSolicitar) ?? false)
                || ($request->user()?->checkPermissionTo(Permiso::GastosAprobar) ?? false),
            403,
        );

        return response()->json($this->padron->consultar($ruc));
    }

    /**
     * Pone (o corrige) el proveedor de un vale por su RUC. El nombre con
     * que se pidió el vale no se toca: es lo que se aprobó.
     */
    public function ponerProveedor(PonerProveedorAlValeRequest $request, ValeGasto $vale): RedirectResponse
    {
        $this->authorize('ponerProveedor', $vale);

        $proveedor = $this->padron->conRuc($request->validated('ruc'));

        $vale->update(['proveedor_id' => $proveedor->id]);

        return back()->with('toast', ['type' => 'success', 'message' => "{$vale->numero()} queda a nombre de {$proveedor->nombre()}."]);
    }

    /**
     * La hoja del vale con su QR: desde que está aprobado.
     */
    public function pdf(ValeGasto $vale, PdfDelValeDeGasto $pdf): HttpResponse
    {
        $this->authorize('view', $vale);

        abort_unless($vale->estado === EstadoValeCompra::Aprobado && ! $vale->estaAnulado(), 404);

        return $pdf->documento($vale)->download($pdf->nombre($vale));
    }

    public function anular(AnularDocumentoRequest $request, ValeGasto $vale): RedirectResponse
    {
        $this->authorize('anular', $vale);

        $vale->update([
            'anulado_at' => now(),
            'anulado_por' => $request->user()?->id,
            'motivo_anulacion' => $request->validated('motivo'),
        ]);

        return back()->with('toast', ['type' => 'success', 'message' => "{$vale->numero()} anulado."]);
    }

    /**
     * Un archivo de sustento del vale. Está en el disco privado: solo se
     * abre por acá.
     */
    public function archivo(Request $request, ValeGasto $vale, Media $archivo): StreamedResponse
    {
        $this->authorize('view', $vale);

        abort_unless($archivo->model_type === $vale->getMorphClass() && (int) $archivo->model_id === $vale->id, 404);

        return $archivo->toInlineResponse($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function cabecera(ValeGasto $vale): array
    {
        return [
            'id' => $vale->id,
            'numero' => $vale->numero(),
            'estado' => match (true) {
                $vale->estaAnulado() => 'anulado',
                $vale->estaPagado() => 'pagado',
                default => $vale->estado->value,
            },
            'estado_label' => $vale->situacion(),
            'area' => $vale->area->label(),
            'categoria' => $vale->categoria->nombre,
            'concepto' => $vale->concepto,
            'monto' => (float) $vale->monto,
            'beneficiario' => $vale->beneficiario,
            // El proveedor que factura, si se dio su RUC.
            'proveedor' => $vale->proveedor === null ? null : [
                'id' => $vale->proveedor->id,
                'nombre' => $vale->proveedor->nombre(),
                'ruc' => $vale->proveedor->ruc,
            ],
            // «Tracto VEP-897», «Carreta BCX-988», «Conductor Juan Pérez»;
            // vacío si es un gasto general del área.
            'destinos' => $vale->destinos(),
            'solicitado_por' => $vale->solicitante?->name,
            'solicitado' => $vale->created_at?->toIso8601String(),
        ];
    }
}
