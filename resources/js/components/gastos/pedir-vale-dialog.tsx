import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import {
    corregir,
    store,
} from '@/actions/App/Http/Controllers/ValeGastoController';
import { CampoArchivo } from '@/components/campo-archivo';
import { CampoRuc } from '@/components/gastos/campo-ruc';
import { SelectorMultiple } from '@/components/selector-multiple';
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
import { Textarea } from '@/components/ui/textarea';
import { formatearPlaca } from '@/lib/format';
import type { EnumOption } from '@/types/fleet';
import type { CategoriaGasto } from '@/types/gastos';

type FormData = {
    area: string;
    categoria_gasto_id: string;
    concepto: string;
    motivo: string;
    monto: string;
    beneficiario: string;
    ruc: string;
    vehiculos: number[];
    conductores: number[];
    sustento: File[];
};

type Vehiculo = { id: number; placa: string; tipo: string };
type ConductorOpcion = { id: number; nombre: string };

/** Lo que manda el servidor para corregir un vale que ya existe. */
export type CorreccionDeVale = {
    valores: Omit<FormData, 'sustento'>;
    /** Cuántos archivos de sustento ya tiene (hasta 3 en total). */
    sustentoActual: number;
    /** Si al guardar vuelve a gerencia para aprobarlo. */
    vuelveAAprobacion: boolean;
    areas: EnumOption[];
    categorias: CategoriaGasto[];
    vehiculos: Vehiculo[];
    conductores: ConductorOpcion[];
};

/**
 * Pedir un vale de gasto: qué se paga, cuánto, a quién y para qué. El área
 * ya viene puesta con la de quien pide. Con `correccion`, corrige uno que
 * ya existe con sus datos puestos.
 */
