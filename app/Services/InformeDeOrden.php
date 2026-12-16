<?php

namespace App\Services;

use App\Models\OrdenTrabajo;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as Documento;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * El informe de una orden de trabajo, en PDF: qué se pidió, quién lo hizo y
 * cuándo, cada tarea con su mecánico y su hora, los repuestos que pidió y
 * los que salieron del almacén, los servicios de terceros, las llantas que
 * se movieron y el panel fotográfico de antes y después.
 *
 * No guarda nada propio: junta lo que ya dice la pantalla de la orden. Los
 * costos solo van si quien lo descarga puede verlos.
 */
class InformeDeOrden
{
    public function __construct(
        private readonly EjecucionDeOrden $ejecucion,
        private readonly MaterialesDeOrden $materiales,
        private readonly CodigoQr $qr,
    ) {}

    public function pdf(OrdenTrabajo $orden, bool $conCostos): Documento
    {
        return Pdf::loadView('pdf.informe-orden', $this->datos($orden, $conCostos));
    }

    /**
     * Lo que el informe dice, antes de volverse PDF.
     *
     * @return array<string, mixed>
     */
    public function datos(OrdenTrabajo $orden, bool $conCostos): array
    {
        $orden->load(['vehiculo:id,placa,marca,modelo,tipo', 'servicio', 'media', 'anuladoPor:id,name']);

        $url = route('mantenimiento.ordenes.edit', $orden);
        $lineas = $this->materiales->lineas($orden);
        $terceros = $this->materiales->terceros([$orden->id]);

        $ejecucion = $this->ejecucion->vista($orden);
        $inicio = $this->horaDeOrden($orden->inicio, $orden->iniciado_por !== null);
        $termino = $this->horaDeOrden($orden->termino, $orden->terminado_por !== null);

        $ejecucion['pasos'] = array_map(fn (array $paso): array => [
            ...$paso,
            'hora' => match ($paso['paso']) {
                'Empezó el trabajo' => $inicio?->format('d/m/Y H:i'),
                'Terminó el trabajo' => $termino?->format('d/m/Y H:i'),
                default => $this->enLima($paso['cuando'])?->format('d/m/Y H:i'),
            },
        ], $ejecucion['pasos']);

        return [
            'orden' => $orden,
            'inicio' => $inicio,
            'termino' => $termino,
            'ejecucion' => $ejecucion,
            'materiales' => $lineas,
            'terceros' => $terceros,
            'costo' => $conCostos ? $this->materiales->costo($orden) : null,
            'conCostos' => $conCostos,
            'fotos' => [
                'antes' => $this->rutasDeFotos($orden, 'antes'),
                'despues' => $this->rutasDeFotos($orden, 'despues'),
            ],
            'url' => $url,
            'qr' => $this->qr->celdas($url),
        ];
    }

    public function nombre(OrdenTrabajo $orden): string
    {
        return 'informe-'.$orden->numero().'-'.str_replace('-', '', $orden->vehiculo->placa).'.pdf';
    }

    /**
     * El inicio y el término de la orden en hora de Lima.
     *
     * Se guardan de dos formas: cuando el mecánico toca «Empezar» o
     * «Terminar» queda el instante en UTC, como todo lo demás; cuando taller
     * los escribe a mano en el formulario quedan tal cual se escribieron, que
     * ya es la hora de Lima.
     */
    private function horaDeOrden(?CarbonInterface $instante, bool $marcadoPorElMecanico): ?CarbonImmutable
    {
        if ($instante === null) {
            return null;
        }

        return $marcadoPorElMecanico
            ? $this->enLima($instante)
            : CarbonImmutable::parse($instante->format('Y-m-d H:i:s'), $this->zona());
    }

    private function enLima(CarbonInterface|string|null $instante): ?CarbonImmutable
    {
        return $instante === null ? null : CarbonImmutable::parse($instante)->timezone($this->zona());
    }

    private function zona(): string
    {
        return (string) config('app.business_timezone');
    }

    /**
     * @return list<string>
     */
    private function rutasDeFotos(OrdenTrabajo $orden, string $coleccion): array
    {
        return array_values($orden->getMedia($coleccion)
            ->map(fn (Media $foto): string => $foto->getPath())
            ->filter(fn (string $ruta): bool => is_file($ruta))
            ->all());
    }
}
