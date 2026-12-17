<?php

namespace Database\Factories;

use App\Models\GastoOrden;
use App\Models\OrdenTrabajo;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GastoOrden>
 */
class GastoOrdenFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'orden_trabajo_id' => OrdenTrabajo::factory(),
            'descripcion' => 'Servicio de '.fake()->words(2, true),
            'proveedor' => fake()->company(),
            'numero_comprobante' => 'F001-'.fake()->numerify('#####'),
            'monto' => fake()->randomFloat(2, 50, 800),
            'fecha' => now(),
        ];
    }
}
