<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Las áreas del vale de gasto pasan a ser las de la empresa. Los vales
     * que ya estuvieran pedidos por un área retirada quedan en la que hoy
     * hace ese trabajo.
     */
    public function up(): void
    {
        foreach ([
            'taller' => 'operaciones',
            'almacen' => 'operaciones',
            'contabilidad' => 'facturacion',
            'administracion' => 'programacion',
        ] as $antes => $ahora) {
            DB::table('vales_gasto')->where('area', $antes)->update(['area' => $ahora]);
        }
    }

    public function down(): void
    {
        // Se corrige hacia adelante: las áreas retiradas ya no existen.
    }
};
