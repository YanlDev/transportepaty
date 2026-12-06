<?php

namespace App\Services;

use App\Enums\DestinoSalida;
use App\Enums\EstadoPiezaEnAlmacen;
use App\Models\Articulo;
use App\Models\ItemEquipamiento;
use App\Models\PiezaEquipamiento;
use App\Models\PiezaRecargada;
use App\Models\RecargaEquipamiento;
use App\Models\SalidaAlmacen;
use App\Models\User;
use App\Models\Vehiculo;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * La recarga de extintores, de punta a punta:
 *
 * - en la unidad, el **cambio**: sale el vencido y entra uno recargado (o
 *   uno nuevo del stock) en un solo paso. El que sale queda en el almacén
 *   «por recargar»;
 * - en el almacén, el **envío**: los que están por recargar se le llevan a
 *   un proveedor (quedan «en recarga») y al volver cada uno recibe su
 *   vencimiento nuevo y queda listo para entregar;
 * - el que se recarga y vuelve a su misma unidad sin pasar por el almacén
 *   solo anota la recarga.
 *
 * En el kardex el extintor nunca deja el almacén mientras se recarga: sigue
 * siendo de la empresa. Lo que cambia es si se puede entregar.
 *
 * @phpstan-import-type PiezaEnAlmacen from ReingresosDeEquipamiento
 */
class RecargasDeEquipamiento
{
    /** Con cuántos días de anticipación se avisa que un extintor vence. */
    public const DIAS_DE_AVISO = 30;

    public function __construct(
        private readonly Kardex $kardex,
        private readonly ReingresosDeEquipamiento $reingresos,
        private readonly PiezasDeEquipamiento $piezas,
        private readonly EquipamientoDeUnidades $equipamiento,
    ) {}

    /**
     * Cambia una pieza de la unidad por otra: la que sale vuelve al almacén
     * (por recargar, o lista si todavía sirve) y entra la elegida, o una
     * nueva del stock a la que se le pone código.
     *
     * @param  array{fecha: string, para_recargar: bool, vence_el?: string|null, motivo?: string|null}  $datos
     */
    public function cambiar(Vehiculo $fierro, PiezaEquipamiento $sale, ?PiezaEquipamiento $entra, array $datos, ?User $usuario): PiezaEquipamiento
    {
        return DB::transaction(function () use ($fierro, $sale, $entra, $datos, $usuario): PiezaEquipamiento {
            $item = ItemEquipamiento::query()->findOrFail($sale->item_equipamiento_id);

            $this->reingresos->registrar($fierro, [
                'item_equipamiento_id' => $item->id,
                'cantidad' => 1,
                'fecha' => $datos['fecha'],
                'pieza_equipamiento_id' => $sale->id,
                'motivo' => $datos['motivo'] ?? ($entra === null ? 'Cambio por uno nuevo' : "Cambio por {$entra->codigo}"),
                'para_recargar' => $datos['para_recargar'],
            ], $usuario?->id);

            $item->refresh();

            // Sin una pieza elegida entra uno nuevo: tiene que haber alguno
            // en el stock que no sea de los que ya tienen código.
            if ($entra === null && $this->nuevosEnStock($item) < 1) {
                throw ValidationException::withMessages(['pieza_entra_id' => "No hay ningún {$item->nombre} nuevo en el almacén: elige uno de los recargados o pide la compra."]);
            }

            $salida = SalidaAlmacen::create([
                'fecha' => $datos['fecha'],
                'destino' => DestinoSalida::Unidad,
                'vehiculo_id' => $fierro->id,
                'entregado_a' => $usuario === null ? 'Taller' : $usuario->name,
                'observacion' => "Cambio de {$item->nombre} en {$fierro->placa}: sale {$sale->codigo}".($entra === null ? '.' : ", entra {$entra->codigo}."),
                'user_id' => $usuario?->id,
            ]);
            $salida->detalles()->create(['articulo_id' => $item->articulo_id, 'cantidad' => 1]);
            $this->kardex->registrarSalida($salida, $usuario?->id);

            if ($entra !== null) {
                $entra->update(['vehiculo_id' => $fierro->id, 'en_almacen' => null]);

                return $entra;
            }

            return $this->piezas
                ->identificar($fierro, $item, $this->equipamiento->asignado($fierro, $item), venceEl: $datos['vence_el'] ?? null, userId: $usuario?->id)
                ->firstOrFail();
        });
    }

