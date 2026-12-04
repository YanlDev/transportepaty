<?php

namespace App\Services;

use App\Enums\AreaGasto;
use App\Enums\EstadoEgreso;
use App\Enums\EstadoValeCompra;
use App\Enums\Moneda;
use App\Enums\Permiso;
use App\Models\Proveedor;
use App\Models\User;
use App\Models\ValeCompra;
use App\Models\ValeGasto;
use App\Policies\ValeGastoPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Todo lo que la empresa pidió gastar, en una sola lista: los pedidos de
 * compra y los vales de gasto, con lo que se pidió, lo que ya se pagó y lo
 * que se debe. Es la memoria que la bandeja de gerencia no tiene: ahí las
 * cosas desaparecen al resolverse, acá quedan.
 *
 * No guarda nada: lee los dos documentos y los lleva a la misma forma.
 *
 * @phpstan-type Egreso array{clave: string, id: int, tipo: 'compra'|'gasto', tipo_label: string, numero: string, fecha: string|null, a_quien: string, ruc: string|null, proveedor_id: int|null, concepto: string, area: string|null, area_label: string|null, pidio: string|null, moneda: string, simbolo: string, total: float, pagado: float, por_pagar: float, estado: string, estado_label: string, grupo: string, vence_el: string|null, vencido: bool, ultimo_pago: string|null, url: string}
 * @phpstan-type FiltrosDeEgresos array{desde: string|null, hasta: string|null, mes: string|null, tipo: string|null, estado: string|null, area: string|null, buscar: string|null}
 * @phpstan-type TotalDeMoneda array{moneda: string, simbolo: string, pedido: float, por_aprobar: float, pagado: float, por_pagar: float}
 */
class RegistroDeEgresos
{
    /** Los grupos del filtro de estado, en el orden en que se ofrecen. */
    public const GRUPOS = ['por_aprobar', 'por_pagar', 'pagado', 'sin_efecto'];

    private const MESES = [
        1 => 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio',
        'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre',
    ];

    public function __construct(private readonly ValeGastoPolicy $gastos) {}

    /**
     * Es de quien lleva la plata: quien ve los vales de todas las áreas o
     * quien paga a los proveedores.
     */
    public function loUsa(User $usuario): bool
    {
        return $this->gastos->veTodos($usuario) || $usuario->checkPermissionTo(Permiso::ComprasPagar);
    }

    /**
     * Lo pedido que calza con los filtros, lo más nuevo primero. El estado
     * no se aplica acá: así se puede contar cuánto hay en cada uno.
     *
     * @param  FiltrosDeEgresos  $filtros
     * @return Collection<int, Egreso>
     */
    public function filas(User $usuario, array $filtros): Collection
    {
        [$desde, $hasta] = $this->rango($filtros);

        $compras = $filtros['tipo'] !== 'gasto' && $usuario->checkPermissionTo(Permiso::ComprasVer)
            ? $this->compras($desde, $hasta)
            : collect();

        $gastos = $filtros['tipo'] !== 'compra' && $this->gastos->veTodos($usuario)
            ? $this->gastos($desde, $hasta)
            : collect();

        $buscar = mb_strtolower(trim((string) $filtros['buscar']));

        return $compras->concat($gastos)
            ->when($filtros['area'] !== null, fn (Collection $filas) => $filas->where('area', $filtros['area']))
            ->when($buscar !== '', fn (Collection $filas) => $filas->filter(
                fn (array $fila): bool => str_contains(
                    mb_strtolower(implode(' ', array_filter([$fila['numero'], $fila['a_quien'], $fila['ruc'], $fila['concepto'], $fila['pidio']]))),
                    $buscar,
                ),
            ))
            ->sortByDesc(fn (array $fila): string => ($fila['fecha'] ?? '').$fila['numero'])
            ->values();
    }

    /**
     * Los pedidos de compra hechos a un proveedor, del más nuevo al más viejo.
     *
     * @return Collection<int, Egreso>
     */
    public function deProveedor(Proveedor $proveedor): Collection
    {
        return $this->compras(null, null, $proveedor->id)->sortByDesc('id')->values();
    }

    /**
     * Los vales de gasto pagados (o por pagar) a un proveedor, del más nuevo
     * al más viejo.
     *
     * @return Collection<int, Egreso>
     */
    public function gastosDeProveedor(Proveedor $proveedor): Collection
    {
        return $this->gastos(null, null, $proveedor->id)->sortByDesc('id')->values();
    }

    /**
     * Las filas de un grupo de estado; todas si no se pide ninguno.
     *
     * @param  Collection<int, Egreso>  $filas
     * @return Collection<int, Egreso>
     */
    public function delGrupo(Collection $filas, ?string $grupo): Collection
    {
        return $grupo === null ? $filas : $filas->where('grupo', $grupo)->values();
    }

    /**
     * Cuántas filas hay en cada grupo de estado.
     *
     * @param  Collection<int, Egreso>  $filas
     * @return array<string, int>
     */
    public function cuentas(Collection $filas): array
    {
        $porGrupo = $filas->countBy('grupo');

        return [
            'todos' => $filas->count(),
            ...array_combine(self::GRUPOS, array_map(fn (string $grupo): int => (int) $porGrupo->get($grupo, 0), self::GRUPOS)),
        ];
    }

