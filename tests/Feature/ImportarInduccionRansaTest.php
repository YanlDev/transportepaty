<?php

use App\Enums\TipoDocumentoConductor;
use App\Models\Conductor;
use App\Models\Viaje;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\artisan;

beforeEach(function (): void {
    Storage::fake('public');

    $this->carpeta = sys_get_temp_dir().'/induccion-ransa-'.uniqid();
    File::makeDirectory($this->carpeta);
});

afterEach(function (): void {
    File::deleteDirectory($this->carpeta);
});

/**
 * Deja en la carpeta un certificado como los que entrega Ransa: una subcarpeta
 * con el nombre que le puso quien lo descargó y, adentro, el PDF con el DNI en
 * el nombre y la fecha del curso y el titular en el texto.
 */
function certificadoRansa(string $carpeta, string $subcarpeta, string $dni, string $fecha, string $titular, ?string $codigo = null): void
{
    File::makeDirectory("{$carpeta}/{$subcarpeta}");

    $html = "<p>{$fecha}</p><p>{$titular}</p>".($codigo !== null ? "<p>{$codigo}</p>" : '');

    File::put("{$carpeta}/{$subcarpeta}/Certificado de Inducción SSOMA{$dni}.pdf", Pdf::loadHTML($html)->output());
}

function conductorEnOperacion(string $dni, string $apellidos, string $nombres): Conductor
{
    $conductor = Conductor::factory()->create(['documento' => $dni, 'apellidos' => $apellidos, 'nombres' => $nombres]);

    Viaje::factory()->create(['conductor_id' => $conductor->id]);

    return $conductor;
}

it('carga el certificado con la fecha del curso que trae el PDF y vence al año', function (): void {
    $conductor = conductorEnOperacion('42274375', 'Alarcon Valer', 'Rolando');

    // La carpeta dice otra fecha: manda la que está impresa en el certificado.
    certificadoRansa($this->carpeta, 'ALARCON VALER ROLANDO 18-10-2025', '42274375', '06/02/2026', 'ROLANDO, ALARCON VALER', '4227437520260206201447');

    artisan('transpaty:importar-induccion-ransa', ['ruta' => $this->carpeta])->assertSuccessful();

    $documento = $conductor->documentos()->sole();

    expect($documento->tipo)->toBe(TipoDocumentoConductor::InduccionRansa)
        ->and($documento->fecha_emision->toDateString())->toBe('2026-02-06')
        ->and($documento->fecha_vencimiento->toDateString())->toBe('2027-02-06')
        ->and($documento->numero)->toBe('4227437520260206201447')
        ->and($documento->getFirstMedia('archivo')?->file_name)->toBe('induccion_ransa_42274375.pdf');
});

it('encuentra al conductor aunque el padrón guarde el DNI sin el cero inicial', function (): void {
    $conductor = conductorEnOperacion('1293441', 'Alca Gutierrez', 'Alfredo');

    certificadoRansa($this->carpeta, 'ALCA GUTIERREZ ALFREDO 02-10-2026', '01293441', '02/10/2026', 'ALFREDO, ALCA GUTIERREZ');

    artisan('transpaty:importar-induccion-ransa', ['ruta' => $this->carpeta])->assertSuccessful();

    expect($conductor->documentos()->sole()->fecha_vencimiento->toDateString())->toBe('2027-10-02');
});

/**
 * Pasó con la carga real: en la carpeta de un conductor venía el certificado
 * de otro. El archivo lleva el DNI de su dueño, así que va a él y no al de la
 * carpeta.
 */
it('le da el certificado al dueño del DNI y no al de la carpeta', function (): void {
    $miranda = conductorEnOperacion('41683249', 'Miranda Castillo', 'Eloy');
    $mercado = conductorEnOperacion('01341287', 'Mercado Gutierrez', 'Rolando');

    certificadoRansa($this->carpeta, 'MERCADO GUTIERREZ ROLANDO 02-10-2026', '41683249', '02/10/2026', 'ELOY, MIRANDA CASTILLO');

    artisan('transpaty:importar-induccion-ransa', ['ruta' => $this->carpeta])
        ->expectsOutputToContain('Conductores activos sin inducción de Ransa (1): Rolando Mercado Gutierrez')
        ->assertSuccessful();

    expect($miranda->documentos()->count())->toBe(1)
        ->and($mercado->documentos()->count())->toBe(0);
});

