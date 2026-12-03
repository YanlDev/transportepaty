<?php

namespace App\Services;

use App\Enums\SentidoTramo;
use App\Models\Abastecimiento;
use App\Models\RutaVuelta;
use App\Models\Vuelta;
use Illuminate\Support\Collection;

/**
 * Dónde y cuánto se suele cargar: para cada ruta y tramo, el grifo y los
 * galones que más se repitieron en la primera carga, en la segunda, etc.
 * (a mina: 150 en Juliaca y después 70 en Arequipa). Sale de lo que ya se
 * registró en los últimos meses, no de una tabla que alguien mantenga: es
 * solo lo que el formulario deja propuesto, y quien registra lo cambia.
 */
class CostumbreDeCarga
{
    /** Cuántos días hacia atrás se mira. */
    private const DIAS = 120;

    /** @var array<string, array{punto_id: int, galones: float}>|null */
    private ?array $tabla = null;

    /**
     * Lo que se suele cargar en la siguiente carga de ese tramo del ticket,
     * o null si de esa ruta todavía no hay historia.
     *
     * @param  int  $yaCargadas  cuántas cargas vigentes tiene ya el tramo
     * @return array{punto_id: int, galones: float}|null
     */
    public function siguiente(Vuelta $vuelta, SentidoTramo $sentido, int $yaCargadas): ?array
    {
        $principal = $this->principal($vuelta->rutasDe($sentido));

        if ($principal === null) {
            return null;
        }

        return $this->tabla()[self::clave($principal, $sentido, $yaCargadas)] ?? null;
    }

    /**
     * La costumbre de cada ruta, tramo y posición de la carga.
     *
     * @return array<string, array{punto_id: int, galones: float}>
     */
    private function tabla(): array
    {
        if ($this->tabla !== null) {
            return $this->tabla;
        }

        $cargas = Abastecimiento::query()
            ->vigentes()
            ->whereNotNull('vuelta_id')
            ->whereNotNull('sentido')
            ->where('fecha', '>=', now()->subDays(self::DIAS)->toDateString())
            ->orderBy('fecha')
            ->orderBy('id')
            ->get(['id', 'vuelta_id', 'sentido', 'punto_abastecimiento_id', 'galones', 'tanque_lleno']);

        $rutas = RutaVuelta::query()
            ->whereIn('vuelta_id', $cargas->pluck('vuelta_id')->unique())
            ->orderBy('orden')
            ->orderBy('id')
            ->get(['id', 'vuelta_id', 'sentido', 'ruta_id', 'es_complemento', 'motivo', 'orden'])
            ->groupBy(fn (RutaVuelta $ruta): string => $ruta->vuelta_id.':'.$ruta->sentido->value);

        /** @var array<string, list<array{punto_id: int, galones: float}>> $vistas */
        $vistas = [];

        foreach ($cargas->groupBy(fn (Abastecimiento $carga): string => $carga->vuelta_id.':'.$carga->sentido->value) as $tramo => $delTramo) {
            $principal = $this->principal($rutas->get($tramo, collect()));

            if ($principal === null) {
                continue;
            }

            foreach ($delTramo->values() as $posicion => $carga) {
                // El tanque full y lo cargado fuera de la lista ocupan su
                // lugar en el orden, pero no son una costumbre que proponer.
                if ($carga->tanque_lleno || $carga->punto_abastecimiento_id === null) {
                    continue;
                }

                $vistas[self::clave($principal, $carga->sentido, $posicion)][] = [
                    'punto_id' => $carga->punto_abastecimiento_id,
                    'galones' => (float) $carga->galones,
                ];
            }
        }

        return $this->tabla = array_map(function (array $vistasAhi): array {
            $punto = self::elMasRepetido(array_column($vistasAhi, 'punto_id'));
            $enEsePunto = array_values(array_filter($vistasAhi, fn (array $vista): bool => $vista['punto_id'] === $punto));

            return [
                'punto_id' => (int) $punto,
                'galones' => (float) self::elMasRepetido(array_map(
                    fn (array $vista): string => (string) $vista['galones'],
                    $enEsePunto,
                )),
            ];
        }, $vistas);
    }

    /**
     * La ruta que define el tramo: la primera que no es un complemento ni
     * un adicional.
     *
     * @param  Collection<int, RutaVuelta>  $rutas
     */
    private function principal(Collection $rutas): ?int
    {
        return $rutas->first(fn (RutaVuelta $ruta): bool => ! $ruta->es_complemento && $ruta->motivo === null && $ruta->ruta_id !== null)?->ruta_id;
    }

    private static function clave(int $rutaId, SentidoTramo $sentido, int $posicion): string
    {
        return "{$rutaId}:{$sentido->value}:{$posicion}";
    }

    /**
     * El valor que más veces aparece; entre empatados, el más reciente.
     * Null solo si no hay ninguno.
     *
     * @param  list<int|string>  $valores  del más viejo al más nuevo
     */
    private static function elMasRepetido(array $valores): int|string|null
    {
        $veces = array_count_values($valores);
        $elegido = null;

        foreach (array_reverse($valores) as $valor) {
            if ($elegido === null || $veces[$valor] > $veces[$elegido]) {
                $elegido = $valor;
            }
        }

        return $elegido;
    }
}