    /**
     * Cuánto se pidió, cuánto se pagó y cuánto se debe, por moneda: un sol
     * y un dólar no se suman. Lo rechazado y lo anulado no cuentan.
     *
     * @param  Collection<int, Egreso>  $filas
     * @return list<TotalDeMoneda>
     */
    public function totales(Collection $filas): array
    {
        $vivas = $filas->filter(fn (array $fila): bool => EstadoEgreso::from($fila['estado'])->cuenta());

        return collect(Moneda::cases())
            ->map(function (Moneda $moneda) use ($vivas): array {
                $deLaMoneda = $vivas->where('moneda', $moneda->value);

                return [
                    'moneda' => $moneda->value,
                    'simbolo' => $moneda->simbolo(),
                    'documentos' => $deLaMoneda->count(),
                    'pedido' => round((float) $deLaMoneda->sum('total'), 2),
                    'por_aprobar' => round((float) $deLaMoneda->where('grupo', 'por_aprobar')->sum('total'), 2),
                    'pagado' => round((float) $deLaMoneda->sum('pagado'), 2),
                    'por_pagar' => round((float) $deLaMoneda->sum('por_pagar'), 2),
                ];
            })
            // Los soles van siempre; los dólares, solo si hubo alguno.
            ->filter(fn (array $total): bool => $total['moneda'] === Moneda::Soles->value || $total['documentos'] > 0)
            ->map(fn (array $total): array => collect($total)->except('documentos')->all())
            ->values()
            ->all();
    }

    /**
     * Los meses en que se pidió algo, del más nuevo al más viejo, para el
     * atajo del calendario.
     *
     * @return list<array{value: string, label: string}>
     */
    public function meses(): array
    {
        $zona = $this->zona();

        return ValeCompra::query()->toBase()->select('created_at')
            ->union(ValeGasto::query()->toBase()->select('created_at'))
            ->pluck('created_at')
            ->filter()
            ->map(fn (string $momento): string => CarbonImmutable::parse($momento, 'UTC')->setTimezone($zona)->format('Y-m'))
            ->unique()
            ->sortDesc()
            ->values()
            ->map(fn (string $mes): array => ['value' => $mes, 'label' => self::etiquetaDeMes($mes)])
            ->all();
    }

    /**
     * «2026-12» leído como «Diciembre 2026».
     */
    public static function etiquetaDeMes(string $mes): string
    {
        return self::MESES[(int) substr($mes, 5, 2)].' '.substr($mes, 0, 4);
    }

    /**
     * @return Collection<int, Egreso>
     */
    private function compras(?CarbonImmutable $desde, ?CarbonImmutable $hasta, ?int $proveedorId = null): Collection
    {
        $hoy = RelojOperativo::fechaDeHoy();

        return ValeCompra::query()
            ->with(['proveedor:id,razon_social,nombre_comercial,ruc', 'solicitante:id,name', 'solicitante.roles:id,name'])
            ->withSum(['pagos as pagado_total' => fn (Builder $pagos) => $pagos->vigentes()], 'monto')
            ->withMax(['pagos as ultimo_pago' => fn (Builder $pagos) => $pagos->vigentes()], 'fecha')
            ->when($proveedorId !== null, fn (Builder $query) => $query->where('proveedor_id', $proveedorId))
            ->tap(fn (Builder $query) => $this->entre($query, $desde, $hasta))
            ->get()
            ->map(function (ValeCompra $vale) use ($hoy): array {
                $pagado = round((float) $vale->getAttribute('pagado_total'), 2);
                $aprobado = ! $vale->estaAnulado() && $vale->estado === EstadoValeCompra::Aprobado;
                $porPagar = $aprobado ? round(max((float) $vale->total - $pagado, 0), 2) : 0.0;
                $debe = $porPagar > ValeCompra::CENTIMO;
                $vence = $debe ? $vale->pagoVenceEl() : null;

                $estado = match (true) {
                    $vale->estaAnulado() => EstadoEgreso::Anulado,
                    $vale->estado === EstadoValeCompra::Rechazado => EstadoEgreso::Rechazado,
                    $vale->estado === EstadoValeCompra::Solicitado => EstadoEgreso::PorAprobar,
                    ! $debe => EstadoEgreso::Pagado,
                    $pagado > 0 => EstadoEgreso::PagoParcial,
                    default => EstadoEgreso::PorPagar,
                };

                $area = $vale->solicitante === null ? null : AreaGasto::deUsuario($vale->solicitante);

                return [
                    'clave' => "compra-{$vale->id}",
                    'id' => $vale->id,
                    'tipo' => 'compra',
                    'tipo_label' => 'Pedido de compra',
                    'numero' => $vale->numero(),
                    'fecha' => $this->dia($vale->created_at),
                    'a_quien' => $vale->proveedor->nombre(),
                    'ruc' => $vale->proveedor->ruc,
                    'proveedor_id' => $vale->proveedor_id,
                    'concepto' => $vale->motivo,
                    'area' => $area?->value,
                    'area_label' => $area?->label(),
                    'pidio' => $vale->solicitante?->name,
                    'moneda' => $vale->moneda->value,
                    'simbolo' => $vale->moneda->simbolo(),
                    'total' => (float) $vale->total,
                    'pagado' => $pagado,
                    'por_pagar' => $porPagar,
                    'estado' => $estado->value,
                    'estado_label' => $estado->label(),
                    'grupo' => $estado->grupo(),
                    'vence_el' => $vence?->toDateString(),
                    'vencido' => $vence?->lt($hoy) ?? false,
                    'ultimo_pago' => $vale->getAttribute('ultimo_pago'),
                    'url' => route('almacen.compras.show', $vale),
                ];
            })
            ->toBase();
    }

