<?php

namespace Database\Factories;

use App\Enums\ZonaRuta;
use App\Models\RetornoVacio;
use App\Models\Vuelta;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RetornoVacio>
 */
class RetornoVacioFactory extends Factory
{
    /**
     * De Pisco a la mina, esperando su GR.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'vuelta_id' => Vuelta::factory(),
            'ruta_vuelta_id' => null,
            'tracto_id' => fn (array $atributos): int => Vuelta::query()->findOrFail($atributos['vuelta_id'])->tracto_id,
            'zona_origen' => ZonaRuta::Pisco,
            'zona_destino' => ZonaRuta::Mina,
            'fecha' => now()->subDays(3)->toDateString(),
            'nota' => null,
            'paradas_creadas' => null,
            'viaje_id' => null,
            'colgado_at' => null,
            'factura_id' => null,
            'user_id' => null,
        ];
    }

    public function delCallao(): static
    {
        return $this->state(['zona_origen' => ZonaRuta::Lima, 'zona_destino' => ZonaRuta::Pisco]);
    }
}
