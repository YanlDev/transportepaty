<?php

namespace App\Console\Commands;

use App\Enums\TipoDocumentoConductor;
use App\Models\Conductor;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use SplFileObject;

#[Signature('transpaty:cargar-documentos-conductores
    {carpeta : Carpeta con los archivos y su manifiesto.csv}
    {--dry-run : Muestra lo que haría sin escribir nada}')]
#[Description('Carga documentos de conductores desde una carpeta con un manifiesto.csv (dni, tipo, fecha_emision, fecha_vencimiento, numero, observaciones, archivo).')]
class CargarDocumentosConductores extends Command
{
    /**
     * Columnas que tiene que traer el manifiesto, en cualquier orden.
     */
    private const COLUMNAS = ['dni', 'tipo', 'fecha_emision', 'fecha_vencimiento', 'numero', 'observaciones', 'archivo'];

    /**
     * Lo que acepta la colección `archivo` de ConductorDocumento.
     */
    private const MIMES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

    public function handle(): int
    {
        $carpeta = rtrim((string) $this->argument('carpeta'), '/');
        $manifiesto = "{$carpeta}/manifiesto.csv";

        if (! is_file($manifiesto)) {
            $this->error("No existe el manifiesto: {$manifiesto}");

            return self::FAILURE;
        }

        $filas = $this->filas($manifiesto);

        if ($filas === null) {
            $this->error('El manifiesto tiene que traer las columnas: '.implode(', ', self::COLUMNAS));

            return self::FAILURE;
        }

        $seco = (bool) $this->option('dry-run');
        $cargados = $sinCambios = $omitidos = 0;

        foreach ($filas as $linea => $fila) {
            $motivo = $this->cargar($fila, $carpeta, $seco);

            if ($motivo === null) {
                $cargados++;
            } elseif ($motivo === '') {
                $sinCambios++;
            } else {
                $this->warn("  ! línea {$linea} ({$fila['dni']}): {$motivo}");
                $omitidos++;
            }
        }

        $this->newLine();
        $this->info(($seco ? '[dry-run] ' : '')."Cargados: {$cargados} · ya estaban: {$sinCambios} · omitidos: {$omitidos}");

        return self::SUCCESS;
    }

    /**
     * Carga una fila del manifiesto. Devuelve `null` si la cargó, una cadena
     * vacía si el conductor ya tenía ese mismo documento, o el motivo por el
     * que se omite.
     *
     * @param  array<string, string>  $fila
     */
    private function cargar(array $fila, string $carpeta, bool $seco): ?string
    {
        $tipo = TipoDocumentoConductor::tryFrom($fila['tipo']);

        if ($tipo === null) {
            return "tipo de documento desconocido «{$fila['tipo']}»";
        }

        $emision = $this->fecha($fila['fecha_emision']);
        $vence = $this->fecha($fila['fecha_vencimiento']);

        if ($emision === false || $vence === false) {
            return 'fecha inválida (van como AAAA-MM-DD)';
        }

        $ruta = "{$carpeta}/{$fila['archivo']}";

        if ($fila['archivo'] === '' || ! is_file($ruta)) {
            return "no está el archivo «{$fila['archivo']}»";
        }

        if (! in_array(mime_content_type($ruta), self::MIMES, true)) {
            return "«{$fila['archivo']}» no es una imagen ni un PDF que el expediente acepte";
        }

        $conductor = Conductor::whereRaw("ltrim(documento, '0') = ?", [ltrim($fila['dni'], '0')])->first();

        if ($conductor === null) {
            return 'no está en el padrón';
        }

        // Solo quien maneja para la empresa lleva expediente: el padrón
        // conserva gente que nunca hizo un viaje.
        if (! $conductor->viajes()->exists()) {
            return "{$conductor->nombre_completo} no tiene viajes registrados";
        }

        $documento = $conductor->documentos()->firstOrNew(['tipo' => $tipo]);

        if ($documento->exists && $documento->hasMedia('archivo')) {
            if ($documento->fecha_emision?->toDateString() === $emision
                && $documento->fecha_vencimiento?->toDateString() === $vence) {
                return '';
            }

            // No se pisa una renovación con el papel anterior.
            if ($emision !== null && $documento->fecha_emision?->toDateString() > $emision) {
                return "{$conductor->nombre_completo} ya tiene uno más reciente ({$documento->fecha_emision->toDateString()})";
            }
        }

        $this->line("  + {$conductor->nombre_completo}: {$tipo->label()} · ".($vence !== null ? "vence {$vence}" : 'sin vencimiento'));

        if ($seco) {
            return null;
        }

        $documento->fill([
            'numero' => $fila['numero'] !== '' ? $fila['numero'] : null,
            'fecha_emision' => $emision,
            'fecha_vencimiento' => $vence,
            'observaciones' => $fila['observaciones'] !== '' ? $fila['observaciones'] : null,
        ])->save();

        $documento->addMedia($ruta)
            ->preservingOriginal()
            ->usingFileName("{$tipo->value}_{$fila['dni']}.".strtolower(pathinfo($ruta, PATHINFO_EXTENSION)))
            ->toMediaCollection('archivo');

        return null;
    }

    /**
     * Las filas del manifiesto por número de línea, cada una con sus columnas
     * por nombre. `null` si al encabezado le falta alguna columna.
     *
     * @return array<int, array<string, string>>|null
     */
    private function filas(string $manifiesto): ?array
    {
        $csv = new SplFileObject($manifiesto);
        $csv->setFlags(SplFileObject::READ_CSV | SplFileObject::SKIP_EMPTY | SplFileObject::READ_AHEAD);
        $csv->setCsvControl(',', '"', '');

        $encabezado = null;
        $filas = [];

        foreach ($csv as $indice => $valores) {
            $valores = array_map(fn (?string $valor): string => trim((string) $valor), $valores);

            if ($encabezado === null) {
                $encabezado = $valores;

                if (array_diff(self::COLUMNAS, $encabezado) !== []) {
                    return null;
                }

                continue;
            }

            $filas[$indice + 1] = array_combine($encabezado, array_pad($valores, count($encabezado), ''));
        }

        return $encabezado === null ? null : $filas;
    }

    /**
     * La fecha en `AAAA-MM-DD`, `null` si viene vacía (documentos que no
     * vencen) o `false` si no es una fecha.
     */
    private function fecha(string $valor): string|false|null
    {
        if ($valor === '') {
            return null;
        }

        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $valor, $partes)
            || ! checkdate((int) $partes[2], (int) $partes[3], (int) $partes[1])) {
            return false;
        }

        return Carbon::parse($valor)->toDateString();
    }
}
