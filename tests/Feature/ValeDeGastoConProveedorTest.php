<?php

use App\Enums\EstadoValeCompra;
use App\Models\CategoriaGasto;
use App\Models\Proveedor;
use App\Models\ValeCompra;
use App\Models\ValeGasto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

/*
 * El vale de gasto con el RUC de quien factura: es opcional, pero con él el
 * proveedor sale del padrón (o se registra solo con lo que dice SUNAT) y el
 * gasto queda en su historial, junto a los pedidos de compra.
 */
beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('local');

    config(['services.sunat_sol.ruc' => '20364000643', 'services.sunat_sol.usuario' => 'PATYGRE', 'services.sunat_sol.clave' => 'secreta']);

    $this->operaciones = actorConRol('operaciones');
    $this->gerencia = actorConRol('gerencia');
});

/** SUNAT conoce a Grifos del Sur (20100136741) y no al 20999999991. */
function sunatConoceAGrifosDelSur(): void
{
    fingirSol(tokenSol(), api: [
        'contribuyentes/20100136741' => Http::response(['datosContribuyente' => [
            'desRazonSocial' => 'Grifos del Sur S.A.C.',
            'desDireccion' => 'AV. LOS INCAS NRO. 120',
            'ubigeo' => ['desDepartamento' => 'AREQUIPA', 'desProvincia' => 'AREQUIPA', 'desDistrito' => 'AREQUIPA'],
            'contacto' => ['numTelefono1' => '054221100'],
            'codCorreo1' => 'VENTAS@GRIFOSDELSUR.PE',
            'codEstado' => '00',
            'codDomHabido' => '00',
        ]]),
        'contribuyentes/20999999991' => Http::response(['msg' => 'no existe'], 404),
    ]);
}

/**
 * Lo que manda el formulario de «Pedir vale de gasto».
 *
 * @return array<string, mixed>
 */
function pedidoDeGasto(array $extra = []): array
{
    return [
        'categoria_gasto_id' => CategoriaGasto::query()->where('nombre', 'Peajes')->value('id'),
        'concepto' => 'Lavado de la cisterna',
        'motivo' => 'La mina no deja entrar la unidad sin el lavado.',
        'monto' => 180,
        'beneficiario' => 'Lavadero de la entrada',
        ...$extra,
    ];
}

it('still takes a vale without RUC, as before', function (): void {
    Http::fake();

    actingAs($this->operaciones)->post(route('gastos.store'), pedidoDeGasto())->assertSessionHasNoErrors();

    $vale = ValeGasto::query()->latest('id')->firstOrFail();

    expect($vale->proveedor_id)->toBeNull()
        ->and($vale->beneficiario)->toBe('Lavadero de la entrada')
        ->and(Proveedor::query()->count())->toBe(0);

    Http::assertNothingSent();
});

it('links the vale to the supplier of that RUC when it is already in the padrón', function (): void {
    Http::fake();
    $proveedor = Proveedor::factory()->create(['ruc' => '20455555551', 'razon_social' => 'Lavadero Misti E.I.R.L.']);

    // El RUC llega como lo escriba la persona, con espacios o guiones.
    actingAs($this->operaciones)
        ->post(route('gastos.store'), pedidoDeGasto(['ruc' => '20455555551 ']))
        ->assertSessionHasNoErrors();

    $vale = ValeGasto::query()->latest('id')->firstOrFail();

    expect($vale->proveedor_id)->toBe($proveedor->id)
        // El nombre con que se pidió no se toca.
        ->and($vale->beneficiario)->toBe('Lavadero de la entrada')
        ->and(Proveedor::query()->count())->toBe(1);

    // Estando en el padrón no hace falta preguntarle a SUNAT.
    Http::assertNothingSent();

    actingAs($this->operaciones)->get(route('gastos.show', $vale))
        ->assertInertia(fn (Assert $page) => $page
            ->where('vale.proveedor.id', $proveedor->id)
            ->where('vale.proveedor.ruc', '20455555551')
            ->where('vale.proveedor.nombre', 'Lavadero Misti E.I.R.L.')
            ->where('puede.ponerProveedor', true)
            // Operaciones entra al almacén: tiene el enlace a la ficha.
            ->where('puede.verProveedor', true));
});

