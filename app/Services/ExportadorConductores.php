<?php

namespace App\Services;

use App\Concerns\EscribeSemaforoEnExcel;
use App\Enums\EstadoDocumento;
use App\Enums\SemaforoDocumental;
use App\Enums\TipoDocumentoConductor;
use App\Models\Conductor;
use App\Models\ConductorDocumento;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * El personal de conducción en Excel.
 *
 * - «Conductores»: una fila por conductor activo y una columna por documento,
 *   con su vencimiento pintado de verde, ámbar o rojo. Es la lectura del
 *   listado de conductores con todas las fechas a la vista.
 * - «Por atender»: un renglón por cada papel vencido, por vencer o sin cargar,
 *   del más urgente al menos urgente.
 * - «Padrón»: los datos de contacto y de licencia de todos, activos y de baja.
 *
 * Los colores siguen a `Conductor::estadoDocumental()`: solo pinta de rojo lo
 * que pone rojo al conductor —un papel que falta o una licencia vencida—. Los
 * demás vencidos van en ámbar, igual que en pantalla, porque se avisan sin
 * sacar a nadie de ruta. Así una fila en ámbar nunca tiene una celda roja.
 */
class ExportadorConductores
{
    use EscribeSemaforoEnExcel;

    /**
     * Columnas fijas de la hoja de conductores, con su ancho. Después vienen
     * las de los documentos y, al final, el detalle.
     *
     * @var array<string, int>
     */
    private const IDENTIDAD = [
        'Conductor' => 36,
        'Semáforo' => 16,
        'N.° de DNI' => 12,
        'Tipo' => 10,
        'Teléfono' => 13,
    ];

    public function semaforoDocumental(string $ruta): void
    {
        $conductores = Conductor::query()
            ->with('documentos')
            ->orderBy('apellidos')
            ->orderBy('nombres')
            ->get();

        // Quien ya se fue no tiene papeles que renovar: los de baja solo
        // aparecen en el padrón.
        $activos = $conductores->where('activo', true)->values();

        $libro = new Spreadsheet;

        $this->hojaDeConductores($libro->getActiveSheet()->setTitle('Conductores'), $activos);
        $this->hojaPorAtender($libro->createSheet()->setTitle('Por atender'), $activos);
        $this->hojaPadron($libro->createSheet()->setTitle('Padrón'), $conductores);

        $libro->setActiveSheetIndex(0);

        (new Xlsx($libro))->save($ruta);
        $libro->disconnectWorksheets();
    }

    /**
     * @param  Collection<int, Conductor>  $conductores
     */
    private function hojaDeConductores(Worksheet $hoja, Collection $conductores): void
    {
        $documentos = $this->columnasDeDocumentos();

        // Lo que hay que atender va arriba: rojo, ámbar y al final lo que está
        // al día. Dentro de cada color, por apellido.
        $filas = $conductores
            ->map(fn (Conductor $conductor): array => ['conductor' => $conductor, 'estado' => $conductor->estadoDocumental()])
            ->sortBy(fn (array $fila): string => $this->urgencia($fila['estado']['semaforo']).$this->nombre($fila['conductor']))
            ->values();

        $conteo = $filas->countBy(fn (array $fila): string => $fila['estado']['semaforo']);

        $hoja->setCellValue('A1', 'Semáforo documental de conductores al '.RelojOperativo::fechaDeHoy()->format('d/m/Y'));
        $hoja->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $hoja->setCellValue('A2', sprintf(
            '%d conductores activos: %d al día · %d por vencer · %d con problemas',
            $filas->count(),
            $conteo->get('verde', 0),
            $conteo->get('ambar', 0),
            $conteo->get('rojo', 0),
        ));
        $this->leyenda($hoja, $this->notaDeLaLeyenda());

        $encabezados = [
            ...array_keys(self::IDENTIDAD),
            ...array_map(fn (TipoDocumentoConductor $documento): string => $documento->label(), $documentos),
            'Detalle',
        ];
        $this->encabezados($hoja, $encabezados, alto: 46);

        $primerDocumento = count(self::IDENTIDAD) + 1;
        $fila = self::FILA_ENCABEZADO;

        foreach ($filas as ['conductor' => $conductor, 'estado' => $estado]) {
            $fila++;
            $semaforo = SemaforoDocumental::from($estado['semaforo']);

            $hoja->setCellValue([1, $fila], $this->nombre($conductor));
            $hoja->setCellValue([2, $fila], $semaforo->label());
            $this->pintar($hoja, 2, $fila, $semaforo->value);
            $hoja->setCellValueExplicit([3, $fila], $conductor->documento, 's');
            $hoja->setCellValue([4, $fila], $this->tipo($conductor));
            $hoja->setCellValueExplicit([5, $fila], (string) $conductor->telefono, 's');

            foreach ($documentos as $indice => $documento) {
                $this->celdaDeDocumento($hoja, $primerDocumento + $indice, $fila, $conductor, $documento);
            }

            $hoja->setCellValue([$primerDocumento + count($documentos), $fila], $this->detalle($estado));
        }

        $ultimaColumna = count($encabezados);
        $ultimaFila = max($fila, self::FILA_ENCABEZADO + 1);

        foreach (array_values(self::IDENTIDAD) as $indice => $ancho) {
            $hoja->getColumnDimensionByColumn($indice + 1)->setWidth($ancho);
        }
        foreach (array_keys($documentos) as $indice) {
            $hoja->getColumnDimensionByColumn($primerDocumento + $indice)->setWidth(15);
        }
        $hoja->getColumnDimensionByColumn($ultimaColumna)->setWidth(80);

        $hoja->getStyle([2, self::FILA_ENCABEZADO + 1, $ultimaColumna - 1, $ultimaFila])
            ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $hoja->getStyle([$primerDocumento, self::FILA_ENCABEZADO + 1, $ultimaColumna - 1, $ultimaFila])
            ->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_DATE_DDMMYYYY);

