<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * El levantamiento pasa a ser de la unidad entera: el tracto con la
     * carreta que jala, y a nombre del conductor que la recibe.
     *
     * - El conteo guarda con qué carreta y con qué conductor se hizo (y en
     *   qué acople), para saber después si hubo un cambio sin entrega.
     * - Cada detalle dice en cuál de los dos fierros está lo contado: así,
     *   cuando la carreta se va a otra unidad, se lleva lo suyo.
     * - `fotos_de_id`: el detalle cuyas fotos siguen valiendo porque en este
     *   levantamiento la cosa estaba igual y no se le tomó foto nueva.
     */
    public function up(): void
    {
        Schema::table('conteos_equipamiento', function (Blueprint $table) {
            $table->foreignId('carreta_id')->nullable()->after('vehiculo_id')->constrained('vehiculos')->nullOnDelete();
            $table->foreignId('conductor_id')->nullable()->after('carreta_id')->constrained('conductores')->nullOnDelete();
            $table->foreignId('acople_id')->nullable()->after('conductor_id')->constrained('acoples')->nullOnDelete();
        });

        Schema::table('detalles_conteo_equipamiento', function (Blueprint $table) {
            $table->foreignId('vehiculo_id')->nullable()->after('conteo_equipamiento_id')->constrained('vehiculos')->cascadeOnDelete();
            $table->foreignId('fotos_de_id')->nullable()->after('nota')->constrained('detalles_conteo_equipamiento')->nullOnDelete();
        });

        // Lo contado hasta hoy estaba todo en la unidad del conteo.
        DB::statement('UPDATE detalles_conteo_equipamiento SET vehiculo_id = (SELECT vehiculo_id FROM conteos_equipamiento WHERE conteos_equipamiento.id = detalles_conteo_equipamiento.conteo_equipamiento_id)');

        // Un ítem ahora puede figurar dos veces en un levantamiento: lo que
        // va en el tracto y lo que va en la carreta.
        Schema::table('detalles_conteo_equipamiento', function (Blueprint $table) {
            $table->dropUnique(['conteo_equipamiento_id', 'item_equipamiento_id']);
            $table->unique(['conteo_equipamiento_id', 'vehiculo_id', 'item_equipamiento_id'], 'detalles_conteo_fierro_item_unique');
        });
    }

    public function down(): void
    {
        Schema::table('detalles_conteo_equipamiento', function (Blueprint $table) {
            $table->dropUnique('detalles_conteo_fierro_item_unique');
            $table->unique(['conteo_equipamiento_id', 'item_equipamiento_id']);
            $table->dropConstrainedForeignId('fotos_de_id');
            $table->dropConstrainedForeignId('vehiculo_id');
        });

        Schema::table('conteos_equipamiento', function (Blueprint $table) {
            $table->dropConstrainedForeignId('acople_id');
            $table->dropConstrainedForeignId('conductor_id');
            $table->dropConstrainedForeignId('carreta_id');
        });
    }
};
