<?php

namespace Database\Factories;

use App\Models\RecargaEquipamiento;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RecargaEquipamiento>
 */
class RecargaEquipamientoFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'proveedor' => 'Extintores del Sur',
            'enviado_el' => '2026-12-01',
            'recibido_el' => null,
            'costo' => null,
            'vale_gasto_id' => null,
            'observacion' => null,
            'user_id' => null,
        ];
    }

    /**
     * Uno que ya volvió del proveedor.
     */
    public function recibida(string $fecha = '2026-12-03'): static
    {
        return $this->state(fn (): array => ['recibido_el' => $fecha]);
    }
}