    /**
     * Se llevan a recargar: quedan «en recarga» hasta que vuelvan.
     *
     * @param  list<int>  $piezaIds
     */
    public function enviar(array $piezaIds, string $proveedor, string $fecha, ?string $observacion, ?int $userId): RecargaEquipamiento
    {
        return DB::transaction(function () use ($piezaIds, $proveedor, $fecha, $observacion, $userId): RecargaEquipamiento {
            $piezas = PiezaEquipamiento::query()
                ->enAlmacen()
                ->whereIn('en_almacen', [EstadoPiezaEnAlmacen::PorRecargar, EstadoPiezaEnAlmacen::Lista])
                ->whereKey($piezaIds)
                ->lockForUpdate()
                ->get();

            if ($piezas->count() !== count(array_unique($piezaIds))) {
                throw ValidationException::withMessages(['piezas' => 'Alguno de esos ya no está en el almacén o ya se envió a recargar.']);
            }

            $recarga = RecargaEquipamiento::create([
                'proveedor' => $proveedor,
                'enviado_el' => $fecha,
                'observacion' => $observacion,
                'user_id' => $userId,
            ]);

            foreach ($piezas as $pieza) {
                $recarga->piezas()->create(['pieza_equipamiento_id' => $pieza->id, 'vencia_el' => $pieza->vence_el]);
                $pieza->update(['en_almacen' => EstadoPiezaEnAlmacen::EnRecarga]);
            }

            return $recarga;
        });
    }

    /**
     * Volvieron recargados: cada uno con su vencimiento nuevo, listos para
     * entregar.
     *
     * @param  array<int, string>  $vencimientos  el vencimiento nuevo, por id de pieza
     */
    public function recibir(RecargaEquipamiento $recarga, array $vencimientos, string $fecha, ?float $costo, ?int $userId): void
    {
        DB::transaction(function () use ($recarga, $vencimientos, $fecha, $costo, $userId): void {
            foreach ($recarga->piezas()->with('pieza')->get() as $linea) {
                $vence = $vencimientos[$linea->pieza_equipamiento_id];

                $linea->update(['vence_el' => $vence]);
                $linea->pieza->update([
                    'vence_el' => $vence,
                    'en_almacen' => $linea->pieza->vehiculo_id === null && $linea->pieza->baja_at === null ? EstadoPiezaEnAlmacen::Lista : null,
                ]);
            }

            $recarga->update(['recibido_el' => $fecha, 'costo' => $costo, 'recibido_por' => $userId]);
        });
    }

    /**
     * El envío que se registró por error: sus piezas vuelven a estar por
     * recargar. Recibido ya no se deshace, ni con un vale pedido.
     */
    public function deshacer(RecargaEquipamiento $recarga): void
    {
        if ($recarga->estaRecibida()) {
            throw ValidationException::withMessages(['recarga' => "El envío {$recarga->numero()} ya se recibió: no se puede deshacer."]);
        }

        if ($recarga->vale !== null && ! $recarga->vale->estaAnulado()) {
            throw ValidationException::withMessages(['recarga' => "El envío {$recarga->numero()} ya tiene el vale {$recarga->vale->numero()}: anula primero el vale."]);
        }

        DB::transaction(function () use ($recarga): void {
            PiezaEquipamiento::query()
                ->whereIn('id', $recarga->piezas()->select('pieza_equipamiento_id'))
                ->where('en_almacen', EstadoPiezaEnAlmacen::EnRecarga)
                ->update(['en_almacen' => EstadoPiezaEnAlmacen::PorRecargar]);

            $recarga->delete();
        });
    }

    /**
     * El extintor que se recargó y volvió a su misma unidad sin pasar por el
     * almacén: queda la recarga anotada y su vencimiento nuevo.
     */
    public function enLaUnidad(PiezaEquipamiento $pieza, string $proveedor, string $fecha, string $venceEl, ?float $costo, ?int $userId): RecargaEquipamiento
    {
        return DB::transaction(function () use ($pieza, $proveedor, $fecha, $venceEl, $costo, $userId): RecargaEquipamiento {
            $recarga = RecargaEquipamiento::create([
                'proveedor' => $proveedor,
                'enviado_el' => $fecha,
                'recibido_el' => $fecha,
                'costo' => $costo,
                'user_id' => $userId,
                'recibido_por' => $userId,
            ]);

            $recarga->piezas()->create([
                'pieza_equipamiento_id' => $pieza->id,
                'vehiculo_id' => $pieza->vehiculo_id,
                'vencia_el' => $pieza->vence_el,
                'vence_el' => $venceEl,
            ]);

            $pieza->update(['vence_el' => $venceEl]);

            return $recarga;
        });
    }

    /**
     * Cuántos del stock de cada artículo no se pueden entregar todavía,
     * porque esperan recarga o están donde el proveedor.
     *
     * @return array<int, array{por_recargar: int, en_recarga: int}> por id de artículo
     */
    public function noDisponibles(): array
    {
        $resultado = [];

        PiezaEquipamiento::query()
            ->enAlmacen()
            ->whereIn('en_almacen', [EstadoPiezaEnAlmacen::PorRecargar, EstadoPiezaEnAlmacen::EnRecarga])
            ->with('item:id,articulo_id')
            ->get()
            ->each(function (PiezaEquipamiento $pieza) use (&$resultado): void {
                $articuloId = $pieza->item->articulo_id;

                if ($articuloId === null) {
                    return;
                }

                $resultado[$articuloId] ??= ['por_recargar' => 0, 'en_recarga' => 0];
                $resultado[$articuloId][$pieza->en_almacen === EstadoPiezaEnAlmacen::EnRecarga ? 'en_recarga' : 'por_recargar']++;
            });

        return $resultado;
    }

