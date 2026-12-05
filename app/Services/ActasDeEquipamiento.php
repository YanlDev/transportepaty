<?php

namespace App\Services;

use App\Models\Acople;
use App\Models\Conductor;
use App\Models\ConteoEquipamiento;
use App\Models\DetalleConteoEquipamiento;
use App\Models\PiezaEquipamiento;
use App\Models\Vehiculo;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as Documento;
use Illuminate\Support\Collection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Los papeles del equipamiento de una unidad:
 *
 * - el **acta** de un levantamiento: qué recibió el conductor, dónde va cada
 *   cosa, qué no apareció y a cargo de quién estaba, con el espacio para
 *   las firmas de quien entrega, quien recibe y taller;
 * - el **reporte de la unidad**: lo que tiene hoy, con qué carretas y qué
 *   conductores anduvo y en qué fechas, y sus levantamientos.
 *
 * Su QR lleva a la ficha de la unidad, que es la que dice cómo está hoy.
 *
 * @phpstan-type LineaDeActa array{
 *     item: string,
 *     minimo: int|null,
 *     buenas: int,
 *     danadas: int,
 *     en_carreta: int,
 *     faltaron: int,
 *     nota: string|null,
 *     codigos: list<string>,
 *     fotos: list<string>,
 *     fotos_del: string|null,
 * }
 * @phpstan-type FaltanteDeEntrega array{fecha: string, unidad: string, item: string, cantidad: int, a_cargo_de: string|null, recibio: string|null}
 * @phpstan-type EquipamientoDeConductor array{
 *     unidad: array{tracto_id: int, tracto: string, carreta: string|null, desde: string}|null,
 *     ultima_entrega: array{conteo_id: int, fecha: string, unidad: string}|null,
 *     faltantes: list<FaltanteDeEntrega>,
 * }
 */
class ActasDeEquipamiento
{
    public function __construct(
        private readonly CodigoQr $qr,
        private readonly EquipamientoDeUnidades $equipamiento,
        private readonly AcoplesDeUnidades $acoples,
    ) {}

    public function acta(ConteoEquipamiento $conteo, bool $conFotos = false): Documento
    {
        return Pdf::loadView('pdf.acta-equipamiento', $this->datosDelActa($conteo, $conFotos));
    }

    /**
     * Lo que el acta dice, antes de volverse PDF.
     *
     * @return array{conteo: ConteoEquipamiento, titulo: string, lineas: list<LineaDeActa>, url: string, qr: list<list<bool>>}
     */
    public function datosDelActa(ConteoEquipamiento $conteo, bool $conFotos = false): array
    {
        $conteo->load([
            'vehiculo:id,placa,marca,tipo', 'carreta:id,placa', 'user:id,name',
            'conductor:id,nombres,apellidos,documento,licencia', 'conductorAnterior:id,nombres,apellidos,documento',
            'detalles.item', 'detalles.media', 'detalles.fotosDe.media', 'detalles.fotosDe.conteo:id,fecha',
        ]);

        $url = route('mantenimiento.equipamiento.show', $conteo->vehiculo_id);

        return [
            'conteo' => $conteo,
            'titulo' => $this->tituloDe($conteo),
            'lineas' => $this->lineas($conteo, $conFotos),
            'url' => $url,
            'qr' => $this->qr->celdas($url),
        ];
    }

    public function nombreDelActa(ConteoEquipamiento $conteo): string
    {
        return 'acta-equipamiento-'.str_replace('-', '', $conteo->vehiculo->placa)."-{$conteo->fecha->toDateString()}.pdf";
    }

    public function reporte(Vehiculo $vehiculo): Documento
    {
        return Pdf::loadView('pdf.reporte-unidad', $this->datosDelReporte($vehiculo));
    }

