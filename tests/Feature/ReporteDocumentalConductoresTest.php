<?php

use App\Enums\TipoDocumentoConductor;
use App\Models\Conductor;
use App\Services\ExportadorConductores;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

beforeEach(function (): void {
    $this->travelTo('2026-12-02 15:00:00');
    $this->salida = storage_path('framework/testing/conductores-'.uniqid().'.xlsx');
});

afterEach(function (): void {
    File::delete($this->salida);
});

/**
 * Deja al conductor con todos los documentos que se le exigen vigentes, salvo
 * los que se indiquen: una fecha los reemplaza, `null` los carga sin fecha y
 * `false` los deja sin cargar.
 *
 * @param  array<string, string|false|null>  $excepciones
 */
function conductorConPapeles(array $atributos, array $excepciones = []): Conductor
{
    $conductor = Conductor::factory()->create($atributos);

    foreach ($conductor->tiposObligatorios() as $tipo) {
        $vence = array_key_exists($tipo->value, $excepciones) ? $excepciones[$tipo->value] : '2027-12-31';

        if ($vence === false) {
            continue;
        }

        $conductor->documentos()->create(['tipo' => $tipo, 'fecha_vencimiento' => $vence]);
    }

    return $conductor;
}

function libroDeConductores(string $ruta): Spreadsheet
{
    app(ExportadorConductores::class)->semaforoDocumental($ruta);

    return IOFactory::load($ruta);
}

/**
 * La tabla de la hoja como lista de filas, cada una indexada por el título de
 * su columna. Las fechas llegan ya formateadas.
 *
 * @return list<array<string, mixed>>
 */
function filasDeLaHoja(Worksheet $hoja): array
{
    $filas = array_slice($hoja->toArray(null, true, true, false), 4);
    $encabezados = array_shift($filas);

    return collect($filas)
        ->filter(fn (array $fila): bool => $fila[0] !== null)
        ->map(fn (array $fila): array => array_combine($encabezados, $fila))
        ->values()
        ->all();
}

/**
 * Las filas de la hoja «Conductores», indexadas por el nombre del conductor.
 *
 * @return array<string, array<string, mixed>>
 */
function filasPorConductor(Worksheet $hoja): array
{
    return collect(filasDeLaHoja($hoja))->keyBy('Conductor')->all();
}

/**
 * El color de fondo de una celda, buscándola por conductor y título.
 */
function colorDelConductor(Worksheet $hoja, string $conductor, string $titulo): string
{
    $tabla = $hoja->toArray(null, true, true, false);
    $columna = array_search($titulo, $tabla[4], true) + 1;
    $fila = collect($tabla)->search(fn (array $fila): bool => $fila[0] === $conductor) + 1;

    return $hoja->getStyle([$columna, $fila])->getFill()->getStartColor()->getARGB();
}

it('downloads the report for whoever can see the drivers', function (): void {
    conductorConPapeles(['apellidos' => 'QUISPE MAMANI', 'nombres' => 'JUAN']);

    actingAs(actorConRol('visor'))
        ->get(route('conductores.reporte-documental'))
        ->assertOk()
        ->assertDownload('semaforo-conductores-2026-12-02.xlsx');
});

it('keeps the report away from guests and from those without access to the drivers', function (): void {
    get(route('conductores.reporte-documental'))->assertRedirect(route('login'));

    actingAs(actorConRol('mecanico'))
        ->get(route('conductores.reporte-documental'))
        ->assertForbidden();
});

it('writes one row per active driver with the expiry of each document', function (): void {
    $conductor = conductorConPapeles(
        ['apellidos' => 'QUISPE MAMANI', 'nombres' => 'JUAN', 'documento' => '02301443', 'telefono' => '951000111'],
        [TipoDocumentoConductor::Dni->value => null],
    );
    $conductor->documentos()->create(['tipo' => TipoDocumentoConductor::Diler]);

    $fila = filasPorConductor(libroDeConductores($this->salida)->getSheetByName('Conductores'))['QUISPE MAMANI JUAN'];

    expect($fila['Semáforo'])->toBe('Al día')
        // Como texto: el cero inicial del DNI no se puede perder.
        ->and($fila['N.° de DNI'])->toBe('02301443')
        // El papel del DNI, cargado sin fecha de caducidad.
        ->and($fila['DNI'])->toBe('Cargado')
        ->and($fila['Tipo'])->toBe('Casa')
        ->and($fila['Teléfono'])->toBe('951000111')
        ->and($fila['Licencia de conducir A-IIIc'])->toBe('31/12/2027')
        ->and($fila['PIC (permiso interno de conducir)'])->toBe('31/12/2027')
        ->and($fila['DILER (conducción eficaz Scania)'])->toBe('Cargado')
        ->and($fila['Detalle'])->toBeNull();
});

/**
 * Solo las licencias sacan de ruta. Un DNI o un curso vencido se avisa en
 * ámbar, igual que en pantalla: una fila ámbar no puede tener una celda roja.
 */
