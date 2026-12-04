<?php

namespace App\Services;

use App\Models\PagoCompra;
use App\Models\ValeGasto;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Las compras y los gastos en Excel, tal como se filtraron en pantalla.
 *
 * - «Compras y gastos»: un renglón por pedido de compra o vale de gasto, con
 *   lo pedido, lo pagado y lo que se debe.
 * - «Pagos»: un renglón por cada pago hecho por esos documentos, con su
 *   fecha, de qué cuenta salió y el número de operación.
 *
 * @phpstan-import-type Egreso from RegistroDeEgresos
 */
class ExportadorEgresos
{
    private const COLOR_ENCABEZADO = 'FF1F2937';

    private const FORMATO_MONTO = '#,##0.00';

    private const FILA_ENCABEZADO = 3;

    /**
     * @param  Collection<int, Egreso>  $filas
     */
    public function libro(Collection $filas, string $titulo, string $ruta): void
    {
        $libro = new Spreadsheet;

        $this->hojaDeDocumentos($libro->getActiveSheet()->setTitle('Compras y gastos'), $filas, $titulo);
        $this->hojaDePagos($libro->createSheet()->setTitle('Pagos'), $filas, $titulo);

        $libro->setActiveSheetIndex(0);

        (new Xlsx($libro))->save($ruta);
        $libro->disconnectWorksheets();
    }

    /**
     * @param  Collection<int, Egreso>  $filas
     */
    private function hojaDeDocumentos(Worksheet $hoja, Collection $filas, string $titulo): void
    {
        $this->titulo($hoja, $titulo);
        $this->encabezados($hoja, [
            'Documento' => 13, 'Tipo' => 17, 'Pedido el' => 12, 'Área' => 22, 'Pidió' => 24,
            'Proveedor o beneficiario' => 36, 'RUC' => 13, 'Para qué' => 60, 'Estado' => 14, 'Moneda' => 9,
            'Pedido' => 14, 'Pagado' => 14, 'Por pagar' => 14, 'Vence' => 12, 'Último pago' => 12,
        ]);

        $fila = self::FILA_ENCABEZADO;

        foreach ($filas as $egreso) {
            $fila++;

            $hoja->setCellValue([1, $fila], $egreso['numero']);
            $hoja->setCellValue([2, $fila], $egreso['tipo_label']);
            $this->fecha($hoja, 3, $fila, $egreso['fecha']);
            $hoja->setCellValue([4, $fila], $egreso['area_label']);
            $hoja->setCellValue([5, $fila], $egreso['pidio']);
            $hoja->setCellValue([6, $fila], $egreso['a_quien']);
            $hoja->setCellValueExplicit([7, $fila], (string) $egreso['ruc'], 's');
            $hoja->setCellValue([8, $fila], $egreso['concepto']);
            $hoja->setCellValue([9, $fila], $egreso['estado_label'].($egreso['vencido'] ? ' · vencido' : ''));
            $hoja->setCellValue([10, $fila], $egreso['moneda']);
            $hoja->setCellValue([11, $fila], $egreso['total']);
            $hoja->setCellValue([12, $fila], $egreso['pagado']);
            $hoja->setCellValue([13, $fila], $egreso['por_pagar']);
            $this->fecha($hoja, 14, $fila, $egreso['vence_el']);
            $this->fecha($hoja, 15, $fila, $egreso['ultimo_pago']);
        }

        $ultima = max($fila, self::FILA_ENCABEZADO + 1);

        $hoja->getStyle([11, self::FILA_ENCABEZADO + 1, 13, $ultima])->getNumberFormat()->setFormatCode(self::FORMATO_MONTO);
        $hoja->getStyle([8, self::FILA_ENCABEZADO + 1, 8, $ultima])->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
        $hoja->freezePane([2, self::FILA_ENCABEZADO + 1]);
        $hoja->setAutoFilter([1, self::FILA_ENCABEZADO, 15, $ultima]);
    }

