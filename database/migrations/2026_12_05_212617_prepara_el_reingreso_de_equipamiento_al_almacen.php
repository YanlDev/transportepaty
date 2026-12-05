<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * El equipamiento que una unidad devuelve al almacén (segunda mano).
     *
     * - `ingresos_almacen.vehiculo_id`: de qué unidad volvió lo que entra.
     * - `movimientos_equipamiento.ingreso_almacen_id`: el ingreso con que el
     *   almacén lo recibió, para que anular uno deshaga el otro.
     */
    public function up(): void
    {
        Schema::table('ingresos_almacen', function (Blueprint $table) {
            $table->foreignId('vehiculo_id')->nullable()->after('salida_almacen_id')->constrained('vehiculos')->nullOnDelete();
        });

        Schema::table('movimientos_equipamiento', function (Blueprint $table) {
            $table->foreignId('ingreso_almacen_id')->nullable()->after('conteo_equipamiento_id')->constrained('ingresos_almacen')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('movimientos_equipamiento', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ingreso_almacen_id');
        });

        Schema::table('ingresos_almacen', function (Blueprint $table) {
            $table->dropConstrainedForeignId('vehiculo_id');
        });
    }
};
