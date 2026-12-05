<?php

namespace App\Http\Controllers;

use App\Models\ConteoEquipamiento;
use App\Models\Vehiculo;
use App\Services\ActasDeEquipamiento;
use App\Services\Archivos\ReglasDeArchivo;
use App\Services\FileUploadService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Los papeles del equipamiento: el acta de cada levantamiento (para
 * imprimir, firmar y volver a subir firmada) y el reporte de la unidad.
 */
class ActaEquipamientoController extends Controller
{
    public function __construct(private readonly ActasDeEquipamiento $actas) {}

    /**
     * El acta de un levantamiento. Con `?fotos=1` lleva al final las fotos
     * de cada ítem; sin eso es una sola hoja.
     */
    public function acta(Request $request, ConteoEquipamiento $conteo): Response
    {
        $this->authorize('viewAny', ConteoEquipamiento::class);

        return $this->actas->acta($conteo, $request->boolean('fotos'))->download($this->actas->nombreDelActa($conteo));
    }

    /**
     * La foto o el PDF del acta ya firmada. Subir otra reemplaza la anterior.
     */
    public function firmada(Request $request, ConteoEquipamiento $conteo, FileUploadService $subidas): RedirectResponse
    {
        $this->authorize('create', ConteoEquipamiento::class);

        $request->validate(
            ['archivo' => ['required', ...ReglasDeArchivo::imagenOPdf()]],
            ['archivo.required' => 'Elige la foto o el PDF del acta firmada.'],
        );

        $subidas->guardar($conteo, $request->file('archivo'), ConteoEquipamiento::ACTA_FIRMADA);

        return back()->with('toast', ['type' => 'success', 'message' => 'Acta firmada guardada.']);
    }

    /**
     * El reporte de la unidad: lo que tiene, con quién anduvo y sus
     * levantamientos.
     */
    public function reporte(Vehiculo $vehiculo): Response
    {
        $this->authorize('viewAny', ConteoEquipamiento::class);

        return $this->actas->reporte($vehiculo)->download($this->actas->nombreDelReporte($vehiculo));
    }
}
