import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import { pagar } from '@/actions/App/Http/Controllers/ValeGastoController';
import { CampoArchivo } from '@/components/campo-archivo';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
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
import { formatearSoles } from '@/lib/format';
import type { EnumOption } from '@/types/fleet';

type FormData = {
    fecha: string;
    medio: string;
    numero_operacion: string;
    voucher: File[];
};

/**
 * Anotar el pago de un vale aprobado: con eso el vale queda cerrado. Lo que
 * pasa por el banco lleva su número de operación y su voucher; el efectivo,
 * no.
 */
export function PagarValeDialog({
    open,
    onOpenChange,
    vale,
    medios,
    hoy,
    maximoKb,
}: {
    open: boolean;
    onOpenChange: (abierto: boolean) => void;
    vale: { id: number; numero: string; monto: number; beneficiario: string };
    medios: EnumOption[];
    hoy: string;
    maximoKb: number;
}) {
    const { data, setData, transform, post, processing, progress, errors } =
        useForm<FormData>({
            fecha: hoy,
            medio: 'transferencia',
            numero_operacion: '',
            voucher: [],
        });
    const [preparando, setPreparando] = useState(false);
    const porBanco = data.medio !== 'efectivo';

    transform((datos) => ({
        fecha: datos.fecha,
        medio: datos.medio,
        numero_operacion: porBanco ? datos.numero_operacion : null,
        voucher: porBanco ? (datos.voucher[0] ?? null) : null,
    }));

    const enviar = (evento: React.FormEvent) => {
        evento.preventDefault();
        post(pagar(vale.id).url, {
            preserveScroll: true,
            // Sin archivo va como JSON: un multipart sin partes pierde el cuerpo.
            forceFormData: porBanco && data.voucher.length > 0,
            onSuccess: () => onOpenChange(false),
        });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>Anotar el pago de {vale.numero}</DialogTitle>
                    <DialogDescription>
                        {formatearSoles(vale.monto)} a {vale.beneficiario}. Al
                        anotarlo, el vale queda cerrado y quien lo pidió recibe
                        el aviso.
                    </DialogDescription>
                </DialogHeader>

                <form onSubmit={enviar} className="flex flex-col gap-4">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field
                            label="Fecha del pago"
                            error={errors.fecha}
                            required
                        >
                            {(id) => (
                                <Input
                                    id={id}
                                    type="date"
                                    max={hoy}
                                    value={data.fecha}
                                    onChange={(evento) =>
                                        setData('fecha', evento.target.value)
                                    }
                                />
                            )}
                        </Field>
                        <Field
                            label="Cómo se pagó"
                            error={errors.medio}
                            required
                        >
                            {(id) => (
                                <Select
                                    value={data.medio}
                                    onValueChange={(valor) =>
                                        setData('medio', valor)
                                    }
                                >
                                    <SelectTrigger id={id} className="w-full">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {medios.map((medio) => (
                                            <SelectItem
                                                key={medio.value}
                                                value={medio.value}
                                            >
                                                {medio.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            )}
                        </Field>
                    </div>

                    {porBanco && (
                        <>
                            <Field
                                label="Número de operación"
                                error={errors.numero_operacion}
                                required
                            >
                                {(id) => (
                                    <Input
                                        id={id}
                                        className="tabular-nums"
                                        value={data.numero_operacion}
                                        onChange={(evento) =>
                                            setData(
                                                'numero_operacion',
                                                evento.target.value,
                                            )
                                        }
                                    />
                                )}
                            </Field>
                            <div className="grid gap-1.5">
                                <span className="text-sm font-medium">
                                    Voucher
                                    <span className="text-destructive"> *</span>
                                </span>
                                <CampoArchivo
                                    archivos={data.voucher}
                                    onArchivos={(lista) =>
                                        setData('voucher', lista.slice(-1))
                                    }
                                    perfil="comprobante"
                                    maximoKb={maximoKb}
                                    progreso={progress?.percentage ?? null}
                                    onPreparando={setPreparando}
                                    error={errors.voucher}
                                />
                            </div>
                        </>
                    )}

                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="outline">
                                Cancelar
                            </Button>
                        </DialogClose>
                        <Button
                            type="submit"
                            disabled={processing || preparando}
                        >
                            {processing && <Spinner />}
                            Anotar el pago
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
