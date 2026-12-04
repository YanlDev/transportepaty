<?php

use App\Enums\TipoDocumentoConductor;
use App\Models\Conductor;
use App\Models\Viaje;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\artisan;

beforeEach(function (): void {
    Storage::fake('public');

    $this->carpeta = sys_get_temp_dir().'/documentos-conductores-'.uniqid();
    File::makeDirectory($this->carpeta);
});

afterEach(function (): void {
    File::deleteDirectory($this->carpeta);
});

/**
 * Escribe el manifiesto de la carpeta y deja una captura por cada fila que
 * nombre un archivo.
 *
 * @param  list<array<string, string>>  $filas
 */
function manifiestoDeDocumentos(string $carpeta, array $filas): void
{
    $columnas = ['dni', 'tipo', 'fecha_emision', 'fecha_vencimiento', 'numero', 'observaciones', 'archivo'];
    $csv = fopen("{$carpeta}/manifiesto.csv", 'w');
    fputcsv($csv, $columnas, ',', '"', '');

    foreach ($filas as $fila) {
        $fila = array_merge(array_fill_keys($columnas, ''), $fila);
        fputcsv($csv, array_map(fn (string $columna): string => $fila[$columna], $columnas), ',', '"', '');

        if ($fila['archivo'] !== '' && ! str_starts_with($fila['archivo'], 'falta')) {
            $captura = UploadedFile::fake()->image('captura.jpg', 40, 30);
            File::put("{$carpeta}/{$fila['archivo']}", $captura->getContent());
        }
    }

    fclose($csv);
}

function conductorConViajes(string $dni): Conductor
{
    $conductor = Conductor::factory()->create(['documento' => $dni]);

    Viaje::factory()->create(['conductor_id' => $conductor->id]);

    return $conductor;
}

it('carga el documento con las fechas del manifiesto y su archivo', function (): void {
    $conductor = conductorConViajes('42274375');

    manifiestoDeDocumentos($this->carpeta, [[
        'dni' => '42274375',
        'tipo' => 'induccion_impala',
        'fecha_emision' => '2026-01-15',
        'fecha_vencimiento' => '2027-01-15',
        'observaciones' => 'Examen en ICMAVirtual, nota 20.00 de 20',
        'archivo' => '42274375.jpg',
    ]]);

    artisan('transpaty:cargar-documentos-conductores', ['carpeta' => $this->carpeta])
        ->expectsOutputToContain('Cargados: 1 · ya estaban: 0 · omitidos: 0')
        ->assertSuccessful();

    $documento = $conductor->documentos()->sole();

    expect($documento->tipo)->toBe(TipoDocumentoConductor::InduccionImpala)
        ->and($documento->fecha_emision->toDateString())->toBe('2026-01-15')
        ->and($documento->fecha_vencimiento->toDateString())->toBe('2027-01-15')
        ->and($documento->observaciones)->toBe('Examen en ICMAVirtual, nota 20.00 de 20')
        ->and($documento->getFirstMedia('archivo')?->file_name)->toBe('induccion_impala_42274375.jpg');
});

it('encuentra al conductor aunque el padrón guarde el DNI sin el cero inicial', function (): void {
    $conductor = conductorConViajes('1341287');

    manifiestoDeDocumentos($this->carpeta, [[
        'dni' => '01341287', 'tipo' => 'induccion_impala', 'fecha_emision' => '2026-10-12', 'fecha_vencimiento' => '2027-10-12', 'archivo' => '01341287.jpg',
    ]]);

    artisan('transpaty:cargar-documentos-conductores', ['carpeta' => $this->carpeta])->assertSuccessful();

    expect($conductor->documentos()->count())->toBe(1);
});

