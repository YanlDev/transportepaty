<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Un gasto puede ser de varias unidades y de varios conductores a la vez
     * (los peajes de tres tractos, un curso de dos conductores, un tracto con
     * su carreta y quien lo maneja). Las columnas de «una unidad» y «un
     * conductor» pasan a ser listas.
     */
    public function up(): void
    {
        Schema::create('vale_gasto_vehiculo', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vale_gasto_id')->constrained('vales_gasto')->cascadeOnDelete();
            $table->foreignId('vehiculo_id')->constrained('vehiculos')->cascadeOnDelete();
            $table->unique(['vale_gasto_id', 'vehiculo_id']);
        });

        Schema::create('conductor_vale_gasto', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vale_gasto_id')->constrained('vales_gasto')->cascadeOnDelete();
            $table->foreignId('conductor_id')->constrained('conductores')->cascadeOnDelete();
            $table->unique(['vale_gasto_id', 'conductor_id']);
        });

        foreach (DB::table('vales_gasto')->whereNotNull('vehiculo_id')->get(['id', 'vehiculo_id']) as $vale) {
            DB::table('vale_gasto_vehiculo')->insert(['vale_gasto_id' => $vale->id, 'vehiculo_id' => $vale->vehiculo_id]);
        }

        if (Schema::hasColumn('vales_gasto', 'conductor_id')) {
            foreach (DB::table('vales_gasto')->whereNotNull('conductor_id')->get(['id', 'conductor_id']) as $vale) {
                DB::table('conductor_vale_gasto')->insert(['vale_gasto_id' => $vale->id, 'conductor_id' => $vale->conductor_id]);
            }

            Schema::table('vales_gasto', function (Blueprint $table) {
                $table->dropConstrainedForeignId('conductor_id');
            });
        }

        Schema::table('vales_gasto', function (Blueprint $table) {
            $table->dropConstrainedForeignId('vehiculo_id');
        });
    }

    public function down(): void
    {
        Schema::table('vales_gasto', function (Blueprint $table) {
            $table->foreignId('vehiculo_id')->nullable()->constrained('vehiculos')->nullOnDelete();
            $table->foreignId('conductor_id')->nullable()->constrained('conductores')->nullOnDelete();
        });

        Schema::dropIfExists('conductor_vale_gasto');
        Schema::dropIfExists('vale_gasto_vehiculo');
    }
};
