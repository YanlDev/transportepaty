<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\BandejaDeGerencia;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * La bandeja de gerencia: todo lo que espera su aprobación o su pago, sea
 * un pedido de compra o un vale de gasto. Cada fila lleva a su ficha, que es
 * donde se aprueba, se rechaza o se anota el pago.
 */
class AprobacionesController extends Controller
{
    public function index(Request $request, BandejaDeGerencia $bandeja): Response
    {
        /** @var User $usuario */
        $usuario = $request->user();

        abort_unless($bandeja->laUsa($usuario), 403);

        return Inertia::render('aprobaciones/index', [
            'porAprobar' => $bandeja->porAprobar($usuario),
            'porPagar' => $bandeja->porPagar($usuario),
        ]);
    }
}