        $this->cuadricula($hoja, $ultimaColumna, $ultimaFila);
        $hoja->freezePane([3, self::FILA_ENCABEZADO + 1]);
        $hoja->setAutoFilter([1, self::FILA_ENCABEZADO, $ultimaColumna, $ultimaFila]);
    }

    /**
     * Un renglón por papel que pide acción, con los días que le quedan (en
     * negativo, los que lleva vencido).
     *
     * @param  Collection<int, Conductor>  $conductores
     */
    private function hojaPorAtender(Worksheet $hoja, Collection $conductores): void
    {
        $hoy = RelojOperativo::fechaDeHoy();
        $pendientes = [];

        foreach ($conductores as $conductor) {
            $exigidos = $conductor->tiposObligatorios();

            foreach ($exigidos as $tipo) {
                if ($conductor->documentoDe($tipo) === null) {
                    $pendientes[] = [
                        'conductor' => $conductor,
                        'documento' => $tipo->label(),
                        'numero' => null,
                        'vence' => null,
                        'dias' => null,
                        'estado' => EstadoDocumento::Faltante,
                        'color' => 'rojo',
                    ];
                }
            }

            foreach ($conductor->documentos as $documento) {
                $estado = $documento->estado();

                // Lo que a este conductor no se le exige —el PIC de un
                // externo— no es algo por atender aunque esté vencido.
                if ($estado === EstadoDocumento::Vigente || ! $this->leCorresponde($documento->tipo, $exigidos)) {
                    continue;
                }

                $pendientes[] = [
                    'conductor' => $conductor,
                    'documento' => $documento->tipo->label(),
                    'numero' => $documento->numero,
                    'vence' => $documento->fecha_vencimiento,
                    'dias' => (int) $hoy->diffInDays($documento->fecha_vencimiento, absolute: false),
                    'estado' => $estado,
                    'color' => $this->color($documento),
                ];
            }
        }

        // Primero lo que tiene fecha, del más vencido al que vence más tarde;
        // al final lo que nunca se cargó.
        usort($pendientes, fn (array $a, array $b): int => [$a['dias'] === null, $a['dias'], $this->nombre($a['conductor'])]
            <=> [$b['dias'] === null, $b['dias'], $this->nombre($b['conductor'])]);

        $hoja->setCellValue('A1', 'Documentos de conductores por atender al '.$hoy->format('d/m/Y'));
        $hoja->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $hoja->setCellValue('A2', $pendientes === []
            ? 'Todos los conductores activos tienen su documentación al día.'
            : count($pendientes).' documentos vencidos, por vencer o sin cargar, del más urgente al menos urgente.');
        $this->leyenda($hoja, $this->notaDeLaLeyenda());

        $encabezados = ['Conductor', 'Situación', 'N.° de DNI', 'Teléfono', 'Documento', 'N.° de documento', 'Vence', 'Días para vencer'];
        $this->encabezados($hoja, $encabezados);

        $fila = self::FILA_ENCABEZADO;

        foreach ($pendientes as $pendiente) {
            $fila++;

            $hoja->setCellValue([1, $fila], $this->nombre($pendiente['conductor']));
            $hoja->setCellValue([2, $fila], $pendiente['estado']->label());
            $this->pintar($hoja, 2, $fila, $pendiente['color']);
            $hoja->setCellValueExplicit([3, $fila], $pendiente['conductor']->documento, 's');
            $hoja->setCellValueExplicit([4, $fila], (string) $pendiente['conductor']->telefono, 's');
            $hoja->setCellValue([5, $fila], $pendiente['documento']);

            if ($pendiente['numero'] !== null) {
                $hoja->setCellValueExplicit([6, $fila], $pendiente['numero'], 's');
            }

            if ($pendiente['vence'] !== null) {
                $hoja->setCellValue([7, $fila], $this->fecha($pendiente['vence']));
                $hoja->setCellValue([8, $fila], $pendiente['dias']);
                $this->pintar($hoja, 7, $fila, $pendiente['color']);
                $this->pintar($hoja, 8, $fila, $pendiente['color']);
            }
        }

        $ultimaFila = max($fila, self::FILA_ENCABEZADO + 1);

        foreach ([36, 16, 12, 13, 34, 20, 14, 12] as $indice => $ancho) {
            $hoja->getColumnDimensionByColumn($indice + 1)->setWidth($ancho);
        }

        $hoja->getStyle([7, self::FILA_ENCABEZADO + 1, 7, $ultimaFila])
            ->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_DATE_DDMMYYYY);
        $hoja->getStyle([2, self::FILA_ENCABEZADO + 1, 4, $ultimaFila])
            ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $hoja->getStyle([6, self::FILA_ENCABEZADO + 1, 8, $ultimaFila])
            ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $this->cuadricula($hoja, count($encabezados), $ultimaFila);
        $hoja->freezePane([2, self::FILA_ENCABEZADO + 1]);
        $hoja->setAutoFilter([1, self::FILA_ENCABEZADO, count($encabezados), $ultimaFila]);
    }

    /**
     * Los datos de cada persona, sin semáforo: a quién llamar, de dónde es,
     * con qué licencia maneja. Incluye a los de baja, con su fecha y motivo.
     *
     * @param  Collection<int, Conductor>  $conductores
     */
    private function hojaPadron(Worksheet $hoja, Collection $conductores): void
    {
        $hoy = RelojOperativo::fechaDeHoy();
        $activos = $conductores->where('activo', true)->count();

        $hoja->setCellValue('A1', 'Padrón de conductores al '.$hoy->format('d/m/Y'));
        $hoja->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $hoja->setCellValue('A2', sprintf(
            '%d conductores: %d activos · %d de baja',
            $conductores->count(),
            $activos,
            $conductores->count() - $activos,
        ));

        $columnas = [
            'Apellidos' => 26,
            'Nombres' => 24,
            'N.° de DNI' => 12,
            'Estado' => 11,
            'Tipo' => 10,
            'Teléfono' => 13,
            'Teléfono alterno' => 13,
            'Correo' => 30,
            'Fecha de nacimiento' => 13,
            'Edad' => 8,
            'Procedencia' => 16,
            'Licencia' => 14,
            'Categoría' => 11,
            'Bienes fiscalizados' => 12,
            'Fecha de baja' => 13,
            'Motivo de baja' => 40,
        ];
        $this->encabezados($hoja, array_keys($columnas));

        $fila = self::FILA_ENCABEZADO;

        // Los activos primero; cada grupo conserva el orden por apellido.
        foreach ($conductores->sortByDesc('activo')->values() as $conductor) {
            $fila++;
            $nacimiento = $conductor->fecha_nacimiento;

            $hoja->setCellValue([1, $fila], $conductor->apellidos);
            $hoja->setCellValue([2, $fila], $conductor->nombres);
            $hoja->setCellValueExplicit([3, $fila], $conductor->documento, 's');
            $hoja->setCellValue([4, $fila], $conductor->activo ? 'Activo' : 'De baja');
            $hoja->setCellValue([5, $fila], $this->tipo($conductor));
            $hoja->setCellValueExplicit([6, $fila], (string) $conductor->telefono, 's');
            $hoja->setCellValueExplicit([7, $fila], (string) $conductor->telefono_alterno, 's');
            $hoja->setCellValue([8, $fila], $conductor->email);
            $hoja->setCellValue([9, $fila], $nacimiento === null ? null : $this->fecha($nacimiento));
            $hoja->setCellValue([10, $fila], $nacimiento === null ? null : (int) $nacimiento->diffInYears($hoy));
            $hoja->setCellValue([11, $fila], $conductor->procedencia);
            $hoja->setCellValueExplicit([12, $fila], (string) $conductor->licencia, 's');
            $hoja->setCellValue([13, $fila], $conductor->categoria_licencia);
            $hoja->setCellValue([14, $fila], $conductor->iqbf ? 'Sí' : null);
            $hoja->setCellValue([15, $fila], $conductor->fecha_baja === null ? null : $this->fecha($conductor->fecha_baja));
            $hoja->setCellValue([16, $fila], $conductor->motivo_baja);
        }

        $ultimaFila = max($fila, self::FILA_ENCABEZADO + 1);

        foreach (array_values($columnas) as $indice => $ancho) {
            $hoja->getColumnDimensionByColumn($indice + 1)->setWidth($ancho);
        }

        foreach ([9, 15] as $columna) {
            $hoja->getStyle([$columna, self::FILA_ENCABEZADO + 1, $columna, $ultimaFila])
                ->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_DATE_DDMMYYYY);
        }
        $hoja->getStyle([3, self::FILA_ENCABEZADO + 1, 7, $ultimaFila])
            ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $hoja->getStyle([9, self::FILA_ENCABEZADO + 1, 15, $ultimaFila])
            ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $this->cuadricula($hoja, count($columnas), $ultimaFila);
        $hoja->freezePane([3, self::FILA_ENCABEZADO + 1]);
        $hoja->setAutoFilter([1, self::FILA_ENCABEZADO, count($columnas), $ultimaFila]);
    }

    /**
     * Todos los papeles con lugar fijo en el expediente, en el orden de la
     * ficha: los obligatorios y el DILER, que no se exige pero se registra.
     *
     * @return list<TipoDocumentoConductor>
     */
    private function columnasDeDocumentos(): array
    {
        return array_values(array_filter(
            TipoDocumentoConductor::cases(),
            fn (TipoDocumentoConductor $tipo): bool => $tipo->tieneRanura(),
        ));
    }

    /**
     * La celda de un documento: su vencimiento con el color de su situación.
     * Los que no llevan fecha —el DILER, muchos DNI— dicen «Cargado».
     */
    private function celdaDeDocumento(Worksheet $hoja, int $columna, int $fila, Conductor $conductor, TipoDocumentoConductor $tipo): void
    {
        $documento = $conductor->documentoDe($tipo);
        $exigido = in_array($tipo, $conductor->tiposObligatorios(), true);

        if (! $documento instanceof ConductorDocumento) {
            if ($exigido) {
                $hoja->setCellValue([$columna, $fila], 'Falta');
                $this->pintar($hoja, $columna, $fila, 'rojo');
            } elseif ($tipo->esObligatorio()) {
                // Exigible a los de la casa, no a este: el externo no lleva
                // PIC ni cursos de la mina.
                $hoja->setCellValue([$columna, $fila], 'No aplica');
            }

            return;
        }

        $hoja->setCellValue(
            [$columna, $fila],
            $documento->fecha_vencimiento === null ? 'Cargado' : $this->fecha($documento->fecha_vencimiento),
        );

        // Lo que no se le exige a este conductor lleva su fecha, sin alarma.
        if ($this->leCorresponde($tipo, $conductor->tiposObligatorios())) {
            $this->pintar($hoja, $columna, $fila, $this->color($documento));
        }
    }

    /**
     * El color de un documento cargado. Vencido solo es rojo si inhabilita
     * —las licencias—; el resto de vencidos avisa en ámbar, como en el
     * semáforo del conductor.
     */
    private function color(ConductorDocumento $documento): string
    {
        return match ($documento->estado()) {
            EstadoDocumento::Vencido => $documento->tipo->vencimientoInhabilita() ? 'rojo' : 'ambar',
            EstadoDocumento::PorVencer => 'ambar',
            default => 'verde',
        };
    }

    /**
     * Si el vencimiento de ese papel le importa a este conductor: los que se
     * le exigen y los que no se le exigen a nadie (DILER, «Otro»). Queda fuera
     * lo que es obligatorio para los de la casa pero no para un externo.
     *
     * @param  list<TipoDocumentoConductor>  $exigidos
     */
    private function leCorresponde(TipoDocumentoConductor $tipo, array $exigidos): bool
    {
        return in_array($tipo, $exigidos, true) || ! $tipo->esObligatorio();
    }

    /**
     * El semáforo en palabras, nombrando cada papel: es la columna que se lee
     * para saber qué hay que tramitar.
     *
     * @param  array{faltantes: list<string>, vencidos: list<string>, por_vencer: list<string>}  $estado
     */
    private function detalle(array $estado): string
    {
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

    private function notaDeLaLeyenda(): string
    {
        return 'Ámbar: vence en '.ConductorDocumento::DIAS_AVISO_VENCIMIENTO.' días o menos, o ya venció un papel que no saca de ruta. '
            .'Rojo: falta un papel o venció una licencia.';
    }

    /**
     * «APELLIDOS NOMBRES», como en el listado y en las guías.
     */
    private function nombre(Conductor $conductor): string
    {
        return trim("{$conductor->apellidos} {$conductor->nombres}");
    }

    private function tipo(Conductor $conductor): string
    {
        return $conductor->externo ? 'Externo' : 'Casa';
    }
}
