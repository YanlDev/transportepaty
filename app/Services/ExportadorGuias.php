<?php

namespace App\Services;

use App\Models\Factura;
use App\Models\Viaje;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Las guías de remisión en Excel, para auditarlas.
 *
 * - «Guías»: un renglón por GR —anuladas incluidas, en gris— ordenadas por
 *   serie y número, tal como se filtraron en pantalla.
 * - «Correlativos»: por serie, la primera y la última del periodo, cuántas
 *   hay, y cada número que falta entre ellas. Un número que falta pero está
 *   en el sistema con otra fecha de emisión se dice aparte: no se perdió,
 *   solo cae fuera del periodo.
 *
 * Los números se comparan como enteros: «EG07-218» y «EG07-00000218» son la
 * misma GR escrita de dos formas, y si están las dos se avisa como repetida.
 *
 * @phpstan-type Observacion array{serie: string, desde: string, hasta: string, cantidad: int, detalle: string, falta: bool}
 * @phpstan-type AnalisisDeSerie array{serie: string, primera: int, ultima: int, en_periodo: int, vigentes: int, anuladas: int, faltan: int, anterior: int|null, siguiente: int|null, observaciones: list<Observacion>}
 */
class ExportadorGuias
{
    private const COLOR_ENCABEZADO = 'FF1F2937';

    private const COLOR_ANULADA = 'FF9CA3AF';

    private const COLOR_FALTA = 'FFFFC7CE';

    private const FILA_ENCABEZADO = 4;

    /**
     * @param  Collection<int, Viaje>  $viajes  Las GR que dejaron los filtros de pantalla.
     * @param  Collection<int, Viaje>  $delPeriodo  Todas las GR del periodo, sin los demás filtros.
     */
    public function libro(Collection $viajes, Collection $delPeriodo, string $titulo, bool $conFacturas, string $ruta): void
    {
        $libro = new Spreadsheet;

        $this->hojaDeGuias($libro->getActiveSheet()->setTitle('Guías'), $viajes, $titulo, $conFacturas);
        $this->hojaDeCorrelativos($libro->createSheet()->setTitle('Correlativos'), $delPeriodo, $titulo);

        $libro->setActiveSheetIndex(0);

        (new Xlsx($libro))->save($ruta);
        $libro->disconnectWorksheets();
    }

    /**
     * La serie y el número de una GR, o null en el número si no se entiende.
     *
     * @return array{serie: string, numero: int|null}
     */
    public static function partes(string $numeroGr): array
    {
        if (preg_match('/^\s*([A-Z0-9]+)\s*-\s*(\d+)\s*$/i', $numeroGr, $partes) !== 1) {
            return ['serie' => trim($numeroGr), 'numero' => null];
        }

        return ['serie' => strtoupper($partes[1]), 'numero' => (int) $partes[2]];
    }

