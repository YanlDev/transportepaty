<?php

namespace App\Services;

use App\Enums\EstadoDocumento;
use App\Enums\EstadoVehiculo;
use App\Enums\SemaforoDocumental;
use App\Enums\TipoDocumento;
use App\Enums\TipoVehiculo;
use App\Models\Vehiculo;
use App\Models\VehiculoDocumento;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * El semáforo documental de la flota en Excel.
 *
 * - «Tractos» y «Carretas»: una fila por unidad y una columna por documento,
 *   con su fecha de vencimiento pintada de verde, ámbar o rojo. Es la misma
 *   lectura del listado de unidades, pero con todas las fechas a la vista.
 *   Cada tracto lleva además la carreta con la que va hoy, y cada carreta su
 *   tracto, según la última GR (`Vehiculo::parejasActuales()`).
 * - «Por atender»: un renglón por cada papel vencido, por vencer o sin cargar,
 *   del más urgente al menos urgente. Es la lista de pendientes.
 *
 * Los colores salen de `Vehiculo::estadoDocumental()` y de
 * `VehiculoDocumento::estado()`, así que la hoja nunca contradice a la pantalla.
 * Las fechas van como fecha de Excel y no como texto, para poder ordenarlas.
 */
class ExportadorUnidades
{
    private const COLOR_ENCABEZADO = 'FF1F2937';

    private const FILA_ENCABEZADO = 5;

    /**
     * Relleno y color de letra de cada luz, en los tonos que Excel usa para
     * «bueno», «neutral» e «incorrecto».
     *
     * @var array<string, array{fondo: string, letra: string}>
     */
    private const COLORES = [
        'verde' => ['fondo' => 'FFC6EFCE', 'letra' => 'FF006100'],
        'ambar' => ['fondo' => 'FFFFEB9C', 'letra' => 'FF9C5700'],
        'rojo' => ['fondo' => 'FFFFC7CE', 'letra' => 'FF9C0006'],
    ];

    /**
     * Columnas fijas de las hojas de tractos y carretas, con su ancho. Después
     * vienen la del enganche —carreta o tracto actual—, las de los documentos
     * y, al final, el detalle.
     *
     * @var array<string, int>
     */
    private const IDENTIDAD = [
        'Placa' => 12,
        'Semáforo' => 16,
        'Marca' => 18,
        'Modelo' => 24,
        'Año' => 8,
        'Estado' => 17,
    ];

    public function semaforoDocumental(string $ruta): void
    {
        $unidades = Vehiculo::query()
            // Una unidad dada de baja ya salió de la flota: sus papeles
            // vencidos no son un pendiente de nadie.
            ->where('estado', '!=', EstadoVehiculo::DadoDeBaja)
            ->with('documentos')
            ->orderBy('placa')
            ->get();

        $parejas = Vehiculo::parejasActuales();

        $libro = new Spreadsheet;

        $this->hojaDeUnidades(
            $libro->getActiveSheet()->setTitle('Tractos'),
            TipoVehiculo::Tracto,
            $unidades->where('tipo', TipoVehiculo::Tracto),
            $parejas,
        );

        $this->hojaDeUnidades(
            $libro->createSheet()->setTitle('Carretas'),
            TipoVehiculo::Carreta,
            $unidades->where('tipo', TipoVehiculo::Carreta),
            $parejas,
        );

        $this->hojaPorAtender($libro->createSheet()->setTitle('Por atender'), $unidades);

        $libro->setActiveSheetIndex(0);

        (new Xlsx($libro))->save($ruta);
        $libro->disconnectWorksheets();
    }

