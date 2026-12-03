import { useForm } from '@inertiajs/react';
import { X } from 'lucide-react';
import { store } from '@/actions/App/Http/Controllers/AbastecimientoController';
import { galones, soles } from '@/components/abastecimiento/barra-combustible';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import type {
    PuntoRegistro,
    TramoCombustible,
    VueltaAbastecimiento,
} from '@/types/abastecimiento';

type FormData = {
    vehiculo_id: number;
    vuelta_id: number;
    sentido: 'ida' | 'regreso';
    punto_abastecimiento_id: number | null;
    fecha: string;
    galones: string;
    precio_galon: string;
    motivo_exceso: string;
};

/** El valor del selector que lleva al formulario completo. */
const MAS_OPCIONES = 'mas';

function hoy(): string {
    const ahora = new Date();
    const mes = String(ahora.getMonth() + 1).padStart(2, '0');
    const dia = String(ahora.getDate()).padStart(2, '0');

    return `${ahora.getFullYear()}-${mes}-${dia}`;
}

/** Sin los restos de sumar decimales: 69.99999 es 70. */
const redondo = (valor: number): number => Math.round(valor * 100) / 100;

/**
 * Lo que ya entró en un punto del tramo: el voucher si lo tiene; si no, lo
 * registrado.
 */
function cargadoEn(
    vuelta: VueltaAbastecimiento,
    tramo: TramoCombustible,
    puntoId: number,
): number {
    return vuelta.abastecimientos
        .filter(
            (registro) =>
                registro.anulado === null &&
                registro.sentido === tramo.sentido &&
                registro.punto_id === puntoId,
        )
        .reduce(
            (suma, registro) =>
                suma + (registro.despacho?.galones ?? registro.galones),
            0,
        );
}

/**
 * Los galones que se proponen en un punto: lo que se suele cargar ahí en
 * esta carga; si no hay historia, lo que la ruta sugiere ahí y todavía no
 * se cargó. Nunca más de lo que le queda al tramo, y en un punto del que no
 * se sabe nada, eso mismo: lo que queda.
 */
function galonesSugeridos(
    vuelta: VueltaAbastecimiento,
    tramo: TramoCombustible,
    puntoId: number | null,
): number {
    const queda = tramo.falta ?? 0;

    // Lo que se suele cargar ahí en esta carga (150 en Juliaca, y después
    // los 70 de Arequipa), sin pasar de lo que queda.
    if (
        puntoId !== null &&
        tramo.sugerencia?.punto_id === puntoId &&
        tramo.sugerencia.galones > 0
    ) {
        return queda > 0
            ? Math.min(tramo.sugerencia.galones, queda)
            : tramo.sugerencia.galones;
    }

    const sugerido =
        puntoId === null
            ? null
            : (tramo.puntos.find((punto) => punto.punto_id === puntoId)
                  ?.previsto ?? null);

    if (puntoId === null || sugerido === null) {
        return queda;
    }

    const delPunto = redondo(sugerido - cargadoEn(vuelta, tramo, puntoId));

    return delPunto > 0 ? Math.min(delPunto, queda) : queda;
}

/**
 * El punto que toca: donde se suele hacer esta carga en esa ruta y, si no
 * hay historia, el primero de los que nombra la ruta que todavía no tiene
 * lo suyo. Null si no se sabe: lo elige quien registra.
 */
function puntoQueToca(
    vuelta: VueltaAbastecimiento,
    tramo: TramoCombustible,
    puntos: PuntoRegistro[],
): number | null {
    const costumbre = tramo.sugerencia?.punto_id ?? null;

    if (costumbre !== null && puntos.some((punto) => punto.id === costumbre)) {
        return costumbre;
    }

    const pendiente = tramo.puntos.find(
        (punto) =>
            punto.punto_id !== null &&
            puntos.some((opcion) => opcion.id === punto.punto_id) &&
            (punto.previsto === null ||
                cargadoEn(vuelta, tramo, punto.punto_id) < punto.previsto),
    );

    return pendiente?.punto_id ?? null;
}

