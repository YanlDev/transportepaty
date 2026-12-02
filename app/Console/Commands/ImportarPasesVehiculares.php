<?php

namespace App\Console\Commands;

use App\Enums\TipoDocumento;
use App\Enums\TipoVehiculo;
use App\Models\Vehiculo;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Smalot\PdfParser\Parser;
use Symfony\Component\Finder\Finder;
use Throwable;

#[Signature('transpaty:importar-pases
    {ruta : Carpeta con los PDF de los pases vehiculares (ej. storage/app/private/pases/2026)}
    {--dry-run : Muestra lo que haría sin escribir nada}')]
#[Description('Adjunta a cada unidad su pase vehicular de la mina, leyendo la placa, el código y la caducidad desde el texto de cada PDF.')]
class ImportarPasesVehiculares extends Command
{
    public function handle(): int
    {
        $ruta = rtrim((string) $this->argument('ruta'), '/');

        if (! is_dir($ruta)) {
            $this->error("La ruta no existe: {$ruta}");

            return self::FAILURE;
        }

        $seco = (bool) $this->option('dry-run');
        $cargados = $sinCambios = $fueraDeFlota = 0;

        foreach ($this->porPlaca($ruta) as $placa => $pases) {
            // Una placa puede traer el pase viejo y el renovado; gana el que caduca más tarde.
            usort($pases, fn (array $a, array $b): int => strcmp($a['caduca'], $b['caduca']));
            $elegido = array_pop($pases);

            foreach ($pases as $descartado) {
                $this->line("  ~ {$placa}: se descarta {$descartado['codigo']} ({$descartado['archivo']}), hay uno que caduca después");
            }

            // El pase trae la placa sin guion (BSE726) y la flota la guarda con él.
            $vehiculo = Vehiculo::whereRaw("replace(placa, '-', '') = ?", [$placa])->first();

            if ($vehiculo === null) {
                $this->warn("  ! {$placa}: tiene pase ({$elegido['codigo']}) pero no está en la flota");
                $fueraDeFlota++;

                continue;
            }

            $documento = $vehiculo->documentos()->firstOrNew(['tipo' => TipoDocumento::PaseVehicular]);

            if ($documento->exists
                && $documento->numero === $elegido['codigo']
                && $documento->fecha_vencimiento?->toDateString() === $elegido['caduca']
                && $documento->hasMedia('archivo')) {
                $sinCambios++;

                continue;
            }

            $this->line("  + {$vehiculo->placa}: {$elegido['codigo']} · caduca {$elegido['caduca']}");
            $cargados++;

            if ($seco) {
                continue;
            }

            $documento->fill([
                'numero' => $elegido['codigo'],
                'fecha_vencimiento' => $elegido['caduca'],
                'observaciones' => $elegido['observaciones'],
            ])->save();

            $documento->addMedia($elegido['ruta'])
                ->preservingOriginal()
                ->usingFileName("pase_vehicular_{$placa}.pdf")
                ->toMediaCollection('archivo');
        }

        $sinPase = Vehiculo::query()
            ->where('tipo', TipoVehiculo::Tracto)
            ->whereDoesntHave('documentos', fn ($consulta) => $consulta->where('tipo', TipoDocumento::PaseVehicular))
            ->orderBy('placa')
            ->pluck('placa');

        if (! $seco && $sinPase->isNotEmpty()) {
            $this->newLine();
            $this->warn("Tractos sin pase vehicular ({$sinPase->count()}): {$sinPase->join(', ')}");
        }

        $this->newLine();
        $this->info(($seco ? '[dry-run] ' : '')."Cargados: {$cargados} · ya estaban: {$sinCambios} · fuera de la flota: {$fueraDeFlota}");

        return self::SUCCESS;
    }

    /**
     * Lee cada PDF de la carpeta y agrupa sus datos por la placa que figura en
     * el código de pase, no por el nombre del archivo: el nombre lo pone quien
     * descarga el pase y el texto lo pone la mina.
     *
     * @return array<string, list<array{codigo: string, caduca: string, observaciones: string, ruta: string, archivo: string}>>
     */
    private function porPlaca(string $ruta): array
    {
        $parser = new Parser;
        $agrupados = [];

        foreach (Finder::create()->files()->in($ruta)->depth(0)->name('*.pdf')->sortByName() as $archivo) {
            try {
                $texto = (string) preg_replace('/\s+/u', ' ', $parser->parseFile((string) $archivo->getRealPath())->getText());
            } catch (Throwable $e) {
                $this->warn("  ! No se pudo leer {$archivo->getFilename()}: {$e->getMessage()}");

                continue;
            }

            $datos = $this->datosDelPase($texto);

            if ($datos === null) {
                $this->warn("  ! {$archivo->getFilename()} no parece un pase vehicular, se omite");

                continue;
            }

            $agrupados[$datos['placa']][] = [
                'codigo' => $datos['codigo'],
                'caduca' => $datos['caduca'],
                'observaciones' => $datos['observaciones'],
                'ruta' => (string) $archivo->getRealPath(),
                'archivo' => $archivo->getFilename(),
            ];
        }

        return $agrupados;
    }

    /**
     * El código de pase tiene la forma `2026-BSE726-7478`: año, placa sin guion
     * y correlativo de la mina. De ahí sale la placa.
     *
     * @return array{placa: string, codigo: string, caduca: string, observaciones: string}|null
     */
    private function datosDelPase(string $texto): ?array
    {
        if (! preg_match('/Código de Pase\s*(\d{4}-([A-Z0-9]{6})-\d+)/u', $texto, $codigo)
            || ! preg_match('/Fecha de Caducidad\s*(\d{2})\/(\d{2})\/(\d{4})/u', $texto, $caducidad)) {
            return null;
        }

        $observaciones = 'Autorización de circulación vehicular de la Unidad Minera San Rafael (MINSUR).';

        if (preg_match('/Cod\. Unidad interno\s*(\S.*?)\s*Color/u', $texto, $interno)) {
            $observaciones .= " Código interno de la unidad: {$interno[1]}.";
        }

        return [
            'placa' => $codigo[2],
            'codigo' => $codigo[1],
            'caduca' => Carbon::create((int) $caducidad[3], (int) $caducidad[2], (int) $caducidad[1])->toDateString(),
            'observaciones' => $observaciones,
        ];
    }
}