it('no carga un certificado cuyo titular no es el dueño del DNI del archivo', function (): void {
    $conductor = conductorEnOperacion('41683249', 'Miranda Castillo', 'Eloy');

    certificadoRansa($this->carpeta, 'MIRANDA CASTILLO ELOY', '41683249', '02/10/2026', 'ROLANDO, MERCADO GUTIERREZ');

    artisan('transpaty:importar-induccion-ransa', ['ruta' => $this->carpeta])
        ->expectsOutputToContain('Cargados: 0 · ya estaban: 0 · omitidos: 1')
        ->assertSuccessful();

    expect($conductor->documentos()->count())->toBe(0);
});

it('omite a quien no está en el padrón o no tiene viajes', function (): void {
    $sinViajes = Conductor::factory()->create(['documento' => '40223703', 'apellidos' => 'Calapuja Palle', 'nombres' => 'Basilio']);

    certificadoRansa($this->carpeta, 'CALAPUJA PALLE BASILIO 7-09-2026', '40223703', '07/09/2026', 'BASILIO EDGAR, CALAPUJA PALLE');
    certificadoRansa($this->carpeta, 'DESCONOCIDO 7-09-2026', '99999999', '07/09/2026', 'JUAN, PEREZ PEREZ');

    artisan('transpaty:importar-induccion-ransa', ['ruta' => $this->carpeta])
        ->expectsOutputToContain('Cargados: 0 · ya estaban: 0 · omitidos: 2')
        ->assertSuccessful();

    expect($sinViajes->documentos()->count())->toBe(0)
        ->and(Conductor::count())->toBe(1);
});

it('no repite la carga y reemplaza el certificado cuando llega uno más nuevo', function (): void {
    $conductor = conductorEnOperacion('42274375', 'Alarcon Valer', 'Rolando');

    certificadoRansa($this->carpeta, 'ALARCON VALER ROLANDO 06-02-2026', '42274375', '06/02/2026', 'ROLANDO, ALARCON VALER');

    artisan('transpaty:importar-induccion-ransa', ['ruta' => $this->carpeta])->assertSuccessful();
    artisan('transpaty:importar-induccion-ransa', ['ruta' => $this->carpeta])
        ->expectsOutputToContain('Cargados: 0 · ya estaban: 1 · omitidos: 0')
        ->assertSuccessful();

    certificadoRansa($this->carpeta, 'ALARCON VALER ROLANDO 05-02-2027', '42274375', '05/02/2027', 'ROLANDO, ALARCON VALER');

    artisan('transpaty:importar-induccion-ransa', ['ruta' => $this->carpeta])
        ->expectsOutputToContain('Cargados: 1 · ya estaban: 0 · omitidos: 0')
        ->assertSuccessful();

    expect($conductor->documentos()->sole()->fecha_vencimiento->toDateString())->toBe('2028-02-05');
});

it('con --dry-run no escribe nada', function (): void {
    $conductor = conductorEnOperacion('42274375', 'Alarcon Valer', 'Rolando');

    certificadoRansa($this->carpeta, 'ALARCON VALER ROLANDO 06-02-2026', '42274375', '06/02/2026', 'ROLANDO, ALARCON VALER');

    artisan('transpaty:importar-induccion-ransa', ['ruta' => $this->carpeta, '--dry-run' => true])
        ->expectsOutputToContain('[dry-run] Cargados: 1')
        ->assertSuccessful();

    expect($conductor->documentos()->count())->toBe(0);
});

/**
 * Va como los demás cursos: tiene que estar en el expediente, vencida avisa
 * sin sacar al conductor de la programación, y al externo no se le pide.
 */
it('trata la inducción de Ransa como los demás cursos del expediente', function (): void {
    $tipo = TipoDocumentoConductor::InduccionRansa;

    expect($tipo->esObligatorio())->toBeTrue()
        ->and($tipo->vencimientoInhabilita())->toBeFalse()
        ->and($tipo->seExigeAExterno())->toBeFalse()
        ->and($tipo->label())->toBe('Inducción SSOMA · Ransa');
});