it('registers a new supplier with what SUNAT says when the RUC is new', function (): void {
    sunatConoceAGrifosDelSur();

    actingAs($this->operaciones)
        ->post(route('gastos.store'), pedidoDeGasto(['ruc' => '20100136741', 'beneficiario' => 'Grifos del Sur S.A.C.']))
        ->assertSessionHasNoErrors();

    $proveedor = Proveedor::query()->where('ruc', '20100136741')->firstOrFail();

    expect($proveedor->razon_social)->toBe('GRIFOS DEL SUR S.A.C.')
        ->and($proveedor->direccion)->toBe('AV. LOS INCAS NRO. 120 - AREQUIPA - AREQUIPA - AREQUIPA')
        ->and($proveedor->telefono)->toBe('054221100')
        ->and($proveedor->email)->toBe('ventas@grifosdelsur.pe')
        ->and($proveedor->activo)->toBeTrue()
        ->and(ValeGasto::query()->latest('id')->firstOrFail()->proveedor_id)->toBe($proveedor->id);

    // El segundo vale con el mismo RUC no lo registra otra vez.
    actingAs($this->operaciones)
        ->post(route('gastos.store'), pedidoDeGasto(['ruc' => '20100136741']))
        ->assertSessionHasNoErrors();

    expect(Proveedor::query()->count())->toBe(1)
        ->and($proveedor->gastos()->count())->toBe(2);
});

it('does not leave a ghost supplier when SUNAT does not confirm the RUC', function (): void {
    sunatConoceAGrifosDelSur();

    actingAs($this->operaciones)
        ->post(route('gastos.store'), pedidoDeGasto(['ruc' => '20999999991']))
        ->assertSessionHasErrors('ruc');

    actingAs($this->operaciones)
        ->post(route('gastos.store'), pedidoDeGasto(['ruc' => '2045']))
        ->assertSessionHasErrors('ruc');

    expect(ValeGasto::query()->count())->toBe(0)
        ->and(Proveedor::query()->count())->toBe(0);
});

it('tells who a RUC is before the vale is sent', function (): void {
    sunatConoceAGrifosDelSur();
    Proveedor::factory()->create(['ruc' => '20455555551', 'razon_social' => 'Lavadero Misti E.I.R.L.', 'nombre_comercial' => 'Lavadero Misti']);

    // Ya es proveedor: sale del padrón.
    actingAs($this->operaciones)->getJson(route('gastos.ruc', '20455555551'))
        ->assertOk()
        ->assertJson(['encontrado' => true, 'en_padron' => true, 'datos' => ['razon_social' => 'Lavadero Misti']]);

    // Es nuevo: lo dice SUNAT, y todavía no se registra nada.
    actingAs($this->operaciones)->getJson(route('gastos.ruc', '20100136741'))
        ->assertOk()
        ->assertJson(['encontrado' => true, 'en_padron' => false, 'observado' => false, 'datos' => ['razon_social' => 'Grifos del Sur S.A.C.']]);

    actingAs($this->operaciones)->getJson(route('gastos.ruc', '20999999991'))
        ->assertOk()
        ->assertJson(['encontrado' => false, 'en_padron' => false]);

    expect(Proveedor::query()->count())->toBe(1);

    // Quien no pide vales no consulta.
    actingAs(actorConRol('mecanico'))->getJson(route('gastos.ruc', '20455555551'))->assertForbidden();
});