/**
 * Registrar una carga sin salir de la fila del ticket: el punto, los
 * galones, el precio y la fecha. Todo viene propuesto (el grifo y los
 * galones que se suelen cargar en esa ruta, el último precio de ese grifo,
 * hoy), así que lo normal es revisar y guardar. Lo raro (tanque full, un grifo fuera de la
 * lista, una observación) va por «Más opciones».
 */
export function CargaRapida({
    vuelta,
    tramo,
    puntos,
    puedeExcederTope,
    onMasOpciones,
    onCerrar,
}: {
    vuelta: VueltaAbastecimiento;
    /** Un tramo con tope: sin tope no hay contra qué registrar. */
    tramo: TramoCombustible;
    puntos: PuntoRegistro[];
    puedeExcederTope: boolean;
    onMasOpciones: () => void;
    onCerrar: () => void;
}) {
    const puntoInicial = puntoQueToca(vuelta, tramo, puntos);
    const precioDe = (puntoId: number | null): string => {
        const precio =
            puntos.find((punto) => punto.id === puntoId)?.ultimo_precio ?? null;

        return precio === null ? '' : String(precio);
    };
    const sugeridosEn = (puntoId: number | null): string => {
        const sugeridos = galonesSugeridos(vuelta, tramo, puntoId);

        return sugeridos > 0 ? String(sugeridos) : '';
    };

    const { data, setData, post, processing, errors } = useForm<FormData>({
        vehiculo_id: vuelta.tracto.id,
        vuelta_id: vuelta.id,
        sentido: tramo.sentido,
        punto_abastecimiento_id: puntoInicial,
        fecha: hoy(),
        galones: sugeridosEn(puntoInicial),
        precio_galon: precioDe(puntoInicial),
        motivo_exceso: '',
    });

    const queda = tramo.falta ?? 0;
    const excede = data.galones !== '' && Number(data.galones) > queda + 0.001;
    const importe =
        data.galones !== '' && data.precio_galon !== ''
            ? Number(data.galones) * Number(data.precio_galon)
            : null;
    const conFull =
        tramo.tanque_lleno.puntos.length > 0 && !tramo.tanque_lleno.usado;
    const fallas = [
        errors.vuelta_id,
        errors.sentido,
        errors.punto_abastecimiento_id,
        errors.fecha,
        errors.vehiculo_id,
    ].filter(Boolean);

    const enviar = (evento: React.FormEvent) => {
        evento.preventDefault();
        post(store().url, {
            preserveScroll: true,
            // Con el tramo completo no hay más que cargar: se cierra. Si
            // queda (el reparto entre grifos), sigue abierto con lo que falta.
            onSuccess: () => {
                if (Number(data.galones) >= queda - 0.001) {
                    onCerrar();
                }
            },
        });
    };

    return (
        <form
            onSubmit={enviar}
            aria-label={`Registrar carga de ${vuelta.tracto.placa}`}
            className="flex flex-col gap-2"
        >
            <div className="grid grid-cols-2 items-start gap-2 md:flex md:flex-wrap">
                <div className="col-span-2 md:w-56">
                    <Field
                        label="Punto"
                        error={undefined}
                        ayuda={
                            conFull
                                ? `Tanque full en ${tramo.tanque_lleno.puntos.map((punto) => punto.punto).join(' o ')}: por «Más opciones».`
                                : undefined
                        }
                    >
                        {(id) => (
                            <Select
                                value={
                                    data.punto_abastecimiento_id
                                        ? String(data.punto_abastecimiento_id)
                                        : undefined
                                }
                                onValueChange={(valor) => {
                                    if (valor === MAS_OPCIONES) {
                                        onMasOpciones();

                                        return;
                                    }

                                    const puntoId = Number(valor);

                                    setData((anterior) => ({
                                        ...anterior,
                                        punto_abastecimiento_id: puntoId,
                                        // Lo que la ruta sugiere en ese
                                        // grifo y su último precio; si no
                                        // calza, se escribe encima.
                                        galones: sugeridosEn(puntoId),
                                        precio_galon:
                                            precioDe(puntoId) ||
                                            anterior.precio_galon,
                                    }));
                                }}
                            >
                                <SelectTrigger id={id} className="w-full">
                                    <SelectValue placeholder="Elegir…" />
                                </SelectTrigger>
                                <SelectContent>
                                    {puntos.map((punto) => (
                                        <SelectItem
                                            key={punto.id}
                                            value={String(punto.id)}
                                        >
                                            {punto.nombre}
                                        </SelectItem>
                                    ))}
                                    <SelectItem value={MAS_OPCIONES}>
                                        Otro punto o tanque full…
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        )}
                    </Field>
                </div>

                <div className="md:w-28">
                    <Field label="Galones" error={errors.galones} required>
                        {(id) => (
                            <Input
                                id={id}
                                autoFocus
                                type="number"
                                inputMode="decimal"
                                min="0"
                                step="0.00001"
                                name="galones"
                                value={data.galones}
                                onFocus={(evento) => evento.target.select()}
                                onChange={(evento) =>
                                    setData('galones', evento.target.value)
                                }
                            />
                        )}
                    </Field>
                </div>

                <div className="md:w-28">
                    <Field
                        label="S/ por galón"
                        error={errors.precio_galon}
                        required
                    >
                        {(id) => (
                            <Input
                                id={id}
                                type="number"
                                inputMode="decimal"
                                min="0"
                                step="0.001"
                                placeholder="16.40"
                                name="precio_galon"
                                value={data.precio_galon}
                                onChange={(evento) =>
                                    setData('precio_galon', evento.target.value)
                                }
                            />
                        )}
                    </Field>
                </div>

                <div className="col-span-2 md:w-40">
                    <Field label="Fecha" error={undefined} required>
                        {(id) => (
                            <Input
                                id={id}
                                type="date"
                                name="fecha"
                                value={data.fecha}
                                onChange={(evento) =>
                                    setData('fecha', evento.target.value)
                                }
                            />
                        )}
                    </Field>
                </div>

                <div className="col-span-2 flex items-center gap-1 md:mt-5.5">
                    <Button
                        type="submit"
                        className="flex-1 md:flex-none pointer-coarse:min-h-11"
                        disabled={
                            processing ||
                            data.galones === '' ||
                            data.precio_galon === '' ||
                            (excede &&
                                (!puedeExcederTope ||
                                    data.motivo_exceso.trim() === ''))
                        }
                    >
                        Guardar
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        className="pointer-coarse:min-h-11"
                        onClick={onMasOpciones}
                    >
                        Más opciones
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        aria-label="Cerrar"
                        title="Cerrar"
                        className="pointer-coarse:size-11"
                        onClick={onCerrar}
                    >
                        <X className="size-4" />
                    </Button>
                </div>
            </div>

            {(excede || errors.motivo_exceso) && (
                <Field
                    label={`Pasa el tope por ${galones(redondo(Number(data.galones) - queda))}: ¿por qué?`}
                    error={errors.motivo_exceso}
                    required
                    ayuda={
                        puedeExcederTope
                            ? 'Queda registrado quién lo dio y por qué.'
                            : 'Pasar el tope lo decide solo quien tiene permiso: pídeselo.'
                    }
                >
                    {(id) => (
                        <Input
                            id={id}
                            maxLength={500}
                            disabled={!puedeExcederTope}
                            placeholder="Ej.: fue a Crucero, movimientos en mina"
                            value={data.motivo_exceso}
                            onChange={(evento) =>
                                setData('motivo_exceso', evento.target.value)
                            }
                        />
                    )}
                </Field>
            )}

            {fallas.length > 0 && (
                <p role="alert" className="text-sm text-destructive">
                    {fallas.join(' ')}
                </p>
            )}

            <p className="text-xs text-muted-foreground tabular-nums">
                {tramo.sentido === 'ida' ? 'Ida' : 'Vuelta'} de {vuelta.codigo}:{' '}
                {queda > 0
                    ? `quedan ${galones(queda)} del tope de ${galones(tramo.previsto)}`
                    : `el tope de ${galones(tramo.previsto)} ya está completo`}
                {importe !== null && ` · esta carga: ${soles(importe)}`}
            </p>
        </form>
    );
}
