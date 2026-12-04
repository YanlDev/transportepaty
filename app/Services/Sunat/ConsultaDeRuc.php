<?php

namespace App\Services\Sunat;

use RuntimeException;

/**
 * Los datos de un RUC según SUNAT, para llenar un formulario sin escribirlos.
 * Sale por la sesión SOL de la empresa (la misma que emite las guías): la
 * consulta pública de RUC no deja pasar a un programa.
 *
 * No lanza nada: que SUNAT no conteste no es un error de la pantalla, se
 * dice y se sigue a mano.
 *
 * @phpstan-type DatosDeRuc array{razon_social: string|null, direccion: string|null, telefono: string|null, email: string|null}
 * @phpstan-type RespuestaDeRuc array{encontrado: bool, mensaje?: string, datos?: DatosDeRuc, observado?: bool}
 */
class ConsultaDeRuc
{
    public function __construct(private readonly ClienteGreSunat $sunat) {}

    /**
     * @return RespuestaDeRuc
     */
    public function de(string $ruc): array
    {
        if (preg_match('/^\d{11}$/', $ruc) !== 1) {
            return ['encontrado' => false, 'mensaje' => 'El RUC tiene 11 dígitos.'];
        }

        try {
            $datos = $this->sunat->contribuyente($ruc);
        } catch (RuntimeException $error) {
            report($error);

            return ['encontrado' => false, 'mensaje' => 'SUNAT no respondió. Llena los datos a mano o intenta en un momento.'];
        }

        if ($datos === null) {
            return ['encontrado' => false, 'mensaje' => 'SUNAT no tiene ese RUC.'];
        }

        $limpio = fn (mixed $valor): ?string => in_array(trim((string) $valor), ['', '-'], true) ? null : trim((string) $valor);
        $lugar = array_filter(array_map($limpio, [
            $datos['ubigeo']['desDistrito'] ?? null,
            $datos['ubigeo']['desProvincia'] ?? null,
            $datos['ubigeo']['desDepartamento'] ?? null,
        ]));
        $telefonos = array_filter(array_map($limpio, (array) ($datos['contacto'] ?? [])));

        return [
            'encontrado' => true,
            'datos' => [
                'razon_social' => $limpio($datos['desRazonSocial'] ?? null),
                'direccion' => $limpio(implode(' - ', array_filter([$limpio($datos['desDireccion'] ?? null), implode(' - ', $lugar)]))),
                'telefono' => $telefonos === [] ? null : implode(' / ', $telefonos),
                'email' => $limpio(mb_strtolower((string) ($datos['codCorreo1'] ?? ''))),
            ],
            // «00» es lo que trae un contribuyente activo y habido; cualquier
            // otro código se avisa para que alguien lo mire antes de comprarle.
            'observado' => ($datos['codEstado'] ?? '00') !== '00' || ($datos['codDomHabido'] ?? '00') !== '00',
        ];
    }
}
