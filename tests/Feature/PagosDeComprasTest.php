<?php

use App\Enums\TipoAlerta;
use App\Models\Articulo;
use App\Models\ConfiguracionAlerta;
use App\Models\CuentaBancaria;
use App\Models\EnvioWhatsapp;
use App\Models\PagoCompra;
use App\Models\Proveedor;
use App\Models\User;
use App\Models\ValeCompra;
use App\Notifications\Alerta;
use App\Services\AvisosPorWhatsapp;
use App\Services\FirmaDeVales;
use App\Services\PdfDelPedido;
use App\Services\WhatsappServicio;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;

/*
 * El pago de una compra: el pedido dice cómo se paga, gerencia se entera
 * por la alerta y lo aprueba desde el enlace, y quien hace la transferencia
 * anota el pago con su voucher. Transpaty no mueve dinero: solo lo anota.
 */
beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-11-19 17:00:00'));
    Storage::fake('public');
    Storage::fake('local');

    config(['transpaty.compras.clave_firma' => app(FirmaDeVales::class)->generarClaves()['privada']]);

    $this->almacen = actorConRol('almacen');
    $this->gerencia = actorConRol('gerencia');
    $this->contador = actorConRol('contador');
    // Las compras las paga gerencia: otro gerente, distinto del que aprueba.
    $this->otroGerente = actorConRol('gerencia');
    $this->proveedor = Proveedor::factory()->create(['cuenta_pago' => 'BCP soles 215-1234567-0-12']);
});

/** Un pedido de compra por S/ 400, pedido por el almacén. */
function pedidoDe400(User $quien, Proveedor $proveedor, array $extra = []): ValeCompra
{
    actingAs($quien)
        ->post(route('almacen.compras.store'), [
            'tipo' => 'normal',
            'proveedor_id' => $proveedor->id,
            'moneda' => 'PEN',
            'motivo' => 'Reposición de filtros',
            'sustento_precio' => 'Precio de lista del proveedor.',
            'detalles' => [['es_servicio' => false, 'articulo_id' => Articulo::factory()->create()->id, 'cantidad' => 4, 'precio_unitario' => 100]],
            ...$extra,
        ])
        ->assertSessionHasNoErrors();

    return ValeCompra::query()->latest('id')->firstOrFail();
}

function voucherDePrueba(): UploadedFile
{
    return UploadedFile::fake()->image('voucher.jpg', 600, 800);
}

it('tells gerencia there is an order to approve, with the link to it', function (): void {
    Notification::fake();

    $pedido = pedidoDe400($this->almacen, $this->proveedor);

    Notification::assertSentTo(
        $this->gerencia,
        Alerta::class,
        fn (Alerta $alerta): bool => $alerta->tipo === TipoAlerta::PedidoPorAprobar
            && str_contains($alerta->titulo, $pedido->numero())
            && str_contains($alerta->titulo, '400.00')
            && $alerta->url === route('almacen.compras.show', $pedido),
    );
    // Quien pidió no recibe su propio aviso.
    Notification::assertNotSentTo($this->almacen, Alerta::class);

    // Al aprobarse, quien compra se entera. Contabilidad no: no lleva compras.
    actingAs($this->gerencia)->post(route('almacen.compras.aprobar', $pedido))->assertSessionHasNoErrors();

    Notification::assertSentTo($this->almacen, Alerta::class, fn (Alerta $alerta): bool => $alerta->tipo === TipoAlerta::PedidoResuelto);
    Notification::assertNotSentTo($this->contador, Alerta::class);
});

it('tells whoever asked that the order was approved, even if its role is not on the list', function (): void {
    ConfiguracionAlerta::factory()->create([
        'tipo' => TipoAlerta::PedidoResuelto, 'activa' => true, 'por_app' => true, 'por_whatsapp' => false, 'roles' => ['contador'], 'usuarios' => [], 'areas' => [],
    ]);
    $pedido = pedidoDe400($this->almacen, $this->proveedor);

    Notification::fake();
    actingAs($this->gerencia)->post(route('almacen.compras.aprobar', $pedido))->assertSessionHasNoErrors();

    Notification::assertSentTo($this->almacen, Alerta::class, fn (Alerta $alerta): bool => $alerta->tipo === TipoAlerta::PedidoResuelto);
    Notification::assertNotSentTo($this->gerencia, Alerta::class);
});

