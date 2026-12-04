<?php

namespace App\Services;

use App\Enums\EstadoEgreso;
use App\Enums\EstadoValeCompra;
use App\Enums\Moneda;
use App\Models\DetalleValeCompra;
use App\Models\PagoCompra;
use App\Models\Proveedor;
use App\Models\ValeCompra;
use App\Models\ValeGasto;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Lo que se sabe de un proveedor por lo que se le pidió: cuánto se le
 * compró, cuánto se le pagó, cuánto se le debe, qué se le compra y a qué
 * precio la última vez. Sale de sus pedidos de compra y de los vales de
 * gasto que llevan su RUC, que es donde queda todo, también lo que no pasa
 * por el almacén.
 *
 * @phpstan-import-type Egreso from RegistroDeEgresos
 *
 * @phpstan-type MontosDeMoneda array{moneda: string, simbolo: string, comprado: float, pagado: float, por_pagar: float}
 */
class FichaDeProveedor
{
    public function __construct(private readonly RegistroDeEgresos $registro) {}

    /**
     * @param  bool  $conCompras  Si quien mira ve los pedidos de compra.
     * @param  bool  $conGastos  Si quien mira ve los vales de gasto de todas las áreas.
     * @return array<string, mixed>
     */
    public function de(Proveedor $proveedor, bool $conCompras = true, bool $conGastos = true): array
    {
        $pedidos = $conCompras ? $this->registro->deProveedor($proveedor) : collect();
        $gastos = $conGastos ? $this->registro->gastosDeProveedor($proveedor) : collect();

        $documentos = $pedidos->concat($gastos)
            ->sortByDesc(fn (array $documento): string => ($documento['fecha'] ?? '').$documento['numero'])
            ->values();
        $firmes = $documentos->filter(fn (array $documento): bool => $this->esFirme($documento));

        return [
            'resumen' => [
                'documentos' => $firmes->count(),
                'por_aprobar' => $documentos->where('estado', EstadoEgreso::PorAprobar->value)->count(),
                'vencidos' => $documentos->where('vencido', true)->count(),
                'primero' => $firmes->min('fecha'),
                'ultimo' => $firmes->max('fecha'),
                'ultimo_pago' => $firmes->max('ultimo_pago'),
                'montos' => $this->montos($firmes),
            ],
            'documentos' => $documentos->all(),
            'pagos' => $this->pagos($pedidos, $gastos),
            'articulos' => $this->loQueSeLeCompra($firmes),
            'cotizaciones' => $this->cotizaciones($pedidos),
        ];
    }

    /**
     * Cuántos pedidos y vales firmes tiene cada proveedor y cuánto se le
     * debe, para el listado.
     *
     * @param  list<int>  $proveedorIds
     * @return array<int, array{documentos: int, ultimo: string|null, montos: list<MontosDeMoneda>}>
     */
    public function resumenes(array $proveedorIds, bool $conCompras = true, bool $conGastos = true): array
    {
        $zona = config()->string('app.business_timezone');

        $pedidos = ! $conCompras ? collect() : ValeCompra::query()
            ->vigentes()
            ->where('estado', EstadoValeCompra::Aprobado)
            ->whereIn('proveedor_id', $proveedorIds)
            ->withSum(['pagos as pagado_total' => fn (Builder $pagos) => $pagos->vigentes()], 'monto')
            ->get()
            ->map(fn (ValeCompra $vale): array => [
                'proveedor_id' => $vale->proveedor_id,
                'fecha' => $vale->created_at?->setTimezone($zona)->toDateString(),
                'moneda' => $vale->moneda->value,
                'total' => (float) $vale->total,
                'pagado' => round((float) $vale->getAttribute('pagado_total'), 2),
                'por_pagar' => round(max((float) $vale->total - (float) $vale->getAttribute('pagado_total'), 0), 2),
            ])
            ->toBase();

        $gastos = ! $conGastos ? collect() : ValeGasto::query()
            ->vigentes()
            ->where('estado', EstadoValeCompra::Aprobado)
            ->whereIn('proveedor_id', $proveedorIds)
            ->get()
            ->map(fn (ValeGasto $vale): array => [
                'proveedor_id' => $vale->proveedor_id,
                'fecha' => $vale->created_at?->setTimezone($zona)->toDateString(),
                'moneda' => Moneda::Soles->value,
                'total' => (float) $vale->monto,
                'pagado' => $vale->estaPagado() ? (float) $vale->monto : 0.0,
                'por_pagar' => $vale->estaPagado() ? 0.0 : (float) $vale->monto,
            ])
            ->toBase();

        return $pedidos->concat($gastos)
            ->groupBy('proveedor_id')
            ->map(fn (Collection $documentos): array => [
                'documentos' => $documentos->count(),
                'ultimo' => $documentos->max('fecha'),
                'montos' => $this->montos($documentos),
            ])
            ->all();
    }

