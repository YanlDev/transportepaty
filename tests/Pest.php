<?php

use App\Enums\Permiso;
use App\Enums\RolBase;
use App\Models\Articulo;
use App\Models\ItemEquipamiento;
use App\Models\Ruta;
use App\Models\User;
use App\Models\Vehiculo;
use App\Services\EquipamientoDeUnidades;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Vite;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', 'Browser');

/*
| Las pruebas de navegador usan siempre los assets compilados (`npm run build`),
| aunque esté corriendo `npm run dev`: con Vite de desarrollo la página abre
| el websocket de recarga en caliente, la red nunca queda quieta y Playwright
| espera para siempre a que termine de cargar.
*/
pest()->beforeEach(function (): void {
    Vite::useHotFile(storage_path('framework/vite.hot.pruebas-de-navegador'));
})->in('Browser');

/*
|--------------------------------------------------------------------------
| Reloj de las pruebas
|--------------------------------------------------------------------------
|
| La aplicación calcula en UTC pero deriva los días de calendario en hora de
| Lima (ver `App\Services\RelojOperativo`). Entre las 19:00 y la medianoche de
| Lima las dos zonas están en días distintos, así que una prueba que corriera
| en ese rato vería «hoy» distinto según qué reloj mirara y fallaría sola.
|
| Congelarlas a mediodía elimina esa ambigüedad: a las 12:00 UTC son las 07:00
| en Lima, el mismo día en ambas zonas, y una fixture escrita como
| `now()->subDay()` significa exactamente «ayer» en los dos marcos.
|
| El borde en sí no queda sin probar: `RelojOperativoTest` se para a propósito
| en la franja donde las zonas discrepan.
|
*/

pest()->beforeEach(function (): void {
    $this->travelTo(now()->setTime(12, 0));
})->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function actorConRol(string $rol): User
{
    // «visor» ya no es un rol de la empresa; en las pruebas sigue siendo el
    // de alguien que solo mira la operación, con lo que tenía.
    if ($rol === 'visor') {
        Role::findOrCreate('visor', 'web')->syncPermissions([
            'tablero.ver', 'vehiculos.ver', 'conductores.ver', 'viajes.ver',
            'programacion.ver', 'clientes.ver', 'cotizaciones.ver',
        ]);
    }

    // «taller», «almacén» y «contador» se retiraron el 02-12-2026 (su trabajo
    // es de Operaciones y de Facturación). En las pruebas siguen siendo el
    // paquete de permisos que tenían: sirven para probar a alguien que solo
    // hace esa parte.
    $base = RolBase::tryFrom($rol);

    if ($base?->estaRetirado()) {
        Role::findOrCreate($rol, 'web')->syncPermissions(
            array_map(fn (Permiso $permiso): string => $permiso->value, $base->permisos()),
        );
    }

    return User::factory()->create()->assignRole($rol);
}

/**
 * Una ruta del catálogo que cargan las migraciones (la de la oficina).
 */
/**
 * La foto del voucher del grifo, obligatoria al registrar un despacho. Las
 * pruebas que la suben falsean el disco público.
 */
function fotoVoucher(): UploadedFile
{
    Storage::fake('public');

    return UploadedFile::fake()->image('voucher.jpg', 600, 800);
}

function rutaDelCatalogo(string $nombre): Ruta
{
    return Ruta::query()->where('nombre', $nombre)->sole();
}

/**
 * Las rutas que manda el formulario de programar para esas paradas: la ida
 * con concentrado a Pisco y la vuelta con escoria, si el tramo tiene paradas.
 *
 * @param  list<array<string, mixed>>  $paradas
 * @return list<array{sentido: string, ruta_id: int, variante_ruta_id: null}>
 */
function rutasParaProgramar(array $paradas): array
{
    $porTramo = ['ida' => 'Concentrado a Pisco', 'regreso' => 'Escoria a mina'];
    $sentidos = array_values(array_unique(array_column($paradas, 'sentido')));

    return array_values(array_map(fn (string $sentido): array => [
        'sentido' => $sentido,
        'ruta_id' => rutaDelCatalogo($porTramo[$sentido])->id,
        'variante_ruta_id' => null,
    ], array_filter(['ida', 'regreso'], fn (string $sentido): bool => in_array($sentido, $sentidos, true))));
}

/** Un JWT con forma real (SUNAT no se verifica acá, solo se lee su `exp`). */
function tokenSol(int $venceEn = 3600): string
{
    $parte = fn (array $datos): string => rtrim(strtr(base64_encode(json_encode($datos)), '+/', '-_'), '=');

    return $parte(['alg' => 'RS256']).'.'.$parte(['exp' => time() + $venceEn, 'sub' => '20364000643']).'.firma';
}

/**
 * Simula el recorrido de login de SOL tal como quedó en la grabación.
 *
 * @param  array<string, mixed>  $api  respuestas de api-cpe por fragmento de ruta
 */