    /**
     * @param  Collection<int, Viaje>  $viajes
     */
    private function hojaDeGuias(Worksheet $hoja, Collection $viajes, string $titulo, bool $conFacturas): void
    {
        $vigentes = $viajes->filter(fn (Viaje $viaje): bool => ! $viaje->estaAnulada())->count();

        $this->titulo($hoja, $titulo, sprintf('%d GR: %d vigentes y %d anuladas', $viajes->count(), $vigentes, $viajes->count() - $vigentes));

        $columnas = [
            'Serie' => 8, 'Número' => 10, 'N.° de GR' => 16, 'Estado' => 10, 'Emitida' => 16, 'Traslado' => 11,
            'GR remitente' => 26, 'Tracto' => 10, 'Carreta' => 10, 'Conductor' => 32, 'DNI' => 11,
            'Cliente' => 30, 'RUC cliente' => 13, 'Remitente' => 30, 'Destinatario' => 30,
            'Origen' => 40, 'Destino' => 40, 'Tipo de carga' => 14, 'Peso' => 10, 'Unidad' => 7, 'BF' => 5,
            'Ticket' => 10, 'GR física' => 9,
        ];

        if ($conFacturas) {
            $columnas['Factura'] = 18;
        }

        $columnas['Anulación'] = 50;

        $this->encabezados($hoja, $columnas);

        $fila = self::FILA_ENCABEZADO;

        $ordenadas = $viajes->sortBy(function (Viaje $viaje): string {
            $partes = self::partes($viaje->numero_gr);

            return $partes['serie'].'#'.str_pad((string) ($partes['numero'] ?? 0), 12, '0', STR_PAD_LEFT);
        });

        foreach ($ordenadas as $viaje) {
            $fila++;
            $partes = self::partes($viaje->numero_gr);
            $columna = 0;

            $hoja->setCellValueExplicit([++$columna, $fila], $partes['serie'], 's');
            $hoja->setCellValue([++$columna, $fila], $partes['numero']);
            $hoja->setCellValueExplicit([++$columna, $fila], $viaje->numero_gr, 's');
            $hoja->setCellValue([++$columna, $fila], $viaje->estaAnulada() ? 'Anulada' : 'Vigente');
            $this->fecha($hoja, ++$columna, $fila, $viaje->fecha_emision, conHora: true);
            $this->fecha($hoja, ++$columna, $fila, $viaje->fecha_traslado);
            $hoja->setCellValue([++$columna, $fila], collect($viaje->guias_remitente ?? [])->pluck('numero')->implode(', '));
            $hoja->setCellValue([++$columna, $fila], $viaje->placa_tracto);
            $hoja->setCellValue([++$columna, $fila], $viaje->placa_carreta);
            $hoja->setCellValue([++$columna, $fila], $viaje->conductor_nombre);
            $hoja->setCellValueExplicit([++$columna, $fila], (string) $viaje->conductor_dni, 's');
            $hoja->setCellValue([++$columna, $fila], $viaje->cliente);
            $hoja->setCellValueExplicit([++$columna, $fila], (string) $viaje->cliente_ruc, 's');
            $hoja->setCellValue([++$columna, $fila], $viaje->remitente);
            $hoja->setCellValue([++$columna, $fila], $viaje->destinatario);
            $hoja->setCellValue([++$columna, $fila], $viaje->origen);
            $hoja->setCellValue([++$columna, $fila], $viaje->destino);
            $hoja->setCellValue([++$columna, $fila], $viaje->tipo_carga->label());
            $hoja->setCellValue([++$columna, $fila], (float) $viaje->peso);
            $hoja->setCellValue([++$columna, $fila], $viaje->unidad_peso);
            $hoja->setCellValue([++$columna, $fila], $viaje->bienes_fiscalizados ? 'Sí' : '');
            $hoja->setCellValue([++$columna, $fila], $viaje->parada?->vuelta?->codigo);
            $hoja->setCellValue([++$columna, $fila], $viaje->gr_fisica_recibida_at !== null ? 'Sí' : 'No');

            if ($conFacturas) {
                $hoja->setCellValue([++$columna, $fila], $viaje->facturas->map(fn (Factura $factura): string => $factura->numero)->implode(', '));
            }

            $hoja->setCellValue([++$columna, $fila], $this->anulacion($viaje));

            if ($viaje->estaAnulada()) {
                $hoja->getStyle([1, $fila, $columna, $fila])->getFont()->getColor()->setARGB(self::COLOR_ANULADA);
            }
        }

        $ultima = max($fila, self::FILA_ENCABEZADO + 1);
        $indicePeso = array_search('Peso', array_keys($columnas), true) + 1;

        $hoja->getStyle([$indicePeso, self::FILA_ENCABEZADO + 1, $indicePeso, $ultima])->getNumberFormat()->setFormatCode('#,##0.000');
        $hoja->freezePane([4, self::FILA_ENCABEZADO + 1]);
        $hoja->setAutoFilter([1, self::FILA_ENCABEZADO, count($columnas), $ultima]);
    }