    /**
     * Un pedido o un vale aprobado y sin anular: es lo que de verdad se le
     * compró.
     *
     * @param  Egreso  $documento
     */
    private function esFirme(array $documento): bool
    {
        return in_array($documento['estado'], [EstadoEgreso::PorPagar->value, EstadoEgreso::PagoParcial->value, EstadoEgreso::Pagado->value], true);
    }

    /**
     * Lo comprado, lo pagado y lo que se debe, por moneda. Los soles van
     * siempre; los dólares, solo si se le compró en dólares.
     *
     * @param  Collection<int, array{moneda: string, total: float, pagado: float, por_pagar: float}>  $pedidos
     * @return list<MontosDeMoneda>
     */
    private function montos(Collection $pedidos): array
    {
        return collect(Moneda::cases())
            ->filter(fn (Moneda $moneda): bool => $moneda === Moneda::Soles || $pedidos->contains('moneda', $moneda->value))
            ->map(fn (Moneda $moneda): array => [
                'moneda' => $moneda->value,
                'simbolo' => $moneda->simbolo(),
                'comprado' => round((float) $pedidos->where('moneda', $moneda->value)->sum('total'), 2),
                'pagado' => round((float) $pedidos->where('moneda', $moneda->value)->sum('pagado'), 2),
                'por_pagar' => round((float) $pedidos->where('moneda', $moneda->value)->sum('por_pagar'), 2),
            ])
            ->values()
            ->all();
    }

    /**
     * Cada pago hecho al proveedor, del más nuevo al más viejo: los de sus
     * pedidos de compra y el de cada vale de gasto pagado.
     *
     * @param  Collection<int, Egreso>  $pedidos
     * @param  Collection<int, Egreso>  $gastos
     * @return list<array<string, mixed>>
     */
    private function pagos(Collection $pedidos, Collection $gastos): array
    {
        $porId = $pedidos->keyBy('id');
        $gastosPorId = $gastos->keyBy('id');

        $deCompras = PagoCompra::query()
            ->vigentes()
            ->whereIn('vale_compra_id', $porId->keys())
            ->with(['cuenta:id,banco,alias', 'user:id,name'])
            ->get()
            ->map(fn (PagoCompra $pago): array => [
                'id' => "compra-{$pago->id}",
                'fecha' => $pago->fecha->toDateString(),
                'pedido' => $porId[$pago->vale_compra_id]['numero'],
                'pedido_url' => $porId[$pago->vale_compra_id]['url'],
                'simbolo' => $porId[$pago->vale_compra_id]['simbolo'],
                'monto' => (float) $pago->monto,
                'medio' => $pago->medio->label(),
                'cuenta' => $pago->cuenta === null ? null : "{$pago->cuenta->banco} · {$pago->cuenta->alias}",
                'numero_operacion' => $pago->numero_operacion,
                'voucher_url' => $pago->voucher_id === null ? null : route('almacen.compras.archivo', [$pago->vale_compra_id, $pago->voucher_id]),
                'anoto' => $pago->user?->name,
            ])
            ->toBase();

        $deGastos = ValeGasto::query()
            ->whereKey($gastosPorId->where('pagado', '>', 0)->keys())
            ->with(['pagadoPor:id,name', 'media'])
            ->get()
            ->map(function (ValeGasto $vale) use ($gastosPorId): array {
                $voucher = $vale->getFirstMedia('voucher');

                return [
                    'id' => "gasto-{$vale->id}",
                    'fecha' => $vale->fecha_pago?->toDateString(),
                    'pedido' => $gastosPorId[$vale->id]['numero'],
                    'pedido_url' => $gastosPorId[$vale->id]['url'],
                    'simbolo' => $gastosPorId[$vale->id]['simbolo'],
                    'monto' => (float) $vale->monto,
                    'medio' => $vale->medio_pago?->label(),
                    'cuenta' => null,
                    'numero_operacion' => $vale->numero_operacion,
                    'voucher_url' => $voucher === null ? null : route('gastos.archivo', [$vale, $voucher]),
                    'anoto' => $vale->pagadoPor?->name,
                ];
            })
            ->toBase();

        return $deCompras->concat($deGastos)
            ->sortByDesc(fn (array $pago): string => ($pago['fecha'] ?? '').$pago['id'])
            ->values()
            ->all();
    }

