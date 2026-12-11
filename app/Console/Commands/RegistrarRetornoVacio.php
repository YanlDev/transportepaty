<?php

namespace App\Console\Commands;

use App\Enums\TipoCarga;
use App\Enums\ZonaRuta;
use App\Models\Ruta;
use App\Models\User;
use App\Models\Vehiculo;
use App\Models\Vuelta;
use App\Services\RetornosVacios;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

#[Signature('transpaty:retorno-vacio
    {placa : La placa del tracto (VEP-779)}
    {fecha : El día que la liberaron sin carga (28/11/2026 o 2026-11-28)}
    {--callao : Vuelve vacía del Callao a Pisco por más metálico; sin esto, de Pisco a la mina}
    {--nota= : Dónde estaba, quién avisó}
    {--usuario=admin : Usuario que figura como quien lo registró}')]
#[Description('Registra un retorno vacío que ya pasó en el ticket que la unidad tenía ese día, también si el ticket ya cerró')]
class RegistrarRetornoVacio extends Command
{
    public function handle(RetornosVacios $retornos): int
    {
        $placa = strtoupper(str_replace('-', '', (string) $this->argument('placa')));
        $tracto = Vehiculo::query()->whereRaw("replace(upper(placa), '-', '') = ?", [$placa])->first();

        if ($tracto === null) {
            $this->components->error("No hay ninguna unidad con la placa {$this->argument('placa')}.");

            return self::FAILURE;
        }

        $texto = (string) $this->argument('fecha');
        $fecha = str_contains($texto, '/') ? Carbon::createFromFormat('d/m/Y', $texto)->startOfDay() : Carbon::parse($texto)->startOfDay();

        // El ticket que la unidad tenía andando ese día: el último que ya había salido.
        $vuelta = Vuelta::query()
            ->where('tracto_id', $tracto->id)
            ->where('inicio', '<=', $fecha->toDateString())
            ->orderByDesc('inicio')
            ->orderByDesc('id')
            ->first();

        if ($vuelta === null) {
            $this->components->error("{$tracto->placa} no tiene ningún ticket que haya salido antes del {$fecha->format('d/m/Y')}.");

            return self::FAILURE;
        }

        // Por de dónde sale el vacío y no por el nombre: el nombre lo cambian en el catálogo.
        $desde = $this->option('callao') ? ZonaRuta::Lima : ZonaRuta::Pisco;
        $ruta = Ruta::query()
            ->where('cobra_retorno_vacio', true)
            ->where('activa', true)
            ->orderBy('id')
            ->get()
            ->first(fn (Ruta $ruta): bool => collect($ruta->paradas)->contains(
                fn (array $parada): bool => ($parada['tipo_carga'] ?? null) === TipoCarga::Vacio->value && ($parada['zona_origen'] ?? null) === $desde->value,
            ));

        if ($ruta === null) {
            $this->components->error("Falta en el catálogo la ruta de retorno vacío que sale de {$desde->label()}.");

            return self::FAILURE;
        }

        if ($vuelta->retornosVacios()->whereHas('rutaVuelta', fn ($query) => $query->where('ruta_id', $ruta->id))->exists()) {
            $this->components->warn("{$vuelta->codigo} ({$tracto->placa}) ya tiene ese retorno vacío: no se repite.");

            return self::SUCCESS;
        }

        try {
            $retorno = $retornos->registrar(
                $vuelta,
                $ruta,
                $fecha,
                $this->option('nota') === null ? null : (string) $this->option('nota'),
                User::query()->where('username', (string) $this->option('usuario'))->first(),
            );
        } catch (ValidationException $error) {
            $this->components->error(collect($error->errors())->flatten()->join(' '));

            return self::FAILURE;
        }

        $guia = $retorno->viaje;

        $this->components->info(sprintf(
            '%s · %s · %s del %s → %s',
            $tracto->placa,
            $vuelta->codigo,
            $retorno->trayecto(),
            $fecha->format('d/m'),
            $guia === null ? 'esperando su guía' : "colgado de {$guia->numero_gr} ({$guia->fecha_traslado->format('d/m')})",
        ));

        return self::SUCCESS;
    }
}
