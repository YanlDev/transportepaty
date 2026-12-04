<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un vale de gasto puede decir a qué proveedor se le paga, por su RUC: así
 * el gasto suma al historial del proveedor junto con sus pedidos de compra.
 * Es opcional: mucho de lo que se paga con un vale no tiene RUC.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vales_gasto', function (Blueprint $table) {
            $table->foreignId('proveedor_id')->nullable()->after('beneficiario')->constrained('proveedores')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('vales_gasto', function (Blueprint $table) {
            $table->dropConstrainedForeignId('proveedor_id');
        });
    }
};