    /**
     * @param  Collection<int, Viaje>  $delPeriodo
     */
    private function hojaDeCorrelativos(Worksheet $hoja, Collection $delPeriodo, string $titulo): void
    {
        $this->titulo($hoja, 'Correlativos · '.$titulo, 'Se revisan todas las GR emitidas en el periodo, sin los demás filtros de la pantalla. Las anuladas cuentan: el número se usó.');

        $series = $this->series($delPeriodo);

        $this->encabezados($hoja, [
            'Serie' => 10, 'Primera' => 16, 'Última' => 16, 'Números en el rango' => 12, 'GR en el periodo' => 11,
            'Vigentes' => 10, 'Anuladas' => 10, 'Faltan' => 10, 'Anterior al periodo' => 18, 'Siguiente al periodo' => 18,
        ]);

        $fila = self::FILA_ENCABEZADO;

        foreach ($series as $serie) {
            $fila++;

            $hoja->setCellValueExplicit([1, $fila], $serie['serie'], 's');
            $hoja->setCellValue([2, $fila], $this->numero($serie['serie'], $serie['primera']));
            $hoja->setCellValue([3, $fila], $this->numero($serie['serie'], $serie['ultima']));
            $hoja->setCellValue([4, $fila], $serie['ultima'] - $serie['primera'] + 1);
            $hoja->setCellValue([5, $fila], $serie['en_periodo']);
            $hoja->setCellValue([6, $fila], $serie['vigentes']);
            $hoja->setCellValue([7, $fila], $serie['anuladas']);
            $hoja->setCellValue([8, $fila], $serie['faltan']);
            $hoja->setCellValue([9, $fila], $serie['anterior'] === null ? '' : $this->numero($serie['serie'], $serie['anterior']));
            $hoja->setCellValue([10, $fila], $serie['siguiente'] === null ? '' : $this->numero($serie['serie'], $serie['siguiente']));

            if ($serie['faltan'] > 0) {
                $this->pintar($hoja, 8, $fila, self::COLOR_FALTA);
            }
        }

        if ($series === []) {
            $fila++;
            $hoja->setCellValue([1, $fila], 'No hay GR emitidas en el periodo.');
        }

        // Debajo del resumen, el detalle de cada salto y cada repetida.
        $fila += 2;
        $inicioDetalle = $fila;
        $hoja->setCellValue([1, $fila], 'Detalle');
        $hoja->getStyle([1, $fila])->getFont()->setBold(true)->setSize(12);
        $fila++;

        $hoja->fromArray(['Serie', 'Desde', 'Hasta', 'Cantidad', 'Qué pasa'], null, 'A'.$fila);
        $this->estiloDeEncabezado($hoja, $fila, 5);

        $observaciones = array_merge(...array_column($series, 'observaciones'));

        foreach ($observaciones as $observacion) {
            $fila++;

            $hoja->setCellValueExplicit([1, $fila], $observacion['serie'], 's');
            $hoja->setCellValue([2, $fila], $observacion['desde']);
            $hoja->setCellValue([3, $fila], $observacion['hasta']);
            $hoja->setCellValue([4, $fila], $observacion['cantidad']);
            $hoja->setCellValue([5, $fila], $observacion['detalle']);

            if ($observacion['falta']) {
                $this->pintar($hoja, 5, $fila, self::COLOR_FALTA);
            }
        }

        if ($observaciones === []) {
            $fila++;
            $hoja->setCellValue([1, $fila], 'Sin saltos ni números repetidos: los correlativos del periodo están completos.');
        }

        $hoja->getColumnDimensionByColumn(5)->setWidth(60);
        $hoja->getStyle([5, $inicioDetalle, 5, $fila])->getAlignment()->setWrapText(true);
        $hoja->freezePane([1, self::FILA_ENCABEZADO + 1]);
    }

