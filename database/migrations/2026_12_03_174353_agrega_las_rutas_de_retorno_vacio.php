<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Las dos rutas de retorno vacío que se le cobran a Minsur, con los galones
 * que dio la empresa el 03-12-2026:
 *
 * - De Pisco a la mina, 65 gal: la unidad descargó concentrado y la liberan
 *   sin carga para que suba a cargar otra vez.
 * - Del Callao a Pisco, 50 gal: llevó metálico al puerto y la llaman de
 *   vuelta a Pisco por más metálico. Los 50 cubren el regreso vacío y el
 *   segundo viaje de Pisco al Callao.
 */
return new class extends Migration
{
    private const A_MINA = 'Retorno vacío a mina';

    private const DEL_CALLAO = 'Retorno vacío Callao – Pisco';

    public function up(): void
    {
        $this->crear(self::A_MINA, 'Liberada en Pisco sin carga: sube vacía a cargar concentrado', 'regreso', false, [
            ['zona_origen' => 'pisco', 'zona_destino' => 'mina', 'tipo_carga' => 'vacio'],
        ], 'Retorno vacío Pisco – mina', 65);

        $this->crear(self::DEL_CALLAO, 'Vuelve vacía del Callao a Pisco y lleva otro metálico al Callao', 'ida', true, [
            ['zona_origen' => 'lima', 'zona_destino' => 'pisco', 'tipo_carga' => 'vacio', 'lugar_origen' => 'Callao', 'lugar_destino' => 'Pisco'],
            ['zona_origen' => 'pisco', 'zona_destino' => 'lima', 'tipo_carga' => 'metalico'],
        ], 'Retorno vacío Callao – Pisco y otro viaje al Callao', 50);
    }

    /**
     * @param  list<array<string, string>>  $paradas
     */
    private function crear(string $nombre, string $descripcion, string $sentido, bool $esComplemento, array $paradas, string $concepto, int $galones): void
    {
        if (DB::table('rutas')->where('nombre', $nombre)->exists()) {
            return;
        }

        $rutaId = DB::table('rutas')->insertGetId([
            'nombre' => $nombre,
            'descripcion' => $descripcion,
            'sentido' => $sentido,
            'es_complemento' => $esComplemento,
            'cobra_retorno_vacio' => true,
            'paradas' => json_encode($paradas),
            'pide_destino' => false,
            'color' => 'morado',
            'activa' => true,
            'orden' => (int) DB::table('rutas')->max('orden') + 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('lineas_ruta')->insert([
            'ruta_id' => $rutaId,
            'tipo' => 'combustible',
            'concepto' => $concepto,
            'galones' => $galones,
            'tanque_lleno' => false,
            'orden' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $ids = DB::table('rutas')->whereIn('nombre', [self::A_MINA, self::DEL_CALLAO])->pluck('id');

        DB::table('lineas_ruta')->whereIn('ruta_id', $ids)->delete();
        DB::table('rutas')->whereIn('id', $ids)->delete();
    }
};