    /**
     * Lo que el reporte dice, antes de volverse PDF.
     *
     * @return array<string, mixed>
     */
    public function datosDelReporte(Vehiculo $vehiculo): array
    {
        $acople = $this->acoples->vigenteDe($vehiculo);
        $url = route('mantenimiento.equipamiento.show', $vehiculo);

        return [
            'vehiculo' => $vehiculo,
            'acople' => $acople === null ? null : $this->acoples->presentar($acople),
            'estado' => $this->equipamiento->paraVehiculo($vehiculo),
            'historial' => $this->acoples->historialDe($vehiculo),
            'levantamientos' => $this->levantamientosDe($vehiculo),
            'faltantes' => $this->faltantes(vehiculo: $vehiculo),
            'url' => $url,
            'qr' => $this->qr->celdas($url),
        ];
    }

    public function nombreDelReporte(Vehiculo $vehiculo): string
    {
        return 'equipamiento-'.str_replace('-', '', $vehiculo->placa).'-'.RelojOperativo::hoy().'.pdf';
    }

    /**
     * Lo que no apareció en las entregas, de la más reciente a la más
     * antigua: de una unidad, o lo que estaba a cargo de un conductor.
     *
     * @return list<FaltanteDeEntrega>
     */
    public function faltantes(?Vehiculo $vehiculo = null, ?int $conductorId = null): array
    {
        return array_values(DetalleConteoEquipamiento::query()
            ->where('faltaron', '>', 0)
            ->whereHas('conteo', fn ($query) => $query
                ->when($vehiculo !== null, fn ($query) => $query->where('vehiculo_id', $vehiculo?->id))
                ->when($conductorId !== null, fn ($query) => $query->where('conductor_anterior_id', $conductorId)))
            ->with(['item:id,nombre', 'conteo.vehiculo:id,placa', 'conteo.conductor:id,nombres,apellidos', 'conteo.conductorAnterior:id,nombres,apellidos'])
            ->orderByDesc('conteo_equipamiento_id')
            ->orderBy('id')
            ->limit(200)
            ->get()
            ->map(fn (DetalleConteoEquipamiento $detalle): array => [
                'fecha' => $detalle->conteo->fecha->toDateString(),
                'unidad' => $detalle->conteo->vehiculo->placa,
                'item' => $detalle->item->nombre,
                'cantidad' => $detalle->faltaron,
                'a_cargo_de' => $detalle->conteo->conductorAnterior?->nombre_completo,
                'recibio' => $detalle->conteo->conductor?->nombre_completo,
            ])
            ->all());
    }

    /**
     * El equipamiento visto desde el conductor: qué unidad tiene a cargo
     * hoy, la última acta con la que recibió una y lo que no apareció
     * cuando entregó.
     *
     * @return EquipamientoDeConductor
     */
    public function deConductor(Conductor $conductor): array
    {
        $acople = Acople::query()
            ->vigentes()
            ->where('conductor_id', $conductor->id)
            ->with(['tracto:id,placa', 'carreta:id,placa'])
            ->first();

        $entrega = ConteoEquipamiento::query()
            ->where('conductor_id', $conductor->id)
            ->with('vehiculo:id,placa')
            ->orderByDesc('fecha')
            ->orderByDesc('id')
            ->first();

        return [
            'unidad' => $acople === null ? null : [
                'tracto_id' => $acople->tracto_id,
                'tracto' => $acople->tracto->placa,
                'carreta' => $acople->carreta?->placa,
                'desde' => $acople->desde->toDateString(),
            ],
            'ultima_entrega' => $entrega === null ? null : [
                'conteo_id' => $entrega->id,
                'fecha' => $entrega->fecha->toDateString(),
                'unidad' => $entrega->vehiculo->placa,
            ],
            'faltantes' => $this->faltantes(conductorId: $conductor->id),
        ];
    }

    /**
     * Qué fue ese levantamiento: el primero de la unidad, una entrega a otro
     * conductor o un repaso con el mismo.
     */
    public function tituloDe(ConteoEquipamiento $conteo): string
    {
        $esElPrimero = ! ConteoEquipamiento::query()
            ->where('vehiculo_id', $conteo->vehiculo_id)
            ->where('id', '<', $conteo->id)
            ->exists();

        return match (true) {
            $esElPrimero => 'Acta de levantamiento de equipamiento',
            $conteo->conductor_id !== null && $conteo->conductor_id !== $conteo->conductor_anterior_id => 'Acta de entrega de equipamiento',
            default => 'Acta de revisión de equipamiento',
        };
    }