    /**
     * El análisis de cada serie del periodo, en orden de serie.
     *
     * @param  Collection<int, Viaje>  $delPeriodo
     * @return list<AnalisisDeSerie>
     */
    private function series(Collection $delPeriodo): array
    {
        /** @var array<string, non-empty-list<array{viaje: Viaje, numero: int}>> $porSerie */
        $porSerie = [];

        foreach ($delPeriodo as $viaje) {
            ['serie' => $serie, 'numero' => $numero] = self::partes($viaje->numero_gr);

            if ($numero !== null) {
                $porSerie[$serie][] = ['viaje' => $viaje, 'numero' => $numero];
            }
        }

        ksort($porSerie);

        $series = [];

        foreach ($porSerie as $serie => $guias) {
            $series[] = $this->serie((string) $serie, $guias);
        }

        return $series;
    }

    /**
     * Una serie: su rango en el periodo, lo que falta en él y los números
     * vecinos de afuera, para ver que empalma con el periodo anterior y el
     * siguiente.
     *
     * @param  non-empty-list<array{viaje: Viaje, numero: int}>  $guias
     * @return AnalisisDeSerie
     */
    private function serie(string $serie, array $guias): array
    {
        $presentes = [];
        $anuladas = 0;
        $primera = $guias[0]['numero'];
        $ultima = $guias[0]['numero'];

        foreach ($guias as $guia) {
            $presentes[$guia['numero']] = true;
            $anuladas += $guia['viaje']->estaAnulada() ? 1 : 0;
            $primera = min($primera, $guia['numero']);
            $ultima = max($ultima, $guia['numero']);
        }

        // Todas las GR de la serie, de cualquier fecha: un número que no
        // está en el periodo puede estar registrado en otro.
        /** @var array<int, list<Viaje>> $registradas */
        $registradas = [];

        $todas = Viaje::query()
            ->conAnuladas()
            ->whereLike('numero_gr', $serie.'-%', caseSensitive: false)
            ->get(['id', 'numero_gr', 'fecha_emision']);

        foreach ($todas as $viaje) {
            $partes = self::partes($viaje->numero_gr);

            if ($partes['serie'] === $serie && $partes['numero'] !== null) {
                $registradas[$partes['numero']][] = $viaje;
            }
        }

        $observaciones = [];
        $faltan = 0;
        $huecoDesde = null;

        for ($numero = $primera; $numero <= $ultima + 1; $numero++) {
            $libre = $numero <= $ultima && ! isset($presentes[$numero]) && ! isset($registradas[$numero]);

            if ($libre) {
                $huecoDesde ??= $numero;
                $faltan++;

                continue;
            }

            if ($huecoDesde !== null) {
                $cantidad = $numero - $huecoDesde;
                $observaciones[] = [
                    'serie' => $serie,
                    'desde' => $this->numero($serie, $huecoDesde),
                    'hasta' => $this->numero($serie, $numero - 1),
                    'cantidad' => $cantidad,
                    'detalle' => $cantidad === 1 ? 'Falta: no está en el sistema.' : 'Faltan: no están en el sistema.',
                    'falta' => true,
                ];
                $huecoDesde = null;
            }

            if ($numero <= $ultima && ! isset($presentes[$numero])) {
                $otra = $registradas[$numero][0];
                $observaciones[] = [
                    'serie' => $serie,
                    'desde' => $otra->numero_gr,
                    'hasta' => $otra->numero_gr,
                    'cantidad' => 1,
                    'detalle' => 'Está en el sistema, emitida el '.$otra->fecha_emision->format('d/m/Y').': fuera del periodo.',
                    'falta' => false,
                ];
            }
        }

        foreach ($registradas as $numero => $repetidas) {
            if (count($repetidas) > 1 && $numero >= $primera && $numero <= $ultima) {
                $escritas = implode(' y ', array_map(fn (Viaje $viaje): string => $viaje->numero_gr, $repetidas));
                $observaciones[] = [
                    'serie' => $serie,
                    'desde' => $this->numero($serie, $numero),
                    'hasta' => $this->numero($serie, $numero),
                    'cantidad' => count($repetidas),
                    'detalle' => "Repetida: el mismo número está registrado como {$escritas}.",
                    'falta' => true,
                ];
            }
        }

        $anteriores = array_filter(array_keys($registradas), fn (int $numero): bool => $numero < $primera);
        $siguientes = array_filter(array_keys($registradas), fn (int $numero): bool => $numero > $ultima);

        return [
            'serie' => $serie,
            'primera' => $primera,
            'ultima' => $ultima,
            'en_periodo' => count($guias),
            'vigentes' => count($guias) - $anuladas,
            'anuladas' => $anuladas,
            'faltan' => $faltan,
            'anterior' => $anteriores === [] ? null : max($anteriores),
            'siguiente' => $siguientes === [] ? null : min($siguientes),
            'observaciones' => $observaciones,
        ];
    }

