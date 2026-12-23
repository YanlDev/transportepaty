<?php

use App\Services\TablaDeTramos;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tacna son dos recorridos distintos y el catálogo de producción ya los
 * separa (se hizo desde la pantalla el 04-12-2026): lo que sube a la mina
 * Pucamarca va por «Materiales a Pucamarca (Tacna)» y la carga particular a
 * la ciudad de Tacna por «Particular a Tacna», con 220 galones por la tabla
 * de tramos. Acá se deja igual donde todavía no está; en producción no
 * cambia nada.
 */
return new class extends Migration
{
    private const NOMBRE_VIEJO = 'Particular a Tacna (Pucamarca)';

    private const PUCAMARCA = 'Materiales a Pucamarca (Tacna)';

    private const PARTICULAR = 'Particular a Tacna';

    public function up(): void
    {
        if (! DB::table('rutas')->where('nombre', self::PUCAMARCA)->exists()) {
            DB::table('rutas')->where('nombre', self::NOMBRE_VIEJO)->update(['nombre' => self::PUCAMARCA, 'updated_at' => now()]);
        }

        if (! DB::table('rutas')->where('nombre', self::PARTICULAR)->exists()) {
            DB::table('rutas')->insert([
                'nombre' => self::PARTICULAR,
                'sentido' => 'regreso',
                'es_complemento' => false,
                'paradas' => json_encode([['zona_origen' => 'lima', 'zona_destino' => 'tacna', 'tipo_carga' => 'particular']]),
                'pide_destino' => false,
                'activa' => true,
                'por_tramos' => true,
                'cobra_retorno_vacio' => false,
                'orden' => (int) DB::table('rutas')->max('orden') + 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('galones_por_tramo')
            ->where('zona_origen', 'lima')
            ->where('zona_destino', 'tacna')
            ->whereNull('galones_cargado')
            ->update(['galones_cargado' => 220, 'updated_at' => now()]);

        app(TablaDeTramos::class)->olvidar();
    }

    public function down(): void
    {
        // El catálogo de producción ya es así: no se vuelve atrás.
    }
};