function fingirSol(string $token, bool $loginAcepta = true, array $api = []): void
{
    $seguridad = 'https://api-seguridad.sunat.gob.pe/v1/clientessol/abc/oauth2';

    Http::fake(function (Request $request) use ($token, $loginAcepta, $api, $seguridad) {
        $url = $request->url();

        return match (true) {
            str_contains($url, 'api-cpe.sunat.gob.pe') => (function () use ($url, $api) {
                foreach ($api as $fragmento => $respuesta) {
                    if (str_contains($url, $fragmento)) {
                        return is_callable($respuesta) ? $respuesta() : $respuesta;
                    }
                }

                return Http::response(['errors' => [['cod' => 404, 'msg' => 'no']]], 422);
            })(),
            str_contains($url, '/oauth2/authen') => Http::response('', 302, [
                'Location' => "{$seguridad}/loginMenuSol?lang=es-PE&state=ESTADO123",
                'Set-Cookie' => 'TS019e7fc2=seg; Path=/',
            ]),
            str_contains($url, '/loginMenuSol') => Http::response('<form name="LoginForm"></form>'),
            str_contains($url, '/j_security_check') => $loginAcepta
                ? Http::response('', 302, ['Location' => 'https://e-menu.sunat.gob.pe/cl-ti-itmenu/AutenticaMenuInternet.htm?state=x&code=CODIGO'])
                : Http::response('<form name="LoginForm">Usuario o clave incorrectos</form>'),
            str_contains($url, 'AutenticaMenuInternet') => Http::response('', 302, [
                'Location' => 'https://e-menu.sunat.gob.pe/cl-ti-itmenu/MenuInternet.htm?pestana=*&agrupacion=*',
                'Set-Cookie' => 'ITMENUSESSION=sesion; Path=/',
            ]),
            str_contains($url, 'action=execute') => Http::response('', 302, [
                'Location' => "https://e-factura.sunat.gob.pe/app/emitirgre.html?token={$token}",
            ]),
            str_contains($url, 'MenuInternet.htm') => Http::response(
                "<script>redirect(\"{$seguridad}/authen?redirect_uri=x&state=ESTADO123\");</script>",
            ),
        };
    });
}

/** Quien levanta el equipamiento en base. */
function deTaller(): User
{
    $rol = Role::findOrCreate('base', 'web');
    $rol->syncPermissions([Permiso::MantenimientoVer->value, Permiso::MantenimientoEquipamiento->value]);

    return User::factory()->create()->assignRole($rol);
}

function item(string $nombre): ItemEquipamiento
{
    return ItemEquipamiento::query()->where('nombre', $nombre)->sole();
}

/**
 * @param  array<string, array{0: int, 1: int, 2?: array<string, mixed>}>  $cosas  por nombre: cuántas hay, cuántas de esas en la carreta, y lo demás
 */
function levantar(Vehiculo $unidad, array $cosas, string $fecha = '2026-12-01'): TestResponse
{
    return test()->actingAs(deTaller())->post(route('mantenimiento.equipamiento.store', $unidad), [
        'fecha' => $fecha,
        'items' => collect($cosas)
            ->map(fn (array $cosa, string $nombre): array => ['id' => item($nombre)->id, 'buenas' => $cosa[0], 'danadas' => 0, 'en_carreta' => $cosa[1], ...($cosa[2] ?? [])])
            ->values()
            ->all(),
    ]);
}

/**
 * @return array<string, mixed>
 */
function filaDe(Vehiculo $unidad, string $nombre): array
{
    return collect(app(EquipamientoDeUnidades::class)->paraVehiculo($unidad)['items'])->firstWhere('nombre', $nombre);
}

/**
 * La unidad devuelve equipamiento al almacén, como taller.
 *
 * @param  array<string, mixed>  $extra
 */
function devolverAlAlmacen(Vehiculo $unidad, string $nombre, int $cantidad = 1, array $extra = []): TestResponse
{
    return test()->actingAs(deTaller())->post(route('mantenimiento.equipamiento.reingresos.store', $unidad), [
        'item_equipamiento_id' => item($nombre)->id,
        'cantidad' => $cantidad,
        'fecha' => '2026-12-04',
        ...$extra,
    ]);
}

/** El artículo del almacén que corresponde al ítem. */
function articuloDe(string $nombre): Articulo
{
    return Articulo::query()->findOrFail(item($nombre)->refresh()->articulo_id);
}

/** El almacén le entrega a la unidad, con un vale a su nombre. */
function entregarA(Vehiculo $unidad, Articulo $articulo, float $cantidad = 1): TestResponse
{
    return test()->actingAs(actorConRol('admin'))->post(route('almacen.salidas.store'), [
        'fecha' => '2026-12-05',
        'entregado_a' => 'Juan Quispe',
        'destino' => 'unidad',
        'vehiculo_id' => $unidad->id,
        'detalles' => [['articulo_id' => $articulo->id, 'cantidad' => $cantidad]],
    ]);
}
