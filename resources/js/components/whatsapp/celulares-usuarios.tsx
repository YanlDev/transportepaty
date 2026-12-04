import { Link, useForm } from '@inertiajs/react';
import { index as alertas } from '@/actions/App/Http/Controllers/ConfiguracionAlertaController';
import whatsapp from '@/actions/App/Http/Controllers/WhatsappController';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { nombreRol } from '@/lib/roles';

export type UsuarioConCelular = {
    id: number;
    nombre: string;
    usuario: string;
    roles: string[];
    celular: string | null;
};

/**
 * A quién le puede llegar una alerta por WhatsApp: cada usuario con su
 * celular, que se carga o se corrige acá mismo. A quién le llega cada alerta
 * se decide en Alertas, por rol.
 */
export function CelularesUsuarios({
    usuarios,
}: {
    usuarios: UsuarioConCelular[];
}) {
    const sinCelular = usuarios.filter(
        (usuario) => usuario.celular === null,
    ).length;

    return (
        <section className="flex max-w-2xl flex-col gap-4 rounded-xl border bg-card p-5">
            <div>
                <h2 className="font-semibold">Celulares de los usuarios</h2>
                <p className="text-sm text-muted-foreground">
                    A ese número le llegan por WhatsApp las alertas de su rol. A
                    quién le llega cada una se elige en{' '}
                    <Link href={alertas()} className="font-medium underline">
                        Alertas
                    </Link>
                    .
                    {sinCelular > 0 &&
                        ` ${sinCelular} ${sinCelular === 1 ? 'usuario no tiene' : 'usuarios no tienen'} celular: solo ${sinCelular === 1 ? 'recibe' : 'reciben'} la campanita.`}
                </p>
            </div>

            <div className="flex flex-col divide-y">
                {usuarios.map((usuario) => (
                    <FilaUsuario key={usuario.id} usuario={usuario} />
                ))}
            </div>
        </section>
    );
}

function FilaUsuario({ usuario }: { usuario: UsuarioConCelular }) {
    const { data, setData, put, processing, errors, isDirty, setDefaults } =
        useForm({ celular: usuario.celular ?? '' });

    return (
        <form
            className="flex flex-wrap items-start justify-between gap-2 py-2.5"
            onSubmit={(evento) => {
                evento.preventDefault();
                put(whatsapp.actualizarCelular(usuario.id).url, {
                    preserveScroll: true,
                    onSuccess: () => setDefaults(),
                });
            }}
        >
            <div className="min-w-40 flex-1">
                <p className="text-sm font-medium">{usuario.nombre}</p>
                <p className="text-xs text-muted-foreground">
                    {usuario.roles.length > 0
                        ? usuario.roles.map(nombreRol).join(' · ')
                        : 'Sin rol'}
                </p>
            </div>
            <div className="flex flex-col gap-1">
                <div className="flex gap-2">
                    <Input
                        value={data.celular}
                        onChange={(evento) =>
                            setData('celular', evento.target.value)
                        }
                        placeholder="Sin celular"
                        inputMode="tel"
                        aria-label={`Celular de ${usuario.nombre}`}
                        className="w-36 font-mono"
                    />
                    <Button
                        type="submit"
                        variant="outline"
                        disabled={processing || !isDirty}
                    >
                        {processing && <Spinner />}
                        Guardar
                    </Button>
                </div>
                <InputError message={errors.celular} />
            </div>
        </form>
    );
}
