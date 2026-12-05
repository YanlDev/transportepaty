<?php

namespace Database\Factories;

use App\Models\Acople;
use App\Models\Conductor;
use App\Models\Vehiculo;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Acople>
 */
class AcopleFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'tracto_id' => Vehiculo::factory(),
            'carreta_id' => Vehiculo::factory()->carreta(),
            'conductor_id' => Conductor::factory(),
            'desde' => '2026-11-01',
            'hasta' => null,
            'nota' => null,
            'user_id' => null,
        ];
    }

    /**
     * Uno que ya terminó: quedó en el historial.
     */
    public function cerrado(string $hasta = '2026-11-20'): static
    {
        return $this->state(fn (): array => ['hasta' => $hasta]);
    }
}
