import imageCompression from 'browser-image-compression';
// La librería corre en un web worker, y ese worker la vuelve a cargar por
// URL. Por defecto la pide a un CDN; acá se le da la copia que sirve la
// propia aplicación, para no depender de nadie de afuera.
import urlLibreria from 'browser-image-compression/dist/browser-image-compression.js?url';

/**
 * Tamaño y calidad con los que sale una foto. Son los mismos números de
 * `config/uploads.php`: si cambias unos, cambia los otros.
 *
 * - `foto`: el estado de una pieza, un tablero, un voucher.
 * - `comprobante`: un papel que hay que poder leer; pide más detalle.
 */
export const PERFILES_DE_IMAGEN = {
    foto: { ladoMaximo: 1920, calidad: 0.8 },
    comprobante: { ladoMaximo: 2200, calidad: 0.85 },
} as const;

export type PerfilDeImagen = keyof typeof PERFILES_DE_IMAGEN;

/** Cuánto pesaba cada archivo antes de comprimirlo, para mostrarlo. */
const pesosOriginales = new WeakMap<File, number>();

/** El peso del archivo tal como salió de la cámara o de la carpeta. */
export function pesoOriginal(archivo: File): number {
    return pesosOriginales.get(archivo) ?? archivo.size;
}

/**
 * Achica una foto antes de subirla. La cámara de un celular saca fotos de 4
 * a 8 MB; con 1920 px de lado mayor queda en unos cientos de KB: sube rápido
 * con datos móviles y no llena el servidor. El trabajo corre en un web
 * worker, así que la pantalla no se congela mientras tanto.
 *
 * Un PDF —o cualquier cosa que no sea imagen— pasa sin tocarse. Si la
 * compresión falla (un formato que el navegador no sabe leer, como el HEIC
 * fuera de Safari) o el resultado pesa más, se devuelve el original y que lo
 * resuelva el servidor.
 */
export async function comprimirImagen(
    archivo: File,
    perfil: PerfilDeImagen = 'foto',
    marcaDeAgua?: string,
): Promise<File> {
    if (!archivo.type.startsWith('image/')) {
        return archivo;
    }

    const listo = await achicar(archivo, perfil);

    if (marcaDeAgua === undefined) {
        return listo;
    }

    const marcado = await estamparMarca(listo, marcaDeAgua, perfil);

    if (marcado !== listo) {
        pesosOriginales.set(marcado, pesoOriginal(listo));
    }

    return marcado;
}

async function achicar(archivo: File, perfil: PerfilDeImagen): Promise<File> {
    const { ladoMaximo, calidad } = PERFILES_DE_IMAGEN[perfil];

    try {
        const comprimido = await imageCompression(archivo, {
            maxWidthOrHeight: ladoMaximo,
            initialQuality: calidad,
            fileType: 'image/jpeg',
            useWebWorker: true,
            libURL: new URL(urlLibreria, window.location.origin).href,
        });

        if (comprimido.size >= archivo.size) {
            return archivo;
        }

        const nombre = archivo.name.replace(/\.[^.]+$/, '') + '.jpg';
        const listo = new File([comprimido], nombre, { type: 'image/jpeg' });

        pesosOriginales.set(listo, archivo.size);

        return listo;
    } catch {
        return archivo;
    }
}

/** «16/12/2026 15:06», la hora del celular en el momento de la foto. */
export function fechaHoraDeAhora(): string {
    return new Intl.DateTimeFormat('es-PE', {
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        hour12: false,
    })
        .format(new Date())
        .replace(',', '');
}

/**
 * Escribe en la foto, sobre una franja oscura abajo, la fecha y hora del
 * celular y el texto que se le pase (la placa, el ítem). Queda grabado en la
 * imagen: sale igual en la ficha y en el acta, y no se puede quitar.
 *
 * Si el navegador no sabe leer la imagen, se devuelve tal cual.
 */
async function estamparMarca(
    archivo: File,
    texto: string,
    perfil: PerfilDeImagen,
): Promise<File> {
    try {
        const imagen = await createImageBitmap(archivo);
        const escala = Math.min(
            1,
            PERFILES_DE_IMAGEN[perfil].ladoMaximo /
                Math.max(imagen.width, imagen.height),
        );
        const lienzo = document.createElement('canvas');
        lienzo.width = Math.round(imagen.width * escala);
        lienzo.height = Math.round(imagen.height * escala);

        const contexto = lienzo.getContext('2d');

        if (!contexto) {
            return archivo;
        }

        contexto.drawImage(imagen, 0, 0, lienzo.width, lienzo.height);
        imagen.close();

        const linea = [fechaHoraDeAhora(), texto].filter(Boolean).join(' · ');
        const letra = Math.max(14, Math.round(lienzo.width / 40));
        const margen = Math.round(letra * 0.6);

        contexto.font = `600 ${letra}px system-ui, sans-serif`;
        contexto.textBaseline = 'middle';

        let mostrado = linea;

        while (
            mostrado.length > 4 &&
            contexto.measureText(mostrado).width > lienzo.width - margen * 2
        ) {
            mostrado = mostrado.slice(0, -2) + '…';
        }

        const alto = letra + margen * 2;

        contexto.fillStyle = 'rgba(0, 0, 0, 0.55)';
        contexto.fillRect(0, lienzo.height - alto, lienzo.width, alto);
        contexto.fillStyle = '#ffffff';
        contexto.fillText(mostrado, margen, lienzo.height - alto / 2);

        const blob = await new Promise<Blob | null>((resolver) =>
            lienzo.toBlob(
                resolver,
                'image/jpeg',
                PERFILES_DE_IMAGEN[perfil].calidad,
            ),
        );

        if (!blob) {
            return archivo;
        }

        const nombre = archivo.name.replace(/\.[^.]+$/, '') + '.jpg';

        return new File([blob], nombre, { type: 'image/jpeg' });
    } catch {
        return archivo;
    }
}

/** «310 KB», «4.2 MB». */
export function formatearPeso(bytes: number): string {
    return bytes < 1024 * 1024
        ? `${Math.max(1, Math.ceil(bytes / 1024))} KB`
        : `${(bytes / 1024 / 1024).toFixed(1)} MB`;
}
