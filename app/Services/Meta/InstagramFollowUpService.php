<?php

declare(strict_types=1);

namespace App\Services\Meta;

use App\Models\Conversation;
use App\Models\InstagramBotSetting;
use App\Models\Message;
use App\Models\Ticket;
use App\Services\TemplateService;
use Illuminate\Support\Facades\Log;

/**
 * El recordatorio a quien recibió la información y no contestó.
 *
 * Instagram solo deja escribirle a alguien dentro de las 24 h desde su último
 * mensaje. Quien pidió info, recibió el menú y no siguió tocando, queda en
 * silencio y a las 24 h se pierde para siempre. Este servicio le manda UN
 * recordatorio antes de que se cierre la ventana.
 *
 * Lo corre crm:vigilar-conversaciones cada 5 minutos. Casi todo el código son
 * las razones para NO mandarlo, como en la respuesta automática al DM: un
 * recordatorio en mal momento (con un agente en medio, a quien ya reservó) es
 * peor que ninguno.
 */
class InstagramFollowUpService
{
    /** Tope por día: Meta penaliza el envío masivo. */
    public const MAX_POR_DIA = 150;

    /** Última hora en que se puede mandar: con margen antes de las 24 h. */
    public const ULTIMA_HORA = 23;

    public function __construct(
        private readonly InstagramService $instagram,
    ) {}

    /** @return int Cuántos recordatorios salieron. */
    public function enviarPendientes(): int
    {
        $config = InstagramBotSetting::actual();

        if (! $config->followup_active || trim((string) $config->followup_text) === '') {
            return 0;
        }

        $restantes = self::MAX_POR_DIA - Message::query()
            ->where('meta_payload->trigger', 'seguimiento')
            ->where('created_at', '>=', now()->startOfDay())
            ->count();

        if ($restantes <= 0) {
            return 0;
        }

        $horas = max(1, min(self::ULTIMA_HORA - 1, (int) $config->followup_hours));

        // Candidatas: Instagram, abiertas, y cuyo cliente escribió por última
        // vez dentro de la franja [horas, 23 h) — ventana todavía abierta.
        $candidatas = Conversation::query()
            ->where('status', Conversation::STATUS_OPEN)
            ->whereHas('contact', fn ($q) => $q->where('channel', 'instagram'))
            ->whereHas('messages', fn ($q) => $q
                ->where('direction', Message::DIRECTION_INBOUND)
                ->where('created_at', '>=', now()->subHours(self::ULTIMA_HORA)))
            ->with(['contact', 'ticket'])
            ->get();

        $enviados = 0;

        foreach ($candidatas as $conversacion) {
            if ($enviados >= $restantes) {
                break;
            }

            if ($this->motivoParaNoEnviar($conversacion, $horas) !== null) {
                continue;
            }

            if ($this->enviar($conversacion, $config)) {
                $enviados++;
            }
        }

        return $enviados;
    }

    /**
     * Por qué NO mandarle el recordatorio, o null si hay que mandarlo.
     *
     * Público para poder probar cada corte por separado.
     */
    public function motivoParaNoEnviar(Conversation $conversacion, int $horas): ?string
    {
        $ticket = $conversacion->ticket;

        // Quien ya avanzó o lo atiende una persona no necesita al bot.
        if ($ticket !== null
            && (! in_array($ticket->status, [Ticket::STATUS_NUEVO, Ticket::STATUS_INTERESADO], true)
                || $ticket->assigned_user_id !== null)) {
            return 'El caso ya avanzó o lo atiende un agente';
        }

        // reorder(): la relación ordena ASCENDENTE y un latest() quedaría
        // detrás (daría el mensaje más viejo).
        $ultimoEntrante = $conversacion->messages()->reorder()
            ->where('direction', Message::DIRECTION_INBOUND)
            ->latest('created_at')->latest('id')
            ->first();

        if ($ultimoEntrante === null || $ultimoEntrante->created_at === null) {
            return 'El cliente nunca escribió';
        }

        $espera = $ultimoEntrante->created_at->diffInMinutes(now(), true) / 60;

        if ($espera < $horas) {
            return 'Todavía es temprano';
        }

        if ($espera >= self::ULTIMA_HORA) {
            return 'La ventana de 24 h está por cerrar';
        }

        // Uno por ventana: si ya se le mandó después de su último mensaje, no
        // se repite.
        if ($conversacion->followup_sent_at !== null
            && $conversacion->followup_sent_at->gte($ultimoEntrante->created_at)) {
            return 'Ya se le mandó un recordatorio en esta ventana';
        }

        $salientesDespues = $conversacion->messages()
            ->where('direction', Message::DIRECTION_OUTBOUND)
            ->where('created_at', '>=', $ultimoEntrante->created_at)
            ->get(['sender_user_id', 'status', 'meta_payload']);

        // Hay que haberle respondido algo (el bot): si no, el cliente espera
        // respuesta y eso lo avisa crm:vigilar-conversaciones al agente.
        if ($salientesDespues->where('status', '!=', Message::STATUS_FAILED)->isEmpty()) {
            return 'Nadie le respondió todavía';
        }

        // Si una persona le escribió (desde el CRM o el teléfono), el
        // seguimiento es de esa persona, no del bot.
        $huboHumano = $salientesDespues->contains(fn (Message $m): bool => $m->sender_user_id !== null
            || (is_array($m->meta_payload) && ($m->meta_payload['origen'] ?? null) === 'app_instagram'));

        if ($huboHumano) {
            return 'Un agente ya le escribió';
        }

        return null;
    }

    private function enviar(Conversation $conversacion, InstagramBotSetting $config): bool
    {
        $igsid = $conversacion->contact?->channel_id;

        if (! is_string($igsid) || $igsid === '') {
            return false;
        }

        $templates = app(TemplateService::class);
        $texto = $templates->render(
            (string) $config->followup_text,
            $templates->valoresPara($conversacion->contact, $conversacion->ticket),
        );

        $menu = $config->followupMenu;
        $burbujas = $menu !== null && $menu->estaCompleto() ? $menu->opcionesParaMeta() : [];

        try {
            $ok = $this->instagram->enviarConBurbujas(
                $conversacion,
                $igsid,
                $texto,
                $burbujas,
                ['trigger' => 'seguimiento'],
            );
        } catch (\Throwable $e) {
            Log::warning('[Instagram] No se pudo mandar el seguimiento', [
                'conversation_id' => $conversacion->id,
                'error'           => $e->getMessage(),
            ]);

            return false;
        }

        // Se marca aunque falle: reintentar cada 5 minutos un envío que Meta
        // rechaza solo llenaría el chat de intentos fallidos.
        $conversacion->forceFill(['followup_sent_at' => now()])->save();

        if ($ok && $burbujas !== []) {
            $menu?->increment('sends');
        }

        return $ok;
    }
}
