<?php

namespace App\Console\Commands;

use App\Enums\TipoDocumentoConductor;
use App\Models\Conductor;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Smalot\PdfParser\Parser;
use Symfony\Component\Finder\Finder;
use Throwable;

#[Signature('transpaty:importar-induccion-ransa
    {ruta : Carpeta con los certificados (se recorren también sus subcarpetas)}
    {--dry-run : Muestra lo que haría sin escribir nada}')]
#[Description('Adjunta a cada conductor su certificado de inducción SSOMA de Ransa, leyendo la fecha del curso desde el texto del PDF. Vence al año.')]
class ImportarInduccionRansa extends Command
{
    public function handle(): int
    {
        $ruta = rtrim((string) $this->argument('ruta'), '/');

        if (! is_dir($ruta)) {
            $this->error("La ruta no existe: {$ruta}");

            return self::FAILURE;
        }

        $seco = (bool) $this->option('dry-run');
        $cargados = $sinCambios = $omitidos = 0;

        foreach ($this->porDni($ruta) as $dni => $certificados) {
            // Puede venir el certificado viejo y el renovado; gana el curso más reciente.
            usort($certificados, fn (array $a, array $b): int => strcmp($a['emision'], $b['emision']));
            $elegido = array_pop($certificados);

            $conductor = Conductor::whereRaw("ltrim(documento, '0') = ?", [ltrim((string) $dni, '0')])->first();

            if ($conductor === null) {
                $this->warn("  ! {$dni} ({$elegido['titular']}): no está en el padrón");
                $omitidos++;

                continue;
            }

            if (! $this->esDe($conductor, $elegido['titular'])) {
                $this->warn("  ! {$elegido['archivo']}: el certificado dice «{$elegido['titular']}» y el DNI {$dni} es de {$conductor->nombre_completo}");
                $omitidos++;

                continue;
            }

            // Solo quien maneja para la empresa lleva expediente: el padrón
            // conserva gente que nunca hizo un viaje.
            if (! $conductor->viajes()->exists()) {
                $this->warn("  ! {$conductor->nombre_completo}: no tiene viajes registrados, se omite");
                $omitidos++;

                continue;
            }

            $documento = $conductor->documentos()->firstOrNew(['tipo' => TipoDocumentoConductor::InduccionRansa]);

            if ($documento->exists
                && $documento->fecha_emision?->toDateString() === $elegido['emision']
                && $documento->hasMedia('archivo')) {
                $sinCambios++;

                continue;
            }

            $vence = Carbon::parse($elegido['emision'])->addYear()->toDateString();

            $this->line("  + {$conductor->nombre_completo}: curso {$elegido['emision']} · vence {$vence}");
            $cargados++;

            if ($seco) {
                continue;
            }

            $documento->fill([
                'numero' => $elegido['codigo'],
                'fecha_emision' => $elegido['emision'],
                'fecha_vencimiento' => $vence,
            ])->save();

            $documento->addMedia($elegido['ruta'])
                ->preservingOriginal()
                ->usingFileName("induccion_ransa_{$dni}.pdf")
                ->toMediaCollection('archivo');
        }

        $sinCertificado = Conductor::query()
            ->where('activo', true)
            ->where('externo', false)
            ->whereHas('viajes')
            ->whereDoesntHave('documentos', fn ($consulta) => $consulta->where('tipo', TipoDocumentoConductor::InduccionRansa))
            ->orderBy('apellidos')
            ->get();

        if (! $seco && $sinCertificado->isNotEmpty()) {
            $this->newLine();
            $this->warn("Conductores activos sin inducción de Ransa ({$sinCertificado->count()}): {$sinCertificado->pluck('nombre_completo')->join(', ')}");
        }

        $this->newLine();
        $this->info(($seco ? '[dry-run] ' : '')."Cargados: {$cargados} · ya estaban: {$sinCambios} · omitidos: {$omitidos}");

        return self::SUCCESS;
    }

    /**
     * Lee cada PDF y lo agrupa por el DNI que trae el nombre del archivo
     * (`Certificado de Inducción SSOMA42274375.pdf`). La fecha y el titular
     * salen del texto del certificado, no de la carpeta: la carpeta la nombra
     * quien descarga y trae erratas y fechas que no son las del documento.
     *
     * @return array<string, list<array{emision: string, titular: string, codigo: string|null, ruta: string, archivo: string}>>
     */
    private function porDni(string $ruta): array
    {
        $parser = new Parser;
        $agrupados = [];

        foreach (Finder::create()->files()->in($ruta)->name('*.pdf')->sortByName() as $archivo) {
            if (! preg_match('/(\d{8})(?:\s*\(\d+\))?$/', $archivo->getBasename('.pdf'), $dni)) {
                $this->warn("  ! {$archivo->getRelativePathname()}: el nombre no trae el DNI, se omite");

                continue;
            }

            try {
                $texto = trim((string) preg_replace('/\s+/u', ' ', $parser->parseFile((string) $archivo->getRealPath())->getText()));
            } catch (Throwable $e) {
                $this->warn("  ! No se pudo leer {$archivo->getRelativePathname()}: {$e->getMessage()}");

                continue;
            }

            $datos = $this->datosDelCertificado($texto);

            if ($datos === null) {
                $this->warn("  ! {$archivo->getRelativePathname()} no parece un certificado de inducción, se omite");

                continue;
            }

            $agrupados[$dni[1]][] = [
                ...$datos,
                'ruta' => (string) $archivo->getRealPath(),
                'archivo' => $archivo->getRelativePathname(),
            ];
        }

        return $agrupados;
    }

    /**
     * El texto del certificado es `06/02/2026 ROLANDO, ALARCON VALER` y, en
     * algunos, un código de verificación al final. Esa fecha es la del curso.
     *
     * @return array{emision: string, titular: string, codigo: string|null}|null
     */
    private function datosDelCertificado(string $texto): ?array
    {
        if (! preg_match('/^(\d{2})\/(\d{2})\/(\d{4})\s+(.+?,.+?)(?:\s+(\d{15,}))?$/u', $texto, $partes)
            || ! checkdate((int) $partes[2], (int) $partes[1], (int) $partes[3])) {
            return null;
        }

        return [
            'emision' => Carbon::create((int) $partes[3], (int) $partes[2], (int) $partes[1])->toDateString(),
            'titular' => $partes[4],
            'codigo' => $partes[5] ?? null,
        ];
    }

    /**
     * Si el titular del certificado es este conductor: sus apellidos tienen que
     * estar en el nombre impreso. Es lo que detecta el certificado de otra
     * persona guardado con el DNI equivocado.
     */
    private function esDe(Conductor $conductor, string $titular): bool
    {
        $palabras = fn (string $texto): array => array_values(array_filter(
            explode(' ', (string) preg_replace('/[^A-Z]+/', ' ', Str::upper(Str::ascii($texto)))),
        ));

        return array_diff($palabras($conductor->apellidos), $palabras($titular)) === [];
    }
}
