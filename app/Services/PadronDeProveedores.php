<?php

namespace App\Services;

use App\Models\Proveedor;
use App\Services\Sunat\ConsultaDeRuc;
use Illuminate\Validation\ValidationException;

/**
 * El padrón de proveedores visto desde un RUC: quien pide un gasto escribe
 * el RUC de quien le va a facturar y el proveedor sale del padrón o, si es
 * nuevo, se registra solo con lo que dice SUNAT.
 *
 * Un proveedor nuevo solo entra con los datos de SUNAT: así un RUC mal
 * escrito no deja un proveedor fantasma en el padrón.
 *
 * @phpstan-import-type RespuestaDeRuc from ConsultaDeRuc
 */
class PadronDeProveedores
{
    public function __construct(private readonly ConsultaDeRuc $sunat) {}

    /**
     * Lo que se sabe de un RUC: si ya es proveedor, sus datos del padrón;
     * si no, los de SUNAT.
     *
     * @return array<string, mixed>
     */
    public function consultar(string $ruc): array
    {
        $proveedor = Proveedor::query()->where('ruc', $ruc)->first();

        if ($proveedor !== null) {
            return [
                'encontrado' => true,
                'en_padron' => true,
                'datos' => ['razon_social' => $proveedor->nombre()],
                'observado' => false,
            ];
        }

        return ['en_padron' => false, ...$this->sunat->de($ruc)];
    }

    /**
     * El proveedor de ese RUC; si no estaba en el padrón, lo registra con
     * los datos de SUNAT.
     *
     * @param  string  $campo  A qué campo del formulario va el error si SUNAT no lo confirma.
     *
     * @throws ValidationException SUNAT no confirmó el RUC
     */
    public function conRuc(string $ruc, string $campo = 'ruc'): Proveedor
    {
        $proveedor = Proveedor::query()->where('ruc', $ruc)->first();

        if ($proveedor !== null) {
            return $proveedor;
        }

        $respuesta = $this->sunat->de($ruc);
        $razonSocial = $respuesta['datos']['razon_social'] ?? null;

        if (! $respuesta['encontrado'] || $razonSocial === null) {
            throw ValidationException::withMessages([
                $campo => 'SUNAT no confirmó ese RUC. Revísalo, o déjalo vacío y ponlo después desde el vale.',
            ]);
        }

        return Proveedor::create([
            'ruc' => $ruc,
            'razon_social' => mb_strtoupper($razonSocial),
            'direccion' => $respuesta['datos']['direccion'] ?? null,
            'telefono' => $respuesta['datos']['telefono'] ?? null,
            'email' => $respuesta['datos']['email'] ?? null,
            'activo' => true,
        ]);
    }
}
