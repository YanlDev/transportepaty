<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * La recarga de extintores.
     *
     * - `items_equipamiento.se_recarga`: lo que al vencer no se bota sino
     *   que se manda a recargar (el extintor).
     * - `piezas_equipamiento.en_almacen`: cómo está la pieza mientras no la
     *   tiene ninguna unidad: lista para entregar, por recargar o en recarga
     *   (donde el proveedor). Null si está en una unidad o de baja.
     * - `recargas_equipamiento`: cada envío a recargar, con su proveedor, lo
     *   que costó y el vale de gasto con que se pidió.
     * - `piezas_recargadas`: qué piezas fueron en cada envío y con qué
     *   vencimiento volvieron: el historial de recargas de cada una.
     */
    public function up(): void
    {
        Schema::table('items_equipamiento', function (Blueprint $table) {
            $table->boolean('se_recarga')->default(false)->after('por_pieza');
        });

        DB::table('items_equipamiento')->where('nombre', 'Extintor')->update(['se_recarga' => true]);

        Schema::table('piezas_equipamiento', function (Blueprint $table) {
            $table->string('en_almacen', 20)->nullable()->after('baja_at');
        });

        // Las que ya habían vuelto al almacén entraron porque servían.
        DB::table('piezas_equipamiento')->whereNull('vehiculo_id')->whereNull('baja_at')->update(['en_almacen' => 'lista']);

        Schema::create('recargas_equipamiento', function (Blueprint $table) {
            $table->id();
            $table->string('proveedor', 150);
            $table->date('enviado_el');
            $table->date('recibido_el')->nullable();
            $table->decimal('costo', 10, 2)->nullable();
            $table->foreignId('vale_gasto_id')->nullable()->constrained('vales_gasto')->nullOnDelete();
            $table->string('observacion', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('recibido_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('piezas_recargadas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recarga_equipamiento_id')->constrained('recargas_equipamiento')->cascadeOnDelete();
            $table->foreignId('pieza_equipamiento_id')->constrained('piezas_equipamiento')->cascadeOnDelete();
            // La unidad que la tenía, si se recargó sin pasar por el almacén.
            $table->foreignId('vehiculo_id')->nullable()->constrained('vehiculos')->nullOnDelete();
            $table->date('vencia_el')->nullable();
            $table->date('vence_el')->nullable();
            $table->timestamps();

            $table->unique(['recarga_equipamiento_id', 'pieza_equipamiento_id'], 'piezas_recargadas_unica');
            $table->index('pieza_equipamiento_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('piezas_recargadas');
        Schema::dropIfExists('recargas_equipamiento');

        Schema::table('piezas_equipamiento', function (Blueprint $table) {
            $table->dropColumn('en_almacen');
        });

        Schema::table('items_equipamiento', function (Blueprint $table) {
            $table->dropColumn('se_recarga');
        });
    }
};
