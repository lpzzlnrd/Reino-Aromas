<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\Ticket;
use App\Models\User;

class TicketService
{
    public function __construct(private readonly ActivityLogService $activityLogService) {}

    /**
     * Crea un ticket para la conversación si todavía no tiene uno.
     */
    /**
     * @param array{source?: string|null, ref?: string|null, label?: string|null}|null $origen
     *        Por dónde entró el cliente. Solo cuenta el PRIMER contacto: si el
     *        caso ya existe, no se pisa (salvo que no tuviera origen).
     */
    public function ensureTicketExists(Conversation $conversation, ?array $origen = null): Ticket
    {
        if ($conversation->ticket) {
            $ticket = $conversation->ticket;

            if ($origen !== null && $ticket->source === null && ($origen['source'] ?? null) !== null) {
                $ticket->update($this->camposDeOrigen($origen));
            }

            return $ticket;
        }

        $ticket = $conversation->ticket()->create([
            'status'   => 'nuevo',
            'priority' => 'media',
            'city'     => $conversation->contact->city,
            // Igual que la sede: se copia del contacto para que el reporte
            // por estado no necesite un JOIN y el ticket conserve de donde
            // venia el cliente aunque despues se corrija su ficha.
            'state'    => $conversation->contact->state,
            ...($origen !== null ? $this->camposDeOrigen($origen) : []),
        ]);

        $this->activityLogService->log(
            causerType: null,
            causerId:   null,
            targetType: Ticket::class,
            targetId:   $ticket->id,
            action:     'ticket.created',
            metadata:   ['channel' => $conversation->contact->channel, 'source' => $ticket->source],
        );

        return $ticket;
    }

    /**
     * El origen de un mensaje que trae `referral`: un anuncio (Click-to-
     * WhatsApp, Click-to-Instagram/Messenger) o un enlace ig.me / m.me.
     *
     * Las tres APIs lo mandan con nombres distintos; se aceptan todos. Sin
     * referral devuelve el origen por defecto del canal.
     *
     * @return array{source: string, ref?: string|null, label?: string|null}
     */
    public static function origenDesdeReferral(mixed $referral, string $porDefecto): array
    {
        if (! is_array($referral) || $referral === []) {
            return ['source' => $porDefecto];
        }

        $tipo = strtolower((string) ($referral['source_type'] ?? $referral['source'] ?? ''));
        $esAnuncio = in_array($tipo, ['ad', 'ads'], true)
            || isset($referral['ad_id'])
            || isset($referral['ads_context_data']);

        $ref = $referral['ad_id'] ?? $referral['source_id'] ?? $referral['ref'] ?? null;
        $etiqueta = $referral['ads_context_data']['ad_title'] ?? $referral['headline'] ?? $referral['ref'] ?? null;

        return [
            'source' => $esAnuncio ? 'ad' : 'link',
            'ref'    => is_scalar($ref) ? (string) $ref : null,
            'label'  => is_string($etiqueta) ? $etiqueta : null,
        ];
    }

    /**
     * @param  array{source?: string|null, ref?: string|null, label?: string|null} $origen
     * @return array{source: string|null, source_ref: string|null, source_label: string|null}
     */
    private function camposDeOrigen(array $origen): array
    {
        return [
            'source'       => $origen['source'] ?? null,
            'source_ref'   => isset($origen['ref']) ? mb_substr((string) $origen['ref'], 0, 191) : null,
            'source_label' => isset($origen['label']) ? mb_substr((string) $origen['label'], 0, 255) : null,
        ];
    }

    /**
     * Califica un ticket desde una automatización, sin usuario humano.
     *
     * Existe aparte de changeStatus/changePriority porque esos exigen un User
     * y aquí no lo hay: el cambio lo origina un Flow de WhatsApp, no un agente.
     * Forzar un usuario real ensuciaría la auditoría atribuyéndole a alguien
     * algo que no hizo.
     *
     * Actualiza estado y prioridad en una sola operación porque en el Flow
     * ambos cambian juntos: "estoy interesado" implica status=interesado Y
     * priority=muy_alta. Dos llamadas separadas dejarían el ticket en un
     * estado intermedio inconsistente si la segunda falla.
     *
     * @param string      $origen   Qué automatización lo originó (ej. 'whatsapp_flow').
     * @param array<string, mixed> $extra Campos adicionales del ticket (course_interest, city…).
     */
    public function qualifyAutomatically(
        Ticket $ticket,
        string $status,
        string $priority,
        string $origen,
        array $extra = [],
    ): Ticket {
        $anterior = ['status' => $ticket->status, 'priority' => $ticket->priority];

        // Para el historial de etapas: este cambio lo hizo una automatización.
        $ticket->origenCambio = $origen;

        $ticket->update([
            'status'      => $status,
            'priority'    => $priority,
            'reserved_at' => $status === 'reservado' ? now() : $ticket->reserved_at,
            'closed_at'   => $status === 'cerrado' ? now() : $ticket->closed_at,
            ...$extra,
        ]);

        // causer nulo a propósito: no hay humano detrás. El campo 'origen' del
        // metadata es lo que permite filtrar después qué tickets llegaron
        // precalificados por un Flow.
        $this->activityLogService->log(
            causerType: null,
            causerId:   null,
            targetType: Ticket::class,
            targetId:   $ticket->id,
            action:     'ticket.qualified_automatically',
            metadata:   [
                'origen'   => $origen,
                'from'     => $anterior,
                'to'       => ['status' => $status, 'priority' => $priority],
            ],
        );

        return $ticket->fresh();
    }

    /**
     * Cambia el estado de un ticket y registra el cambio en activity_logs.
     */
    public function changeStatus(Ticket $ticket, string $status, User $byUser): void
    {
        $previous = $ticket->status;

        $ticket->update([
            'status'      => $status,
            'closed_at'   => $status === 'cerrado' ? now() : $ticket->closed_at,
            'reserved_at' => $status === 'reservado' ? now() : $ticket->reserved_at,
        ]);

        $this->activityLogService->log(
            causerType: User::class,
            causerId:   $byUser->id,
            targetType: Ticket::class,
            targetId:   $ticket->id,
            action:     'ticket.status_changed',
            metadata:   ['from' => $previous, 'to' => $status],
        );
    }

    /**
     * Cambia la prioridad de un ticket y registra el cambio.
     */
    public function changePriority(Ticket $ticket, string $priority, User $byUser): void
    {
        $previous = $ticket->priority;

        $ticket->update(['priority' => $priority]);

        $this->activityLogService->log(
            causerType: User::class,
            causerId:   $byUser->id,
            targetType: Ticket::class,
            targetId:   $ticket->id,
            action:     'ticket.priority_changed',
            metadata:   ['from' => $previous, 'to' => $priority],
        );
    }
}
