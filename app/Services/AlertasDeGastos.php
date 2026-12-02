<?php

namespace App\Services;

use App\Enums\EstadoValeCompra;
use App\Enums\TipoAlerta;
use App\Models\User;
use App\Models\ValeGasto;

/**
 * Los avisos de un vale de gasto: a gerencia cuando hay uno por aprobar, y a
 * quien lo pidió cuando se resuelve.
 */
class AlertasDeGastos
{
    public function __construct(private readonly Alertas $alertas) {}

    public function porAprobar(ValeGasto $vale, ?User $autor): void
    {
        $vale->loadMissing(['categoria', 'vehiculos:id,placa,tipo', 'conductores:id,nombres,apellidos', 'solicitante:id,name']);
        $sustento = $vale->getMedia('sustento');

        $this->alertas->avisar(
            TipoAlerta::ValeGastoPorAprobar,
            "Vale de gasto {$vale->numero()} por aprobar: {$this->monto($vale)}",
            implode("\n", array_filter([
                "Área: {$vale->area->label()}".($vale->solicitante === null ? '' : " ({$vale->solicitante->name})"),
                "Categoría: {$vale->categoria->nombre}",
                "Qué: {$vale->concepto}",
                "Para qué: {$vale->motivo}",
                "Se paga a: {$vale->beneficiario}",
                $vale->para() === null ? null : "Para: {$vale->para()}",
                'Abre el enlace para aprobarlo o rechazarlo.',
            ])),
            route('gastos.show', $vale),
            $autor,
            // Por WhatsApp va con su formato y, si hay, la cotización adjunta.
            whatsapp: implode("\n", array_filter([
                '🧾 *Vale de gasto por aprobar*',
                "*{$vale->numero()}* · *{$this->monto($vale)}*",
                '',
                "🏢 {$vale->area->label()}".($vale->solicitante === null ? '' : " · pidió {$vale->solicitante->name}"),
                "🏷️ {$vale->categoria->nombre}",
                "📝 {$vale->concepto}",
                "💬 {$vale->motivo}",
                "💵 Se le paga a: {$vale->beneficiario}",
                ...array_map(fn (string $destino): string => "🚛 {$destino}", $vale->destinos()),
                '',
                match ($sustento->count()) {
                    0 => null,
                    1 => '📎 Va adjunto el sustento.',
                    default => "📎 Va adjunto un sustento; hay {$sustento->count()} en el vale.",
                },
                'Aprobar o rechazar:',
                route('gastos.show', $vale),
            ], fn (?string $linea): bool => $linea !== null)),
            adjunto: $sustento->first()?->id,
        );
    }

    public function resuelto(ValeGasto $vale, ?User $autor): void
    {
        if ($vale->solicitado_por === null) {
            return;
        }

        $aprobado = $vale->estado === EstadoValeCompra::Aprobado;

        $this->alertas->avisar(
            TipoAlerta::ValeGastoResuelto,
            $aprobado
                ? "Vale de gasto {$vale->numero()} aprobado: {$this->monto($vale)}"
                : "Vale de gasto {$vale->numero()} rechazado",
            $aprobado
                ? "Ya se puede hacer el gasto: {$vale->concepto}."
                : 'Motivo: '.($vale->motivo_rechazo ?? '—'),
            route('gastos.show', $vale),
            $autor,
            [$vale->solicitado_por],
        );
    }

    /**
     * A quien pidió el vale: ya está pagado.
     */
    public function pagado(ValeGasto $vale, ?User $autor): void
    {
        if ($vale->solicitado_por === null) {
            return;
        }

        $this->alertas->avisar(
            TipoAlerta::ValeGastoResuelto,
            "Vale de gasto {$vale->numero()} pagado: {$this->monto($vale)}",
            implode(' · ', array_filter([
                $vale->medio_pago?->label(),
                $vale->numero_operacion === null ? null : "operación {$vale->numero_operacion}",
                $vale->concepto,
            ])),
            route('gastos.show', $vale),
            $autor,
            [$vale->solicitado_por],
        );
    }

    private function monto(ValeGasto $vale): string
    {
        return 'S/ '.number_format((float) $vale->monto, 2);
    }
}
