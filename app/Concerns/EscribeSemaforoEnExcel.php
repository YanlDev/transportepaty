<?php

namespace App\Concerns;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Lo que comparten los reportes de semáforo documental en Excel —el de
 * unidades y el de conductores—: los tres colores, la leyenda, el encabezado
 * de la tabla y la forma de escribir una fecha. Así un «por vencer» se ve
 * igual en los dos libros.
 *
 * Toda hoja lleva el título en la fila 1, el resumen en la 2, la leyenda en la
 * 3 y la tabla desde `FILA_ENCABEZADO`.
 */
trait EscribeSemaforoEnExcel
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

    /**
     * Las tres luces con su nombre y, al lado, la nota que explica qué cuenta
     * como ámbar en ese reporte.
     */
    private function leyenda(Worksheet $hoja, string $nota): void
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

        $hoja->setCellValue([$columna + 1, 3], $nota);
        $hoja->getStyle([$columna + 1, 3])->getFont()->setItalic(true);
    }

    /**
     * @param  list<string>  $titulos
     */
    private function encabezados(Worksheet $hoja, array $titulos, int $alto = 32): void
    {
        $hoja->fromArray($titulos, null, 'A'.self::FILA_ENCABEZADO);

        $estilo = $hoja->getStyle([1, self::FILA_ENCABEZADO, count($titulos), self::FILA_ENCABEZADO]);
        $estilo->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $estilo->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB(self::COLOR_ENCABEZADO);
        $estilo->getAlignment()
            ->setVertical(Alignment::VERTICAL_CENTER)
            ->setHorizontal(Alignment::HORIZONTAL_CENTER)
            ->setWrapText(true);

        $hoja->getRowDimension(self::FILA_ENCABEZADO)->setRowHeight($alto);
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
