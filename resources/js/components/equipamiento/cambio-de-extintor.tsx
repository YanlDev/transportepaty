import { useForm } from '@inertiajs/react';
import {
    cambiar,
    recargar,
} from '@/actions/App/Http/Controllers/PiezaEquipamientoController';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialogo-responsivo';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { formatearFecha, formatearPlaca } from '@/lib/format';
import type { ItemCarreta, PiezaEnAlmacen } from '@/types/equipamiento';

/** Un año después, que es lo que dura una recarga. */
function unAnoDespues(fecha: string): string {
    const [ano, mes, dia] = fecha.split('-').map(Number);

    return `${ano + 1}-${String(mes).padStart(2, '0')}-${String(dia).padStart(2, '0')}`;
}

const NUEVO = 0;

/**
 * El cambio de extintor en un solo paso: sale el de la unidad —vencido o por
 * vencer— y entra uno de los recargados que el almacén tiene listos, o uno
 * nuevo del stock. El que sale queda en el almacén esperando recarga.
 */
export function CambiarPiezaDialog({
    item,
    placa,
    listas,
    hoy,
    onCerrar,
}: {
    item: ItemCarreta;
    placa: string;
    /** Los recargados que el almacén tiene listos para entregar. */
    listas: PiezaEnAlmacen[];
    hoy: string;
    onCerrar: () => void;
}) {
    // Sale primero el vencido; si no hay, el que vence antes.
    const sugerida =
        item.piezas.find((una) => una.vencido) ??
        item.piezas.find((una) => una.por_vencer) ??
        item.piezas[0];

    const { data, setData, post, transform, processing, errors } = useForm<{
        pieza_sale_id: number;
        pieza_entra_id: number;
        fecha: string;
        para_recargar: boolean;
        vence_el: string;
    }>({
        pieza_sale_id: sugerida.id,
        pieza_entra_id: listas[0]?.id ?? NUEVO,
        fecha: hoy,
        para_recargar: true,
        vence_el: '',
    });

    const sale = item.piezas.find((una) => una.id === data.pieza_sale_id);
    const entraNuevo = data.pieza_entra_id === NUEVO;

    const guardar = (evento: React.FormEvent) => {
        evento.preventDefault();
        evento.stopPropagation();

        transform((datos) => ({
            pieza_sale_id: datos.pieza_sale_id,
            pieza_entra_id: datos.pieza_entra_id || null,
            fecha: datos.fecha,
            para_recargar: datos.para_recargar,
            vence_el: entraNuevo ? datos.vence_el || null : null,
        }));
        // Sale del fierro en el que está: el tracto o la carreta que jala.
        post(cambiar(sale?.vehiculo_id ?? 0).url, {
            preserveScroll: true,
            onSuccess: onCerrar,
        });
    };

    return (
        <Dialog open onOpenChange={(abierto) => !abierto && onCerrar()}>
            <DialogContent className="sm:max-w-md">
                <form onSubmit={guardar} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>Cambiar {item.nombre}</DialogTitle>
                        <DialogDescription>
                            {placa} entrega el suyo y recibe otro. El que sale
                            queda en el almacén.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-1.5">
                        <Label htmlFor="cambio-sale">Cuál sale</Label>
                        <select
                            id="cambio-sale"
                            value={data.pieza_sale_id}
                            onChange={(e) =>
                                setData('pieza_sale_id', Number(e.target.value))
                            }
                            className="h-9 w-full min-w-0 rounded-md border bg-background px-2 text-sm"
                        >
                            {item.piezas.map((una) => (
                                <option key={una.id} value={una.id}>
                                    {una.codigo}
                                    {una.vence_el
                                        ? ` · ${una.vencido ? 'venció' : 'vence'} el ${formatearFecha(una.vence_el)}`
                                        : ' · sin vencimiento anotado'}
                                    {una.en_carreta && ' · en la carreta'}
                                </option>
                            ))}
                        </select>
                        <InputError message={errors.pieza_sale_id} />
                    </div>

                    <div className="grid gap-1.5">
                        <Label htmlFor="cambio-entra">Cuál entra</Label>
                        <select
                            id="cambio-entra"
                            value={data.pieza_entra_id}
                            onChange={(e) =>
                                setData(
                                    'pieza_entra_id',
                                    Number(e.target.value),
                                )
                            }
                            className="h-9 w-full min-w-0 rounded-md border bg-background px-2 text-sm"
                        >
                            {listas.map((una) => (
                                <option key={una.id} value={una.id}>
                                    {una.codigo}
                                    {una.vence_el
                                        ? ` · vence el ${formatearFecha(una.vence_el)}`
                                        : ' · sin vencimiento anotado'}
                                    {una.vino_de &&
                                        ` · estuvo en ${formatearPlaca(una.vino_de)}`}
                                </option>
                            ))}
                            <option value={NUEVO}>
                                Uno nuevo del stock (se le pone código)
                            </option>
                        </select>
                        {listas.length === 0 && (
                            <p className="text-xs text-muted-foreground">
                                No hay ninguno recargado listo en el almacén.
                            </p>
                        )}
                        <InputError message={errors.pieza_entra_id} />
                    </div>

                    <div className="grid grid-cols-2 gap-3">
                        <div className="grid gap-1.5">
                            <Label htmlFor="cambio-fecha">Fecha</Label>
                            <Input
                                id="cambio-fecha"
                                type="date"
                                max={hoy}
                                value={data.fecha}
                                onChange={(e) =>
                                    setData('fecha', e.target.value)
                                }
                            />
                            <InputError message={errors.fecha} />
                        </div>
                        {entraNuevo && (
                            <div className="grid gap-1.5">
                                <Label htmlFor="cambio-vence">
                                    El nuevo vence el
                                </Label>
                                <Input
                                    id="cambio-vence"
                                    type="date"
                                    value={data.vence_el}
                                    onChange={(e) =>
                                        setData('vence_el', e.target.value)
                                    }
                                />
                                <InputError message={errors.vence_el} />
                            </div>
                        )}
                    </div>

                    <label className="flex items-start gap-2 text-sm">
                        <Checkbox
                            checked={data.para_recargar}
                            onCheckedChange={(marcado) =>
                                setData('para_recargar', marcado === true)
                            }
                            className="mt-0.5"
                        />
                        <span>
                            El que sale va a recarga
                            <span className="block text-xs text-muted-foreground">
                                No se le entrega a nadie hasta que vuelva
                                recargado. Desmárcalo solo si todavía sirve tal
                                como está.
                            </span>
                        </span>
                    </label>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={onCerrar}
                        >
                            Cancelar
                        </Button>
                        <Button type="submit" disabled={processing}>
                            {processing && <Spinner />}
                            Cambiar
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/**
 * El extintor que se recargó y volvió a la misma unidad, sin pasar por el
 * almacén: queda anotada la recarga y su vencimiento nuevo.
 */
export function RecargaDePiezaDialog({
    item,
    placa,
    hoy,
    onCerrar,
}: {
    item: ItemCarreta;
    placa: string;
    hoy: string;
    onCerrar: () => void;
}) {
    const sugerida =
        item.piezas.find((una) => una.vencido) ??
        item.piezas.find((una) => una.por_vencer) ??
        item.piezas[0];

    const { data, setData, post, transform, processing, errors } = useForm({
        pieza_id: sugerida.id,
        proveedor: '',
        fecha: hoy,
        vence_el: unAnoDespues(hoy),
        costo: '',
    });

    const guardar = (evento: React.FormEvent) => {
        evento.preventDefault();
        evento.stopPropagation();

        transform((datos) => ({
            proveedor: datos.proveedor,
            fecha: datos.fecha,
            vence_el: datos.vence_el,
            costo: datos.costo || null,
        }));
        post(recargar(data.pieza_id).url, {
            preserveScroll: true,
            onSuccess: onCerrar,
        });
    };

    return (
        <Dialog open onOpenChange={(abierto) => !abierto && onCerrar()}>
            <DialogContent className="sm:max-w-md">
                <form onSubmit={guardar} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>Anotar recarga</DialogTitle>
                        <DialogDescription>
                            {item.nombre} de {placa} que se recargó y sigue en
                            la unidad. Si recibe otro distinto, usa «Cambiar por
                            otro».
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid grid-cols-2 gap-3">
                        <div className="grid gap-1.5">
                            <Label htmlFor="recarga-pieza">Cuál</Label>
                            <select
                                id="recarga-pieza"
                                value={data.pieza_id}
                                onChange={(e) =>
                                    setData('pieza_id', Number(e.target.value))
                                }
                                className="h-9 w-full min-w-0 rounded-md border bg-background px-2 text-sm"
                            >
                                {item.piezas.map((una) => (
                                    <option key={una.id} value={una.id}>
                                        {una.codigo}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="recarga-fecha">Se recargó el</Label>
                            <Input
                                id="recarga-fecha"
                                type="date"
                                max={hoy}
                                value={data.fecha}
                                onChange={(e) =>
                                    setData('fecha', e.target.value)
                                }
                            />
                            <InputError message={errors.fecha} />
                        </div>
                    </div>

                    <div className="grid gap-1.5">
                        <Label htmlFor="recarga-proveedor">Dónde</Label>
                        <Input
                            id="recarga-proveedor"
                            value={data.proveedor}
                            maxLength={150}
                            placeholder="El proveedor que lo recargó"
                            onChange={(e) =>
                                setData('proveedor', e.target.value)
                            }
                        />
                        <InputError message={errors.proveedor} />
                    </div>

                    <div className="grid grid-cols-2 gap-3">
                        <div className="grid gap-1.5">
                            <Label htmlFor="recarga-vence">
                                Ahora vence el
                            </Label>
                            <Input
                                id="recarga-vence"
                                type="date"
                                value={data.vence_el}
                                onChange={(e) =>
                                    setData('vence_el', e.target.value)
                                }
                            />
                            <InputError message={errors.vence_el} />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="recarga-costo">
                                Costo (opcional)
                            </Label>
                            <Input
                                id="recarga-costo"
                                inputMode="decimal"
                                value={data.costo}
                                placeholder="S/"
                                onChange={(e) =>
                                    setData(
                                        'costo',
                                        e.target.value.replace(/[^\d.]/g, ''),
                                    )
                                }
                            />
                            <InputError message={errors.costo} />
                        </div>
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="ghost"
                            onClick={onCerrar}
                        >
                            Cancelar
                        </Button>
                        <Button type="submit" disabled={processing}>
                            {processing && <Spinner />}
                            Guardar
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