it('lets the RUC be put on the vale later, when the invoice arrives', function (): void {
    sunatConoceAGrifosDelSur();

    actingAs($this->operaciones)->post(route('gastos.store'), pedidoDeGasto())->assertSessionHasNoErrors();
    $vale = ValeGasto::query()->latest('id')->firstOrFail();

    // Otra área no toca un vale ajeno.
    actingAs(actorConRol('rrhh'))->post(route('gastos.proveedor', $vale), ['ruc' => '20100136741'])->assertForbidden();

    actingAs($this->operaciones)->post(route('gastos.proveedor', $vale), ['ruc' => '20999999991'])->assertSessionHasErrors('ruc');
    actingAs($this->operaciones)->post(route('gastos.proveedor', $vale), ['ruc' => ''])->assertSessionHasErrors('ruc');

    actingAs($this->operaciones)->post(route('gastos.proveedor', $vale), ['ruc' => '20100136741'])->assertSessionHasNoErrors();

    $grifos = Proveedor::query()->where('ruc', '20100136741')->firstOrFail();

    expect($vale->refresh()->proveedor_id)->toBe($grifos->id)
        ->and($vale->beneficiario)->toBe('Lavadero de la entrada');

    // Gerencia lo corrige aunque no sea suyo, también ya aprobado.
    $otro = Proveedor::factory()->create(['ruc' => '20455555551']);
    actingAs($this->gerencia)->post(route('gastos.aprobar', $vale))->assertSessionHasNoErrors();
    actingAs($this->gerencia)->post(route('gastos.proveedor', $vale), ['ruc' => '20455555551'])->assertSessionHasNoErrors();

    expect($vale->refresh()->proveedor_id)->toBe($otro->id);

    // Un vale anulado ya no se toca.
    $vale->update(['anulado_at' => now(), 'anulado_por' => $this->gerencia->id, 'motivo_anulacion' => 'Se pidió por error']);

    actingAs($this->gerencia)->post(route('gastos.proveedor', $vale), ['ruc' => '20100136741'])->assertForbidden();
    expect($this->gerencia->can('ponerProveedor', $vale))->toBeFalse();
});

it('shows the expense under the name and RUC of the supplier in the register', function (): void {
    $proveedor = Proveedor::factory()->create(['ruc' => '20455555551', 'razon_social' => 'Lavadero Misti E.I.R.L.', 'nombre_comercial' => null]);
    $conRuc = ValeGasto::factory()->aprobado()->for($proveedor)->create(['beneficiario' => 'Lavadero de la entrada']);
    $sinRuc = ValeGasto::factory()->aprobado()->create(['beneficiario' => 'Conductor Juan Pérez']);

    actingAs($this->gerencia)->get(route('compras-gastos.index'))
        ->assertInertia(function (Assert $page) use ($conRuc, $sinRuc): void {
            $filas = collect($page->toArray()['props']['egresos']['data'])->keyBy('numero');

            expect($filas[$conRuc->numero()]['a_quien'])->toBe('Lavadero Misti E.I.R.L.')
                ->and($filas[$conRuc->numero()]['ruc'])->toBe('20455555551')
                ->and($filas[$conRuc->numero()]['proveedor_id'])->toBe($conRuc->proveedor_id)
                ->and($filas[$sinRuc->numero()]['a_quien'])->toBe('Conductor Juan Pérez')
                ->and($filas[$sinRuc->numero()]['ruc'])->toBeNull();
        });

    // Se encuentra por el RUC o por la razón social.
    actingAs($this->gerencia)->get(route('compras-gastos.index', ['buscar' => '20455555551']))
        ->assertInertia(fn (Assert $page) => $page->has('egresos.data', 1)->where('egresos.data.0.numero', $conRuc->numero()));
});

