<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * La API que consume el Monitor de Flota (otra aplicación) entra con un token
 * fijo, no con usuario: es una máquina hablando con otra. Sin token configurado
 * la API queda cerrada, así un ambiente sin `MONITOR_FLOTA_TOKEN` no la expone.
 */
class AutenticarMonitorFlota
{
    public function handle(Request $request, Closure $next): Response
    {
        $esperado = (string) config('services.monitor_flota.token');
        $recibido = (string) $request->bearerToken();

        if ($esperado === '' || $recibido === '' || ! hash_equals($esperado, $recibido)) {
            return response()->json(['message' => 'No autorizado.'], 401);
        }

        return $next($request);
    }
}
