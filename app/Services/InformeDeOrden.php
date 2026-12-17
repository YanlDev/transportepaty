<?php

namespace App\Services;

use App\Enums\TipoVehiculo;
use App\Models\Acople;
use App\Models\GastoOrden;
use App\Models\OrdenTrabajo;
use App\Models\ValeCompra;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as Documento;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * El informe de mantenimiento de una unidad, en PDF: la orden de trabajo con
 * sus datos, la unidad como andaba ese día (tracto, carreta y conductor),
 * qué se pidió y qué causó la falla, las actividades con su mecánico y su
 * hora, los repuestos que salieron del almacén, el próximo servicio y las
 * fotos de antes y después con la hora en que se tomaron.
 *
 * No guarda nada propio: junta lo que ya dice la orden. Los costos solo van
 * si quien lo descarga puede verlos. Todas las horas, en hora de Lima.
 *
 * @phpstan-type FotoDelInforme array{ruta: string, hora: string}
 */
class InformeDeOrden
{
    public function __construct(
        private readonly EjecucionDeOrden $ejecucion,
        private readonly MaterialesDeOrden $materiales,
        private readonly ProximoMantenimiento $proximo,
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
        $orden->load(['vehiculo', 'servicio', 'media', 'gastos.media', 'anuladoPor:id,name', 'revisadoPor:id,name']);

        $url = route('mantenimiento.ordenes.edit', $orden);
        $inicio = $this->enLima($orden->inicio);
        $termino = $this->enLima($orden->termino);
        $ejecucion = $this->ejecucion->vista($orden);
        $terceros = $this->materiales->terceros([$orden->id]);
        $gastos = $orden->gastos->map(fn (GastoOrden $gasto): array => [
            'descripcion' => $gasto->descripcion,
            'proveedor' => $gasto->proveedor,
            'numero_comprobante' => $gasto->numero_comprobante,
            'monto' => (float) $gasto->monto,
            'hora' => $this->enLima($gasto->fecha)?->format('d/m/Y H:i'),
        ]);

        $ejecucion['tareas'] = array_map(fn (array $tarea): array => [
            ...$tarea,
            'hora' => $this->enLima($tarea['hecha_at'])?->format('d/m/Y H:i'),
        ], $ejecucion['tareas']);

        return [
            'orden' => $orden,
            'inicio' => $inicio,
            'termino' => $termino,
            'acople' => $this->acopleDelDia($orden),
            'ejecucion' => $ejecucion,
            'materiales' => $this->materiales->lineas($orden),
            'terceros' => $terceros,
            'gastos' => $gastos,
            'totalGastos' => $conCostos ? round($gastos->sum('monto'), 2) : null,
            'comprobantes' => $this->comprobantes($orden, $terceros),
            'costo' => $conCostos ? $this->materiales->costo($orden) : null,
            'conCostos' => $conCostos,
            'proximo' => $orden->estaAnulado() ? null : $this->proximo->paraVehiculo($orden->vehiculo)['proximo'],
            'proximoIndicado' => $orden->proximo_mantenimiento,
            'fotos' => [
                'antes' => $this->fotos($orden, 'antes'),
                'despues' => $this->fotos($orden, 'despues'),
            ],
            'revisado' => $this->enLima($orden->revisado_at),
            'generado' => $this->enLima(now()),
            'url' => $url,
            'qr' => $this->qr->celdas($url),
        ];
    }

    public function nombre(OrdenTrabajo $orden): string
    {
        return 'informe-'.$orden->numero().'-'.str_replace('-', '', $orden->vehiculo->placa).'.pdf';
    }

    /**
     * Con qué carreta y qué conductor andaba la unidad el día de la orden.
     */
    private function acopleDelDia(OrdenTrabajo $orden): ?Acople
    {
        $columna = $orden->vehiculo->tipo === TipoVehiculo::Tracto ? 'tracto_id' : 'carreta_id';
        $dia = $orden->fecha->toDateString();

        return Acople::query()
            ->where($columna, $orden->vehiculo_id)
            ->whereDate('desde', '<=', $dia)
            ->where(fn ($consulta) => $consulta->whereNull('hasta')->orWhereDate('hasta', '>=', $dia))
            ->with(['tracto:id,placa', 'carreta:id,placa', 'conductor:id,nombres,apellidos'])
            ->latest('desde')
            ->first();
    }

    /**
     * Los comprobantes que respaldan los servicios y los gastos manuales:
     * las fotos van al anexo; de un PDF se dice que está en el sistema.
     *
     * @param  list<array<string, mixed>>  $terceros
     * @return list<array{de: string, ruta: string|null, archivo: string}>
     */
    private function comprobantes(OrdenTrabajo $orden, array $terceros): array
    {
        $lista = [];
        $lineas = collect($terceros)->keyBy('id');

        foreach (ValeCompra::query()->whereIn('id', $lineas->pluck('vale_id')->unique())->with('media')->get() as $vale) {
            foreach ($vale->getMedia('comprobantes_servicio') as $archivo) {
                $linea = $lineas->get($archivo->getCustomProperty('detalle_id'));
                $lista[] = $this->comprobante($archivo, $vale->numero().($linea === null ? '' : ' · '.$linea['descripcion']));
            }
        }

        foreach ($orden->gastos as $gasto) {
            foreach ($gasto->getMedia('comprobantes') as $archivo) {
                $lista[] = $this->comprobante($archivo, 'Gasto manual · '.$gasto->descripcion);
            }
        }

        return $lista;
    }

    /**
     * @return array{de: string, ruta: string|null, archivo: string}
     */
    private function comprobante(Media $archivo, string $de): array
    {
        $esImagen = str_starts_with((string) $archivo->mime_type, 'image/') && is_file($archivo->getPath());

        return ['de' => $de, 'ruta' => $esImagen ? $archivo->getPath() : null, 'archivo' => $archivo->file_name];
    }

    /**
     * Todo se guarda en UTC; el informe se lee en hora de Lima.
     */
    private function enLima(CarbonInterface|string|null $instante): ?CarbonImmutable
    {
        return $instante === null ? null : CarbonImmutable::parse($instante)->timezone((string) config('app.business_timezone'));
    }

    /**
     * Las fotos de un momento, con la hora en que se subieron.
     *
     * @return list<FotoDelInforme>
     */
    private function fotos(OrdenTrabajo $orden, string $coleccion): array
    {
        return array_values($orden->getMedia($coleccion)
            ->filter(fn (Media $foto): bool => is_file($foto->getPath()))
            ->map(fn (Media $foto): array => [
                'ruta' => $foto->getPath(),
                'hora' => (string) $this->enLima($foto->created_at)?->format('d/m/Y H:i'),
            ])
            ->all());
    }
}