    private function anulacion(Viaje $viaje): string
    {
        if (! $viaje->estaAnulada()) {
            return '';
        }

        return collect([
            $viaje->motivo_anulacion,
            $viaje->anuladaPor?->name !== null ? 'por '.$viaje->anuladaPor->name : null,
            $viaje->anulada_at?->format('d/m/Y'),
            $viaje->baja_sunat_at !== null ? 'baja en SUNAT el '.$viaje->baja_sunat_at->format('d/m/Y') : null,
        ])->filter()->implode(' · ');
    }

    /**
     * El número completo con los ocho dígitos con que se imprime la GR.
     */
    private function numero(string $serie, int $numero): string
    {
        return $serie.'-'.str_pad((string) $numero, 8, '0', STR_PAD_LEFT);
    }

    private function titulo(Worksheet $hoja, string $titulo, string $resumen): void
    {
        $hoja->setCellValue('A1', $titulo);
        $hoja->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $hoja->setCellValue('A2', $resumen);
        $hoja->getStyle('A2')->getFont()->setItalic(true);
    }

    /**
     * @param  array<string, int>  $columnas  El título de cada columna y su ancho.
     */
    private function encabezados(Worksheet $hoja, array $columnas): void
    {
        $hoja->fromArray(array_keys($columnas), null, 'A'.self::FILA_ENCABEZADO);

        foreach (array_values($columnas) as $indice => $ancho) {
            $hoja->getColumnDimensionByColumn($indice + 1)->setWidth($ancho);
        }

        $this->estiloDeEncabezado($hoja, self::FILA_ENCABEZADO, count($columnas));
    }

    private function estiloDeEncabezado(Worksheet $hoja, int $fila, int $columnas): void
    {
        $estilo = $hoja->getStyle([1, $fila, $columnas, $fila]);
        $estilo->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $estilo->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB(self::COLOR_ENCABEZADO);
        $estilo->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
    }

    private function pintar(Worksheet $hoja, int $columna, int $fila, string $color): void
    {
        $hoja->getStyle([$columna, $fila])->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($color);
    }

    /**
     * Una fecha como fecha de Excel, para que se pueda ordenar y filtrar.
     */
    private function fecha(Worksheet $hoja, int $columna, int $fila, ?CarbonInterface $fecha, bool $conHora = false): void
    {
        if ($fecha === null) {
            return;
        }

        $hoja->setCellValue([$columna, $fila], Date::PHPToExcel($conHora ? $fecha : $fecha->copy()->startOfDay()));
        $hoja->getStyle([$columna, $fila])->getNumberFormat()->setFormatCode($conHora ? 'dd/mm/yyyy hh:mm' : NumberFormat::FORMAT_DATE_DDMMYYYY);
    }
}