it('no repite la carga, acepta la renovación y no la pisa con el papel anterior', function (): void {
    $conductor = conductorConViajes('42274375');
    $fila = ['dni' => '42274375', 'tipo' => 'induccion_impala', 'fecha_emision' => '2026-01-15', 'fecha_vencimiento' => '2027-01-15', 'archivo' => '42274375.jpg'];

    manifiestoDeDocumentos($this->carpeta, [$fila]);

    artisan('transpaty:cargar-documentos-conductores', ['carpeta' => $this->carpeta])->assertSuccessful();
    artisan('transpaty:cargar-documentos-conductores', ['carpeta' => $this->carpeta])
        ->expectsOutputToContain('Cargados: 0 · ya estaban: 1 · omitidos: 0')
        ->assertSuccessful();

    manifiestoDeDocumentos($this->carpeta, [[...$fila, 'fecha_emision' => '2027-01-10', 'fecha_vencimiento' => '2028-01-10']]);

    artisan('transpaty:cargar-documentos-conductores', ['carpeta' => $this->carpeta])
        ->expectsOutputToContain('Cargados: 1 · ya estaban: 0 · omitidos: 0')
        ->assertSuccessful();

    manifiestoDeDocumentos($this->carpeta, [$fila]);

    artisan('transpaty:cargar-documentos-conductores', ['carpeta' => $this->carpeta])
        ->expectsOutputToContain('ya tiene uno más reciente (2027-01-10)')
        ->assertSuccessful();

    expect($conductor->documentos()->sole()->fecha_vencimiento->toDateString())->toBe('2028-01-10');
});

it('omite las filas que no puede cargar y dice por qué', function (array $fila, string $motivo): void {
    conductorConViajes('42274375');
    Conductor::factory()->create(['documento' => '40223703']);

    manifiestoDeDocumentos($this->carpeta, [array_merge(
        ['dni' => '42274375', 'tipo' => 'induccion_impala', 'fecha_emision' => '2026-01-15', 'fecha_vencimiento' => '2027-01-15', 'archivo' => 'captura.jpg'],
        $fila,
    )]);

    artisan('transpaty:cargar-documentos-conductores', ['carpeta' => $this->carpeta])
        ->expectsOutputToContain($motivo)
        ->expectsOutputToContain('Cargados: 0 · ya estaban: 0 · omitidos: 1')
        ->assertSuccessful();

    expect(Conductor::count())->toBe(2)
        ->and(Conductor::has('documentos')->count())->toBe(0);
})->with([
    'no está en el padrón' => [['dni' => '99999999'], 'no está en el padrón'],
    'sin viajes' => [['dni' => '40223703'], 'no tiene viajes registrados'],
    'tipo desconocido' => [['tipo' => 'induccion_marte'], 'tipo de documento desconocido'],
    'fecha mal escrita' => [['fecha_vencimiento' => '15/01/2027'], 'fecha inválida'],
    'archivo ausente' => [['archivo' => 'falta.jpg'], 'no está el archivo'],
]);

it('con --dry-run no escribe nada', function (): void {
    $conductor = conductorConViajes('42274375');

    manifiestoDeDocumentos($this->carpeta, [[
        'dni' => '42274375', 'tipo' => 'induccion_impala', 'fecha_emision' => '2026-01-15', 'fecha_vencimiento' => '2027-01-15', 'archivo' => '42274375.jpg',
    ]]);

    artisan('transpaty:cargar-documentos-conductores', ['carpeta' => $this->carpeta, '--dry-run' => true])
        ->expectsOutputToContain('[dry-run] Cargados: 1')
        ->assertSuccessful();

    expect($conductor->documentos()->count())->toBe(0);
});

it('falla si la carpeta no trae manifiesto', function (): void {
    artisan('transpaty:cargar-documentos-conductores', ['carpeta' => $this->carpeta])->assertFailed();
});

/**
 * Va como los demás cursos: tiene que estar en el expediente, vencida avisa
 * sin sacar al conductor de la programación, y al externo no se le pide.
 */
it('trata la inducción de Impala como los demás cursos del expediente', function (): void {
    $tipo = TipoDocumentoConductor::InduccionImpala;

    expect($tipo->esObligatorio())->toBeTrue()
        ->and($tipo->vencimientoInhabilita())->toBeFalse()
        ->and($tipo->seExigeAExterno())->toBeFalse()
        ->and($tipo->label())->toBe('Inducción de seguridad · Impala');
});
