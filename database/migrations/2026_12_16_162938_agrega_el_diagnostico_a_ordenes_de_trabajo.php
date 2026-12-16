<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El diagnóstico del mecánico: la causa que encontró. Va en el informe de
 * mantenimiento; en una correctiva es obligatorio al terminar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ordenes_trabajo', function (Blueprint $table): void {
            $table->text('diagnostico')->nullable()->after('nota_mecanico');
        });
    }

    public function down(): void
    {
        Schema::table('ordenes_trabajo', function (Blueprint $table): void {
            $table->dropColumn('diagnostico');
        });
    }
};
