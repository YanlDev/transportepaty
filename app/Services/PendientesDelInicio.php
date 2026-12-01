<?php

namespace App\Services;

use App\Enums\EstadoVuelta;
use App\Enums\Permiso;
use App\Enums\ResultadoTaller;
use App\Enums\SentidoTramo;
use App\Models\Factura;
use App\Models\User;
use App\Models\Viaje;
use App\Models\Vuelta;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * Lo que le toca hacer hoy a cada quien, según lo que puede hacer: taller ve
 * lo que espera revisión, abastecimiento lo que sale sin combustible,
 * programación las unidades en base sin ticket, facturación las GR sin
 * facturar. Cada pendiente dice cuántos son, muestra los primeros y lleva
 * directo a donde se resuelve.
 *
 * Un pendiente en cero también se muestra («al día»): así cada quien sabe
 * qué le corresponde mirar.
 *
 * @phpstan-import-type GastosTicket from GastosDelTicket
 *
 * @phpstan-type Item array{texto: string, detalle: string|null, href: string}
 * @phpstan-type Pendiente array{area: string, clave: string, titulo: string, ayuda: string, cantidad: int, tono: 'alerta'|'aviso'|'info', href: string, items: list<Item>}
 */
class PendientesDelInicio
{
    /** Cuántos se muestran de cada pendiente; el resto, en su pantalla. */
    private const MOSTRADOS = 5;

    /** Hasta cuántos días en base se muestra una unidad sin ticket. */
    private const DIAS_EN_BASE = 30;

    private ?User $usuario = null;

    /** @var Collection<int, Vuelta>|null */
    private ?Collection $abiertas = null;

    /** @var array<int, GastosTicket>|null */
    private ?array $gastos = null;

    public function __construct(private readonly GastosDelTicket $gastosDelTicket) {}

    /**
     * @return list<Pendiente>
     */
    public function para(User $usuario): array
    {
        $this->usuario = $usuario;
        // Cada llamada lee la base de nuevo: la instancia puede quedar viva
        // entre pedidos (el controlador se reutiliza).
        $this->abiertas = null;
        $this->gastos = null;
        $puede = fn (Permiso $permiso): bool => $usuario->checkPermissionTo($permiso);
        $pendientes = [];

        if ($puede(Permiso::TallerRevisar)) {
            $pendientes[] = $this->porRevisar();
            $pendientes[] = $this->noAptos();
        }

        if ($puede(Permiso::AbastecimientoRegistrar)) {
            $pendientes[] = $this->combustible(SentidoTramo::Ida);
            $pendientes[] = $this->combustible(SentidoTramo::Regreso);
            $pendientes[] = $this->despachos();
        }

        // Depositar es de abastecimiento; facturación solo los corrige.
        if ($puede(Permiso::AbastecimientoViaticos) && $puede(Permiso::AbastecimientoRegistrar)) {
            $pendientes[] = $this->viaticos();
        }

        if ($puede(Permiso::ProgramacionAsignarGr)) {
            $pendientes[] = $this->guiasPorAsignar();
        }

        if ($puede(Permiso::ProgramacionLlegada)) {
            $pendientes[] = $this->llegadasAtrasadas();
        }

        if ($puede(Permiso::ProgramacionCrear)) {
            $pendientes[] = $this->enBaseSinTicket();
            $pendientes[] = $this->regresosPorDefinir();
            $pendientes[] = $this->salidasAtrasadas();
        }

        if ($puede(Permiso::ProgramacionCerrar)) {
            $pendientes[] = $this->porCerrar();
        }

        if ($puede(Permiso::CobranzaGestionar)) {
            $pendientes[] = $this->sinFacturar();
            $pendientes[] = $this->cobrosSinEntidad();
        }

        return $pendientes;
    }

