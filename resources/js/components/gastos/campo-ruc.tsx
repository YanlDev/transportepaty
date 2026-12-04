import { useHttp } from '@inertiajs/react';
import { useState } from 'react';
import { consultarRuc } from '@/actions/App/Http/Controllers/ValeGastoController';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';

/** Lo que se sabe de un RUC: por el padrón de proveedores o por SUNAT. */
type RespuestaDeRuc = {
    encontrado: boolean;
    /** Ya es proveedor: no hace falta registrarlo. */
    en_padron: boolean;
    mensaje?: string;
    datos?: { razon_social: string | null };
    /** SUNAT no lo trae como activo y habido. */
    observado?: boolean;
};

type Aviso = { texto: string; alerta: boolean };

/**
 * El RUC de quien factura un gasto. Al completar los 11 dígitos busca solo:
 * si ya es proveedor dice quién es; si no, trae el nombre de SUNAT y avisa
 * que se registrará al guardar.
 */
export function CampoRuc({
    id,
    valor,
    onCambio,
    onEncontrado,
}: {
    id?: string;
    valor: string;
    onCambio: (ruc: string) => void;
    /** Recibe la razón social cuando el RUC se reconoce. */
    onEncontrado?: (razonSocial: string) => void;
}) {
    const consulta = useHttp<Record<string, never>, RespuestaDeRuc>({});
    const [aviso, setAviso] = useState<Aviso | null>(null);

    const buscar = (ruc: string) => {
        consulta.get(consultarRuc(ruc).url, {
            onSuccess: (respuesta) => {
                const nombre = respuesta.datos?.razon_social;

                if (!respuesta.encontrado || !nombre) {
                    setAviso({
                        texto:
                            respuesta.mensaje ??
                            'SUNAT no encontró ese RUC. Revísalo o déjalo vacío.',
                        alerta: true,
                    });

                    return;
                }

                onEncontrado?.(nombre);
                setAviso(
                    respuesta.en_padron
                        ? {
                              texto: `${nombre} ya está en el padrón de proveedores.`,
                              alerta: false,
                          }
                        : {
                              texto: respuesta.observado
                                  ? `${nombre}. SUNAT no lo trae como activo y habido: revísalo. Se registrará como proveedor al guardar.`
                                  : `${nombre}. Se registrará como proveedor al guardar.`,
                              alerta: respuesta.observado === true,
                          },
                );
            },
            onError: () =>
                setAviso({
                    texto: 'No se pudo consultar a SUNAT. Puedes dejar el RUC vacío y ponerlo después desde el vale.',
                    alerta: true,
                }),
        });
    };

    const cambiar = (texto: string) => {
        const ruc = texto.replace(/\D/g, '').slice(0, 11);

        onCambio(ruc);
        setAviso(null);

        if (ruc.length === 11 && ruc !== valor) {
            buscar(ruc);
        }
    };

    return (
        <div className="flex flex-col gap-1.5">
            <div className="relative">
                <Input
                    id={id}
                    inputMode="numeric"
                    maxLength={11}
                    value={valor}
                    onChange={(e) => cambiar(e.target.value)}
                    placeholder="20123456789"
                />
                {consulta.processing && (
                    <span className="absolute inset-y-0 right-3 flex items-center text-muted-foreground">
                        <Spinner />
                    </span>
                )}
            </div>
            {aviso && (
                <p
                    role="status"
                    className={
                        aviso.alerta
                            ? 'text-xs text-amber-700 dark:text-amber-400'
                            : 'text-xs text-muted-foreground'
                    }
                >
                    {aviso.texto}
                </p>
            )}
        </div>
    );
}
