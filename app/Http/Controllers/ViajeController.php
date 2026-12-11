<?php

namespace App\Http\Controllers;

use App\Enums\EstadoVehiculo;
use App\Enums\MotivoBajaGre;
use App\Enums\TipoCarga;
use App\Enums\TipoVehiculo;
use App\Http\Requests\AnularViajeRequest;
use App\Http\Requests\StoreViajeManualRequest;
use App\Http\Requests\StoreViajeRequest;
use App\Http\Requests\UpdatePesoViajeRequest;
use App\Http\Requests\UpdateTipoCargaViajeRequest;
use App\Models\Conductor;
use App\Models\Factura;
use App\Models\Vehiculo;
use App\Models\Viaje;
use App\Services\ExportadorGuias;
use App\Services\FileUploadService;
use App\Services\ImportadorViaje;
use App\Services\RegistroDeEgresos;
use App\Services\RelojOperativo;
use App\Services\Sunat\BajaGre;
use App\Services\Sunat\BajaRechazada;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ViajeController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Viaje::class);

        $filtros = $this->filtros($request);

        // Las facturas de cada GR solo para quien ve la cobranza: el visor ve
        // la operación, no los montos ni los documentos de cobro.
        $veFacturas = $request->user()?->can('viewAny', Factura::class) ?? false;

        $viajes = $this->consultaFiltrada($filtros)
            // `media` va acá también: sin precargarla, `getFirstMediaUrl()` de
            // más abajo dispara una consulta por viaje de la página (N+1).
            ->with([
                'tracto:id,placa,iqbf',
                'carreta:id,placa,iqbf',
                'conductor:id,nombres,apellidos,iqbf',
                'clienteDelPadron:id,alias',
                'retornoVacio.factura:id,numero',
                'media',
                'anuladaPor:id,name',
            ])
            ->when($veFacturas, fn ($query) => $query->with([
                'facturas' => fn ($query) => $query->orderBy('fecha_emision')->orderBy('facturas.id'),
                'facturas.media',
            ]))
            ->orderByDesc('fecha_traslado')
            ->orderByDesc('numero_gr')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (Viaje $viaje): array => [
                ...$viaje->datosDeListado(),
                // Quién de la GR figura en el registro de bienes fiscalizados.
                'tracto_iqbf' => (bool) $viaje->tracto?->iqbf,
                'carreta_iqbf' => (bool) $viaje->carreta?->iqbf,
                'conductor_iqbf' => (bool) $viaje->conductor?->iqbf,
                // Una anulada no se agrupa con la GR que la reemplazó: tiene
                // su propia clave, así no comparten el borde de «mismo viaje».
                'grupo_viaje' => $viaje->estaAnulada() ? "anulada:{$viaje->id}" : $viaje->claveGrupoViaje(),
                'anulacion' => $viaje->estaAnulada() ? [
                    'fecha' => $viaje->anulada_at?->toIso8601String(),
                    'por' => $viaje->anuladaPor?->name,
                    'motivo' => $viaje->motivo_anulacion,
                    'baja_sunat' => $viaje->baja_sunat_at?->toIso8601String(),
                ] : null,
                // Para ver desde la GR con qué factura se cobró. Null para quien
                // no ve la cobranza; vacío si la GR todavía no se facturó.
                'facturas' => $veFacturas
                    ? $viaje->facturas->map(fn (Factura $factura): array => [
                        'id' => $factura->id,
                        'numero' => $factura->numero,
                        'fecha_emision' => $factura->fecha_emision->toDateString(),
                        'estado' => $factura->estado()->value,
                        'estado_label' => $factura->estado()->label(),
                        'archivo_url' => $factura->getFirstMediaUrl('archivo') ?: null,
                    ])->values()->all()
                    : null,
            ]);

        return Inertia::render('viajes/index', [
            'viajes' => $viajes,
            'filtros' => $filtros,
            'pendientes' => $this->pendientes()->count(),
            // Los catálogos de los selectores no dependen de los filtros: van
            // en closures para que una búsqueda que no los pide no los arme.
            'tiposCarga' => fn (): array => TipoCarga::opcionesDeViaje(),
            'clientes' => fn (): array => Viaje::opcionesDeCliente(),
            'ciudadesDestino' => fn (): array => $this->opcionesCiudadesDestino(),
            'meses' => fn (): array => $this->opcionesMeses(),
        ]);
    }

    /**
     * Las GR que se ven en pantalla, en Excel y sin paginar: el listado
     * completo para auditar los correlativos del periodo.
     */
    public function exportar(Request $request, ExportadorGuias $exportador): BinaryFileResponse
    {
        $this->authorize('viewAny', Viaje::class);

        $filtros = $this->filtros($request);
        $veFacturas = $request->user()?->can('viewAny', Factura::class) ?? false;

        $viajes = $this->consultaFiltrada($filtros)
            ->with(['anuladaPor:id,name', 'parada.vuelta:id,codigo'])
            ->when($veFacturas, fn ($query) => $query->with('facturas:id,numero'))
            ->get();

        // Los saltos se miden contra todas las GR del periodo, no solo las
        // que dejó el cliente o la búsqueda: un número de otro cliente no
        // falta, solo no se filtró.
        $delPeriodo = $this->consultaFiltrada([...$filtros, 'buscar' => null, 'cliente' => null, 'destino_ciudad' => null, 'tipo_carga' => null])
            ->get(['id', 'numero_gr', 'fecha_emision', 'anulada_at']);

        $ruta = tempnam(sys_get_temp_dir(), 'guias');

        $exportador->libro($viajes, $delPeriodo, $this->tituloDelPeriodo($filtros), $veFacturas, $ruta);

        return response()
            ->download($ruta, 'guias-de-remision-'.($filtros['mes'] ?? RelojOperativo::hoy()).'.xlsx')
            ->deleteFileAfterSend();
    }

    /**
     * Los filtros llegan por la URL: lo que no se entiende se ignora en vez
     * de romper la pantalla. El periodo es el de emisión de la GR, que es
     * el que manda en el correlativo.
     *
     * @return array{buscar: string, cliente: string, destino_ciudad: string, tipo_carga: string, desde: string|null, hasta: string|null, mes: string|null}
     */
    private function filtros(Request $request): array
    {
        $mes = $request->string('mes')->value();

        return [
            'buscar' => $request->string('buscar')->trim()->value(),
            'cliente' => $request->string('cliente')->trim()->value(),
            'destino_ciudad' => $request->string('destino_ciudad')->trim()->value(),
            'tipo_carga' => $request->string('tipo_carga')->trim()->value(),
            'desde' => $this->dia($request->string('desde')->value()),
            'hasta' => $this->dia($request->string('hasta')->value()),
            'mes' => $this->dia($mes.'-01') === null ? null : $mes,
        ];
    }

    /**
     * Un día `AAAA-MM-DD` que existe, o null.
     */
    private function dia(string $texto): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $texto, $partes) !== 1) {
            return null;
        }

        return checkdate((int) $partes[2], (int) $partes[3], (int) $partes[1]) ? $texto : null;
    }

    /**
     * La consulta del listado con sus filtros, sin orden de pantalla ni
     * paginar: la comparten la pantalla y el Excel.
     *
     * @param  array{buscar: string|null, cliente: string|null, destino_ciudad: string|null, tipo_carga: string|null, desde: string|null, hasta: string|null, mes: string|null}  $filtros
     * @return Builder<Viaje>
     */
    private function consultaFiltrada(array $filtros): Builder
    {
        [$desde, $hasta] = $filtros['mes'] !== null
            ? [$filtros['mes'].'-01', CarbonImmutable::parse($filtros['mes'].'-01')->endOfMonth()->toDateString()]
            : [$filtros['desde'], $filtros['hasta']];

        return Viaje::query()
            // Las GR anuladas se listan igual —en gris— para que se vea que
            // existieron y por qué no cuentan; en el resto del sistema no están.
            ->conAnuladas()
            ->when($filtros['buscar'], fn ($query, string $buscar) => $query->buscando($buscar))
            ->when($filtros['cliente'], fn ($query, string $cliente) => $query->where('cliente', $cliente))
            ->when($filtros['tipo_carga'], fn ($query, string $tipoCarga) => $query->where('tipo_carga', $tipoCarga))
            ->when($filtros['destino_ciudad'], function ($query, string $ciudad): void {
                // `destino_ciudad` no es una columna —se deriva de `destino`
                // en el modelo (ver `Viaje::ciudadDesde`)—, así que acá se
                // busca por el patrón de texto que ese método asume: la
                // ciudad entre guiones, o al final si la dirección es corta.
                $query->where(function ($query) use ($ciudad): void {
                    $query->whereLike('destino', "%- {$ciudad} -%")
                        ->orWhereLike('destino', "%- {$ciudad}");
                });
            })
            ->when($desde, fn ($query, string $dia) => $query->whereDate('fecha_emision', '>=', $dia))
            ->when($hasta, fn ($query, string $dia) => $query->whereDate('fecha_emision', '<=', $dia));
    }

    /**
     * Los meses en que se emitió alguna GR, del más reciente al más viejo,
     * como atajos del filtro de fechas.
     *
     * @return array<int, array{value: string, label: string}>
     */
    private function opcionesMeses(): array
    {
        return Viaje::query()
            ->conAnuladas()
            ->toBase()
            ->pluck('fecha_emision')
            ->map(fn (string $momento): string => substr($momento, 0, 7))
            ->unique()
            ->sortDesc()
            ->values()
            ->map(fn (string $mes): array => ['value' => $mes, 'label' => RegistroDeEgresos::etiquetaDeMes($mes)])
            ->all();
    }

    /**
     * @param  array{desde: string|null, hasta: string|null, mes: string|null}  $filtros
     */
    private function tituloDelPeriodo(array $filtros): string
    {
        $corta = fn (string $dia): string => CarbonImmutable::parse($dia)->format('d/m/Y');

        $periodo = match (true) {
            $filtros['mes'] !== null => 'emitidas en '.mb_strtolower(RegistroDeEgresos::etiquetaDeMes($filtros['mes'])),
            $filtros['desde'] !== null && $filtros['hasta'] !== null => 'emitidas del '.$corta($filtros['desde']).' al '.$corta($filtros['hasta']),
            $filtros['desde'] !== null => 'emitidas desde el '.$corta($filtros['desde']),
            $filtros['hasta'] !== null => 'emitidas hasta el '.$corta($filtros['hasta']),
            default => 'al '.RelojOperativo::fechaDeHoy()->format('d/m/Y'),
        };

        return 'Guías de remisión '.$periodo;
    }

    /**
     * Igual que las ciudades no son una columna (ver `Viaje::ciudadDesde`),
     * la lista de opciones sale de derivar cada `destino` distinto y
     * deduplicar — varias direcciones exactas caen en la misma ciudad.
     *
     * @return array<int, array{value: string, label: string}>
     */
    private function opcionesCiudadesDestino(): array
    {
        return Viaje::query()
            ->select('destino')
            ->distinct()
            ->pluck('destino')
            ->map(fn (string $destino): string => Viaje::ciudadDesde($destino))
            ->unique()
            ->sort()
            ->values()
            ->map(fn (string $ciudad): array => ['value' => $ciudad, 'label' => $ciudad])
            ->values()
            ->all();
    }

    /**
     * Sube uno o varios PDFs de GR y crea/actualiza un `Viaje` por cada uno.
     * Los que no se reconocen (no son una GRE de Paty, o vienen incompletos)
     * se saltan sin tumbar el resto del lote.
     */
    public function store(StoreViajeRequest $request, ImportadorViaje $importador): RedirectResponse
    {
        $this->authorize('create', Viaje::class);

        $creados = 0;
        $noReconocidos = 0;
        $sinPeso = [];

        foreach ($request->file('archivos') as $archivo) {
            $resultado = $importador->importar($archivo);

            if ($resultado['reconocido']) {
                $creados++;

                if ($resultado['viaje']->faltaPeso()) {
                    $sinPeso[] = [
                        'id' => $resultado['viaje']->id,
                        'numero_gr' => $resultado['viaje']->numero_gr,
                        'cliente' => $resultado['viaje']->nombreCliente(),
                        'placa_tracto' => $resultado['viaje']->placa_tracto,
                    ];
                }
            } else {
                $noReconocidos++;
            }
        }

        $mensaje = $creados === 1 ? '1 viaje importado.' : "{$creados} viajes importados.";

        if ($noReconocidos > 0) {
            $mensaje .= $noReconocidos === 1
                ? ' 1 archivo no se reconoció como GR de Paty.'
                : " {$noReconocidos} archivos no se reconocieron como GR de Paty.";
        }

        // La GR de bienes fiscalizados no trae peso: la pantalla lo pide
        // apenas termina la subida.
        if ($sinPeso !== []) {
            Inertia::flash('pedir_peso', $sinPeso);
        }

        return back()->with('toast', [
            'type' => $creados > 0 ? 'success' : 'info',
            'message' => $mensaje,
        ]);
    }

    /**
     * Formulario para un viaje que nunca va a tener GR-transportista: cuando
     * la GRE-Remitente ya trae vehículo y conductor, SUNAT no deja emitir una
     * GRE-Transportista aparte, así que no hay PDF que importar. Sin esto el
     * viaje simplemente no quedaría registrado.
     */
    public function create(): Response
    {
        $this->authorize('create', Viaje::class);

        return Inertia::render('viajes/create', $this->opcionesFormulario());
    }

    public function storeManual(StoreViajeManualRequest $request, FileUploadService $subidas): RedirectResponse
    {
        $this->authorize('create', Viaje::class);

        $tracto = Vehiculo::query()->findOrFail($request->integer('tracto_id'));
        $carreta = $request->filled('carreta_id')
            ? Vehiculo::query()->find($request->integer('carreta_id'))
            : null;
        $conductor = Conductor::query()->findOrFail($request->integer('conductor_id'));

        // En mayúsculas: es el mismo tono en el que llega todo lo que se lee
        // de una GR-transportista real, y estos campos conviven con esos en
        // la misma tabla.
        $viaje = Viaje::create([
            'numero_gr' => Str::upper($request->string('numero_gr')->value()),
            'fecha_emision' => $request->string('fecha_traslado')->value(),
            'fecha_traslado' => $request->string('fecha_traslado')->value(),
            'origen' => Str::upper($request->string('origen')->value()),
            'destino' => Str::upper($request->string('direccion_destino')->value().' - '.$request->string('departamento_destino')->value()),
            'cliente' => Str::upper($request->string('cliente')->value()),
            'destinatario' => Str::upper($request->string('destinatario')->value()),
            'peso' => $request->float('peso'),
            'unidad_peso' => Str::upper($request->string('unidad_peso')->value()),
            'placa_tracto' => $tracto->placa,
            'placa_carreta' => $carreta?->placa,
            'tracto_id' => $tracto->id,
            'carreta_id' => $carreta?->id,
            // En mayúsculas y apellidos primero: así llega el nombre del
            // chofer en toda GR-transportista real, y conductor_nombre existe
            // para mostrarse junto al resto de viajes sin desentonar.
            'conductor_nombre' => Str::upper("{$conductor->apellidos} {$conductor->nombres}"),
            'conductor_dni' => $conductor->documento,
            'conductor_id' => $conductor->id,
            'tipo_carga' => $request->string('tipo_carga')->value(),
            'observaciones' => $request->string('observaciones')->value() ?: null,
        ]);

        if ($request->hasFile('archivo')) {
            $subidas->guardar($viaje, $request->file('archivo'), 'archivo');
        }

        return to_route('viajes.index')
            ->with('toast', [
                'type' => 'success',
                'message' => 'Viaje registrado manualmente.',
            ]);
    }

    /**
     * El tipo de carga no viene en la GR —solo lo sabe quien clasifica el
     * archivo en su carpeta local—, así que se corrige a mano desde la tabla.
     */
    public function actualizarTipoCarga(UpdateTipoCargaViajeRequest $request, Viaje $viaje): RedirectResponse
    {
        $this->authorize('update', $viaje);

        $viaje->update(['tipo_carga' => $request->validated('tipo_carga')]);

        return back();
    }

    /**
     * El peso en toneladas de una GR de bienes fiscalizados, que el PDF no
     * trae (ver `LectorGuiaRemision::extraerCamposBienesFiscalizados`).
     */
    public function actualizarPeso(UpdatePesoViajeRequest $request, Viaje $viaje): RedirectResponse
    {
        $this->authorize('cargarPeso', $viaje);

        $viaje->update([
            'peso' => $request->validated('peso'),
            'unidad_peso' => 'TNE',
        ]);

        return back()->with('toast', [
            'type' => 'success',
            'message' => "Peso de la GR {$viaje->numero_gr} guardado.",
        ]);
    }

    /**
     * Marca la GR como anulada: queda en el listado, en gris, y deja de
     * contar como viaje en todo lo demás (ver `Viaje::booted()`). Con
     * `baja_sunat` además la da de baja en SUNAT, primero, y solo si SUNAT
     * acepta se marca anulada.
     */
    public function anular(AnularViajeRequest $request, Viaje $viaje, BajaGre $baja): RedirectResponse
    {
        $this->authorize('anular', $viaje);

        $motivoBaja = $request->enum('baja_sunat', MotivoBajaGre::class);

        if ($motivoBaja === null) {
            $viaje->forceFill([
                'anulada_at' => now(),
                'anulada_por' => $request->user()->id,
                'motivo_anulacion' => $request->validated('motivo') ?: null,
            ])->save();

            return back()->with('toast', [
                'type' => 'success',
                'message' => "GR {$viaje->numero_gr} marcada como anulada.",
            ]);
        }

        $this->authorize('emitir', Viaje::class);

        try {
            $baja->darDeBaja($viaje, $motivoBaja, $request->user(), $request->validated('motivo') ?: null);
        } catch (BajaRechazada $rechazo) {
            return back()->withErrors(['baja_sunat' => "SUNAT no la dio de baja: {$rechazo->getMessage()}"]);
        } catch (RuntimeException $duda) {
            return back()->withErrors(['baja_sunat' => $duda->getMessage()]);
        }

        return back()->with('toast', [
            'type' => 'success',
            'message' => "GR {$viaje->numero_gr} dada de baja en SUNAT y anulada.",
        ]);
    }

    /**
     * Deshace una anulación hecha por error: la GR vuelve a contar. Una dada
     * de baja en SUNAT no: esa baja no tiene vuelta atrás.
     */
    public function reactivar(Viaje $viaje): RedirectResponse
    {
        $this->authorize('anular', $viaje);

        if ($viaje->baja_sunat_at !== null) {
            return back()->with('toast', [
                'type' => 'error',
                'message' => "GR {$viaje->numero_gr} está dada de baja en SUNAT: no se puede reactivar.",
            ]);
        }

        $viaje->forceFill([
            'anulada_at' => null,
            'anulada_por' => null,
            'motivo_anulacion' => null,
        ])->save();

        return back()->with('toast', [
            'type' => 'success',
            'message' => "GR {$viaje->numero_gr} reactivada.",
        ]);
    }

    public function destroy(Viaje $viaje): RedirectResponse
    {
        $this->authorize('delete', $viaje);

        $viaje->delete();

        return back()->with('toast', [
            'type' => 'success',
            'message' => 'Viaje eliminado.',
        ]);
    }

    /**
     * Vuelve a intentar resolver tracto, carreta y conductor de los viajes que
     * quedaron sin coincidencia, contra el padrón de hoy —típicamente porque
     * la GR se subió antes de cargar el vehículo o el conductor.
     */
    public function resolver(ImportadorViaje $importador): RedirectResponse
    {
        $this->authorize('create', Viaje::class);

        $resueltos = 0;

        foreach ($this->pendientes()->get() as $viaje) {
            if ($importador->reintentar($viaje)) {
                $resueltos++;
            }
        }

        $mensaje = match (true) {
            $resueltos === 0 => 'No se encontraron coincidencias nuevas.',
            $resueltos === 1 => '1 viaje actualizado.',
            default => "{$resueltos} viajes actualizados.",
        };

        return back()->with('toast', [
            'type' => $resueltos > 0 ? 'success' : 'info',
            'message' => $mensaje,
        ]);
    }

    /**
     * Opciones del formulario manual: toda la flota que todavía no salió de
     * la operación y los conductores activos, sin filtrar por si la unidad ya
     * está en uso — un viaje puede registrarse para cualquiera de ellas.
     *
     * @return array<string, mixed>
     */
    private function opcionesFormulario(): array
    {
        return [
            'tractos' => $this->opcionesDeVehiculo(TipoVehiculo::Tracto),
            'carretas' => $this->opcionesDeVehiculo(TipoVehiculo::Carreta),
            'conductores' => Conductor::query()
                ->where('activo', true)
                ->orderBy('nombres')
                ->orderBy('apellidos')
                ->get(['id', 'nombres', 'apellidos', 'telefono'])
                ->map(fn (Conductor $conductor): array => [
                    'id' => $conductor->id,
                    'nombre_completo' => $conductor->nombre_completo,
                    'telefono' => $conductor->telefono,
                ]),
            'tiposCarga' => TipoCarga::opcionesDeViaje(),
        ];
    }

    /**
     * @return Collection<int, array{id: int, placa: string, descripcion: string}>
     */
    private function opcionesDeVehiculo(TipoVehiculo $tipo): Collection
    {
        return Vehiculo::query()
            ->where('tipo', $tipo)
            ->whereIn('estado', EstadoVehiculo::asignables())
            ->orderBy('placa')
            ->get(['id', 'placa', 'marca', 'modelo'])
            ->map(fn (Vehiculo $vehiculo): array => [
                'id' => $vehiculo->id,
                'placa' => $vehiculo->placa,
                'descripcion' => $vehiculo->descripcion(),
            ]);
    }

    /**
     * Viajes con al menos un dato sin resolver contra el padrón: sin tracto,
     * sin conductor, o con carreta en el texto pero sin matchear.
     *
     * @return Builder<Viaje>
     */
    private function pendientes(): Builder
    {
        return Viaje::query()->where(function ($query): void {
            $query->whereNull('tracto_id')
                ->orWhereNull('conductor_id')
                ->orWhere(function ($query): void {
                    $query->whereNotNull('placa_carreta')->whereNull('carreta_id');
                });
        });
    }
}
