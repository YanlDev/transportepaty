<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Los números de área del panel de WhatsApp eran personas que hoy
     * tienen su usuario: el celular pasa al usuario y las alertas le llegan
     * por ahí (con campanita, y sin repetirse).
     *
     * @var array<string, string>
     */
    private const CELULARES = [
        // «Operaciones Melvin».
        'yovanim' => '973282147',
        // «Administrador Milder».
        'admin' => '923275353',
        // «Abastecimiento».
        'reneq' => '950301881',
        // «Facturación».
        'facturacion' => '950301882',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('areas_aviso') || ! Schema::hasTable('configuracion_alertas')) {
            return;
        }

        // El celular de cada quien, sin pisar el que ya tenga cargado.
        foreach (self::CELULARES as $usuario => $celular) {
            DB::table('users')->where('username', $usuario)->whereNull('celular')->update(['celular' => $celular]);
        }

        // De qué usuario es cada número de área: el que tiene ese celular.
        $usuarioDelNumero = DB::table('users')
            ->whereNull('baja_at')
            ->whereNotNull('celular')
            ->pluck('id', 'celular')
            ->mapWithKeys(fn (int $id, int|string $celular): array => [$this->nueveDigitos((string) $celular) => $id]);
        $usuarioDelArea = DB::table('areas_aviso')
            ->pluck('numero', 'id')
            ->map(fn (string $numero): ?int => $usuarioDelNumero->get($this->nueveDigitos($numero)));

        // Cada alerta que iba a un área ahora va a ese usuario.
        foreach (DB::table('configuracion_alertas')->get(['id', 'usuarios', 'areas']) as $configuracion) {
            $areas = json_decode((string) $configuracion->areas, true) ?: [];

            if ($areas === []) {
                continue;
            }

            $usuarios = json_decode((string) $configuracion->usuarios, true) ?: [];
            $delArea = array_filter(array_map(fn (int $area): ?int => $usuarioDelArea->get($area), $areas));

            DB::table('configuracion_alertas')->where('id', $configuracion->id)->update([
                'usuarios' => json_encode(array_values(array_unique([...$usuarios, ...$delArea]))),
                'areas' => json_encode([]),
                'updated_at' => now(),
            ]);
        }

        // Las áreas ya no reciben nada: ni el botón del ticket ni el
        // recordatorio sin GR.
        DB::table('areas_aviso')->update(['activa' => false, 'recibe_recordatorio' => false, 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Se corrige hacia adelante: los celulares y los avisos se ajustan
        // desde el panel.
    }

    private function nueveDigitos(string $numero): string
    {
        return substr(preg_replace('/\D/', '', $numero) ?? '', -9);
    }
};