    /**
     * Cuántos pendientes tiene cada entrada del menú, para el número junto a
     * Taller, Abastecimiento y Programación. Las GR sin facturar no cuentan:
     * son un atraso acumulado, no algo de hoy.
     *
     * @return array<string, int>
     */
    public function porEntradaDelMenu(User $usuario): array
    {
        $entradas = ['Taller' => 'taller', 'Abastecimiento' => 'abastecimiento', 'Programación' => 'programacion'];
        $cuentas = [];

        foreach ($this->para($usuario) as $pendiente) {
            $entrada = $entradas[$pendiente['area']] ?? null;

            if ($entrada !== null) {
                $cuentas[$entrada] = ($cuentas[$entrada] ?? 0) + $pendiente['cantidad'];
            }
        }

        return $cuentas;
    }

    /**
     * @return Pendiente
     */
    private function porRevisar(): array
    {
        $tickets = $this->abiertas()
            ->filter(fn (Vuelta $vuelta): bool => $vuelta->revision === null && $vuelta->etapa() !== 'en_base');

        return $this->pendiente('Taller', 'por_revisar', 'Por revisar', 'Tickets que esperan el apto para salir.', 'aviso', route('taller.index'), $tickets,
            fn (Vuelta $vuelta): ?string => $vuelta->inicio ? 'Sale el '.$vuelta->inicio->format('d/m') : null);
    }

    /**
     * @return Pendiente
     */
    private function noAptos(): array
    {
        $ahora = RelojOperativo::ahora();
        $tickets = $this->abiertas()
            ->filter(fn (Vuelta $vuelta): bool => $vuelta->revision?->resultado === ResultadoTaller::NoApto);
        $vencidos = $tickets->contains(fn (Vuelta $vuelta): bool => $vuelta->revision?->disponible_estimado?->lt($ahora) ?? false);

        return $this->pendiente('Taller', 'no_aptos', 'No aptos en taller',
            $vencidos ? 'Alguna ya pasó la hora en que iba a estar lista.' : 'Unidades en taller, con la hora en que estarán listas.',
            $vencidos ? 'alerta' : 'info', route('taller.index'), $tickets,
            fn (Vuelta $vuelta): ?string => $vuelta->revision?->disponible_estimado
                ? 'Lista '.$vuelta->revision->disponible_estimado->format('d/m H:i')
                : null);
    }

    /**
     * Los tickets que pueden recibir combustible y a los que todavía les falta
     * el de ese tramo: el de ida antes de salir o en la ida; el de vuelta
     * cuando el regreso ya está definido y no llegó a la base.
     *
     * @return Pendiente
     */
    private function combustible(SentidoTramo $sentido): array
    {
        $ida = $sentido === SentidoTramo::Ida;
        $tramoBuscado = $ida ? 'ida' : 'regreso';
        $etapas = $ida ? ['programada', 'en_ida'] : ['en_ida', 'en_vuelta'];

        $tickets = $this->abiertas()->filter(function (Vuelta $vuelta) use ($tramoBuscado, $etapas): bool {
            if ($vuelta->bloqueoDeGastos($this->usuario) !== null || ! in_array($vuelta->etapa(), $etapas, true)) {
                return false;
            }

            $tramo = collect($this->gastos()[$vuelta->id]['tramos'])->firstWhere('sentido', $tramoBuscado);

            $faltaElFull = $tramo !== null && $tramo['tanque_lleno']['puntos'] !== [] && ! $tramo['tanque_lleno']['usado'];

            return $tramo !== null && (! $tramo['confirmada'] || $faltaElFull || ($tramo['falta'] === null ? $tramo['registrado'] === 0.0 : $tramo['falta'] > 0));
        });

        return $this->pendiente('Abastecimiento', $ida ? 'combustible_ida' : 'combustible_vuelta',
            $ida ? 'Combustible de ida' : 'Combustible de vuelta',
            $ida ? 'Con el apto de taller y sin todo el combustible de la ida.' : 'Con el regreso definido y sin todo el combustible de la vuelta.',
            'aviso', route('abastecimiento.index'), $tickets,
            function (Vuelta $vuelta) use ($tramoBuscado): ?string {
                $tramo = collect($this->gastos()[$vuelta->id]['tramos'])->firstWhere('sentido', $tramoBuscado);

                if ($tramo && ! $tramo['confirmada']) {
                    return $tramo['pendiente'] ?? 'Sin tope';
                }

                if ($tramo && $tramo['falta'] === 0.0 && $tramo['tanque_lleno']['puntos'] !== [] && ! $tramo['tanque_lleno']['usado']) {
                    return 'Falta el tanque full';
                }

                return $tramo && $tramo['falta'] !== null ? 'Faltan '.round($tramo['falta'], 1).' gal' : null;
            },
            fn (Vuelta $vuelta): string => route('abastecimiento.index', ['ticket' => $vuelta->id]));
    }

