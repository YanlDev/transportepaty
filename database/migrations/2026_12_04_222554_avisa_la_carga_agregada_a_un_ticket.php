<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * «Carga agregada a un ticket» nace avisando a los mismos que ya se
     * enteran de un ticket programado, por los mismos canales: el metálico o
     * el regreso que se suma después le importa a la misma gente. Si nadie
     * configuró «Ticket programado», vale lo de fábrica del tipo nuevo; y si
     * alguien ya configuró el nuevo desde el panel, no se toca.
     */
    public function up(): void
    {
        if (! Schema::hasTable('configuracion_alertas')
            || DB::table('configuracion_alertas')->where('tipo', 'carga_programada')->exists()) {
            return;
        }

        $programado = DB::table('configuracion_alertas')->where('tipo', 'ticket_programado')->first();

        if ($programado === null) {
            return;
        }

        DB::table('configuracion_alertas')->insert([
            'tipo' => 'carga_programada',
            'activa' => $programado->activa,
            'por_app' => $programado->por_app,
            'por_whatsapp' => $programado->por_whatsapp,
            'roles' => $programado->roles,
            'usuarios' => $programado->usuarios,
            'areas' => $programado->areas,
            'hora' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Se corrige hacia adelante: los avisos se ajustan desde el panel.
    }
};
