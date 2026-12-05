<?php

namespace App\Console\Commands;

use App\Enums\TipoVehiculo;
use App\Models\Acople;
use App\Models\Conductor;
use App\Models\Vehiculo;
use App\Models\Vuelta;
use App\Services\AcoplesDeUnidades;
use App\Services\RelojOperativo;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * El primer acople de la flota, de una sola vez: a cada tracto que todavía
 * no está acoplado le pone la carreta y el conductor de su último ticket,
 * desde la fecha en que ese ticket salió.
 *
 * Va del ticket más reciente al más antiguo, así que si dos tractos usaron
 * la misma carreta o el mismo conductor se lo queda el que salió último. Lo
 * ya acoplado a mano no se toca.
 *
 * Sin `--aplicar` solo muestra cómo quedaría.
 */
#[Signature('equipamiento:acoplar-desde-tickets
    {--aplicar : Guarda los acoples; sin esto solo los muestra}
    {--dias=45 : Solo los tractos con un ticket en estos últimos días}')]
#[Description('Acopla cada tracto sin acoplar con la carreta y el conductor de su último ticket.')]
class AcoplarUnidadesDesdeTickets extends Command
{
    public function handle(AcoplesDeUnidades $acoples): int
    {
        $desde = RelojOperativo::ahora()->subDays(max(1, (int) $this->option('dias')))->toDateString();
        $acoplados = Acople::query()->vigentes()->pluck('tracto_id');

        $ultimos = Vuelta::query()
            ->whereDate('inicio', '>=', $desde)
            ->whereNotIn('tracto_id', $acoplados)
            ->whereHas('tracto', fn ($query) => $query->where('tipo', TipoVehiculo::Tracto))
            ->orderByDesc('inicio')
            ->orderByDesc('id')
            ->get(['id', 'codigo', 'tracto_id', 'inicio'])
            ->unique('tracto_id')
            ->values();

        if ($ultimos->isEmpty()) {
            $this->components->info("No hay tractos sin acoplar con un ticket desde el {$desde}.");

            return self::SUCCESS;
        }

        $tractos = Vehiculo::query()->whereKey($ultimos->pluck('tracto_id'))->get()->keyBy('id');
        $filas = [];

        // Todo junto y, en la simulación, deshecho al final: así lo que se
        // muestra es exactamente lo que el `--aplicar` guardaría.
        DB::beginTransaction();

        foreach ($ultimos as $vuelta) {
            $tracto = $tractos[$vuelta->tracto_id];
            $propuesta = $acoples->propuesta($tracto);

            if ($propuesta['carreta_id'] === null && $propuesta['conductor_id'] === null) {
                $filas[] = [$tracto->placa, '—', '—', $vuelta->codigo, 'Sin acoplar: su carreta y su conductor ya están en otra unidad o no los tiene'];

                continue;
            }

            $acoples->cambiar($tracto, $propuesta['carreta_id'], $propuesta['conductor_id'], $vuelta->inicio, "Del ticket {$vuelta->codigo}");

            $filas[] = [
                $tracto->placa,
                $propuesta['carreta_id'] === null ? '—' : Vehiculo::query()->whereKey($propuesta['carreta_id'])->value('placa'),
                $propuesta['conductor_id'] === null ? '—' : Conductor::query()->find($propuesta['conductor_id'])?->nombre_completo,
                $vuelta->codigo,
                "Desde el {$vuelta->inicio->format('d/m/Y')}",
            ];
        }

        $this->table(['Tracto', 'Carreta', 'Conductor', 'Último ticket', ''], $filas);

        $hechos = count(array_filter($filas, fn (array $fila): bool => str_starts_with($fila[4], 'Desde')));

        if (! $this->option('aplicar')) {
            DB::rollBack();
            $this->components->warn("Simulación: {$hechos} de {$ultimos->count()} tractos quedarían acoplados. Con --aplicar se guarda.");

            return self::SUCCESS;
        }

        DB::commit();
        $this->components->info("{$hechos} tractos acoplados.");

        return self::SUCCESS;
    }
}