    /**
     * Combustible autorizado sin el voucher (galones reales y precio): sin
     * eso el ticket no se liquida.
     *
     * @return Pendiente
     */
    private function despachos(): array
    {
        $tickets = $this->abiertas()->filter(fn (Vuelta $vuelta): bool => $this->gastos()[$vuelta->id]['despachos_pendientes'] > 0);

        return $this->pendiente('Abastecimiento', 'despachos', 'Despachos por registrar', 'Combustible autorizado sin el voucher del grifo.', 'aviso',
            route('abastecimiento.index'), $tickets,
            fn (Vuelta $vuelta): string => $this->gastos()[$vuelta->id]['despachos_pendientes'].' sin voucher',
            fn (Vuelta $vuelta): string => route('abastecimiento.index', ['ticket' => $vuelta->id]));
    }

    /**
     * Las GR que todavía no están en un ticket: ninguna entra sola.
     *
     * @return Pendiente
     */
    private function guiasPorAsignar(): array
    {
        $guias = Viaje::query()
            ->whereNull('parada_vuelta_id')
            ->whereNull('sin_ticket_at')
            ->orderBy('fecha_traslado')
            ->get(['id', 'numero_gr', 'placa_tracto', 'fecha_traslado']);

        return [
            'area' => 'Programación',
            'clave' => 'guias_por_asignar',
            'titulo' => 'GR por asignar',
            'ayuda' => 'Guías que todavía no están en ningún ticket.',
            'cantidad' => $guias->count(),
            'tono' => 'aviso',
            'href' => route('vueltas.guias'),
            'items' => array_values($guias
                ->take(self::MOSTRADOS)
                ->map(fn (Viaje $guia): array => [
                    'texto' => $guia->placa_tracto.' · '.$guia->numero_gr,
                    'detalle' => $guia->fecha_traslado->format('d/m'),
                    'href' => route('vueltas.guias'),
                ])
                ->all()),
        ];
    }

    /**
     * Los que van de vuelta y ya pasaron el día en que deberían haber
     * llegado: o se atrasaron o falta registrar la llegada.
     *
     * @return Pendiente
     */
    private function llegadasAtrasadas(): array
    {
        $hoy = RelojOperativo::fechaDeHoy();
        $tickets = $this->abiertas()->filter(fn (Vuelta $vuelta): bool => $vuelta->etapa() === 'en_vuelta'
            && ($vuelta->llegadaPrevista()?->lt($hoy) ?? false));

        return $this->pendiente('Programación', 'llegadas', 'Llegadas por registrar', 'Ya deberían haber vuelto a la base: registra la llegada o revisa el atraso.', 'alerta',
            route('vueltas.index'), $tickets,
            fn (Vuelta $vuelta): ?string => ($prevista = $vuelta->llegadaPrevista()) ? 'Debía llegar el '.$prevista->format('d/m') : null);
    }

    /**
     * @return Pendiente
     */
    private function viaticos(): array
    {
        $tickets = $this->abiertas()->filter(fn (Vuelta $vuelta): bool => $vuelta->bloqueoDeGastos($this->usuario) === null
            && $this->gastos()[$vuelta->id]['viatico_pendiente'] > 0);

        return $this->pendiente('Abastecimiento', 'viaticos', 'Viáticos por depositar', 'Lo que dice la pizarra y todavía no se depositó.', 'aviso',
            route('abastecimiento.index'), $tickets,
            fn (Vuelta $vuelta): string => 'S/ '.number_format($this->gastos()[$vuelta->id]['viatico_pendiente'], 2),
            fn (Vuelta $vuelta): string => route('abastecimiento.index', ['ticket' => $vuelta->id]));
    }

