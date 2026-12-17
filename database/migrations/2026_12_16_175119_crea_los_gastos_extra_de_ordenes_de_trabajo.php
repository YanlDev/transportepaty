<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que una orden de trabajo pagó por fuera del almacén (un servicio
 * contratado, un gasto en ruta) cuando no hay pedido de servicio, con la foto
 * de su comprobante; el próximo mantenimiento que deja indicado taller, y el
 * N° de factura de los servicios confirmados. Todo va al informe.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gastos_orden_trabajo', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('orden_trabajo_id')->constrained('ordenes_trabajo')->cascadeOnDelete();
            $table->string('descripcion', 300);
            $table->string('proveedor', 200)->nullable();
            $table->string('numero_comprobante', 60)->nullable();
            $table->decimal('monto', 12, 2)->nullable();
            $table->timestamp('fecha')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('ordenes_trabajo', function (Blueprint $table): void {
            $table->string('proximo_mantenimiento', 500)->nullable()->after('diagnostico');
        });

        // El N° de la factura del proveedor, que se anota al confirmar el
        // servicio junto con la foto del comprobante.
        Schema::table('detalles_vale_compra', function (Blueprint $table): void {
            $table->string('numero_comprobante', 60)->nullable()->after('atendido_por');
        });
    }

    public function down(): void
    {
        Schema::table('detalles_vale_compra', function (Blueprint $table): void {
            $table->dropColumn('numero_comprobante');
        });

        Schema::table('ordenes_trabajo', function (Blueprint $table): void {
            $table->dropColumn('proximo_mantenimiento');
        });

        Schema::dropIfExists('gastos_orden_trabajo');
    }
};
