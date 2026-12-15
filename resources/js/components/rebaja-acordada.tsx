import { useForm } from '@inertiajs/react';
import { BadgePercent } from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialogo-responsivo';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { formatearFechaHora } from '@/lib/format';

/** Lo cotizado y la rebaja que dio el proveedor después de aprobado. */
export type RebajaAcordada = {
    cotizado: number;
    motivo: string | null;
    por: string | null;
    at: string | null;
};

const importe = (simbolo: string, valor: number) =>
    `${simbolo} ${valor.toLocaleString('es-PE', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

/**
 * Anotar la rebaja que el proveedor aceptó después de aprobado (cotizó 500,
 * cobra 490). Solo baja el monto, así que no vuelve a aprobación.
 */
export function RebajaAcordadaDialog({
    url,
    numero,
    actual,
    simbolo = 'S/',
}: {
    url: string;
    numero: string;
    /** El monto de hoy: la rebaja tiene que quedar por debajo. */
    actual: number;
    simbolo?: string;
}) {
    const [abierto, setAbierto] = useState(false);
    const { data, setData, post, processing, errors, reset, clearErrors } =
        useForm({ monto: '', motivo: '' });

    const enviar = (evento: React.FormEvent) => {
        evento.preventDefault();
        evento.stopPropagation();

        post(url, {
            preserveScroll: true,
            onSuccess: () => {
                reset();
                setAbierto(false);
            },
        });
    };

    return (
        <Dialog
            open={abierto}
            onOpenChange={(valor) => {
                setAbierto(valor);

                if (!valor) {
                    clearErrors();
                }
            }}
        >
            <DialogTrigger asChild>
                <Button variant="outline">
                    <BadgePercent className="size-4" />
                    Rebaja acordada
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={enviar}>
                    <DialogHeader>
                        <DialogTitle>Rebaja acordada · {numero}</DialogTitle>
                        <DialogDescription>
                            Si el proveedor aceptó cobrar menos de lo cotizado.
                            Hoy es {importe(simbolo, actual)}; queda guardado lo
                            cotizado y sigue aprobado.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-4 py-4">
                        <div className="grid gap-1.5">
                            <Label htmlFor="monto-rebaja">
                                Monto acordado ({simbolo})
                            </Label>
                            <Input
                                id="monto-rebaja"
                                type="number"
                                inputMode="decimal"
                                min="0"
                                step="0.01"
                                value={data.monto}
                                onChange={(e) =>
                                    setData('monto', e.target.value)
                                }
                                placeholder="0.00"
                            />
                            <InputError message={errors.monto} />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="motivo-rebaja">
                                Cómo se acordó
                            </Label>
                            <Textarea
                                id="motivo-rebaja"
                                rows={2}
                                value={data.motivo}
                                onChange={(e) =>
                                    setData('motivo', e.target.value)
                                }
                                placeholder="Por teléfono con el proveedor, aceptó dejarlo en…"
                            />
                            <InputError message={errors.motivo} />
                        </div>
                    </div>
                    <DialogFooter>
                        <Button type="submit" disabled={processing}>
                            {processing && <Spinner />}
                            Anotar rebaja
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** «Cotizado S/ 500.00 · rebaja acordada: … — por X el …». */
export function NotaDeRebaja({
    rebaja,
    simbolo = 'S/',
}: {
    rebaja: RebajaAcordada;
    simbolo?: string;
}) {
    return (
        <span className="block text-xs text-muted-foreground">
            Cotizado {importe(simbolo, rebaja.cotizado)} · rebaja acordada
            {rebaja.motivo && `: ${rebaja.motivo}`}
            {rebaja.por && ` — ${rebaja.por}`}
            {rebaja.at && `, ${formatearFechaHora(rebaja.at)}`}
        </span>
    );
}
