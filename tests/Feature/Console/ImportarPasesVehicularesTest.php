<?php

use App\Enums\SemaforoDocumental;
use App\Enums\TipoDocumento;
use App\Models\Vehiculo;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Escribe un PDF con los mismos rótulos que trae un pase real de San Rafael:
 * código de pase, placa, código interno de la unidad y fecha de caducidad.
 */
function paseDePrueba(string $carpeta, string $archivo, string $placa, string $correlativo, string $caducidad, string $interno = 'ETP24'): void
{
    Pdf::loadHTML("<p>Autorización de Circulación Vehicular UNIDAD MINERA SAN RAFAEL</p>
        <p>Código de Pase</p><p>2026-{$placa}-{$correlativo}</p>
        <p>Empresa</p><p>TRANSPORTES PATY</p><p>Placa</p><p>{$placa}</p>
        <p>Cod. Unidad interno</p><p>{$interno}</p><p>Color</p><p>AZUL</p>
        <p>Fecha de Caducidad</p><p>{$caducidad}</p>
        <p>Lugar de Acceso</p><p>TRANSPORTE DE CONCENTRADO</p>")
        ->save("{$carpeta}/{$archivo}");
}

beforeEach(function (): void {
    Storage::fake('public');
    $this->carpeta = sys_get_temp_dir().'/pases-'.uniqid();
    File::makeDirectory($this->carpeta);
});

afterEach(function (): void {
    File::deleteDirectory($this->carpeta);
});

it('adjunta el pase al tracto leyendo la placa, el código y la caducidad del texto', function (): void {
    $tracto = Vehiculo::factory()->create(['placa' => 'BSE-726']);
    // El nombre del archivo dice otra placa: manda lo que figura en el pase.
    paseDePrueba($this->carpeta, 'PASE_VEHICULAR_XXX000.pdf', 'BSE726', '7478', '31/12/2026');

    $this->artisan('transpaty:importar-pases', ['ruta' => $this->carpeta])->assertSuccessful();

    $documento = $tracto->documentoDe(TipoDocumento::PaseVehicular);

    expect($documento)->not->toBeNull()
        ->and($documento->numero)->toBe('2026-BSE726-7478')
        ->and($documento->fecha_vencimiento->format('Y-m-d'))->toBe('2026-12-31')
        ->and($documento->observaciones)->toContain('San Rafael')->toContain('ETP24')
        ->and($documento->getFirstMedia('archivo')?->file_name)->toBe('pase_vehicular_BSE726.pdf');
});

it('se queda con el pase que caduca más tarde cuando una placa trae dos', function (): void {
    $tracto = Vehiculo::factory()->create(['placa' => 'VEP-796']);
    paseDePrueba($this->carpeta, 'a_renovado.pdf', 'VEP796', '7600', '31/12/2026');
    paseDePrueba($this->carpeta, 'b_viejo.pdf', 'VEP796', '7354', '31/10/2026');

    $this->artisan('transpaty:importar-pases', ['ruta' => $this->carpeta])->assertSuccessful();

    expect($tracto->documentos()->where('tipo', TipoDocumento::PaseVehicular)->count())->toBe(1)
        ->and($tracto->documentoDe(TipoDocumento::PaseVehicular)->numero)->toBe('2026-VEP796-7600');
});

it('no vuelve a cargar lo que ya está y no escribe nada en seco', function (): void {
    $tracto = Vehiculo::factory()->create(['placa' => 'BSE-726']);
    paseDePrueba($this->carpeta, 'PASE_VEHICULAR_BSE726.pdf', 'BSE726', '7478', '31/12/2026');

    $this->artisan('transpaty:importar-pases', ['ruta' => $this->carpeta, '--dry-run' => true])
        ->expectsOutputToContain('[dry-run] Cargados: 1')
        ->assertSuccessful();

    expect($tracto->documentoDe(TipoDocumento::PaseVehicular))->toBeNull();

    $this->artisan('transpaty:importar-pases', ['ruta' => $this->carpeta])->assertSuccessful();
    $this->artisan('transpaty:importar-pases', ['ruta' => $this->carpeta])
        ->expectsOutputToContain('Cargados: 0 · ya estaban: 1')
        ->assertSuccessful();

    expect($tracto->fresh()->documentoDe(TipoDocumento::PaseVehicular)->getMedia('archivo'))->toHaveCount(1);
});

it('avisa las placas que no están en la flota, los PDF que no son pases y los tractos sin pase', function (): void {
    Vehiculo::factory()->create(['placa' => 'TCD-879']);
    Vehiculo::factory()->carreta()->create(['placa' => 'VGB-985']);
    paseDePrueba($this->carpeta, 'PASE_VEHICULAR_ZZZ999.pdf', 'ZZZ999', '7001', '31/12/2026');
    Pdf::loadHTML('<p>Constancia de otra cosa</p>')->save("{$this->carpeta}/otro.pdf");

    $this->artisan('transpaty:importar-pases', ['ruta' => $this->carpeta])
        ->expectsOutputToContain('ZZZ999: tiene pase (2026-ZZZ999-7001) pero no está en la flota')
        ->expectsOutputToContain('otro.pdf no parece un pase vehicular')
        ->expectsOutputToContain('Tractos sin pase vehicular (1): TCD-879')
        ->assertSuccessful();
});

it('no exige el pase en el semáforo documental pero lo muestra en el expediente', function (): void {
    $tracto = Vehiculo::factory()->create(['placa' => 'BSE-726']);

    foreach ($tracto->tipo->documentosObligatorios() as $tipo) {
        $tracto->documentos()->create(['tipo' => $tipo, 'fecha_vencimiento' => now()->addYear()]);
    }

    expect($tracto->fresh()->estadoDocumental()['semaforo'])->toBe(SemaforoDocumental::Verde->value);

    $tracto->documentos()->create([
        'tipo' => TipoDocumento::PaseVehicular,
        'fecha_vencimiento' => now()->subDay(),
    ]);

    $tracto = $tracto->fresh();
    $ranura = collect($tracto->ranurasDocumentales())->firstWhere('tipo', TipoDocumento::PaseVehicular->value);

    expect($tracto->estadoDocumental()['semaforo'])->toBe(SemaforoDocumental::Verde->value)
        ->and($ranura['label'])->toBe('Pase vehicular (San Rafael)')
        ->and($ranura['obligatorio'])->toBeFalse()
        ->and($ranura['estado'])->toBe('vencido');
});
