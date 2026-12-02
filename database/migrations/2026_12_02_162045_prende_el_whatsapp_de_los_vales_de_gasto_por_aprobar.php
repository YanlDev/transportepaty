<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Lo que hay que aprobar le llega a gerencia y a la asistente de gerencia
     * por WhatsApp, además de la campanita: un vale de gasto que nadie ve en
     * la campanita se queda días sin aprobar.
     *
     * - «Vale de gasto por aprobar»: se prende el WhatsApp, a los dos roles.
     *   Si alguien ya lo configuró desde el panel, no se toca.
     * - «Pedido de compra por aprobar»: se suma la asistente de gerencia a
     *   quien ya lo recibe.
     */
    public function up(): void
    {
        if (! Schema::hasTable('configuracion_alertas')) {
            return;
        }

        if (! DB::table('configuracion_alertas')->where('tipo', 'vale_gasto_por_aprobar')->exists()) {
            DB::table('configuracion_alertas')->insert([
                'tipo' => 'vale_gasto_por_aprobar',
                'activa' => true,
                'por_app' => true,
                'por_whatsapp' => true,
                'roles' => json_encode(['gerencia', 'asistente_gerencia']),
                'usuarios' => json_encode([]),
                'areas' => json_encode([]),
                'hora' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $pedidos = DB::table('configuracion_alertas')->where('tipo', 'pedido_por_aprobar')->first(['id', 'roles']);

        if ($pedidos !== null) {
            $roles = json_decode((string) $pedidos->roles, true) ?: [];

            if (in_array('gerencia', $roles, true) && ! in_array('asistente_gerencia', $roles, true)) {
                DB::table('configuracion_alertas')->where('id', $pedidos->id)->update([
                    'roles' => json_encode([...$roles, 'asistente_gerencia']),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        // Se corrige hacia adelante: los avisos se ajustan desde el panel.
    }
};