it('paints red only what takes the driver off the road', function (): void {
    conductorConPapeles(['apellidos' => 'ROJAS', 'nombres' => 'ANA'], [
        TipoDocumentoConductor::LicenciaConducir->value => '2026-11-20',
    ]);
    conductorConPapeles(['apellidos' => 'AMBAR', 'nombres' => 'LUIS'], [
        TipoDocumentoConductor::Dni->value => '2026-10-02',
        TipoDocumentoConductor::ExamenMedico->value => '2026-12-10',
    ]);
    conductorConPapeles(['apellidos' => 'FALTA', 'nombres' => 'RAUL'], [
        TipoDocumentoConductor::Pic->value => false,
    ]);

    $hoja = libroDeConductores($this->salida)->getSheetByName('Conductores');
    $filas = filasPorConductor($hoja);

    expect($filas['ROJAS ANA']['Semáforo'])->toBe('Con problemas')
        ->and($filas['ROJAS ANA']['Detalle'])->toBe('Vencido: Licencia de conducir A-IIIc')
        ->and(colorDelConductor($hoja, 'ROJAS ANA', 'Licencia de conducir A-IIIc'))->toBe('FFFFC7CE')
        ->and(colorDelConductor($hoja, 'ROJAS ANA', 'Semáforo'))->toBe('FFFFC7CE')
        ->and($filas['AMBAR LUIS']['Semáforo'])->toBe('Por vencer')
        ->and($filas['AMBAR LUIS']['DNI'])->toBe('02/10/2026')
        ->and(colorDelConductor($hoja, 'AMBAR LUIS', 'DNI'))->toBe('FFFFEB9C')
        ->and($filas['AMBAR LUIS']['Detalle'])->toBe('Vencido: DNI · Por vencer: Examen médico ocupacional')
        ->and(colorDelConductor($hoja, 'AMBAR LUIS', 'Examen médico ocupacional'))->toBe('FFFFEB9C')
        ->and(colorDelConductor($hoja, 'AMBAR LUIS', 'Semáforo'))->toBe('FFFFEB9C')
        ->and(colorDelConductor($hoja, 'AMBAR LUIS', 'MATPEL'))->toBe('FFC6EFCE')
        ->and($filas['FALTA RAUL']['Semáforo'])->toBe('Con problemas')
        ->and($filas['FALTA RAUL']['PIC (permiso interno de conducir)'])->toBe('Falta')
        ->and(colorDelConductor($hoja, 'FALTA RAUL', 'PIC (permiso interno de conducir)'))->toBe('FFFFC7CE');
});

it('lists first the drivers that need attention', function (): void {
    conductorConPapeles(['apellidos' => 'ALVA', 'nombres' => 'AL DIA']);
    conductorConPapeles(['apellidos' => 'BRAVO', 'nombres' => 'POR VENCER'], [
        TipoDocumentoConductor::Matpel->value => '2026-12-10',
    ]);
    conductorConPapeles(['apellidos' => 'CRUZ', 'nombres' => 'VENCIDO'], [
        TipoDocumentoConductor::LicenciaEspecial->value => '2026-11-01',
    ]);

    $filas = filasDeLaHoja(libroDeConductores($this->salida)->getSheetByName('Conductores'));

    expect(array_column($filas, 'Conductor'))->toBe(['CRUZ VENCIDO', 'BRAVO POR VENCER', 'ALVA AL DIA'])
        ->and(array_column($filas, 'Semáforo'))->toBe(['Con problemas', 'Por vencer', 'Al día']);
});

/**
 * Al externo solo se le piden el DNI y las licencias: el PIC que no tiene no
 * es una falta, y uno vencido que sí tenga cargado no es un pendiente.
 */
it('asks an outside driver only for the papers that apply to him', function (): void {
    $externo = conductorConPapeles(['apellidos' => 'PACHECO', 'nombres' => 'LUCIO', 'externo' => true]);
    $externo->documentos()->create(['tipo' => TipoDocumentoConductor::Matpel, 'fecha_vencimiento' => '2026-01-15']);

    $libro = libroDeConductores($this->salida);
    $hoja = $libro->getSheetByName('Conductores');
    $fila = filasPorConductor($hoja)['PACHECO LUCIO'];

    expect($fila['Semáforo'])->toBe('Al día')
        ->and($fila['Tipo'])->toBe('Externo')
        ->and($fila['Licencia de conducir A-IIIc'])->toBe('31/12/2027')
        ->and($fila['PIC (permiso interno de conducir)'])->toBe('No aplica')
        ->and($fila['MATPEL'])->toBe('15/01/2026')
        ->and(colorDelConductor($hoja, 'PACHECO LUCIO', 'MATPEL'))->not->toBe('FFFFEB9C')
        ->and(colorDelConductor($hoja, 'PACHECO LUCIO', 'MATPEL'))->not->toBe('FFFFC7CE')
        ->and(filasDeLaHoja($libro->getSheetByName('Por atender')))->toBe([]);
});

