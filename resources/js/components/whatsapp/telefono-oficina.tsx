import { useForm } from '@inertiajs/react';
import whatsapp from '@/actions/App/Http/Controllers/WhatsappController';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';

/** El teléfono que va al pie de la advertencia de documentación. */
export function TelefonoOficina({ telefono }: { telefono: string | null }) {
    const { data, setData, put, processing, errors, isDirty, setDefaults } =
        useForm({
            telefono_oficina: telefono ?? '',
        });

    return (
        <section className="flex max-w-2xl flex-col gap-3 rounded-xl border bg-card p-5">
            <div>
                <h2 className="font-semibold">Teléfono de la oficina</h2>
                <p className="text-sm text-muted-foreground">
                    Va al pie de la advertencia, para que el conductor sepa a
                    quién llamar.
                </p>
            </div>
            <form
                className="flex flex-wrap gap-2"
                onSubmit={(evento) => {
                    evento.preventDefault();
                    put(whatsapp.actualizarOficina().url, {
                        preserveScroll: true,
                        onSuccess: () => setDefaults(),
                    });
                }}
            >
                <Input
                    value={data.telefono_oficina}
                    onChange={(evento) =>
                        setData('telefono_oficina', evento.target.value)
                    }
                    placeholder="Ej. 923-275-353 / 980-586-089"
                    aria-label="Teléfono de la oficina"
                    className="max-w-sm"
                />
                <Button
                    type="submit"
                    variant="outline"
                    disabled={processing || !isDirty}
                >
                    {processing && <Spinner />}
                    Guardar
                </Button>
                <InputError message={errors.telefono_oficina} />
            </form>
        </section>
    );
}
