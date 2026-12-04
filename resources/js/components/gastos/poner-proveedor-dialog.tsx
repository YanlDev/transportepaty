import { useForm } from '@inertiajs/react';
import { ponerProveedor } from '@/actions/App/Http/Controllers/ValeGastoController';
import { CampoRuc } from '@/components/gastos/campo-ruc';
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
import { Spinner } from '@/components/ui/spinner';
import type { ValeGastoDetalle } from '@/types/gastos';

/**
 * Poner o corregir el RUC de quien facturó un vale de gasto: suele saberse
 * recién cuando llega la factura.
 */
export function PonerProveedorDialog({
    open,
    onOpenChange,
    vale,
}: {
    open: boolean;
    onOpenChange: (abierto: boolean) => void;
    vale: ValeGastoDetalle;
}) {
    const { data, setData, post, processing, errors, clearErrors } = useForm({
        ruc: vale.proveedor?.ruc ?? '',
    });

    const guardar = (evento: React.FormEvent) => {
        evento.preventDefault();
        post(ponerProveedor(vale.id).url, {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
        });
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(abierto) => {
                onOpenChange(abierto);

                if (!abierto) {
                    clearErrors();
                }
            }}
        >
            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>RUC de quien factura</DialogTitle>
                    <DialogDescription>
                        Con el RUC, {vale.numero} queda en el historial del
                        proveedor. Si es nuevo, se registra solo con los datos
                        de SUNAT.
                    </DialogDescription>
                </DialogHeader>

                <form onSubmit={guardar} className="flex flex-col gap-4">
                    <Field label="RUC" error={errors.ruc} required>
                        {(id) => (
                            <CampoRuc
                                id={id}
                                valor={data.ruc}
                                onCambio={(ruc) => setData('ruc', ruc)}
                            />
                        )}
                    </Field>

                    <DialogFooter>
                        <DialogClose asChild>
                            <Button variant="outline" type="button">
                                Cancelar
                            </Button>
                        </DialogClose>
                        <Button
                            type="submit"
                            disabled={processing || data.ruc.length !== 11}
                        >
                            {processing && <Spinner />}
                            Guardar
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
