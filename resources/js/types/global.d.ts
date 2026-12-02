import type { Campanita } from '@/types/alertas';
import type { Auth } from '@/types/auth';

declare module 'react' {
    // eslint-disable-next-line @typescript-eslint/no-unused-vars
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            esAmbientePrueba: boolean;
            /** La campanita: alertas sin leer y las últimas. Null sin sesión. */
            campanita: Campanita | null;
            /** Pendientes de hoy por entrada del menú (taller, abastecimiento, programacion) y lo que espera a gerencia. */
            pendientesMenu: Partial<
                Record<
                    | 'taller'
                    | 'abastecimiento'
                    | 'programacion'
                    | 'aprobaciones',
                    number
                >
            >;
            auth: Auth;
            sidebarOpen: boolean;
            [key: string]: unknown;
        };
    }
}