    /**
     * Los pagos de los documentos listados, del más nuevo al más viejo. Un
     * pedido de compra puede tener varios; un vale de gasto, uno solo.
     *
     * @param  Collection<int, Egreso>  $filas
     */
    private function hojaDePagos(Worksheet $hoja, Collection $filas, string $titulo): void
    {
        $this->titulo($hoja, 'Pagos · '.$titulo);
        $this->encabezados($hoja, [
            'Fecha de pago' => 14, 'Documento' => 13, 'Proveedor o beneficiario' => 36, 'Moneda' => 9, 'Monto' => 14,
            'Medio' => 16, 'Cuenta de la empresa' => 30, 'N.° de operación' => 20, 'Lo anotó' => 24,
        ]);

        $fila = self::FILA_ENCABEZADO;

        foreach ($this->pagos($filas) as $pago) {
            $fila++;

            $this->fecha($hoja, 1, $fila, $pago['fecha']);
            $hoja->setCellValue([2, $fila], $pago['numero']);
            $hoja->setCellValue([3, $fila], $pago['a_quien']);
            $hoja->setCellValue([4, $fila], $pago['moneda']);
            $hoja->setCellValue([5, $fila], $pago['monto']);
            $hoja->setCellValue([6, $fila], $pago['medio']);
            $hoja->setCellValue([7, $fila], $pago['cuenta']);
            $hoja->setCellValueExplicit([8, $fila], (string) $pago['numero_operacion'], 's');
            $hoja->setCellValue([9, $fila], $pago['anoto']);
        }

        $ultima = max($fila, self::FILA_ENCABEZADO + 1);

        $hoja->getStyle([5, self::FILA_ENCABEZADO + 1, 5, $ultima])->getNumberFormat()->setFormatCode(self::FORMATO_MONTO);
        $hoja->freezePane([1, self::FILA_ENCABEZADO + 1]);
        $hoja->setAutoFilter([1, self::FILA_ENCABEZADO, 9, $ultima]);
    }

    /**
     * @param  Collection<int, Egreso>  $filas
     * @return Collection<int, array{fecha: string|null, numero: string, a_quien: string, moneda: string, monto: float, medio: string|null, cuenta: string|null, numero_operacion: string|null, anoto: string|null}>
     */
    private function pagos(Collection $filas): Collection
    {
        $compras = $filas->where('tipo', 'compra')->keyBy('id');
        $gastos = $filas->where('tipo', 'gasto')->keyBy('id');

        $deCompras = PagoCompra::query()
            ->vigentes()
            ->whereIn('vale_compra_id', $compras->keys())
            ->with(['cuenta:id,banco,alias', 'user:id,name'])
            ->get()
            ->map(fn (PagoCompra $pago): array => [
                'fecha' => $pago->fecha->toDateString(),
                'numero' => $compras[$pago->vale_compra_id]['numero'],
                'a_quien' => $compras[$pago->vale_compra_id]['a_quien'],
                'moneda' => $compras[$pago->vale_compra_id]['moneda'],
                'monto' => (float) $pago->monto,
                'medio' => $pago->medio->label(),
                'cuenta' => $pago->cuenta === null ? null : "{$pago->cuenta->banco} · {$pago->cuenta->alias}",
                'numero_operacion' => $pago->numero_operacion,
                'anoto' => $pago->user?->name,
            ])
            ->toBase();

        $deGastos = ValeGasto::query()
            ->whereKey($gastos->where('pagado', '>', 0)->keys())
            ->with('pagadoPor:id,name')
            ->get()
            ->map(fn (ValeGasto $vale): array => [
                'fecha' => $vale->fecha_pago?->toDateString(),
                'numero' => $vale->numero(),
                'a_quien' => $gastos[$vale->id]['a_quien'],
                'moneda' => $gastos[$vale->id]['moneda'],
                'monto' => (float) $vale->monto,
                'medio' => $vale->medio_pago?->label(),
                'cuenta' => null,
                'numero_operacion' => $vale->numero_operacion,
                'anoto' => $vale->pagadoPor?->name,
            ])
            ->toBase();

        return $deCompras->concat($deGastos)->sortByDesc('fecha')->values();
    }

    private function titulo(Worksheet $hoja, string $titulo): void
    {
        $hoja->setCellValue('A1', $titulo);
        $hoja->getStyle('A1')->getFont()->setBold(true)->setSize(13);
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

        $estilo = $hoja->getStyle([1, self::FILA_ENCABEZADO, count($columnas), self::FILA_ENCABEZADO]);
        $estilo->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $estilo->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB(self::COLOR_ENCABEZADO);
        $estilo->getAlignment()->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
    }

    /**
     * Una fecha como fecha de Excel, para que se pueda ordenar y filtrar.
     */
    private function fecha(Worksheet $hoja, int $columna, int $fila, ?string $fecha): void
    {
        if ($fecha === null) {
            return;
        }

        $hoja->setCellValue([$columna, $fila], Date::PHPToExcel(CarbonImmutable::parse($fecha)->startOfDay()));
        $hoja->getStyle([$columna, $fila])->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_DATE_DDMMYYYY);
    }
}