    /**
     * Qué se le compra: cada artículo o servicio de sus pedidos firmes, con
     * cuántas veces se pidió y a qué precio la última vez. Lo más pedido,
     * arriba.
     *
     * @param  Collection<int, Egreso>  $firmes
     * @return list<array<string, mixed>>
     */
    private function loQueSeLeCompra(Collection $firmes): array
    {
        $porId = $firmes->where('tipo', 'compra')->keyBy('id');

        return DetalleValeCompra::query()
            ->whereIn('vale_compra_id', $porId->keys())
            ->with('articulo:id,codigo,nombre,unidad,unidad_compra')
            ->orderBy('vale_compra_id')
            ->orderBy('id')
            ->get()
            // Un servicio no tiene artículo: se junta por cómo se lo describió.
            ->groupBy(fn (DetalleValeCompra $detalle): string => $detalle->articulo_id !== null
                ? "articulo-{$detalle->articulo_id}"
                : 'servicio-'.mb_strtolower(trim((string) $detalle->descripcion)))
            ->map(function (Collection $lineas, string $clave) use ($porId): array {
                /** @var DetalleValeCompra $ultima */
                $ultima = $lineas->last();
                $pedido = $porId[$ultima->vale_compra_id];
                $anterior = $lineas->where('vale_compra_id', '!=', $ultima->vale_compra_id)->last();

                return [
                    'clave' => $clave,
                    'articulo_id' => $ultima->articulo_id,
                    'codigo' => $ultima->articulo?->codigo,
                    'nombre' => $ultima->articulo?->nombre ?? (string) $ultima->descripcion,
                    'es_servicio' => $ultima->es_servicio,
                    'unidad' => $ultima->articulo === null ? 'serv' : ($ultima->articulo->unidad_compra ?? $ultima->articulo->unidad)->abreviatura(),
                    'veces' => $lineas->unique('vale_compra_id')->count(),
                    'cantidad' => round((float) $lineas->sum('cantidad'), 3),
                    'simbolo' => $pedido['simbolo'],
                    'ultimo_precio' => (float) $ultima->precio_unitario,
                    'ultima_fecha' => $pedido['fecha'],
                    'ultimo_pedido' => $pedido['numero'],
                    // El precio de la vez anterior, para ver si subió o bajó.
                    'precio_anterior' => $anterior === null || $porId[$anterior->vale_compra_id]['moneda'] !== $pedido['moneda']
                        ? null
                        : (float) $anterior->precio_unitario,
                ];
            })
            ->sortBy([['veces', 'desc'], ['nombre', 'asc']])
            ->values()
            ->all();
    }

    /**
     * Las cotizaciones que se adjuntaron a sus pedidos, de la más nueva a la
     * más vieja.
     *
     * @param  Collection<int, Egreso>  $pedidos
     * @return list<array<string, mixed>>
     */
    private function cotizaciones(Collection $pedidos): array
    {
        $porId = $pedidos->keyBy('id');

        return Media::query()
            ->where('model_type', (new ValeCompra)->getMorphClass())
            ->whereIn('model_id', $porId->keys())
            ->where('collection_name', 'cotizaciones')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Media $archivo): array => [
                'id' => $archivo->id,
                'nombre' => $archivo->file_name,
                'pedido' => $porId[$archivo->model_id]['numero'],
                'pedido_url' => $porId[$archivo->model_id]['url'],
                'fecha' => $porId[$archivo->model_id]['fecha'],
                'url' => route('almacen.compras.archivo', [$archivo->model_id, $archivo->id]),
            ])
            ->all();
    }
}
