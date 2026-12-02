<?php

use App\Enums\EstadoVehiculo;
use App\Enums\TipoDocumento;
use App\Enums\TipoVehiculo;
use App\Models\Vehiculo;
use App\Models\Viaje;
use App\Services\ExportadorUnidades;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

beforeEach(function (): void {
    $this->travelTo('2026-12-02 15:00:00');
    $this->salida = storage_path('framework/testing/semaforo-'.uniqid().'.xlsx');
});

afterEach(function (): void {
    File::delete($this->salida);
});

/**
 * Deja a la unidad con todos sus documentos obligatorios vigentes, salvo los
 * que se indiquen: una fecha los reemplaza y `false` los deja sin cargar.
 *
 * @param  array<string, string|false>  $excepciones
 */
function unidadConPapeles(array $atributos, array $excepciones = []): Vehiculo
{
    $unidad = Vehiculo::factory()->create($atributos);

    foreach ($unidad->tipo->documentosObligatorios() as $tipo) {
        $vence = $excepciones[$tipo->value] ?? ($tipo->sueleVencer() ? '2027-12-31' : null);

        if ($vence === false) {
            continue;
        }

        $unidad->documentos()->create(['tipo' => $tipo, 'fecha_vencimiento' => $vence]);
    }

    return $unidad;
}

function libroDelSemaforo(string $ruta): Spreadsheet
{
    app(ExportadorUnidades::class)->semaforoDocumental($ruta);

    return IOFactory::load($ruta);
}

/**
 * La tabla de la hoja indexada por placa, con cada fila indexada por el título
 * de su columna. Las fechas llegan ya formateadas.
 *
 * @return array<string, array<string, mixed>>
 */
function filasPorPlaca(Worksheet $hoja): array
{
    $filas = array_slice($hoja->toArray(null, true, true, false), 4);
    $encabezados = array_shift($filas);

    return collect($filas)
        ->filter(fn (array $fila): bool => $fila[0] !== null)
        ->mapWithKeys(fn (array $fila): array => [$fila[0] => array_combine($encabezados, $fila)])
        ->all();
}

/**
 * El color de fondo de la celda de un documento, buscándola por placa y título.
 */
function colorDeCelda(Worksheet $hoja, string $placa, string $titulo): string
{
    $tabla = $hoja->toArray(null, true, true, false);
    $columna = array_search($titulo, $tabla[4], true) + 1;
    $fila = collect($tabla)->search(fn (array $fila): bool => $fila[0] === $placa) + 1;

    return $hoja->getStyle([$columna, $fila])->getFill()->getStartColor()->getARGB();
}

it('downloads the report for whoever can see the units', function (): void {
    unidadConPapeles(['placa' => 'AAA-111']);

    actingAs(actorConRol('visor'))
        ->get(route('vehiculos.reporte-documental'))
        ->assertOk()
        ->assertDownload('semaforo-unidades-2026-12-02.xlsx');
});

it('keeps the report away from guests and from those without access to the units', function (): void {
    get(route('vehiculos.reporte-documental'))->assertRedirect(route('login'));

    actingAs(actorConRol('mecanico'))
        ->get(route('vehiculos.reporte-documental'))
        ->assertForbidden();
});

it('puts tractors and trailers on their own sheets, each with its documents', function (): void {
    unidadConPapeles(['placa' => 'AAA-111', 'tipo' => TipoVehiculo::Tracto]);
    unidadConPapeles(['placa' => 'CCC-333', 'tipo' => TipoVehiculo::Carreta, 'caja' => null]);

    $libro = libroDelSemaforo($this->salida);

    $tractos = filasPorPlaca($libro->getSheetByName('Tractos'));
    $carretas = filasPorPlaca($libro->getSheetByName('Carretas'));

    expect(array_keys($tractos))->toBe(['AAA111'])
        ->and(array_keys($carretas))->toBe(['CCC333'])
        ->and($tractos['AAA111'])->toHaveKey('SOAT')
        // El SOAT cubre a la unidad motriz: la carreta no lleva esa columna.
        ->and($carretas['CCC333'])->not->toHaveKey('SOAT')
        ->and($tractos['AAA111']['Semáforo'])->toBe('Al día')
        ->and($tractos['AAA111']['SOAT'])->toBe('31/12/2027')
        ->and($tractos['AAA111']['Tarjeta de propiedad'])->toBe('Cargado');
});

