<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vales_gasto', function (Blueprint $table) {
            // El gasto puede ser de un conductor (un examen médico, un curso)
            // en vez de una unidad: así se sabe después cuánto se gastó en él.
            $table->foreignId('conductor_id')->nullable()->after('vehiculo_id')->constrained('conductores')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('vales_gasto', function (Blueprint $table) {
            $table->dropConstrainedForeignId('conductor_id');
        });
    }
};
