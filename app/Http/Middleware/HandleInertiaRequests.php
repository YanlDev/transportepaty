<?php

namespace App\Http\Middleware;

use App\Http\Controllers\AlertaController;
use App\Services\BandejaDeGerencia;
use App\Services\PendientesDelInicio;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Middleware;
use Symfony\Component\HttpFoundation\Response;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Los controladores avisan con `->with('toast', [...])`, pero Inertia v3
     * solo manda al cliente lo que pasa por `Inertia::flash()`: sin este
     * puente el aviso se quedaba en la sesión y nunca salía en pantalla.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->hasSession() && $request->session()->has('toast') && ! array_key_exists('toast', Inertia::getFlashed($request))) {
            Inertia::flash('toast', $request->session()->get('toast'));
        }

        return parent::handle($request, $next);
    }

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            // trpatytest.aveja.cloud corre con los datos copiados de prod: sin
            // la franja de aviso, alguien podría cargar ahí algo real.
            'esAmbientePrueba' => app()->environment('staging'),
            'auth' => [
                'user' => $user,
                'roles' => $user ? $user->getRoleNames()->all() : [],
                // Los del rol más los sueltos del usuario: es lo que chequean
                // las policies, así que el menú y los botones leen lo mismo.
                'permisos' => $user ? $user->getAllPermissions()->pluck('name')->values()->all() : [],
            ],
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            // El número junto a Taller, Abastecimiento y Programación. Se
            // calcula a lo más una vez por minuto por usuario: va en todas
            // las páginas.
            // La campanita: cuántas alertas faltan leer y las últimas. Se
            // pide de nuevo cada minuto desde la página abierta. Va con nombre
            // propio (no «alertas») para no chocar con el prop de la bandeja
            // en `/alertas`, que se llama igual y la dejaría sin datos.
            'campanita' => fn (): ?array => $user ? AlertaController::campanita($request) : null,
            'pendientesMenu' => fn (): array => $user
                ? Cache::remember("pendientes-menu:{$user->id}", 60, fn (): array => [
                    ...app(PendientesDelInicio::class)->porEntradaDelMenu($user),
                    // Lo que espera a gerencia: compras y vales de gasto. Solo
                    // para quien aprueba o paga.
                    ...(app(BandejaDeGerencia::class)->laUsa($user) ? ['aprobaciones' => app(BandejaDeGerencia::class)->cuenta($user)] : []),
                ])
                : [],
        ];
    }
}
