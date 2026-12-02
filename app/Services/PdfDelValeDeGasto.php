<?php

namespace App\Services;

use App\Models\ValeGasto;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as Documento;

/**
 * La hoja del vale de gasto aprobado: quién pidió, de qué área, para qué,
 * cuánto, quién lo aprobó y si ya se pagó. Su QR lleva al vale en el
 * sistema, que es lo que da fe de su estado de hoy.
 */
class PdfDelValeDeGasto
{
    public function __construct(private readonly CodigoQr $qr) {}

    public function documento(ValeGasto $vale): Documento
    {
        $vale->load([
            'categoria:id,nombre', 'solicitante:id,name', 'aprobador:id,name', 'pagadoPor:id,name',
            'vehiculos:id,placa,tipo', 'conductores:id,nombres,apellidos',
        ]);

        $url = route('gastos.show', $vale);

        return Pdf::loadView('pdf.vale-gasto', [
            'vale' => $vale,
            'url' => $url,
            'qr' => $this->qr->celdas($url),
        ]);
    }

    public function nombre(ValeGasto $vale): string
    {
        return "vale-de-gasto-{$vale->numero()}.pdf";
    }
}
