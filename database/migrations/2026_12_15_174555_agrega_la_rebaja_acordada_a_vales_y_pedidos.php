<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La rebaja acordada con el proveedor después de aprobado: el monto baja,
 * y queda lo que se había cotizado, por qué y quién lo bajó.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vales_gasto', function (Blueprint $table): void {
            $table->decimal('monto_cotizado', 12, 2)->nullable()->after('monto');
            $table->string('motivo_rebaja', 500)->nullable()->after('monto_cotizado');
            $table->foreignId('rebajado_por')->nullable()->after('motivo_rebaja')->constrained('users')->nullOnDelete();
            $table->timestamp('rebajado_at')->nullable()->after('rebajado_por');
        });

        Schema::table('vales_compra', function (Blueprint $table): void {
            $table->decimal('total_cotizado', 14, 2)->nullable()->after('total');
            $table->string('motivo_rebaja', 500)->nullable()->after('total_cotizado');
            $table->foreignId('rebajado_por')->nullable()->after('motivo_rebaja')->constrained('users')->nullOnDelete();
            $table->timestamp('rebajado_at')->nullable()->after('rebajado_por');
        });
    }

    public function down(): void
    {
        Schema::table('vales_gasto', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('rebajado_por');
            $table->dropColumn(['monto_cotizado', 'motivo_rebaja', 'rebajado_at']);
        });

        Schema::table('vales_compra', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('rebajado_por');
            $table->dropColumn(['total_cotizado', 'motivo_rebaja', 'rebajado_at']);
        });
    }
};
