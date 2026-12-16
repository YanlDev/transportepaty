<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * El inicio y el término de una orden de trabajo quedaban guardados de dos
 * formas: en UTC cuando el mecánico tocaba «Empezar» o «Terminar», y tal
 * cual se escribieron (hora de Lima) cuando taller los ponía a mano en el
 * formulario. Desde ahora el formulario convierte a UTC; esto pasa a UTC
 * los que se escribieron a mano, que son los que no tienen mecánico que
 * los marcó.
 */
return new class extends Migration
{
    private const ZONA = 'America/Lima';

    public function up(): void
    {
        $this->convertir(fn (string $valor): string => CarbonImmutable::parse($valor, self::ZONA)->utc()->format('Y-m-d H:i:s'));
    }

    public function down(): void
    {
        $this->convertir(fn (string $valor): string => CarbonImmutable::parse($valor, 'UTC')->timezone(self::ZONA)->format('Y-m-d H:i:s'));
    }

    private function convertir(Closure $conversion): void
    {
        foreach (['inicio' => 'iniciado_por', 'termino' => 'terminado_por'] as $campo => $marcadoPor) {
            DB::table('ordenes_trabajo')
                ->whereNotNull($campo)
                ->whereNull($marcadoPor)
                ->orderBy('id')
                ->select(['id', $campo])
                ->each(function (object $fila) use ($campo, $conversion): void {
                    DB::table('ordenes_trabajo')
                        ->where('id', $fila->id)
                        ->update([$campo => $conversion($fila->{$campo})]);
                });
        }
    }
};