it('tells operaciones about approved orders where nobody has the warehouse role', function (): void {
    $operaciones = actorConRol('operaciones');
    $pedido = pedidoDe400($this->almacen, $this->proveedor);

    Notification::fake();
    actingAs($this->gerencia)->post(route('almacen.compras.aprobar', $pedido))->assertSessionHasNoErrors();

    Notification::assertSentTo($operaciones, Alerta::class, fn (Alerta $alerta): bool => $alerta->tipo === TipoAlerta::PedidoResuelto);
});

it('only lets gerencia approve from the link', function (): void {
    $pedido = pedidoDe400($this->almacen, $this->proveedor);

    // Sin sesión, el enlace lleva a iniciar sesión.
    auth()->logout();
    $this->get(route('almacen.compras.show', $pedido))->assertRedirect(route('login'));

    // Contabilidad no lleva las compras: ni las ve.
    actingAs($this->contador)->get(route('almacen.compras.show', $pedido))->assertForbidden();
    actingAs($this->contador)->post(route('almacen.compras.aprobar', $pedido))->assertForbidden();
    actingAs($this->contador)->get(route('almacen.compras.index'))->assertForbidden();

    actingAs($this->gerencia)
        ->get(route('almacen.compras.show', $pedido))
        ->assertInertia(fn (Assert $page) => $page->where('puede.aprobar', true)->where('vale.pago', null));
});

it('records a cash-down purchase as paid with its voucher', function (): void {
    $pedido = pedidoDe400($this->almacen, $this->proveedor);
    $cuenta = CuentaBancaria::factory()->create();
    $pago = fn (array $extra = []): array => [
        'fecha' => '2026-11-19', 'monto' => 400, 'medio' => 'transferencia', 'cuenta_bancaria_id' => $cuenta->id,
        'numero_operacion' => '00458712', 'voucher' => voucherDePrueba(), ...$extra,
    ];

    // Sin aprobar no hay nada que pagar.
    actingAs($this->gerencia)->post(route('almacen.compras.pagos.store', $pedido), $pago())->assertForbidden();

    actingAs($this->gerencia)->post(route('almacen.compras.aprobar', $pedido))->assertSessionHasNoErrors();

    actingAs($this->gerencia)
        ->get(route('almacen.compras.show', $pedido))
        ->assertInertia(fn (Assert $page) => $page
            ->where('puede.pagar', true)
            ->where('vale.forma_pago', 'Contado')
            ->where('vale.pago.por_pagar', 400)
            ->where('vale.pago.vence_el', '2026-11-19')
            ->where('vale.pago.cuenta_proveedor', 'BCP soles 215-1234567-0-12'));

    // Quien pidió no paga; una transferencia lleva operación y voucher; no se paga de más.
    actingAs($this->almacen)->post(route('almacen.compras.pagos.store', $pedido), $pago())->assertForbidden();
    actingAs($this->gerencia)->post(route('almacen.compras.pagos.store', $pedido), $pago(['numero_operacion' => null, 'voucher' => null]))->assertSessionHasErrors(['numero_operacion', 'voucher']);
    actingAs($this->gerencia)->post(route('almacen.compras.pagos.store', $pedido), $pago(['monto' => 450]))->assertSessionHasErrors('monto');

    actingAs($this->gerencia)->post(route('almacen.compras.pagos.store', $pedido), $pago())->assertSessionHasNoErrors();

    expect($pedido->refresh()->pagado())->toBe(400.0)
        ->and($pedido->tienePagoPendiente())->toBeFalse()
        ->and($pedido->pagos()->sole()->voucher_id)->not->toBeNull();

    actingAs($this->otroGerente)
        ->get(route('almacen.compras.show', $pedido))
        ->assertInertia(fn (Assert $page) => $page
            ->where('vale.pago.por_pagar', 0)
            ->where('vale.pago.pagos.0.numero_operacion', '00458712')
            ->where('vale.pago.pagos.0.registro', $this->gerencia->name));
});

