<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Lo que no apareció en una entrega y a cargo de quién estaba.
     *
     * - `conteos_equipamiento.conductor_anterior_id`: quien tenía la unidad
     *   hasta ese levantamiento (el que la entrega).
     * - `detalles_conteo_equipamiento.faltaron`: cuántas de ese ítem debía
     *   tener la unidad y no se encontraron. Se anota al guardar, porque
     *   después la cuenta de la unidad sigue cambiando.
     */
    public function up(): void
    {
        Schema::table('conteos_equipamiento', function (Blueprint $table) {
            $table->foreignId('conductor_anterior_id')->nullable()->after('conductor_id')->constrained('conductores')->nullOnDelete();
        });

        Schema::table('detalles_conteo_equipamiento', function (Blueprint $table) {
            $table->unsignedSmallInteger('faltaron')->default(0)->after('danadas');
        });
    }

    public function down(): void
    {
        Schema::table('detalles_conteo_equipamiento', function (Blueprint $table) {
            $table->dropColumn('faltaron');
        });

        Schema::table('conteos_equipamiento', function (Blueprint $table) {
            $table->dropConstrainedForeignId('conductor_anterior_id');
        });
    }
};
