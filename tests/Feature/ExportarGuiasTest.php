<?php

use App\Models\Viaje;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    foreach (['admin', 'visor', 'conductor'] as $role) {
        Role::findOrCreate($role, 'web');
    }
});

function guiaEmitida(string $numero, string $fecha, array $atributos = []): Viaje
{
    return Viaje::factory()->create([
        'numero_gr' => $numero,
        'fecha_emision' => "{$fecha} 10:00:00",
        'fecha_traslado' => $fecha,
        ...$atributos,
    ]);
}

/**
 * @return array{guias: Worksheet, correlativos: Worksheet}
 */
function hojasDeGuias(array $query = []): array
{
    $respuesta = actingAs(actorConRol('admin'))->get(route('viajes.exportar', $query));
    $respuesta->assertSuccessful();

    $libro = IOFactory::load($respuesta->baseResponse->getFile()->getPathname());

    return ['guias' => $libro->getSheetByName('Guías'), 'correlativos' => $libro->getSheetByName('Correlativos')];
}

/**
 * Los valores de una columna de la hoja, desde la primera fila de datos.
 *
 * @return list<mixed>
 */
function columnaDe(Worksheet $hoja, string $columna): array
{
    $valores = [];

    for ($fila = 5; $fila <= $hoja->getHighestDataRow(); $fila++) {
        $valores[] = $hoja->getCell("{$columna}{$fila}")->getValue();
    }

    return $valores;
}

it('filtra el listado por el mes de emisión', function (): void {
    guiaEmitida('EG03-00000010', '2026-10-31');
    guiaEmitida('EG03-00000011', '2026-11-01');
    guiaEmitida('EG03-00000012', '2026-11-30');
    guiaEmitida('EG03-00000013', '2026-12-01');

    actingAs(actorConRol('admin'))
        ->get(route('viajes.index', ['mes' => '2026-11']))
        ->assertInertia(fn ($page) => $page
            ->where('filtros.mes', '2026-11')
            ->has('viajes.data', 2)
            ->has('meses', 3));

    actingAs(actorConRol('admin'))
        ->get(route('viajes.index', ['desde' => '2026-11-30', 'hasta' => '2026-12-01']))
        ->assertInertia(fn ($page) => $page->has('viajes.data', 2));
});

it('exporta las GR del periodo ordenadas por número, con las anuladas', function (): void {
    guiaEmitida('EG03-00000012', '2026-11-03');
    guiaEmitida('EG03-00000010', '2026-11-01');
    guiaEmitida('EG03-00000011', '2026-11-02')
        ->forceFill(['anulada_at' => now(), 'motivo_anulacion' => 'Placa mal escrita'])->save();
    guiaEmitida('EG03-00000020', '2026-12-01');

    ['guias' => $guias] = hojasDeGuias(['mes' => '2026-11']);

    expect(columnaDe($guias, 'C'))->toBe(['EG03-00000010', 'EG03-00000011', 'EG03-00000012'])
        ->and(columnaDe($guias, 'D'))->toBe(['Vigente', 'Anulada', 'Vigente'])
        ->and($guias->getCell('A1')->getValue())->toBe('Guías de remisión emitidas en noviembre 2026');
});

it('respeta los demás filtros de la pantalla', function (): void {
    guiaEmitida('EG03-00000010', '2026-11-01', ['cliente' => 'MINSUR S.A.']);
    guiaEmitida('EG03-00000011', '2026-11-02', ['cliente' => 'OTRO S.A.C.']);

    ['guias' => $guias] = hojasDeGuias(['mes' => '2026-11', 'cliente' => 'MINSUR S.A.']);

    expect(columnaDe($guias, 'C'))->toBe(['EG03-00000010']);
});

it('marca los números que faltan y los que están en otro periodo', function (): void {
    guiaEmitida('EG03-00000009', '2026-10-31');
    guiaEmitida('EG03-00000010', '2026-11-01');
    // 11 y 12 no existen en ningún lado.
    guiaEmitida('EG03-00000013', '2026-11-05');
    // El 14 se emitió en diciembre: está, pero fuera del periodo.
    guiaEmitida('EG03-00000014', '2026-12-01');
    guiaEmitida('EG03-00000015', '2026-11-28', ['cliente' => 'OTRO S.A.C.']);

    // El filtro de cliente no esconde el 15 del análisis de correlativos.
    ['correlativos' => $hoja] = hojasDeGuias(['mes' => '2026-11', 'cliente' => 'MINSUR S.A.']);

    expect($hoja->getCell('A5')->getValue())->toBe('EG03')
        ->and($hoja->getCell('B5')->getValue())->toBe('EG03-00000010')
        ->and($hoja->getCell('C5')->getValue())->toBe('EG03-00000015')
        ->and($hoja->getCell('E5')->getValue())->toBe(3)
        ->and($hoja->getCell('H5')->getValue())->toBe(2)
        ->and($hoja->getCell('I5')->getValue())->toBe('EG03-00000009');

    // Detalle: título en la fila 7, encabezado en la 8.
    expect([$hoja->getCell('B9')->getValue(), $hoja->getCell('C9')->getValue(), $hoja->getCell('D9')->getValue()])
        ->toBe(['EG03-00000011', 'EG03-00000012', 2])
        ->and($hoja->getCell('B10')->getValue())->toBe('EG03-00000014')
        ->and($hoja->getCell('E10')->getValue())->toContain('01/12/2026');
});

it('reconoce el mismo número escrito con y sin ceros como repetido', function (): void {
    guiaEmitida('EG07-00000217', '2026-11-01');
    guiaEmitida('EG07-218', '2026-11-02');
    guiaEmitida('EG07-00000218', '2026-11-03');

    ['correlativos' => $hoja] = hojasDeGuias(['mes' => '2026-11']);

    expect($hoja->getCell('H5')->getValue())->toBe(0)
        ->and($hoja->getCell('E9')->getValue())->toContain('Repetida');
});

it('no deja exportar a quien no ve las guías', function (): void {
    actingAs(actorConRol('conductor'))
        ->get(route('viajes.exportar'))
        ->assertForbidden();
});
