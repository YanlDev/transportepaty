<?php

namespace App\Http\Requests;

use App\Enums\EstadoOrdenTrabajo;
use App\Enums\PrioridadOrden;
use App\Enums\TipoOrdenTrabajo;
use App\Models\OrdenTrabajo;
use App\Models\PlanMantenimiento;
use App\Models\ServicioMantenimiento;
use App\Models\Vehiculo;
use App\Services\Archivos\ReglasDeArchivo;
use App\Services\EjecucionDeOrden;
use App\Services\MaterialesDeOrden;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Registrar un trabajo de taller, con su panel fotográfico. Las fotos llegan
 * ya achicadas desde el celular; el límite por foto es para la que se suba
 * sin pasar por ahí.
 */
class StoreOrdenTrabajoRequest extends FormRequest
{
    private const MAXIMO_FOTOS = 12;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'vehiculo_id' => ['required', 'integer', Rule::exists('vehiculos', 'id')->whereNull('deleted_at')],
            ...$this->reglasComunes(),
        ];
    }

    /**
     * Lo que comparten el alta y la edición.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    protected function reglasComunes(): array
    {
        return [
            'tipo' => ['required', Rule::enum(TipoOrdenTrabajo::class)],
            'servicio_mantenimiento_id' => [
                'nullable',
                'required_if:tipo,'.TipoOrdenTrabajo::Preventiva->value,
                'prohibited_if:tipo,'.TipoOrdenTrabajo::Correctiva->value,
                'integer',
                Rule::exists('servicios_mantenimiento', 'id'),
            ],
            'estado' => ['required', Rule::in($this->estadosElegibles())],
            'prioridad' => ['nullable', Rule::enum(PrioridadOrden::class)],
            // Dónde está la unidad si no está en la base; vacío = en la base.
            'ubicacion' => ['nullable', 'string', 'max:150'],
            // A quién se le asigna: uno o varios mecánicos, con su usuario.
            // Una pre-orden es para un mecánico: sin él nadie arma el
            // requerimiento.
            'mecanicos' => [Rule::requiredIf($this->input('estado') === EstadoOrdenTrabajo::Solicitada->value && ($this->orden() === null || $this->has('mecanicos'))), 'nullable', 'array', 'max:10'],
            'mecanicos.*' => ['integer', 'distinct', Rule::in($this->mecanicosElegibles())],
            'responsable_id' => ['nullable', 'integer'],
            'tareas' => ['nullable', 'array', 'max:60'],
            'tareas.*.id' => ['nullable', 'integer'],
            'tareas.*.descripcion' => ['required', 'string', 'max:500'],
            'fecha' => ['required', 'date'],
            'kilometraje' => ['nullable', 'integer', 'min:1', 'max:9999999'],
            'inicio' => ['nullable', 'date'],
            'termino' => ['nullable', 'date', 'after_or_equal:inicio'],
            'trabajo' => ['required', 'string', 'max:5000'],
            'tecnico' => ['nullable', 'string', 'max:150'],
            'observacion' => ['nullable', 'string', 'max:2000'],
            'diagnostico' => ['nullable', 'string', 'max:2000'],
            'proximo_mantenimiento' => ['nullable', 'string', 'max:500'],
            'justificacion_materiales' => ['nullable', 'string', 'min:10', 'max:1000'],
            'fotos_antes' => ['nullable', 'array', 'max:'.self::MAXIMO_FOTOS],
            'fotos_antes.*' => ReglasDeArchivo::imagen(),
            'fotos_despues' => ['nullable', 'array', 'max:'.self::MAXIMO_FOTOS],
            'fotos_despues.*' => ReglasDeArchivo::imagen(),
        ];
    }

    /**
     * El servicio tiene que ser del plan de la marca de la unidad, y una
     * preventiva que se da por finalizada necesita su km: es desde ahí que
     * se cuenta el próximo servicio.
     *
     * Además, para finalizarla tiene que haber salido del almacén todo lo
     * que pide su nivel. Si algo no salió (no se cambió, no había), se
     * finaliza igual pero diciendo por qué: queda escrito en la orden.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty() || $this->input('tipo') !== TipoOrdenTrabajo::Preventiva->value) {
                    return;
                }

                $vehiculo = $this->vehiculo();
                $plan = PlanMantenimiento::deMarca($vehiculo->marca);
                $servicio = ServicioMantenimiento::query()->find($this->integer('servicio_mantenimiento_id'));

                if ($plan === null || $servicio?->plan_mantenimiento_id !== $plan->id) {
                    $validator->errors()->add(
                        'servicio_mantenimiento_id',
                        $plan === null
                            ? 'La marca de '.$vehiculo->placa.' todavía no tiene plan de mantenimiento: regístralo como correctiva.'
                            : 'Ese servicio no es del plan '.$plan->marca.'.',
                    );

                    return;
                }

                if ($this->input('estado') !== EstadoOrdenTrabajo::Finalizada->value) {
                    return;
                }

                if (! $this->filled('kilometraje')) {
                    $validator->errors()->add('kilometraje', 'Anota el km: el próximo servicio se cuenta desde acá.');
                }

                $faltantes = app(MaterialesDeOrden::class)->faltantes($servicio, $this->orden());

                if ($faltantes !== [] && ! $this->filled('justificacion_materiales')) {
                    $validator->errors()->add(
                        'justificacion_materiales',
                        'No salió del almacén todo lo que pide el servicio '.$servicio->codigo.': '
                            .implode('; ', array_slice($faltantes, 0, 8))
                            .(count($faltantes) > 8 ? '; y '.(count($faltantes) - 8).' más' : '')
                            .'. Registra la entrega o explica por qué se cierra así.',
                    );
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'servicio_mantenimiento_id.required_if' => 'Elige el servicio del plan.',
            'estado.in' => 'Ese estado no se elige a mano: sale de lo que hace el mecánico.',
            'mecanicos.required' => 'Elige al mecánico que va a armar el requerimiento.',
            'mecanicos.*.in' => 'Ese usuario no es mecánico o ya no está activo.',
            'tareas.*.descripcion.required' => 'Escribe la tarea o quítala.',
            'justificacion_materiales.min' => 'Explica un poco más por qué se cierra sin esos repuestos.',
            'fotos_antes.max' => 'Hasta :max fotos por grupo.',
            'fotos_despues.max' => 'Hasta :max fotos por grupo.',
            'fotos_antes.*.max' => 'Cada foto debe pesar menos de 10 MB.',
            'fotos_despues.*.max' => 'Cada foto debe pesar menos de 10 MB.',
            'fotos_antes.*.mimetypes' => 'Cada foto debe ser JPG, PNG, WEBP o HEIC.',
            'fotos_despues.*.mimetypes' => 'Cada foto debe ser JPG, PNG, WEBP o HEIC.',
            'termino.after_or_equal' => 'El término no puede ser antes del inicio.',
        ];
    }

    /**
     * Una orden nueva nace como pre-orden, o se registra directo como
     * pendiente, en proceso o finalizada (un trabajo ya hecho). Al editar
     * también vale dejarla como está: los demás estados salen de una
     * acción, no se eligen.
     *
     * @return list<string>
     */
    protected function estadosElegibles(): array
    {
        return array_values(array_unique(array_filter([
            ...array_map(fn (EstadoOrdenTrabajo $estado): string => $estado->value, EstadoOrdenTrabajo::deTaller()),
            $this->orden() === null ? EstadoOrdenTrabajo::Solicitada->value : $this->orden()->estado->value,
        ])));
    }

    /**
     * Los mecánicos activos, más los que la orden ya tenía (aunque después
     * hayan dejado de serlo: no se pierde quién hizo el trabajo).
     *
     * @return list<int>
     */
    protected function mecanicosElegibles(): array
    {
        return array_values(array_unique([
            ...app(EjecucionDeOrden::class)->mecanicosDisponibles()->modelKeys(),
            ...($this->orden()?->mecanicos()->pluck('users.id')->all() ?? []),
        ]));
    }

    /**
     * La orden que se edita; al registrar una nueva todavía no hay.
     */
    protected function orden(): ?OrdenTrabajo
    {
        return null;
    }

    protected function vehiculo(): Vehiculo
    {
        return Vehiculo::query()->withTrashed()->findOrFail($this->integer('vehiculo_id'));
    }
}
