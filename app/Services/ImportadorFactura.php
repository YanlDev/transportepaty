<?php

namespace App\Services;

use App\Enums\TipoCarga;
use App\Models\CierreDeMes;
use App\Models\Cliente;
use App\Models\Factura;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Registra una factura a partir de su PDF y la asocia con las GR que cita.
 *
 * Si la factura ya existe (se cargó a mano, o se vuelve a subir), el PDF
 * manda: se actualizan sus cifras con las impresas y se le adjunta el
 * archivo, sin tocar lo que no sale del PDF —las fechas de cobro, la cuenta,
 * la observación de la cobranza— ni sacarle las GR que ya tenía.
 *
 * @phpstan-type ResultadoImportacion array{
 *     archivo: string,
 *     reconocida: bool,
 *     numero: string|null,
 *     nueva: bool,
 *     asociadas: list<string>,
 *     alertas: list<string>,
 * }
 */
class ImportadorFactura
{
    public function __construct(
        private readonly LectorFactura $lector,
        private readonly AsociadorFacturas $asociador,
        private readonly FileUploadService $subidas,
    ) {}

    /**
     * @return ResultadoImportacion
     */
    public function importar(UploadedFile $archivo): array
    {
        $nombre = $archivo->getClientOriginalName();

        try {
            $campos = $this->lector->extraerDesdeArchivo((string) $archivo->getRealPath());
        } catch (\Throwable) {
            $campos = null;
        }

        if ($campos === null) {
            return $this->noReconocida($nombre, 'No se reconoció como una factura electrónica.');
        }

        if ($campos['emisor_ruc'] !== config('transpaty.facturacion.ruc_empresa')) {
            return $this->noReconocida($nombre, "La factura {$campos['numero']} la emitió el RUC {$campos['emisor_ruc']}, no la empresa.");
        }

        if ($campos['valor'] === null || $campos['total'] === null) {
            return $this->noReconocida($nombre, "No se pudieron leer los montos de la factura {$campos['numero']}.");
        }

        if (CierreDeMes::estaCerrado($campos['fecha_emision'])) {
            return $this->noReconocida($nombre, "La factura {$campos['numero']} es de un mes cerrado: reábrelo para subirla.");
        }

        return DB::transaction(function () use ($archivo, $campos, $nombre): array {
            // Una anulada no se pisa con el PDF: se anuló porque se cargó mal,
            // así que queda aparte con su historia y el PDF entra como nueva.
            $anulada = Factura::conMismoNumero($campos['numero']);

            if ($anulada?->estaAnulada()) {
                $anulada->liberarNumero();
            }

            // La que se cargó a mano puede tener el número escrito de otra
            // forma (`E001-014393`): es la misma, no una segunda factura.
            $factura = Factura::conMismoNumero($campos['numero'])?->fresh()
                ?? new Factura(['numero' => $campos['numero']]);
            $nueva = ! $factura->exists;

            $factura->fill([
                'fecha_emision' => $campos['fecha_emision'],
                'fecha_vencimiento' => $campos['fecha_vencimiento'],
                'moneda' => $campos['moneda'],
                'cliente_ruc' => $campos['cliente_ruc'],
                'cliente_razon_social' => $campos['cliente_razon_social'],
                'gr_citadas' => $campos['gr_transportista'],
                'periodo_desde' => $campos['periodo_desde'],
                'periodo_hasta' => $campos['periodo_hasta'],
                // Lo que diga el PDF: con céntimos impresos, o si es de Minsur
                // —que la emite con céntimos—, no se redondea si alguien la
                // recalcula después.
                'detraccion_redondeada' => $campos['cliente_ruc'] !== TipoCarga::RUC_MINSUR
                    && round($campos['detraccion']) === $campos['detraccion'],
                // Con detracción y el neto pendiente igual al total, el cliente
                // paga todo y la detracción la deposita la empresa.
                'detraccion_por_empresa' => $campos['detraccion'] > 0
                    && $campos['neto'] !== null
                    && abs($campos['neto'] - $campos['total']) < 0.005,
            ]);

            $factura->guardarCifrasImpresas([
                'monto' => $campos['valor'],
                'igv' => $campos['igv'],
                'total' => $campos['total'],
                'detraccion' => $campos['detraccion'],
                'neto' => $campos['neto'],
            ]);

            if ($nueva) {
                // La observación de la factura solo al crearla: en una que ya
                // existía es la nota de la cobranza y no se pisa.
                $factura->observacion = $campos['observacion'] === null ? null : mb_substr($campos['observacion'], 0, 1000);
            }

            $factura->save();

            // A quien se le factura es cliente de la casa: si el RUC impreso
            // no estaba en el padrón, entra ahora.
            if ($factura->cliente_ruc !== null && $factura->cliente_razon_social !== null) {
                Cliente::darDeAltaFacturado($factura->cliente_ruc, $factura->cliente_razon_social);
            }

            $this->subidas->guardar($factura, $archivo, 'archivo', 'archivos');

            $resultado = $this->asociador->asociarCitadas($factura);

            return [
                'archivo' => $nombre,
                'reconocida' => true,
                'numero' => $factura->numero,
                'nueva' => $nueva,
                'asociadas' => $resultado['asociadas'],
                'alertas' => $resultado['alertas'],
            ];
        });
    }

    /**
     * @return ResultadoImportacion
     */
    private function noReconocida(string $nombre, string $motivo): array
    {
        return [
            'archivo' => $nombre,
            'reconocida' => false,
            'numero' => null,
            'nueva' => false,
            'asociadas' => [],
            'alertas' => [$motivo],
        ];
    }
}