export function PedirValeDialog({
    open,
    onOpenChange,
    areas,
    areaDelUsuario,
    categorias,
    vehiculos,
    conductores,
    maximoKb,
    correccion,
}: {
    open: boolean;
    onOpenChange: (abierto: boolean) => void;
    areas: EnumOption[];
    areaDelUsuario: string;
    categorias: CategoriaGasto[];
    vehiculos: Vehiculo[];
    conductores: ConductorOpcion[];
    maximoKb: number;
    correccion?: CorreccionDeVale & { valeId: number };
}) {
    const { data, setData, post, processing, progress, errors } =
        useForm<FormData>(
            correccion
                ? { ...correccion.valores, sustento: [] }
                : {
                      area: areaDelUsuario,
                      categoria_gasto_id: '',
                      concepto: '',
                      motivo: '',
                      monto: '',
                      beneficiario: '',
                      ruc: '',
                      vehiculos: [],
                      conductores: [],
                      sustento: [],
                  },
        );
    const [preparando, setPreparando] = useState(false);
    // El nombre que puso el RUC: si la persona escribió otro, no se pisa.
    const [nombreDelRuc, setNombreDelRuc] = useState('');
    const ponerNombreDelRuc = (razonSocial: string) => {
        setData((actual) => ({
            ...actual,
            beneficiario:
                actual.beneficiario.trim() === '' ||
                actual.beneficiario === nombreDelRuc
                    ? razonSocial
                    : actual.beneficiario,
        }));
        setNombreDelRuc(razonSocial);
    };
    const errores = errors as Record<string, string | undefined>;
    const tractos = vehiculos.filter((vehiculo) => vehiculo.tipo === 'tracto');
    const carretas = vehiculos.filter(
        (vehiculo) => vehiculo.tipo === 'carreta',
    );
    const delTipo = (lista: typeof vehiculos) =>
        data.vehiculos.filter((id) => lista.some((uno) => uno.id === id));
    // Cambiar los tractos no toca las carretas elegidas, y al revés.
    const elegirDelTipo = (lista: typeof vehiculos, elegidos: number[]) =>
        setData('vehiculos', [
            ...data.vehiculos.filter(
                (id) => !lista.some((uno) => uno.id === id),
            ),
            ...elegidos,
        ]);

    const enviar = (evento: React.FormEvent) => {
        evento.preventDefault();

        if (correccion) {
            post(corregir(correccion.valeId).url, {
                preserveScroll: true,
                onSuccess: () => onOpenChange(false),
            });

            return;
        }

        post(store().url, { preserveScroll: true });
    };

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>
                        {correccion ? 'Corregir vale' : 'Pedir vale de gasto'}
                    </DialogTitle>
                    <DialogDescription>
                        {correccion
                            ? correccion.vuelveAAprobacion
                                ? 'Ya estaba aprobado: al guardar vuelve a gerencia para aprobarlo de nuevo. Si solo cobran menos, usa «Rebaja acordada».'
                                : 'Corrige lo que haga falta. Si cambias el monto, el nuevo es el que vale.'
                            : 'El vale se pide antes de gastar: gerencia lo revisa y te avisa cuando lo aprueba.'}
                    </DialogDescription>
                </DialogHeader>

                <form onSubmit={enviar} className="flex flex-col gap-4">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field
                            label="Área que pide"
                            error={errors.area}
                            required
                        >
                            {(id) => (
                                <Select
                                    value={data.area}
                                    onValueChange={(valor) =>
                                        setData('area', valor)
                                    }
                                >
                                    <SelectTrigger id={id} className="w-full">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {areas.map((area) => (
                                            <SelectItem
                                                key={area.value}
                                                value={area.value}
                                            >
                                                {area.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            )}
                        </Field>
                        <Field
                            label="Categoría"
                            error={errors.categoria_gasto_id}
                            required
                        >
                            {(id) => (
                                <Select
                                    value={data.categoria_gasto_id}
                                    onValueChange={(valor) =>
                                        setData('categoria_gasto_id', valor)
                                    }
                                >
                                    <SelectTrigger id={id} className="w-full">
                                        <SelectValue placeholder="Elige una" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {categorias.map((categoria) => (
                                            <SelectItem
                                                key={categoria.id}
                                                value={String(categoria.id)}
                                            >
                                                {categoria.nombre}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            )}
                        </Field>
                    </div>

                    <Field
                        label="Qué se va a pagar"
                        error={errors.concepto}
                        required
                    >
                        {(id) => (
                            <Input
                                id={id}
                                value={data.concepto}
                                onChange={(e) =>
                                    setData('concepto', e.target.value)
                                }
                                placeholder="Peajes de la ruta a Arequipa"
                            />
                        )}
                    </Field>

                    <Field label="Para qué" error={errors.motivo} required>
                        {(id) => (
                            <Textarea
                                id={id}
                                rows={2}
                                value={data.motivo}
                                onChange={(e) =>
                                    setData('motivo', e.target.value)
                                }
                                placeholder="Por qué hace falta el gasto"
                            />
                        )}
                    </Field>

                    <Field
                        label="RUC de quien factura (opcional)"
                        error={errors.ruc}
                        ayuda="Si te van a dar factura, ponlo: trae el nombre de SUNAT y el gasto queda en el historial del proveedor."
                    >
                        {(id) => (
                            <CampoRuc
                                id={id}
                                valor={data.ruc}
                                onCambio={(ruc) => setData('ruc', ruc)}
                                onEncontrado={ponerNombreDelRuc}
                            />
                        )}
                    </Field>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field label="Monto (S/)" error={errors.monto} required>
                            {(id) => (
                                <Input
                                    id={id}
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
                            )}
                        </Field>
                        <Field
                            label="A quién se le paga"
                            error={errors.beneficiario}
                            required
                        >
                            {(id) => (
                                <Input
                                    id={id}
                                    value={data.beneficiario}
                                    onChange={(e) =>
                                        setData('beneficiario', e.target.value)
                                    }
                                    placeholder="Persona o empresa"
                                />
                            )}
                        </Field>
                    </div>

                    <fieldset className="grid gap-3 rounded-lg border p-3">
                        <legend className="px-1 text-sm font-medium">
                            ¿Para qué es el gasto?
                        </legend>
                        <p className="-mt-1 text-xs text-muted-foreground">
                            Marca las unidades y los conductores que
                            correspondan, uno o varios. Si es un gasto general
                            del área, déjalo vacío.
                        </p>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Field label="Tractos" error={errores['vehiculos']}>
                                {(id) => (
                                    <SelectorMultiple
                                        id={id}
                                        etiqueta="Ninguno"
                                        valores={delTipo(tractos)}
                                        onCambio={(elegidos) =>
                                            elegirDelTipo(tractos, elegidos)
                                        }
                                        opciones={tractos.map((vehiculo) => ({
                                            valor: vehiculo.id,
                                            etiqueta: formatearPlaca(
                                                vehiculo.placa,
                                            ),
                                        }))}
                                    />
                                )}
                            </Field>
                            <Field label="Carretas">
                                {(id) => (
                                    <SelectorMultiple
                                        id={id}
                                        etiqueta="Ninguna"
                                        valores={delTipo(carretas)}
                                        onCambio={(elegidos) =>
                                            elegirDelTipo(carretas, elegidos)
                                        }
                                        opciones={carretas.map((vehiculo) => ({
                                            valor: vehiculo.id,
                                            etiqueta: formatearPlaca(
                                                vehiculo.placa,
                                            ),
                                        }))}
                                    />
                                )}
                            </Field>
                        </div>
                        <Field
                            label="Conductores"
                            error={errores['conductores']}
                        >
                            {(id) => (
                                <SelectorMultiple
                                    id={id}
                                    etiqueta="Ninguno"
                                    valores={data.conductores}
                                    onCambio={(elegidos) =>
                                        setData('conductores', elegidos)
                                    }
                                    opciones={conductores.map((conductor) => ({
                                        valor: conductor.id,
                                        etiqueta: conductor.nombre,
                                    }))}
                                />
                            )}
                        </Field>
                    </fieldset>

                    <div className="grid gap-1.5">
                        <span className="text-sm font-medium">
                            {correccion
                                ? `Agregar sustento (ya tiene ${correccion.sustentoActual} de 3)`
                                : 'Sustento (opcional)'}
                        </span>
                        <CampoArchivo
                            archivos={data.sustento}
                            onArchivos={(lista) => setData('sustento', lista)}
                            multiple
                            perfil="comprobante"
                            maximoKb={maximoKb}
                            progreso={progress?.percentage ?? null}
                            onPreparando={setPreparando}
                            error={
                                errores.sustento ??
                                Object.entries(errores).find(([clave]) =>
                                    clave.startsWith('sustento.'),
                                )?.[1]
                            }
                        />
                    </div>

                    <DialogFooter>
                        <DialogClose asChild>
                            <Button variant="outline" type="button">
                                Cancelar
                            </Button>
                        </DialogClose>
                        <Button
                            type="submit"
                            disabled={processing || preparando}
                        >
                            {processing && <Spinner />}
                            {correccion ? 'Guardar corrección' : 'Pedir vale'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