    /**
     * Una línea por ítem, con lo del tracto y lo de la carreta juntos.
     *
     * @return list<LineaDeActa>
     */
    private function lineas(ConteoEquipamiento $conteo, bool $conFotos): array
    {
        $codigos = $this->codigosDe($conteo);

        return array_values($conteo->detalles
            ->groupBy('item_equipamiento_id')
            ->sortBy(fn (Collection $partes): int => $partes->first()->item->orden)
            ->map(function (Collection $partes) use ($conteo, $conFotos, $codigos): array {
                $item = $partes->first()->item;
                $conFoto = $partes->first(fn (DetalleConteoEquipamiento $parte): bool => $parte->fotosDe !== null || $parte->getMedia('fotos')->isNotEmpty());

                return [
                    'item' => $item->nombre,
                    'minimo' => $item->minimo,
                    'buenas' => (int) $partes->sum('buenas'),
                    'danadas' => (int) $partes->sum('danadas'),
                    'en_carreta' => (int) $partes->where('vehiculo_id', $conteo->carreta_id)->sum(fn (DetalleConteoEquipamiento $parte): int => $parte->buenas + $parte->danadas),
                    'faltaron' => (int) $partes->sum('faltaron'),
                    'nota' => $partes->pluck('nota')->filter()->join(' · ') ?: null,
                    'codigos' => $codigos[$item->id] ?? [],
                    'fotos' => $conFotos && $conFoto !== null
                        ? array_values(($conFoto->fotosDe ?? $conFoto)->getMedia('fotos')
                            ->map(fn (Media $foto): string => $foto->getPath())
                            ->filter(fn (string $ruta): bool => is_file($ruta))
                            ->all())
                        : [],
                    'fotos_del' => $conFoto?->fotosDe?->conteo->fecha->toDateString(),
                ];
            })
            ->all());
    }

    /**
     * Los códigos de las piezas, por id de ítem. Solo se saben los de hoy:
     * valen para el último levantamiento de la unidad, no para uno viejo.
     *
     * @return array<int, list<string>>
     */
    private function codigosDe(ConteoEquipamiento $conteo): array
    {
        $esElUltimo = ! ConteoEquipamiento::query()
            ->where('vehiculo_id', $conteo->vehiculo_id)
            ->where('id', '>', $conteo->id)
            ->exists();

        if (! $esElUltimo) {
            return [];
        }

        return PiezaEquipamiento::query()
            ->enUso()
            ->whereIn('vehiculo_id', array_filter([$conteo->vehiculo_id, $conteo->carreta_id]))
            ->orderBy('codigo')
            ->get(['codigo', 'item_equipamiento_id'])
            ->groupBy('item_equipamiento_id')
            ->map(fn (Collection $piezas): array => array_values($piezas->pluck('codigo')->all()))
            ->all();
    }

    /**
     * @return list<array{fecha: string, recibio: string|null, entrego: string|null, carreta: string|null, faltaron: int, levanto: string|null}>
     */
    private function levantamientosDe(Vehiculo $vehiculo): array
    {
        return array_values(ConteoEquipamiento::query()
            ->where(fn ($query) => $query->where('vehiculo_id', $vehiculo->id)->orWhere('carreta_id', $vehiculo->id))
            ->with(['conductor:id,nombres,apellidos', 'conductorAnterior:id,nombres,apellidos', 'carreta:id,placa', 'user:id,name'])
            ->withSum('detalles as faltaron', 'faltaron')
            ->orderByDesc('fecha')
            ->orderByDesc('id')
            ->limit(40)
            ->get()
            ->map(fn (ConteoEquipamiento $conteo): array => [
                'fecha' => $conteo->fecha->toDateString(),
                'recibio' => $conteo->conductor?->nombre_completo,
                'entrego' => $conteo->conductor_anterior_id === $conteo->conductor_id ? null : $conteo->conductorAnterior?->nombre_completo,
                'carreta' => $conteo->carreta?->placa,
                'faltaron' => (int) $conteo->getAttribute('faltaron'),
                'levanto' => $conteo->user?->name,
            ])
            ->all());
    }
}