    /**
     * @param  Collection<int, Vehiculo>  $unidades
     * @param  array<int, string>  $parejas  Placa de la pareja actual por id de unidad.
     */
    private function hojaDeUnidades(Worksheet $hoja, TipoVehiculo $tipo, Collection $unidades, array $parejas): void
    {
        $documentos = $this->columnasDeDocumentos($tipo, $unidades);
        $esTracto = $tipo === TipoVehiculo::Tracto;

        // Con qué va hoy la unidad: lo primero que se pregunta al ubicarla.
        $identidad = [...self::IDENTIDAD, $esTracto ? 'Carreta actual' : 'Tracto actual' => 15];
        $columnaPareja = count($identidad);

        // Lo que hay que atender va arriba: rojo, ámbar y al final lo que está
        // al día. Dentro de cada color, por placa.
        $filas = $unidades
            ->map(fn (Vehiculo $unidad): array => ['unidad' => $unidad, 'estado' => $unidad->estadoDocumental()])
            ->sortBy(fn (array $fila): string => $this->urgencia($fila['estado']['semaforo']).$fila['unidad']->placa)
            ->values();

        $plural = $esTracto ? 'tractos' : 'carretas';
        $conteo = $filas->countBy(fn (array $fila): string => $fila['estado']['semaforo']);

        $hoja->setCellValue('A1', "Semáforo documental de {$plural} al ".RelojOperativo::fechaDeHoy()->format('d/m/Y'));
        $hoja->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $hoja->setCellValue('A2', sprintf(
            '%d %s: %d al día · %d por vencer · %d con problemas',
            $filas->count(),
            $plural,
            $conteo->get('verde', 0),
            $conteo->get('ambar', 0),
            $conteo->get('rojo', 0),
        ));
        $this->leyenda($hoja);

        $encabezados = [
            ...array_keys($identidad),
            ...array_map(fn (TipoDocumento $documento): string => $documento->label(), $documentos),
            'Detalle',
        ];
        $this->encabezados($hoja, $encabezados);

        $primerDocumento = count($identidad) + 1;
        $fila = self::FILA_ENCABEZADO;

        foreach ($filas as ['unidad' => $unidad, 'estado' => $estado]) {
            $fila++;
            $semaforo = SemaforoDocumental::from($estado['semaforo']);

            $hoja->setCellValueExplicit([1, $fila], $this->placa($unidad->placa), 's');
            $hoja->setCellValue([2, $fila], $semaforo->label());
            $this->pintar($hoja, 2, $fila, $semaforo->value);
            $hoja->setCellValue([3, $fila], $unidad->marca);
            $hoja->setCellValue([4, $fila], $unidad->modelo);
            $hoja->setCellValue([5, $fila], $unidad->anio);
            $hoja->setCellValue([6, $fila], $unidad->estado->label());

            $pareja = $parejas[$unidad->id] ?? null;
            $hoja->setCellValueExplicit(
                [$columnaPareja, $fila],
                $pareja === null ? ($esTracto ? 'Sin carreta' : 'Sin tracto') : $this->placa($pareja),
                's',
            );

            foreach ($documentos as $indice => $documento) {
                $this->celdaDeDocumento($hoja, $primerDocumento + $indice, $fila, $unidad, $documento);
            }

            $hoja->setCellValue([$primerDocumento + count($documentos), $fila], $this->detalle($unidad, $estado));
        }

        $ultimaColumna = count($encabezados);
        $ultimaFila = max($fila, self::FILA_ENCABEZADO + 1);

        foreach (array_values($identidad) as $indice => $ancho) {
            $hoja->getColumnDimensionByColumn($indice + 1)->setWidth($ancho);
        }
        foreach (array_keys($documentos) as $indice) {
            $hoja->getColumnDimensionByColumn($primerDocumento + $indice)->setWidth(17);
        }
        $hoja->getColumnDimensionByColumn($ultimaColumna)->setWidth(70);

        $hoja->getStyle([$primerDocumento, self::FILA_ENCABEZADO + 1, $ultimaColumna - 1, $ultimaFila])
            ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $hoja->getStyle([$primerDocumento, self::FILA_ENCABEZADO + 1, $ultimaColumna - 1, $ultimaFila])
            ->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_DATE_DDMMYYYY);
        $hoja->getStyle([2, self::FILA_ENCABEZADO + 1, 2, $ultimaFila])
            ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $hoja->getStyle([$columnaPareja, self::FILA_ENCABEZADO + 1, $columnaPareja, $ultimaFila])
            ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $this->cuadricula($hoja, $ultimaColumna, $ultimaFila);
        $hoja->freezePane([3, self::FILA_ENCABEZADO + 1]);
        $hoja->setAutoFilter([1, self::FILA_ENCABEZADO, $ultimaColumna, $ultimaFila]);
    }

    /**
     * Un renglón por papel que pide acción, con los días que le quedan (en
     * negativo, los que lleva vencido).
     *
     * @param  Collection<int, Vehiculo>  $unidades
     */
    private function hojaPorAtender(Worksheet $hoja, Collection $unidades): void
    {
        $hoy = RelojOperativo::fechaDeHoy();
        $pendientes = [];

        foreach ($unidades as $unidad) {
            foreach ($unidad->tipo->documentosObligatorios() as $tipo) {
                if ($unidad->documentoDe($tipo) === null && $unidad->exige($tipo)) {
                    $pendientes[] = [
                        'unidad' => $unidad,
                        'documento' => $tipo->label(),
                        'numero' => null,
                        'vence' => null,
                        'dias' => null,
                        'estado' => EstadoDocumento::Faltante,
                    ];
                }
            }

            foreach ($unidad->documentos as $documento) {
                $estado = $documento->estado();

                // Lo que a la unidad aún no se le exige —la revisión técnica
                // de una nueva— no es algo por atender aunque esté vencido.
                if ($estado === EstadoDocumento::Vigente || ! $unidad->exige($documento->tipo)) {
                    continue;
                }

                $pendientes[] = [
                    'unidad' => $unidad,
                    'documento' => $documento->nombre ?: $documento->tipo->label(),
                    'numero' => $documento->numero,
                    'vence' => $documento->fecha_vencimiento,
                    'dias' => (int) $hoy->diffInDays($documento->fecha_vencimiento, absolute: false),
                    'estado' => $estado,
                ];
            }
        }

        // Primero lo que tiene fecha, del más vencido al que vence más tarde;
        // al final lo que nunca se cargó.
        usort($pendientes, fn (array $a, array $b): int => [$a['dias'] === null, $a['dias'], $a['unidad']->placa]
            <=> [$b['dias'] === null, $b['dias'], $b['unidad']->placa]);

        $hoja->setCellValue('A1', 'Documentos por atender al '.$hoy->format('d/m/Y'));
        $hoja->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $hoja->setCellValue('A2', $pendientes === []
            ? 'Toda la flota tiene su documentación al día.'
            : count($pendientes).' documentos vencidos, por vencer o sin cargar, del más urgente al menos urgente.');
        $this->leyenda($hoja);

        $encabezados = ['Placa', 'Situación', 'Tipo', 'Documento', 'N.° de documento', 'Vence', 'Días para vencer'];
        $this->encabezados($hoja, $encabezados);

        $fila = self::FILA_ENCABEZADO;

        foreach ($pendientes as $pendiente) {
            $fila++;
            $color = $pendiente['estado'] === EstadoDocumento::PorVencer ? 'ambar' : 'rojo';

            $hoja->setCellValueExplicit([1, $fila], $this->placa($pendiente['unidad']->placa), 's');
            $hoja->setCellValue([2, $fila], $pendiente['estado']->label());
            $this->pintar($hoja, 2, $fila, $color);
            $hoja->setCellValue([3, $fila], $pendiente['unidad']->tipo->label());
            $hoja->setCellValue([4, $fila], $pendiente['documento']);

            if ($pendiente['numero'] !== null) {
                $hoja->setCellValueExplicit([5, $fila], $pendiente['numero'], 's');
            }

            if ($pendiente['vence'] !== null) {
                $hoja->setCellValue([6, $fila], $this->fecha($pendiente['vence']));
                $hoja->setCellValue([7, $fila], $pendiente['dias']);
                $this->pintar($hoja, 6, $fila, $color);
                $this->pintar($hoja, 7, $fila, $color);
            }
        }

        $ultimaFila = max($fila, self::FILA_ENCABEZADO + 1);

        foreach ([12, 16, 12, 36, 20, 14, 12] as $indice => $ancho) {
            $hoja->getColumnDimensionByColumn($indice + 1)->setWidth($ancho);
        }

        $hoja->getStyle([6, self::FILA_ENCABEZADO + 1, 6, $ultimaFila])
            ->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_DATE_DDMMYYYY);
        $hoja->getStyle([6, self::FILA_ENCABEZADO + 1, 7, $ultimaFila])
            ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $hoja->getStyle([2, self::FILA_ENCABEZADO + 1, 2, $ultimaFila])
            ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $this->cuadricula($hoja, count($encabezados), $ultimaFila);
        $hoja->freezePane([2, self::FILA_ENCABEZADO + 1]);
        $hoja->setAutoFilter([1, self::FILA_ENCABEZADO, count($encabezados), $ultimaFila]);
    }

    /**
     * Los documentos que llevan columna: los obligatorios del tipo y, si alguna
     * unidad de la hoja lo tiene, el pase vehicular de la mina. Ese no es
     * exigible —solo lo llevan las que suben a San Rafael—, pero su fecha
     * también se vigila.
     *
     * @param  Collection<int, Vehiculo>  $unidades
     * @return list<TipoDocumento>
     */
    private function columnasDeDocumentos(TipoVehiculo $tipo, Collection $unidades): array
    {
        $documentos = $tipo->documentosObligatorios();

        $algunaTienePase = $unidades->contains(
            fn (Vehiculo $unidad): bool => $unidad->documentoDe(TipoDocumento::PaseVehicular) !== null,
        );

        if ($algunaTienePase) {
            $documentos[] = TipoDocumento::PaseVehicular;
        }

        return array_values($documentos);
    }

    /**
     * La celda de un documento: su vencimiento con el color de su situación.
     * Si no lleva fecha —la tarjeta de propiedad, el permiso de bonificación—
     * basta con saber que está cargado.
     */
    private function celdaDeDocumento(Worksheet $hoja, int $columna, int $fila, Vehiculo $unidad, TipoDocumento $tipo): void
    {
        $documento = $unidad->documentoDe($tipo);

        $exigible = $unidad->exige($tipo);

        if (! $documento instanceof VehiculoDocumento) {
            if (! $exigible) {
                $hoja->setCellValue([$columna, $fila], EstadoDocumento::NoExigible->label());

                return;
            }

            // Lo que no es exigible y no está cargado no es un faltante.
            if ($tipo->esObligatorio()) {
                $hoja->setCellValue([$columna, $fila], 'Falta');
                $this->pintar($hoja, $columna, $fila, 'rojo');
            }

            return;
        }

        $color = match ($documento->estado()) {
            EstadoDocumento::Vencido => 'rojo',
            EstadoDocumento::PorVencer => 'ambar',
            default => 'verde',
        };

        $hoja->setCellValue([$columna, $fila], match (true) {
            $documento->fecha_vencimiento !== null => $this->fecha($documento->fecha_vencimiento),
            $tipo->sueleVencer() => 'Sin fecha',
            default => 'Cargado',
        });

        // Vencido pero aún no exigible: la fecha queda escrita, sin color.
        if ($exigible || $color === 'verde') {
            $this->pintar($hoja, $columna, $fila, $color);
        }
    }

    /**
     * El semáforo en palabras, nombrando cada papel: es la columna que se lee
     * para saber qué hay que tramitar. Suma el pase vehicular, que no mueve el
     * semáforo de la unidad pero igual hay que renovarlo.
     *
     * @param  array{faltantes: list<string>, vencidos: list<string>, por_vencer: list<string>}  $estado
     */
    private function detalle(Vehiculo $unidad, array $estado): string
    {
        $pase = $unidad->documentoDe(TipoDocumento::PaseVehicular);

        match ($pase?->estado()) {
            EstadoDocumento::Vencido => $estado['vencidos'][] = TipoDocumento::PaseVehicular->label(),
            EstadoDocumento::PorVencer => $estado['por_vencer'][] = TipoDocumento::PaseVehicular->label(),
            default => null,
        };

        $partes = [];

        if ($estado['vencidos'] !== []) {
            $partes[] = 'Vencido: '.implode(', ', $estado['vencidos']);
        }

        if ($estado['faltantes'] !== []) {
            $partes[] = 'Falta: '.implode(', ', $estado['faltantes']);
        }

        if ($estado['por_vencer'] !== []) {
            $partes[] = 'Por vencer: '.implode(', ', $estado['por_vencer']);
        }

        return implode(' · ', $partes);
    }

    /**
     * Prefijo para ordenar: primero lo rojo, después lo ámbar, al final lo verde.
     */
    private function urgencia(string $semaforo): string
    {
        return match ($semaforo) {
            'rojo' => '0',
            'ambar' => '1',
            default => '2',
        };
    }

    private function leyenda(Worksheet $hoja): void
    {
        $textos = [
            'verde' => 'Vigente',
            'ambar' => 'Por vencer',
            'rojo' => 'Vencido o falta',
        ];

        $columna = 0;

        foreach ($textos as $color => $texto) {
            $columna++;
            $hoja->setCellValue([$columna, 3], $texto);
            $this->pintar($hoja, $columna, 3, $color);
            $hoja->getStyle([$columna, 3])->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }

        $hoja->setCellValue([$columna + 1, 3], 'Por vencer: vence en '.VehiculoDocumento::DIAS_AVISO_VENCIMIENTO.' días o menos.');
        $hoja->getStyle([$columna + 1, 3])->getFont()->setItalic(true);
    }

    /**
     * @param  list<string>  $titulos
     */
    private function encabezados(Worksheet $hoja, array $titulos): void
    {
        $hoja->fromArray($titulos, null, 'A'.self::FILA_ENCABEZADO);

        $estilo = $hoja->getStyle([1, self::FILA_ENCABEZADO, count($titulos), self::FILA_ENCABEZADO]);
        $estilo->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $estilo->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB(self::COLOR_ENCABEZADO);
        $estilo->getAlignment()
            ->setVertical(Alignment::VERTICAL_CENTER)
            ->setHorizontal(Alignment::HORIZONTAL_CENTER)
            ->setWrapText(true);

        $hoja->getRowDimension(self::FILA_ENCABEZADO)->setRowHeight(32);
    }

    private function pintar(Worksheet $hoja, int $columna, int $fila, string $color): void
    {
        $estilo = $hoja->getStyle([$columna, $fila]);
        $estilo->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB(self::COLORES[$color]['fondo']);
        $estilo->getFont()->getColor()->setARGB(self::COLORES[$color]['letra']);
    }

    /**
     * Bordes finos en toda la tabla: con celdas de color, sin ellos las filas
     * se funden unas con otras al imprimir.
     */
    private function cuadricula(Worksheet $hoja, int $ultimaColumna, int $ultimaFila): void
    {
        $hoja->getStyle([1, self::FILA_ENCABEZADO, $ultimaColumna, $ultimaFila])
            ->getBorders()->getAllBorders()
            ->setBorderStyle(Border::BORDER_THIN)
            ->getColor()->setARGB('FFD1D5DB');
    }

    /**
     * La placa sin separadores, como la muestra el resto del sistema.
     */
    private function placa(string $placa): string
    {
        return mb_strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $placa) ?? $placa);
    }

    /**
     * El serial de fecha que entiende Excel, contado sobre la fecha pelada.
     * Igual que en `ExportadorCobranza`: `Date::PHPToExcel()` pasa por la zona
     * horaria del proceso y con el huso de Lima devuelve el día anterior.
     */
    private function fecha(CarbonInterface $fecha): float
    {
        return (float) Carbon::parse('1899-12-30')
            ->diffInDays($fecha->copy()->startOfDay(), absolute: true);
    }
}