    /**
     * @return Collection<int, Egreso>
     */
    private function gastos(?CarbonImmutable $desde, ?CarbonImmutable $hasta, ?int $proveedorId = null): Collection
    {
        return ValeGasto::query()
            ->with(['solicitante:id,name', 'proveedor:id,razon_social,nombre_comercial,ruc'])
            ->when($proveedorId !== null, fn (Builder $query) => $query->where('proveedor_id', $proveedorId))
            ->tap(fn (Builder $query) => $this->entre($query, $desde, $hasta))
            ->get()
            ->map(function (ValeGasto $vale): array {
                $monto = (float) $vale->monto;
                $aprobado = ! $vale->estaAnulado() && $vale->estado === EstadoValeCompra::Aprobado;

                $estado = match (true) {
                    $vale->estaAnulado() => EstadoEgreso::Anulado,
                    $vale->estado === EstadoValeCompra::Rechazado => EstadoEgreso::Rechazado,
                    $vale->estado === EstadoValeCompra::Solicitado => EstadoEgreso::PorAprobar,
                    $vale->estaPagado() => EstadoEgreso::Pagado,
                    default => EstadoEgreso::PorPagar,
                };

                return [
                    'clave' => "gasto-{$vale->id}",
                    'id' => $vale->id,
                    'tipo' => 'gasto',
                    'tipo_label' => 'Vale de gasto',
                    'numero' => $vale->numero(),
                    'fecha' => $this->dia($vale->created_at),
                    // Con RUC, a nombre del proveedor; sin él, como se escribió.
                    'a_quien' => $vale->proveedor?->nombre() ?? $vale->beneficiario,
                    'ruc' => $vale->proveedor?->ruc,
                    'proveedor_id' => $vale->proveedor_id,
                    'concepto' => $vale->concepto,
                    'area' => $vale->area->value,
                    'area_label' => $vale->area->label(),
                    'pidio' => $vale->solicitante?->name,
                    'moneda' => Moneda::Soles->value,
                    'simbolo' => Moneda::Soles->simbolo(),
                    'total' => $monto,
                    'pagado' => $aprobado && $vale->estaPagado() ? $monto : 0.0,
                    'por_pagar' => $aprobado && ! $vale->estaPagado() ? $monto : 0.0,
                    'estado' => $estado->value,
                    'estado_label' => $estado->label(),
                    'grupo' => $estado->grupo(),
                    'vence_el' => null,
                    'vencido' => false,
                    'ultimo_pago' => $vale->fecha_pago?->toDateString(),
                    'url' => route('gastos.show', $vale),
                ];
            })
            ->toBase();
    }

    /**
     * Los días del filtro como instantes: un mes entero manda sobre el
     * rango, igual que en el calendario.
     *
     * @param  FiltrosDeEgresos  $filtros
     * @return array{CarbonImmutable|null, CarbonImmutable|null}
     */
    private function rango(array $filtros): array
    {
        $zona = $this->zona();

        if ($filtros['mes'] !== null) {
            $inicio = CarbonImmutable::parse($filtros['mes'].'-01', $zona)->startOfDay();

            return [$inicio, $inicio->endOfMonth()];
        }

        return [
            $filtros['desde'] === null ? null : CarbonImmutable::parse($filtros['desde'], $zona)->startOfDay(),
            $filtros['hasta'] === null ? null : CarbonImmutable::parse($filtros['hasta'], $zona)->endOfDay(),
        ];
    }

    /**
     * Pedido entre dos instantes: la fecha de un pedido es cuando se pidió.
     *
     * @param  Builder<ValeCompra>|Builder<ValeGasto>  $query
     */
    private function entre(Builder $query, ?CarbonImmutable $desde, ?CarbonImmutable $hasta): void
    {
        $query
            ->when($desde !== null, fn (Builder $query) => $query->where('created_at', '>=', $desde?->utc()))
            ->when($hasta !== null, fn (Builder $query) => $query->where('created_at', '<=', $hasta?->utc()));
    }

    /**
     * El día de calendario de la operación en que pasó algo.
     */
    private function dia(?\DateTimeInterface $momento): ?string
    {
        return $momento === null ? null : CarbonImmutable::instance($momento)->setTimezone($this->zona())->toDateString();
    }

    private function zona(): string
    {
        return config()->string('app.business_timezone');
    }
}