it('adds the expenses to the history of the supplier, next to its purchase orders', function (): void {
    travelTo('2026-12-03 15:00:00');
    $proveedor = Proveedor::factory()->create(['ruc' => '20455555551', 'razon_social' => 'Lavadero Misti E.I.R.L.']);

    ValeCompra::factory()->for($proveedor)->create([
        'estado' => EstadoValeCompra::Aprobado, 'aprobado_at' => now(), 'total' => 1000, 'created_at' => '2026-11-10 15:00:00',
    ]);
    $pagado = ValeGasto::factory()->aprobado()->for($proveedor)->create(['monto' => 180, 'created_at' => '2026-11-20 15:00:00']);
    $porPagar = ValeGasto::factory()->aprobado()->for($proveedor)->create(['monto' => 70]);
    // Ni lo que espera aprobación ni lo de otro cuenta como comprado.
    $pedido = ValeGasto::factory()->for($proveedor)->create(['monto' => 40]);
    ValeGasto::factory()->aprobado()->create(['monto' => 999]);

    actingAs($this->gerencia)
        ->post(route('gastos.pagar', $pagado), [
            'fecha' => '2026-12-02', 'medio' => 'transferencia', 'numero_operacion' => '00458712',
            'voucher' => UploadedFile::fake()->image('voucher.jpg', 600, 800),
        ])
        ->assertSessionHasNoErrors();

    actingAs($this->gerencia)
        ->get(route('almacen.proveedores.show', $proveedor))
        ->assertInertia(fn (Assert $page) => $page
            ->where('compras.resumen.documentos', 3)
            ->where('compras.resumen.por_aprobar', 1)
            ->where('compras.resumen.primero', '2026-11-10')
            ->where('compras.resumen.ultimo', '2026-12-03')
            ->where('compras.resumen.ultimo_pago', '2026-12-02')
            ->where('compras.resumen.montos.0.comprado', 1250)
            ->where('compras.resumen.montos.0.pagado', 180)
            ->where('compras.resumen.montos.0.por_pagar', 1070)
            // Del más nuevo al más viejo, pedidos y vales mezclados.
            ->has('compras.documentos', 4)
            ->where('compras.documentos.0.numero', $pedido->numero())
            ->where('compras.documentos.1.numero', $porPagar->numero())
            ->where('compras.documentos.2.numero', $pagado->numero())
            ->where('compras.documentos.2.estado', 'pagado')
            ->where('compras.documentos.3.tipo', 'compra')
            ->has('compras.pagos', 1)
            ->where('compras.pagos.0.pedido', $pagado->numero())
            ->where('compras.pagos.0.monto', 180)
            ->where('compras.pagos.0.numero_operacion', '00458712')
            ->where('compras.pagos.0.anoto', $this->gerencia->name)
            ->whereNot('compras.pagos.0.voucher_url', null));

    // En el listado cuenta lo firme: un pedido y dos vales.
    actingAs($this->gerencia)
        ->get(route('almacen.proveedores.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('proveedores.data.0.pedidos.documentos', 3)
            ->where('proveedores.data.0.pedidos.montos.0.por_pagar', 1070));
});

it('shows each one only what it may see of a supplier', function (): void {
    $proveedor = Proveedor::factory()->create(['razon_social' => 'Alfa Servicios']);
    $frecuente = Proveedor::factory()->create(['razon_social' => 'Zeta Lavados']);

    ValeCompra::factory()->for($proveedor)->create(['estado' => EstadoValeCompra::Aprobado, 'aprobado_at' => now(), 'total' => 1000]);
    ValeGasto::factory()->aprobado()->for($proveedor)->create(['monto' => 180]);
    ValeGasto::factory()->aprobado()->count(3)->for($frecuente)->create(['monto' => 50]);

    // Operaciones ve los pedidos de compra, no los vales de las otras áreas.
    actingAs($this->operaciones)
        ->get(route('almacen.proveedores.show', $proveedor))
        ->assertInertia(fn (Assert $page) => $page
            ->where('compras.resumen.documentos', 1)
            ->where('compras.resumen.montos.0.comprado', 1000)
            ->has('compras.documentos', 1));

    actingAs($this->operaciones)
        ->get(route('almacen.proveedores.index', ['orden' => 'frecuentes']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('proveedores.data.0.razon_social', 'Alfa Servicios')
            ->where('proveedores.data.1.pedidos.documentos', 0));

    // Gerencia ve todo: por los vales, Zeta es el más frecuente.
    actingAs($this->gerencia)
        ->get(route('almacen.proveedores.index', ['orden' => 'frecuentes']))
        ->assertInertia(fn (Assert $page) => $page
            ->where('proveedores.data.0.razon_social', 'Zeta Lavados')
            ->where('proveedores.data.0.pedidos.documentos', 3)
            ->where('proveedores.data.1.pedidos.documentos', 2));
});

it('still prints the sheet of a vale that carries a RUC', function (): void {
    $proveedor = Proveedor::factory()->create(['ruc' => '20455555551']);
    $vale = ValeGasto::factory()->aprobado()->for($proveedor)->create(['solicitado_por' => $this->operaciones->id]);

    actingAs($this->operaciones)->get(route('gastos.pdf', $vale))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');
});