it('paints each expiry with the colour of its situation', function (): void {
    unidadConPapeles(['placa' => 'AAA-111'], [
        TipoDocumento::Soat->value => '2026-11-20',
        TipoDocumento::Matpel->value => '2026-12-10',
        TipoDocumento::TarjetaPropiedad->value => false,
    ]);

    $hoja = libroDelSemaforo($this->salida)->getSheetByName('Tractos');
    $fila = filasPorPlaca($hoja)['AAA111'];

    expect($fila['Semáforo'])->toBe('Con problemas')
        ->and($fila['SOAT'])->toBe('20/11/2026')
        ->and($fila['Tarjeta de propiedad'])->toBe('Falta')
        ->and($fila['Detalle'])->toBe('Vencido: SOAT · Falta: Tarjeta de propiedad · Por vencer: MATPEL (materiales peligrosos)')
        ->and(colorDeCelda($hoja, 'AAA111', 'SOAT'))->toBe('FFFFC7CE')
        ->and(colorDeCelda($hoja, 'AAA111', 'Tarjeta de propiedad'))->toBe('FFFFC7CE')
        ->and(colorDeCelda($hoja, 'AAA111', 'MATPEL (materiales peligrosos)'))->toBe('FFFFEB9C')
        ->and(colorDeCelda($hoja, 'AAA111', 'TUC (habilitación MTC)'))->toBe('FFC6EFCE')
        ->and(colorDeCelda($hoja, 'AAA111', 'Semáforo'))->toBe('FFFFC7CE');
});

it('lists first the units that need attention', function (): void {
    unidadConPapeles(['placa' => 'AAA-111']);
    unidadConPapeles(['placa' => 'BBB-222'], [TipoDocumento::Matpel->value => '2026-12-10']);
    unidadConPapeles(['placa' => 'CCC-333'], [TipoDocumento::Soat->value => '2026-11-20']);

    $filas = filasPorPlaca(libroDelSemaforo($this->salida)->getSheetByName('Tractos'));

    expect(array_keys($filas))->toBe(['CCC333', 'BBB222', 'AAA111'])
        ->and(array_column($filas, 'Semáforo'))->toBe(['Con problemas', 'Por vencer', 'Al día']);
});

/**
 * El pase de San Rafael no es exigible: a la unidad que no lo tiene no se le
 * marca nada, pero al que lo tiene vencido hay que avisarle.
 */
it('watches the mine pass without counting it as missing', function (): void {
    $conPase = unidadConPapeles(['placa' => 'AAA-111']);
    $conPase->documentos()->create(['tipo' => TipoDocumento::PaseVehicular, 'fecha_vencimiento' => '2026-10-31']);
    unidadConPapeles(['placa' => 'BBB-222']);

    $libro = libroDelSemaforo($this->salida);
    $hoja = $libro->getSheetByName('Tractos');
    $filas = filasPorPlaca($hoja);

    expect($filas['AAA111']['Pase vehicular (San Rafael)'])->toBe('31/10/2026')
        ->and($filas['AAA111']['Semáforo'])->toBe('Al día')
        ->and($filas['AAA111']['Detalle'])->toBe('Vencido: Pase vehicular (San Rafael)')
        ->and(colorDeCelda($hoja, 'AAA111', 'Pase vehicular (San Rafael)'))->toBe('FFFFC7CE')
        ->and($filas['BBB222']['Pase vehicular (San Rafael)'])->toBeNull()
        ->and($filas['BBB222']['Detalle'])->toBeNull()
        ->and(filasPorPlaca($libro->getSheetByName('Por atender')))->toHaveKey('AAA111');
});

it('gathers every pending document in one sheet, the most urgent first', function (): void {
    unidadConPapeles(['placa' => 'AAA-111'], [
        TipoDocumento::Soat->value => '2026-11-20',
        TipoDocumento::Matpel->value => '2026-12-10',
    ]);
    unidadConPapeles(['placa' => 'CCC-333', 'tipo' => TipoVehiculo::Carreta, 'caja' => null], [
        TipoDocumento::RevisionTecnicaCarga->value => '2026-12-02',
        TipoDocumento::Bonificacion->value => false,
    ]);
    unidadConPapeles(['placa' => 'DDD-444']);

    $tabla = libroDelSemaforo($this->salida)->getSheetByName('Por atender')->toArray(null, true, true, false);
    $pendientes = collect(array_slice($tabla, 5))
        ->filter(fn (array $fila): bool => $fila[0] !== null)
        ->map(fn (array $fila): array => array_combine($tabla[4], $fila))
        ->values();

    expect($pendientes->pluck('Placa')->all())->toBe(['AAA111', 'CCC333', 'AAA111', 'CCC333'])
        ->and($pendientes->pluck('Situación')->all())->toBe(['Vencido', 'Por vencer', 'Por vencer', 'Sin cargar'])
        ->and($pendientes->pluck('Documento')->all())->toBe([
            'SOAT',
            'Revisión técnica de mercancías',
            'MATPEL (materiales peligrosos)',
            'Permiso de bonificación (PROVIAS)',
        ])
        ->and($pendientes->pluck('Vence')->all())->toBe(['20/11/2026', '02/12/2026', '10/12/2026', null])
        // En negativo, los días que lleva vencido; lo que vence hoy va en cero.
        ->and($pendientes->pluck('Días para vencer')->all())->toBe(['-12', '0', '8', null]);
});