    /**
     * Las unidades cuyo último ticket ya volvió a la base y que no tienen el
     * siguiente programado: son las que hay que programar.
     *
     * @return Pendiente
     */
    private function enBaseSinTicket(): array
    {
        $hoy = RelojOperativo::fechaDeHoy();
        $ultimas = Vuelta::query()->selectRaw('max(id)')->where('estado', '!=', EstadoVuelta::Anulada)->groupBy('tracto_id');

        $tickets = Vuelta::query()
            ->whereIn('id', $ultimas)
            ->whereIn('estado', [EstadoVuelta::EnCurso, EstadoVuelta::Cerrada])
            ->with(['tracto:id,placa', 'conductor:id,nombres,apellidos', 'paradas.viajes:id,parada_vuelta_id,fecha_traslado'])
            ->get()
            ->filter(fn (Vuelta $vuelta): bool => $vuelta->etapa() === 'en_base'
                && ($this->llegada($vuelta)?->greaterThanOrEqualTo($hoy->subDays(self::DIAS_EN_BASE)) ?? false))
            ->sortBy(fn (Vuelta $vuelta): string => $this->llegada($vuelta)?->toDateString() ?? '');

        return $this->pendiente('Programación', 'en_base', 'En base sin ticket', 'Unidades que volvieron y esperan su próximo viaje.', 'info',
            route('vueltas.index'), $tickets,
            function (Vuelta $vuelta) use ($hoy): ?string {
                $llegada = $this->llegada($vuelta);

                return $llegada ? 'En base hace '.(int) $llegada->diffInDays($hoy).' d' : null;
            });
    }

    /**
     * @return Pendiente
     */
    private function regresosPorDefinir(): array
    {
        $tickets = $this->abiertas()->filter(fn (Vuelta $vuelta): bool => $vuelta->etapa() === 'en_ida'
            && $vuelta->paradasDe(SentidoTramo::Regreso)->isEmpty());

        return $this->pendiente('Programación', 'regresos', 'Regresos por definir', 'Ya van de ida y no se sabe con qué vuelven.', 'aviso',
            route('vueltas.index'), $tickets,
            fn (Vuelta $vuelta): ?string => $vuelta->paradas->last()->lugar_destino ?? $vuelta->paradas->last()?->zona_destino?->label());
    }

    /**
     * @return Pendiente
     */
    private function salidasAtrasadas(): array
    {
        $hoy = RelojOperativo::fechaDeHoy();
        $tickets = $this->abiertas()->filter(fn (Vuelta $vuelta): bool => $vuelta->estado === EstadoVuelta::Programada
            && $vuelta->inicio !== null && $vuelta->inicio->lt($hoy));

        return $this->pendiente('Programación', 'atrasadas', 'Salidas atrasadas', 'Debían salir y todavía no tienen GR.', 'alerta',
            route('vueltas.index'), $tickets,
            fn (Vuelta $vuelta): string => 'Salía el '.$vuelta->inicio?->format('d/m'));
    }

    /**
     * @return Pendiente
     */
    private function porCerrar(): array
    {
        $tickets = $this->abiertas()->filter(fn (Vuelta $vuelta): bool => $vuelta->estado === EstadoVuelta::EnCurso
            && $vuelta->llegoABase());

        return $this->pendiente('Programación', 'por_cerrar', 'Por liquidar', 'Ya llegaron a la base: revisa la liquidación y ciérralos.', 'info',
            route('vueltas.index'), $tickets,
            fn (Vuelta $vuelta): ?string => ($llegada = $this->llegada($vuelta)) ? 'Llegó el '.$llegada->format('d/m') : null);
    }

    /**
     * Solo la cantidad: la lista entera está en contabilidad.
     *
     * @return Pendiente
     */
    private function sinFacturar(): array
    {
        $cantidad = Viaje::query()->whereDoesntHave('facturas')->whereNull('no_facturable_at')->count();

        return [
            'area' => 'Facturación',
            'clave' => 'sin_facturar',
            'titulo' => 'GR sin facturar',
            'ayuda' => 'Guías que todavía no tienen factura.',
            'cantidad' => $cantidad,
            'tono' => 'info',
            'href' => route('contabilidad.index', ['estado' => 'sin_facturar']),
            'items' => [],
        ];
    }

