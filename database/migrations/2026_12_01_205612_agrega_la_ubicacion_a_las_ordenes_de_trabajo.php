<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ordenes_trabajo', function (Blueprint $table) {
            // Dónde está la unidad cuando no está en la base (Juliaca): un
            // correctivo en ruta, en Arequipa o en un taller de Lima. Vacío
            // quiere decir que el trabajo se hace en la base.
            $table->string('ubicacion', 150)->nullable()->after('prioridad');
        });
    }

    public function down(): void
    {
        Schema::table('ordenes_trabajo', function (Blueprint $table) {
            $table->dropColumn('ubicacion');
        });
    }
};