it('leaves out the units that already left the fleet', function (): void {
    unidadConPapeles(['placa' => 'AAA-111']);
    Vehiculo::factory()->create(['placa' => 'BBB-222', 'estado' => EstadoVehiculo::DadoDeBaja]);

    $libro = libroDelSemaforo($this->salida);

    expect(array_keys(filasPorPlaca($libro->getSheetByName('Tractos'))))->toBe(['AAA111'])
        ->and(filasPorPlaca($libro->getSheetByName('Por atender')))->toBe([]);
});

it('still writes a readable book when the fleet is empty', function (): void {
    $libro = libroDelSemaforo($this->salida);

    expect($libro->getSheetNames())->toBe(['Tractos', 'Carretas', 'Por atender'])
        ->and($libro->getSheetByName('Por atender')->getCell('A2')->getValue())
        ->toBe('Toda la flota tiene su documentación al día.');
});

it('does not flag the revisión técnica of a unit too new to need one', function (): void {
    unidadConPapeles(['placa' => 'AAA-111', 'anio' => 2026], [
        TipoDocumento::RevisionTecnicaCarga->value => '2026-10-10',
    ]);
    unidadConPapeles(['placa' => 'BBB-222', 'anio' => 2025], [
        TipoDocumento::RevisionTecnicaCarga->value => false,
    ]);
    unidadConPapeles(['placa' => 'DDD-444', 'anio' => 2020], [
        TipoDocumento::RevisionTecnicaCarga->value => '2026-10-10',
    ]);

    $libro = libroDelSemaforo($this->salida);
    $hoja = $libro->getSheetByName('Tractos');
    $filas = filasPorPlaca($hoja);
    $titulo = TipoDocumento::RevisionTecnicaCarga->label();

    // La fecha vencida se sigue leyendo, pero sin rojo; la que falta dice por qué.
    expect($filas['AAA111'][$titulo])->toBe('10/10/2026')
        ->and($filas['AAA111']['Semáforo'])->toBe('Al día')
        ->and(colorDeCelda($hoja, 'AAA111', $titulo))->not->toBe('FFFFC7CE')
        ->and($filas['BBB222'][$titulo])->toBe('Aún no le toca')
        ->and($filas['BBB222']['Semáforo'])->toBe('Al día')
        // A la que ya le toca, vencida es vencida.
        ->and(colorDeCelda($hoja, 'DDD444', $titulo))->toBe('FFFFC7CE')
        ->and(array_keys(filasPorPlaca($libro->getSheetByName('Por atender'))))->toBe(['DDD444']);
});

it('tells which trailer each tractor is pulling today, and which tractor each trailer', function (): void {
    $tracto = unidadConPapeles(['placa' => 'AAA-111']);
    $suelto = unidadConPapeles(['placa' => 'BBB-222']);
    $anterior = unidadConPapeles(['placa' => 'CCC-333', 'tipo' => TipoVehiculo::Carreta, 'caja' => null]);
    $actual = unidadConPapeles(['placa' => 'DDD-444', 'tipo' => TipoVehiculo::Carreta, 'caja' => null]);

    foreach (['2026-11-20' => $anterior, '2026-11-28' => $actual] as $fecha => $carreta) {
        Viaje::factory()->create([
            'fecha_emision' => $fecha,
            'fecha_traslado' => $fecha,
            'tracto_id' => $tracto->id,
            'placa_tracto' => $tracto->placa,
            'carreta_id' => $carreta->id,
            'placa_carreta' => $carreta->placa,
        ]);
    }

    $libro = libroDelSemaforo($this->salida);
    $tractos = filasPorPlaca($libro->getSheetByName('Tractos'));
    $carretas = filasPorPlaca($libro->getSheetByName('Carretas'));

    // Manda la última GR: la carreta anterior ya quedó suelta.
    expect($tractos['AAA111']['Carreta actual'])->toBe('DDD444')
        ->and($tractos['BBB222']['Carreta actual'])->toBe('Sin carreta')
        ->and($carretas['DDD444']['Tracto actual'])->toBe('AAA111')
        ->and($carretas['CCC333']['Tracto actual'])->toBe('Sin tracto');
});