    /**
     * Cuántos del artículo se pueden entregar hoy: el stock menos los que
     * esperan recarga.
     */
    public function disponible(Articulo $articulo): float
    {
        $no = $this->noDisponibles()[$articulo->id] ?? ['por_recargar' => 0, 'en_recarga' => 0];

        return max(0.0, (float) $articulo->stock - $no['por_recargar'] - $no['en_recarga']);
    }

    /**
     * Todo lo que el almacén tiene que ver de las recargas: lo que espera,
     * lo que está donde el proveedor, lo listo para entregar y lo último
     * que volvió.
     *
     * @return array{
     *     por_cambiar: list<array{id: int, codigo: string, item: string, vehiculo_id: int, placa: string, vence_el: string, vencido: bool}>,
     *     por_recargar: list<PiezaEnAlmacen>,
     *     listas: list<PiezaEnAlmacen>,
     *     en_recarga: list<array<string, mixed>>,
     *     historial: list<array<string, mixed>>,
     * }
     */
    public function bandeja(): array
    {
        $envios = RecargaEquipamiento::query()
            ->with(['piezas.pieza.item:id,nombre', 'vale', 'user:id,name'])
            ->orderByDesc('enviado_el')
            ->orderByDesc('id');

        $hoy = RelojOperativo::fechaDeHoy();

        return [
            // Los que siguen en una unidad y ya vencieron o vencen en un
            // mes: son los próximos cambios.
            'por_cambiar' => array_values(PiezaEquipamiento::query()
                ->enUso()
                ->whereIn('item_equipamiento_id', ItemEquipamiento::query()->where('se_recarga', true)->select('id'))
                ->whereDate('vence_el', '<=', $hoy->addDays(self::DIAS_DE_AVISO)->toDateString())
                ->with(['item:id,nombre', 'vehiculo:id,placa'])
                ->orderBy('vence_el')
                ->get()
                ->map(fn (PiezaEquipamiento $pieza): array => [
                    'id' => $pieza->id,
                    'codigo' => $pieza->codigo,
                    'item' => $pieza->item->nombre,
                    'vehiculo_id' => (int) $pieza->vehiculo_id,
                    'placa' => (string) $pieza->vehiculo?->placa,
                    'vence_el' => (string) $pieza->vence_el?->toDateString(),
                    'vencido' => $pieza->vence_el !== null && $pieza->vence_el->lt($hoy),
                ])
                ->all()),
            'por_recargar' => array_merge(...array_values($this->reingresos->piezasEnAlmacen(EstadoPiezaEnAlmacen::PorRecargar))),
            'listas' => array_merge(...array_values($this->reingresos->piezasEnAlmacen(EstadoPiezaEnAlmacen::Lista))),
            'en_recarga' => array_values((clone $envios)->whereNull('recibido_el')->get()->map($this->presentar(...))->all()),
            'historial' => array_values((clone $envios)->whereNotNull('recibido_el')->limit(30)->get()->map($this->presentar(...))->all()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function presentar(RecargaEquipamiento $recarga): array
    {
        return [
            'id' => $recarga->id,
            'numero' => $recarga->numero(),
            'proveedor' => $recarga->proveedor,
            'enviado_el' => $recarga->enviado_el->toDateString(),
            'recibido_el' => $recarga->recibido_el?->toDateString(),
            'costo' => $recarga->costo === null ? null : (float) $recarga->costo,
            'observacion' => $recarga->observacion,
            'usuario' => $recarga->user?->name,
            'vale' => $recarga->vale === null ? null : [
                'id' => $recarga->vale->id,
                'numero' => $recarga->vale->numero(),
                'situacion' => $recarga->vale->situacion(),
                'monto' => (float) $recarga->vale->monto,
            ],
            'piezas' => array_values($recarga->piezas->map(fn (PiezaRecargada $linea): array => [
                'id' => $linea->pieza_equipamiento_id,
                'codigo' => $linea->pieza->codigo,
                'item' => $linea->pieza->item->nombre,
                'vencia_el' => $linea->vencia_el?->toDateString(),
                'vence_el' => $linea->vence_el?->toDateString(),
            ])->all()),
        ];
    }

    /**
     * Los del stock que todavía no tienen código: los comprados nuevos.
     */
    private function nuevosEnStock(ItemEquipamiento $item): float
    {
        $conCodigo = PiezaEquipamiento::query()->enAlmacen()->where('item_equipamiento_id', $item->id)->count();

        return (float) Articulo::query()->whereKey($item->articulo_id)->value('stock') - $conCodigo;
    }
}
