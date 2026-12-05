<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Un tracto, una carreta y un conductor solo pueden estar en un acople
     * vigente a la vez. Van en SQL crudo porque el Blueprint no expone la
     * cláusula WHERE; la sintaxis es común a PostgreSQL y SQLite.
     *
     * @var array<string, string>
     */
    private const INDICES_VIGENTES = [
        'acoples_tracto_vigente_unique' => 'tracto_id',
        'acoples_carreta_vigente_unique' => 'carreta_id',
        'acoples_conductor_vigente_unique' => 'conductor_id',
    ];

    /**
     * La unidad como conjunto: con qué carreta y con qué conductor anda un
     * tracto, desde cuándo y hasta cuándo. Cambiar la carreta o el conductor
     * no pisa la fila: la cierra (`hasta`) y abre otra, y eso es el historial.
     */
    public function up(): void
    {
        Schema::create('acoples', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tracto_id')->constrained('vehiculos')->cascadeOnDelete();
            $table->foreignId('carreta_id')->nullable()->constrained('vehiculos')->nullOnDelete();
            $table->foreignId('conductor_id')->nullable()->constrained('conductores')->nullOnDelete();
            $table->date('desde');
            $table->date('hasta')->nullable();
            $table->string('nota', 300)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['tracto_id', 'desde']);
            $table->index('carreta_id');
            $table->index('conductor_id');
        });

        foreach (self::INDICES_VIGENTES as $nombre => $columna) {
            DB::statement("CREATE UNIQUE INDEX {$nombre} ON acoples ({$columna}) WHERE hasta IS NULL");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('acoples');
    }
};
