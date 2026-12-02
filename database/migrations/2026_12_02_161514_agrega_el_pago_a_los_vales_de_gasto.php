<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vales_gasto', function (Blueprint $table) {
            // El vale aprobado se cierra al pagarse: cuándo, por qué medio y
            // con qué operación. El voucher va adjunto (colección «voucher»).
            $table->date('fecha_pago')->nullable()->after('motivo_rechazo');
            $table->string('medio_pago', 20)->nullable()->after('fecha_pago');
            $table->string('numero_operacion', 60)->nullable()->after('medio_pago');
            $table->timestamp('pagado_at')->nullable()->after('numero_operacion');
            $table->foreignId('pagado_por')->nullable()->after('pagado_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('vales_gasto', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pagado_por');
            $table->dropColumn(['fecha_pago', 'medio_pago', 'numero_operacion', 'pagado_at']);
        });
    }
};