it('gathers every pending document in one sheet, the most urgent first', function (): void {
    conductorConPapeles(['apellidos' => 'ROJAS', 'nombres' => 'ANA', 'documento' => '40000001'], [
        TipoDocumentoConductor::LicenciaConducir->value => '2026-11-20',
        TipoDocumentoConductor::ExamenMedico->value => '2026-12-10',
    ]);
    conductorConPapeles(['apellidos' => 'SOTO', 'nombres' => 'LUIS', 'documento' => '40000002'], [
        TipoDocumentoConductor::Dni->value => '2026-10-02',
        TipoDocumentoConductor::Pic->value => false,
    ]);
    conductorConPapeles(['apellidos' => 'ALVA', 'nombres' => 'AL DIA']);

    $hoja = libroDeConductores($this->salida)->getSheetByName('Por atender');
    $pendientes = collect(filasDeLaHoja($hoja));

    expect($pendientes->pluck('Conductor')->all())->toBe(['SOTO LUIS', 'ROJAS ANA', 'ROJAS ANA', 'SOTO LUIS'])
        ->and($pendientes->pluck('Situación')->all())->toBe(['Vencido', 'Vencido', 'Por vencer', 'Sin cargar'])
        ->and($pendientes->pluck('Documento')->all())->toBe([
            'DNI',
            'Licencia de conducir A-IIIc',
            'Examen médico ocupacional',
            'PIC (permiso interno de conducir)',
        ])
        ->and($pendientes->pluck('Vence')->all())->toBe(['02/10/2026', '20/11/2026', '10/12/2026', null])
        // En negativo, los días que lleva vencido.
        ->and($pendientes->pluck('Días para vencer')->all())->toBe(['-61', '-12', '8', null])
        // El DNI vencido avisa en ámbar; la licencia vencida y lo que falta, en rojo.
        ->and($hoja->getStyle('B6')->getFill()->getStartColor()->getARGB())->toBe('FFFFEB9C')
        ->and($hoja->getStyle('B7')->getFill()->getStartColor()->getARGB())->toBe('FFFFC7CE')
        ->and($hoja->getStyle('B8')->getFill()->getStartColor()->getARGB())->toBe('FFFFEB9C')
        ->and($hoja->getStyle('B9')->getFill()->getStartColor()->getARGB())->toBe('FFFFC7CE');
});

it('keeps those who left out of the semaphore but in the register', function (): void {
    conductorConPapeles(['apellidos' => 'ALVA', 'nombres' => 'ACTIVO']);
    Conductor::factory()->inactivo()->create([
        'apellidos' => 'ZEGARRA',
        'nombres' => 'DE BAJA',
        'fecha_baja' => '2026-09-30',
        'motivo_baja' => 'Renuncia',
    ]);

    $libro = libroDeConductores($this->salida);
    $padron = collect(filasDeLaHoja($libro->getSheetByName('Padrón')))->keyBy('Apellidos');

    expect(array_keys(filasPorConductor($libro->getSheetByName('Conductores'))))->toBe(['ALVA ACTIVO'])
        ->and(filasDeLaHoja($libro->getSheetByName('Por atender')))->toBe([])
        ->and($padron->keys()->all())->toBe(['ALVA', 'ZEGARRA'])
        ->and($padron['ALVA']['Estado'])->toBe('Activo')
        ->and($padron['ZEGARRA']['Estado'])->toBe('De baja')
        ->and($padron['ZEGARRA']['Fecha de baja'])->toBe('30/09/2026')
        ->and($padron['ZEGARRA']['Motivo de baja'])->toBe('Renuncia');
});

it('writes the personal data of each driver in the register', function (): void {
    Conductor::factory()->create([
        'apellidos' => 'QUISPE MAMANI',
        'nombres' => 'JUAN',
        'documento' => '02301443',
        'telefono' => '951000111',
        'telefono_alterno' => '951000222',
        'email' => 'juan@example.com',
        'fecha_nacimiento' => '1985-12-03',
        'procedencia' => 'Puno',
        'licencia' => 'U02301443',
        'categoria_licencia' => 'A-IIIc',
        'iqbf' => true,
    ]);

    $fila = filasDeLaHoja(libroDeConductores($this->salida)->getSheetByName('Padrón'))[0];

    expect($fila)->toMatchArray([
        'Apellidos' => 'QUISPE MAMANI',
        'Nombres' => 'JUAN',
        'N.° de DNI' => '02301443',
        'Estado' => 'Activo',
        'Tipo' => 'Casa',
        'Teléfono' => '951000111',
        'Teléfono alterno' => '951000222',
        'Correo' => 'juan@example.com',
        'Fecha de nacimiento' => '03/12/1985',
        // Cumple 41 mañana: hoy todavía tiene 40.
        'Edad' => '40',
        'Procedencia' => 'Puno',
        'Licencia' => 'U02301443',
        'Categoría' => 'A-IIIc',
        'Bienes fiscalizados' => 'Sí',
    ]);
});

it('still writes a readable book when there are no drivers', function (): void {
    $libro = libroDeConductores($this->salida);

    expect($libro->getSheetNames())->toBe(['Conductores', 'Por atender', 'Padrón'])
        ->and($libro->getSheetByName('Por atender')->getCell('A2')->getValue())
        ->toBe('Todos los conductores activos tienen su documentación al día.');
});
