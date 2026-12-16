import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import { update } from '@/actions/App/Http/Controllers/FacturaController';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialogo-responsivo';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import type { CuentaOpcion } from '@/types/contabilidad';

function hoy(): string {
    const fecha = new Date();
    const dos = (n: number) => String(n).padStart(2, '0');

    return `${fecha.getFullYear()}-${dos(fecha.getMonth() + 1)}-${dos(fecha.getDate())}`;
}

/**
 * El pago de una factura que todavía no tiene cobro, desde su fila: la fecha,
 * la entidad y el N° de operación van juntos y se guardan de una vez. Antes
 * cada celda se guardaba sola; al poner la fecha la factura pasaba a pagada,
 * salía de la vista de pendientes y la entidad y la operación había que
 * buscarlas de nuevo para llenarlas.
 *
 * Ya cobrada, cada dato se corrige en su celda como siempre.
 */
export function RegistrarPagoFila({
    facturaId,
    numero,
    moneda,
    cuentas,
    trigger,
}: {
    facturaId: number;
    numero: string | null;
    moneda: string;
    cuentas: CuentaOpcion[];
    trigger: React.ReactNode;
}) {
    const [abierto, setAbierto] = useState(false);
    const compatibles = cuentas.filter((cuenta) => cuenta.moneda === moneda);
    const { data, setData, patch, processing, errors, reset, clearErrors } =
        useForm({
            fecha_pago: hoy(),
            cuenta_bancaria_id: '',
            numero_operacion: '',
        });

    const efectivo =
        compatibles.find(
            (cuenta) => String(cuenta.id) === data.cuenta_bancaria_id,
        )?.tipo === 'caja';

    const guardar = (evento: React.FormEvent) => {
        evento.preventDefault();

        patch(update(facturaId).url, {
            preserveScroll: true,
            onSuccess: () => {
                setAbierto(false);
                reset();
            },
        });
    };

    return (
        <Dialog
            open={abierto}
            onOpenChange={(valor) => {
                setAbierto(valor);

                if (!valor) {
                    reset();
                    clearErrors();
                }
            }}
        >
            <DialogTrigger asChild>{trigger}</DialogTrigger>
            <DialogContent className="sm:max-w-md">
                <form onSubmit={guardar} className="flex flex-col gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            Registrar pago{numero ? ` · ${numero}` : ''}
                        </DialogTitle>
                        <DialogDescription>
                            Lo que entró del neto. Se guarda todo junto.
                        </DialogDescription>
                    </DialogHeader>

                    <Field
                        label="Fecha de pago"
                        error={errors.fecha_pago}
                        required
                    >
                        {(id) => (
                            <Input
                                id={id}
                                type="date"
                                value={data.fecha_pago}
                                max={hoy()}
                                onChange={(evento) =>
                                    setData('fecha_pago', evento.target.value)
                                }
                                required
                            />
                        )}
                    </Field>

                    <Field label="Entidad" error={errors.cuenta_bancaria_id}>
                        {(id) =>
                            compatibles.length === 0 ? (
                                <p className="text-sm text-muted-foreground">
                                    No hay cuentas en {moneda}. Regístrala en
                                    Cuentas.
                                </p>
                            ) : (
                                <Select
                                    value={data.cuenta_bancaria_id}
                                    onValueChange={(valor) =>
                                        setData('cuenta_bancaria_id', valor)
                                    }
                                >
                                    <SelectTrigger id={id} className="w-full">
                                        <SelectValue placeholder="Por dónde entró" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {compatibles.map((cuenta) => (
                                            <SelectItem
                                                key={cuenta.id}
                                                value={String(cuenta.id)}
                                            >
                                                {cuenta.alias}
                                                <span className="ml-2 text-xs text-muted-foreground">
                                                    {cuenta.tipo === 'caja'
                                                        ? 'pago en efectivo'
                                                        : cuenta.numero_cuenta}
                                                </span>
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            )
                        }
                    </Field>

                    <Field
                        label={
                            efectivo
                                ? 'N° de recibo de caja'
                                : 'N° de operación'
                        }
                        error={errors.numero_operacion}
                    >
                        {(id) => (
                            <Input
                                id={id}
                                value={data.numero_operacion}
                                maxLength={30}
                                onChange={(evento) =>
                                    setData(
                                        'numero_operacion',
                                        evento.target.value,
                                    )
                                }
                            />
                        )}
                    </Field>

                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="outline">
                                Cancelar
                            </Button>
                        </DialogClose>
                        <Button type="submit" disabled={processing}>
                            {processing && <Spinner />}
                            Guardar pago
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
