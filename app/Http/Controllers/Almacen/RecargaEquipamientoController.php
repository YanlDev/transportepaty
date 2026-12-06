<?php

namespace App\Http\Controllers\Almacen;

use App\Http\Controllers\Controller;
use App\Http\Requests\Almacen\EnviarRecargaRequest;
use App\Http\Requests\Almacen\RecibirRecargaRequest;
use App\Models\Articulo;
use App\Models\CategoriaGasto;
use App\Models\IngresoAlmacen;
use App\Models\RecargaEquipamiento;
use App\Models\SalidaAlmacen;
use App\Models\ValeGasto;
use App\Services\RecargasDeEquipamiento;
use App\Services\RelojOperativo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Las recargas de extintores, del lado del almacén: lo que espera recarga
 * se le lleva a un proveedor, y al volver queda listo para entregar. El
 * gasto se pide con un vale de gasto, desde el mismo envío.
 */
class RecargaEquipamientoController extends Controller
{
    public function __construct(private readonly RecargasDeEquipamiento $recargas) {}

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Articulo::class);

        $usuario = $request->user();

        return Inertia::render('almacen/recargas/index', [
            ...$this->recargas->bandeja(),
            'puedeEnviar' => $usuario?->can('create', SalidaAlmacen::class) ?? false,
            'puedeRecibir' => $usuario?->can('create', IngresoAlmacen::class) ?? false,
            'puedePedirVale' => $usuario?->can('create', ValeGasto::class) ?? false,
            // Para pedir el vale de gasto de un envío sin salir de acá.
            'categoriasDeGasto' => CategoriaGasto::query()->where('activa', true)->orderBy('nombre')->get(['id', 'nombre']),
            'hoy' => RelojOperativo::hoy(),
        ]);
    }

    public function store(EnviarRecargaRequest $request): RedirectResponse
    {
        $this->authorize('create', SalidaAlmacen::class);

        $datos = $request->validated();
        $recarga = $this->recargas->enviar(
            array_values(array_map(intval(...), $datos['piezas'])),
            $datos['proveedor'],
            $datos['fecha'],
            $datos['observacion'] ?? null,
            $request->user()?->id,
        );

        return back()->with('toast', [
            'type' => 'success',
            'message' => "Envío {$recarga->numero()}: ".count($datos['piezas']).' en recarga con '.$recarga->proveedor.'.',
        ]);
    }

    public function recibir(RecibirRecargaRequest $request, RecargaEquipamiento $recarga): RedirectResponse
    {
        $this->authorize('create', IngresoAlmacen::class);

        $datos = $request->validated();

        $this->recargas->recibir(
            $recarga,
            $datos['vencimientos'],
            $datos['fecha'],
            isset($datos['costo']) ? (float) $datos['costo'] : null,
            $request->user()?->id,
        );

        return back()->with('toast', ['type' => 'success', 'message' => "Envío {$recarga->numero()} recibido: ya se pueden entregar."]);
    }

    /**
     * El envío registrado por error: lo suyo vuelve a estar por recargar.
     */
    public function destroy(RecargaEquipamiento $recarga): RedirectResponse
    {
        $this->authorize('create', SalidaAlmacen::class);

        $numero = $recarga->numero();

        try {
            $this->recargas->deshacer($recarga);
        } catch (ValidationException $rechazo) {
            return back()->with('toast', ['type' => 'error', 'message' => $rechazo->getMessage()]);
        }

        return back()->with('toast', ['type' => 'success', 'message' => "Envío {$numero} deshecho: vuelven a estar por recargar."]);
    }
}