it('pays a credit purchase in parts, by its due date, and voids a wrong payment', function (): void {
    $pedido = pedidoDe400($this->almacen, $this->proveedor, ['forma_pago' => 'credito', 'dias_credito' => 30]);
    actingAs($this->gerencia)->post(route('almacen.compras.aprobar', $pedido))->assertSessionHasNoErrors();

    expect($pedido->refresh()->pagoVenceEl()?->toDateString())->toBe('2026-12-19');

    // Otro gerente anota un adelanto en efectivo: sin operación ni voucher.
    actingAs($this->otroGerente)
        ->post(route('almacen.compras.pagos.store', $pedido), ['fecha' => '2026-11-19', 'monto' => 150, 'medio' => 'efectivo'])
        ->assertSessionHasNoErrors();

    expect($pedido->refresh()->porPagar())->toBe(250.0)->and($pedido->tienePagoPendiente())->toBeTrue();

    // Aparece en «Por pagar» de la portada, para quien paga.
    actingAs($this->otroGerente)
        ->get(route('almacen.compras.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('porPagar.0.id', $pedido->id)
            ->where('porPagar.0.por_pagar', 250)
            ->where('porPagar.0.vence_el', '2026-12-19'));

    // Se anotó mal: se anula con su motivo y vuelve a deberse todo.
    actingAs($this->otroGerente)
        ->post(route('almacen.compras.pagos.anular', [$pedido, $pedido->pagos()->sole()]), ['motivo' => 'Era de otro pedido'])
        ->assertSessionHasNoErrors();

    expect($pedido->refresh()->porPagar())->toBe(400.0);

    actingAs($this->almacen)
        ->post(route('almacen.compras.store'), [
            'tipo' => 'normal', 'proveedor_id' => $this->proveedor->id, 'moneda' => 'PEN', 'motivo' => 'Otra compra a crédito',
            'sustento_precio' => 'Precio de lista del proveedor.', 'forma_pago' => 'credito',
            'detalles' => [['es_servicio' => false, 'articulo_id' => Articulo::factory()->create()->id, 'cantidad' => 1, 'precio_unitario' => 10]],
        ])
        ->assertSessionHasErrors('dias_credito');
});

it('tells whoever scans the QR how much of the order is already paid', function (): void {
    $pedido = pedidoDe400($this->almacen, $this->proveedor);
    actingAs($this->gerencia)->post(route('almacen.compras.aprobar', $pedido))->assertSessionHasNoErrors();

    $pagoEn = fn (): array => \Pest\Laravel\get(route('vales.verificar', $pedido->codigo_publico))->viewData('page')['props']['vale'];

    expect($pagoEn())->toMatchArray(['pagado' => 0.0, 'por_pagar' => 400.0, 'pagado_completo' => false, 'ultimo_pago_el' => null]);

    $parcial = PagoCompra::factory()->create(['vale_compra_id' => $pedido->id, 'monto' => 150, 'fecha' => '2026-11-19']);

    expect($pagoEn())->toMatchArray(['pagado' => 150.0, 'por_pagar' => 250.0, 'pagado_completo' => false]);

    PagoCompra::factory()->create(['vale_compra_id' => $pedido->id, 'monto' => 250, 'fecha' => '2026-11-20']);

    // Pagado entero y sin recibir: sigue sirviendo para entregar, pero avisa que no se cobra otra vez.
    expect($pagoEn())->toMatchArray(['pagado' => 400.0, 'por_pagar' => 0.0, 'pagado_completo' => true, 'valido' => true])
        ->and(substr((string) $pagoEn()['ultimo_pago_el'], 0, 10))->toBe('2026-11-20');

    // Un pago anulado deja de contar.
    $parcial->update(['anulado_at' => now(), 'motivo_anulacion' => 'Se anotó dos veces']);

    expect($pagoEn())->toMatchArray(['pagado' => 250.0, 'por_pagar' => 150.0, 'pagado_completo' => false]);
});

it('records a payment made in several bank operations, each with its own voucher', function (): void {
    Notification::fake();

    $pedido = pedidoDe400($this->almacen, $this->proveedor);
    actingAs($this->gerencia)->post(route('almacen.compras.aprobar', $pedido))->assertSessionHasNoErrors();

    $pago = fn (array $operaciones): array => ['fecha' => '2026-11-19', 'medio' => 'deposito', 'operaciones' => $operaciones];
    $operacion = fn (float $monto, ?string $numero): array => ['monto' => $monto, 'numero_operacion' => $numero, 'voucher' => voucherDePrueba()];

    // Cada operación lleva su número y su voucher, sin repetirse, y entre todas no pasan lo que falta.
    actingAs($this->gerencia)
        ->post(route('almacen.compras.pagos.store', $pedido), $pago([$operacion(250, '405005'), ['monto' => 150]]))
        ->assertSessionHasErrors(['operaciones.1.numero_operacion', 'operaciones.1.voucher']);
    actingAs($this->gerencia)
        ->post(route('almacen.compras.pagos.store', $pedido), $pago([$operacion(250, '405005'), $operacion(150, '405005')]))
        ->assertSessionHasErrors('operaciones.1.numero_operacion');
    actingAs($this->gerencia)
        ->post(route('almacen.compras.pagos.store', $pedido), $pago([$operacion(250, '405005'), $operacion(200, '405003')]))
        ->assertSessionHasErrors('operaciones');

    expect($pedido->pagos()->count())->toBe(0);

    actingAs($this->gerencia)
        ->post(route('almacen.compras.pagos.store', $pedido), $pago([$operacion(250, '405005'), $operacion(150, '405003')]))
        ->assertSessionHasNoErrors();

    $pagos = $pedido->refresh()->pagos()->get();

    expect($pedido->porPagar())->toBe(0.0)
        ->and($pagos->pluck('numero_operacion')->all())->toBe(['405005', '405003'])
        ->and($pagos->map(fn (PagoCompra $anotado): float => (float) $anotado->monto)->all())->toBe([250.0, 150.0])
        ->and($pagos->pluck('voucher_id')->filter()->unique())->toHaveCount(2)
        ->and($pagos->every(fn (PagoCompra $anotado): bool => $anotado->medio->value === 'deposito'))->toBeTrue();

    // Un solo aviso, por el total de lo anotado.
    $avisos = Notification::sent($this->almacen, Alerta::class, fn (Alerta $alerta): bool => $alerta->tipo === TipoAlerta::PagoRegistrado);

    expect($avisos)->toHaveCount(1)
        ->and($avisos->first()->titulo)->toContain('400.00');
});

it('does not let a paid order be corrected or voided until its payments are voided', function (): void {
    $pedido = pedidoDe400($this->almacen, $this->proveedor);
    actingAs($this->gerencia)->post(route('almacen.compras.aprobar', $pedido))->assertSessionHasNoErrors();
    $pago = PagoCompra::factory()->create(['vale_compra_id' => $pedido->id, 'monto' => 400, 'fecha' => '2026-11-19']);
    $admin = actorConRol('admin');

    actingAs($this->almacen)->get(route('almacen.compras.edit', $pedido))->assertForbidden();
    actingAs($admin)->post(route('almacen.compras.anular', $pedido), ['motivo' => 'Ya no hace falta'])->assertForbidden();
    actingAs($this->almacen)
        ->get(route('almacen.compras.show', $pedido))
        ->assertInertia(fn (Assert $page) => $page->where('puede.corregir', false)->where('puede.anular', false));

    // Anulado el pago, el pedido vuelve a poder corregirse y anularse.
    actingAs($this->gerencia)->post(route('almacen.compras.pagos.anular', [$pedido, $pago]), ['motivo' => 'Se anotó por error'])->assertSessionHasNoErrors();

    actingAs($this->almacen)->get(route('almacen.compras.edit', $pedido))->assertOk();
    actingAs($admin)->post(route('almacen.compras.anular', $pedido), ['motivo' => 'Ya no hace falta'])->assertSessionHasNoErrors();
});

it('builds the PDF of an approved order and sends it as a WhatsApp document', function (): void {
    config(['transpaty.whatsapp.url' => 'http://whatsapp.test', 'transpaty.whatsapp.token' => 'token-de-prueba']);
    Http::fake(['whatsapp.test/enviar' => Http::response(['id' => 'DOC1'])]);

    $pedido = pedidoDe400($this->almacen, $this->proveedor);
    actingAs($this->gerencia)->post(route('almacen.compras.aprobar', $pedido))->assertSessionHasNoErrors();

    $pdf = app(PdfDelPedido::class);
    $binario = $pdf->binario($pedido->refresh());

    expect($binario)->toStartWith('%PDF')
        ->and($pdf->nombre($pedido))->toBe("pedido-de-compra-{$pedido->numero()}.pdf");

    // La descarga del pedido sigue saliendo igual.
    actingAs($this->almacen)->get(route('almacen.compras.pdf', $pedido))->assertOk()->assertHeader('content-type', 'application/pdf');

    expect(app(WhatsappServicio::class)->enviarDocumento('51987654321', 'Pedido aprobado', $binario, $pdf->nombre($pedido)))->toBe('DOC1');

    Http::assertSent(fn ($request): bool => $request->url() === 'http://whatsapp.test/enviar'
        && $request['numero'] === '51987654321'
        && $request['texto'] === 'Pedido aprobado'
        && $request['documento']['nombre'] === $pdf->nombre($pedido)
        && $request['documento']['mime'] === 'application/pdf'
        && str_starts_with((string) base64_decode($request['documento']['base64']), '%PDF'));
});

it('tells whoever scans the QR which step the order is at: approve, pay or receive', function (): void {
    $pedido = pedidoDe400($this->almacen, $this->proveedor);
    $etapa = fn (): string => \Pest\Laravel\get(route('vales.verificar', $pedido->codigo_publico))->viewData('page')['props']['vale']['etapa'];

    expect($etapa())->toBe('por_aprobar');

    actingAs($this->gerencia)->post(route('almacen.compras.aprobar', $pedido))->assertSessionHasNoErrors();
    expect($etapa())->toBe('por_pagar');

    $pago = PagoCompra::factory()->create(['vale_compra_id' => $pedido->id, 'monto' => 400, 'fecha' => '2026-11-19']);
    expect($etapa())->toBe('por_recibir');

    $articulo = $pedido->detalles()->sole()->articulo_id;
    actingAs($this->almacen)
        ->post(route('almacen.compras.recibir', $pedido), ['fecha' => '2026-11-19', 'detalles' => [['articulo_id' => $articulo, 'cantidad' => 4]]])
        ->assertSessionHasNoErrors();
    expect($etapa())->toBe('completo');

    // A crédito la mercadería llega antes que el pago.
    $pago->update(['anulado_at' => now(), 'motivo_anulacion' => 'Se anotó por error']);
    expect($etapa())->toBe('recibido_por_pagar');
});

it('sends gerencia the order to approve by WhatsApp with its quotation attached', function (): void {
    Queue::fake();
    config(['transpaty.whatsapp.url' => 'http://whatsapp.test', 'transpaty.whatsapp.token' => 'token-de-prueba']);
    Http::fake(['whatsapp.test/enviar' => Http::response(['id' => 'WA1'])]);
    $this->gerencia->update(['celular' => '987654321']);
    $this->contador->update(['celular' => '987654322']);

    foreach ([[TipoAlerta::PedidoPorAprobar, 'gerencia'], [TipoAlerta::PedidoResuelto, 'contador'], [TipoAlerta::PagoRegistrado, 'contador']] as [$tipo, $rol]) {
        ConfiguracionAlerta::factory()->create(['tipo' => $tipo, 'por_app' => true, 'por_whatsapp' => true, 'roles' => [$rol]]);
    }

    $pedido = pedidoDe400($this->almacen, $this->proveedor, ['cotizaciones' => [UploadedFile::fake()->createWithContent('cotizacion.pdf', "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n")]]);
    $cotizacion = $pedido->getMedia('cotizaciones')->sole();
    $porAprobar = EnvioWhatsapp::query()->sole();

    expect($porAprobar->numero)->toBe('51987654321')
        ->and($porAprobar->adjunto_media_id)->toBe($cotizacion->id)
        ->and($porAprobar->texto)->toStartWith("🛒 *Pedido de compra por aprobar*\n*{$pedido->numero()}* · *S/ 400.00* · Contado\n\n🏪 ")
        ->and($porAprobar->texto)->toContain("👤 Pidió: {$this->almacen->name}")
        ->and($porAprobar->texto)->toContain('— S/ 100.00')
        ->and($porAprobar->texto)->toContain('📎 Va adjunta la cotización.')
        ->and($porAprobar->texto)->toEndWith("Aprobar o rechazar:\n".route('almacen.compras.show', $pedido));

    // Al mandarlo, la cotización viaja como documento con el mensaje de leyenda.
    app(AvisosPorWhatsapp::class)->mandar($porAprobar);

    Http::assertSent(fn ($request): bool => $request['numero'] === '51987654321'
        && $request['documento']['nombre'] === $cotizacion->file_name
        && $request['documento']['mime'] === 'application/pdf'
        && str_starts_with((string) $request['texto'], '🛒 *Pedido de compra por aprobar*'));

    // Aprobado: a quien paga. Pagado: a quien recibe.
    actingAs($this->gerencia)->post(route('almacen.compras.aprobar', $pedido))->assertSessionHasNoErrors();
    actingAs($this->gerencia)
        ->post(route('almacen.compras.pagos.store', $pedido), ['fecha' => '2026-11-19', 'monto' => 400, 'medio' => 'efectivo'])
        ->assertSessionHasNoErrors();

    $textos = EnvioWhatsapp::query()->where('numero', '51987654322')->orderBy('id')->pluck('texto');

    expect($textos)->toHaveCount(2)
        ->and($textos[0])->toStartWith("✅ *Pedido de compra aprobado*\n*{$pedido->numero()}* · por pagar *S/ 400.00* · Contado")
        ->and($textos[0])->toContain('🏦 Se le paga a: BCP soles 215-1234567-0-12')
        ->and($textos[1])->toStartWith("💵 *Pedido pagado: ya se puede recibir*\n*{$pedido->numero()}* · pagado S/ 400.00")
        ->and($textos[1])->not->toContain('S/ 100.00');
});
