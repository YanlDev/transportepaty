<?php

namespace App\Http\Controllers;

use App\Enums\AreaGasto;
use App\Models\User;
use App\Services\ExportadorEgresos;
use App\Services\RegistroDeEgresos;
use App\Services\RelojOperativo;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * El registro de compras y gastos: todos los pedidos de compra y los vales
 * de gasto en una sola lista, con lo pedido, lo pagado y lo que se debe.
 * La bandeja de gerencia dice qué falta resolver; esto, qué se resolvió.
 *
 * @phpstan-import-type FiltrosDeEgresos from RegistroDeEgresos
 */
class ComprasYGastosController extends Controller
{
    private const POR_PAGINA = 40;

    public function __construct(private readonly RegistroDeEgresos $registro) {}

    public function index(Request $request): Response
    {
        $usuario = $this->quienEntra($request);
        $filtros = $this->filtros($request);

        // Las cuentas de cada estado salen de lo filtrado sin el estado; los
        // totales, de lo que se está viendo.
        $todas = $this->registro->filas($usuario, $filtros);
        $filas = $this->registro->delGrupo($todas, $filtros['estado']);

        return Inertia::render('compras-gastos/index', [
            'egresos' => new LengthAwarePaginator(
                $filas->forPage(LengthAwarePaginator::resolveCurrentPage(), self::POR_PAGINA)->values(),
                $filas->count(),
                self::POR_PAGINA,
                options: ['path' => $request->url(), 'query' => $request->query()],
            ),
            'totales' => $this->registro->totales($filas),
            'vencidos' => $filas->where('vencido', true)->count(),
            'cuentas' => $this->registro->cuentas($todas),
            'filtros' => $filtros,
            'areas' => AreaGasto::options(),
            'meses' => $this->registro->meses(),
        ]);
    }

    /**
     * Lo mismo que se ve, en Excel: los documentos y, aparte, sus pagos.
     */
    public function exportar(Request $request, ExportadorEgresos $exportador): BinaryFileResponse
    {
        $usuario = $this->quienEntra($request);
        $filtros = $this->filtros($request);
        $filas = $this->registro->delGrupo($this->registro->filas($usuario, $filtros), $filtros['estado']);

        $ruta = tempnam(sys_get_temp_dir(), 'egresos');

        $exportador->libro($filas, $this->titulo($filtros), $ruta);

        return response()
            ->download($ruta, 'compras-y-gastos-'.RelojOperativo::hoy().'.xlsx')
            ->deleteFileAfterSend();
    }

    private function quienEntra(Request $request): User
    {
        /** @var User $usuario */
        $usuario = $request->user();

        abort_unless($this->registro->loUsa($usuario), 403);

        return $usuario;
    }

    /**
     * Los filtros llegan por la URL: lo que no se entiende se ignora en vez
     * de romper la pantalla.
     *
     * @return FiltrosDeEgresos
     */
    private function filtros(Request $request): array
    {
        $mes = $request->string('mes')->value();
        $tipo = $request->string('tipo')->value();
        $estado = $request->string('estado')->value();
        $buscar = $request->string('buscar')->trim()->value();

        return [
            'desde' => $this->dia($request->string('desde')->value()),
            'hasta' => $this->dia($request->string('hasta')->value()),
            'mes' => $this->dia($mes.'-01') === null ? null : $mes,
            'tipo' => in_array($tipo, ['compra', 'gasto'], true) ? $tipo : null,
            'estado' => in_array($estado, RegistroDeEgresos::GRUPOS, true) ? $estado : null,
            'area' => AreaGasto::tryFrom($request->string('area')->value())?->value,
            'buscar' => $buscar === '' ? null : $buscar,
        ];
    }

    /**
     * Un día `AAAA-MM-DD` que existe, o null.
     */
    private function dia(string $texto): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $texto, $partes) !== 1) {
            return null;
        }

        return checkdate((int) $partes[2], (int) $partes[3], (int) $partes[1]) ? $texto : null;
    }

    /**
     * @param  FiltrosDeEgresos  $filtros
     */
    private function titulo(array $filtros): string
    {
        $periodo = match (true) {
            $filtros['mes'] !== null => 'de '.mb_strtolower(RegistroDeEgresos::etiquetaDeMes($filtros['mes'])),
            $filtros['desde'] !== null && $filtros['hasta'] !== null => 'del '.$this->corta($filtros['desde']).' al '.$this->corta($filtros['hasta']),
            $filtros['desde'] !== null => 'desde el '.$this->corta($filtros['desde']),
            $filtros['hasta'] !== null => 'hasta el '.$this->corta($filtros['hasta']),
            default => 'al '.RelojOperativo::fechaDeHoy()->format('d/m/Y'),
        };

        return 'Compras y gastos '.$periodo;
    }

    private function corta(string $dia): string
    {
        return date('d/m/Y', (int) strtotime($dia));
    }
}