    /**
     * Facturas marcadas como cobradas sin decir por dónde entró la plata. Sin
     * la entidad no se pueden cruzar con el estado de cuenta del banco ni con
     * la caja.
     *
     * @return Pendiente
     */
    private function cobrosSinEntidad(): array
    {
        $facturas = app(ResumenCobranza::class)
            ->cobradasSinEntidad(Factura::query())
            ->orderBy('fecha_pago')
            ->get(['id', 'numero', 'cliente_razon_social', 'fecha_pago']);

        return [
            'area' => 'Facturación',
            'clave' => 'cobros_sin_entidad',
            'titulo' => 'Cobros sin entidad',
            'ayuda' => 'Facturas cobradas que no dicen si entraron por un banco o en efectivo.',
            'cantidad' => $facturas->count(),
            'tono' => 'aviso',
            'href' => route('contabilidad.index', ['estado' => ResumenCobranza::SIN_ENTIDAD]),
            'items' => array_values($facturas
                ->take(self::MOSTRADOS)
                ->map(fn (Factura $factura): array => [
                    'texto' => $factura->numero,
                    'detalle' => 'Cobrada el '.$factura->fecha_pago?->format('d/m'),
                    'href' => route('contabilidad.index', ['buscar' => $factura->numero]),
                ])
                ->all()),
        ];
    }

    /**
     * @param  'alerta'|'aviso'|'info'  $tono
     * @param  \Illuminate\Support\Collection<int, Vuelta>  $tickets
     * @param  callable(Vuelta): (string|null)  $detalle
     * @param  (callable(Vuelta): string)|null  $enlace  a dónde lleva cada ticket; si no, a su expediente
     * @return Pendiente
     */
    private function pendiente(string $area, string $clave, string $titulo, string $ayuda, string $tono, string $href, \Illuminate\Support\Collection $tickets, callable $detalle, ?callable $enlace = null): array
    {
        $verExpediente = $this->usuario?->checkPermissionTo(Permiso::ProgramacionVer) ?? false;

        return [
            'area' => $area,
            'clave' => $clave,
            'titulo' => $titulo,
            'ayuda' => $ayuda,
            'cantidad' => $tickets->count(),
            'tono' => $tono,
            'href' => $href,
            'items' => array_values($tickets
                ->take(self::MOSTRADOS)
                ->map(fn (Vuelta $vuelta): array => [
                    'texto' => $vuelta->tracto->placa.' · '.$vuelta->codigo,
                    'detalle' => $detalle($vuelta),
                    'href' => $enlace !== null
                        ? $enlace($vuelta)
                        : ($verExpediente ? route('vueltas.show', $vuelta) : $href),
                ])
                ->all()),
        ];
    }

    /**
     * Los tickets abiertos, cargados una sola vez para todos los pendientes.
     *
     * @return Collection<int, Vuelta>
     */
    private function abiertas(): Collection
    {
        return $this->abiertas ??= Vuelta::query()
            ->whereIn('estado', [EstadoVuelta::Programada, EstadoVuelta::EnCurso])
            ->with([
                'tracto:id,placa',
                'conductor:id,nombres,apellidos',
                'paradas.viajes:id,parada_vuelta_id,numero_gr,origen,destino,peso,unidad_peso,fecha_traslado',
                'revision',
                'rutas.ruta.variantes',
            ])
            ->orderBy('inicio')
            ->orderBy('id')
            ->get();
    }

    /**
     * Combustible y viáticos de los tickets abiertos, solo si algún pendiente
     * los necesita.
     *
     * @return array<int, GastosTicket>
     */
    private function gastos(): array
    {
        return $this->gastos ??= $this->gastosDelTicket->de($this->abiertas());
    }

    /**
     * Cuándo volvió a la base: la llegada que se registró (o el cierre).
     */
    private function llegada(Vuelta $vuelta): ?CarbonInterface
    {
        return $vuelta->llegada_el ?? $vuelta->fin;
    }
}
