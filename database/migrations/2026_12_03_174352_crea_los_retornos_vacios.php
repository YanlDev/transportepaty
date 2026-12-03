<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los retornos vacíos que se cobran: la unidad vuelve sin carga porque el
 * cliente la manda a cargar otra vez (de Pisco a la mina por concentrado, del
 * Callao a Pisco por más metálico). Gastan combustible y se facturan aparte
 * del flete, todos juntos, pero no tienen GR: cada uno se cuelga de la
 * próxima GR de la unidad, que es la carga que fue a buscar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rutas', function (Blueprint $table): void {
            $table->boolean('cobra_retorno_vacio')->default(false)->after('es_complemento');
        });

        Schema::create('retornos_vacios', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vuelta_id')->constrained('vueltas')->cascadeOnDelete();
            $table->foreignId('ruta_vuelta_id')->nullable()->constrained('rutas_vuelta')->nullOnDelete();
            $table->foreignId('tracto_id')->constrained('vehiculos')->cascadeOnDelete();
            $table->string('zona_origen', 20);
            $table->string('zona_destino', 20);
            $table->date('fecha');
            $table->string('nota', 180)->nullable();
            $table->json('paradas_creadas')->nullable();
            $table->foreignId('viaje_id')->nullable()->constrained('viajes')->nullOnDelete();
            $table->timestamp('colgado_at')->nullable();
            $table->foreignId('factura_id')->nullable()->constrained('facturas')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tracto_id', 'viaje_id']);
            $table->index('viaje_id');
            $table->index('factura_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('retornos_vacios');

        Schema::table('rutas', function (Blueprint $table): void {
            $table->dropColumn('cobra_retorno_vacio');
        });
    }
};
