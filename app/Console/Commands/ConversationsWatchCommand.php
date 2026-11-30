<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Events\ConversationAwaiting;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Console\Command;

/**
 * Vigila las conversaciones: cierra las ventanas de 24 h vencidas y avisa de
 * los clientes que esperan respuesta.
 *
 * Lo corre el scheduler cada 5 minutos (routes/console.php).
 *
 * ## La ventana
 * `within_24h_window` solo se recalculaba al ENTRAR un mensaje, así que nunca
 * se vencía: el aviso "ventana cerrada" del chat no aparecía jamás y el agente
 * escribía mensajes que Meta iba a rechazar.
 *
 * ## Los avisos
 * Un cliente cuyo último mensaje no tiene respuesta recibe dos avisos como
 * mucho, uno por nivel, mientras su ventana siga abierta:
 *  1. a los 15 minutos, "lleva rato sin respuesta";
 *  2. a las 20 horas, "la ventana se cierra en 4 horas": pasado eso, en
 *     Instagram y Messenger ya no se le puede escribir.
 * Las esperas de más de 24 h no se avisan: ya no hay nada que hacer a tiempo, y
 * el primer despliegue avisaría de cientos de conversaciones viejas.
 */
class ConversationsWatchCommand extends Command
{
    protected $signature = 'crm:vigilar-conversaciones';

    protected $description = 'Cierra las ventanas de 24 h vencidas y avisa de los clientes sin respuesta';

    public const AVISO_MINUTOS = 15;

    public const VENTANA_POR_CERRAR_HORAS = 20;

    /** Tope de avisos por pasada: que una racha no inunde la pantalla. */
    public const MAX_AVISOS = 30;

    public function handle(): int
    {
        $cerradas = $this->cerrarVentanasVencidas();
        $avisos   = $this->avisarEsperas();

        // El recordatorio a quien recibió la info y no contestó, antes de que
        // se cierre su ventana. Apagado salvo que el negocio lo encienda.
        $seguimientos = app(\App\Services\Meta\InstagramFollowUpService::class)->enviarPendientes();

        $this->info("Ventanas cerradas: {$cerradas}. Avisos: {$avisos}. Seguimientos: {$seguimientos}.");

        return self::SUCCESS;
    }

    private function cerrarVentanasVencidas(): int
    {
        return Conversation::query()
            ->where('within_24h_window', true)
            ->whereDoesntHave('messages', fn ($q) => $q
                ->where('direction', Message::DIRECTION_INBOUND)
                ->where('created_at', '>=', now()->subDay()))
            ->update(['within_24h_window' => false]);
    }

    private function avisarEsperas(): int
    {
        $avisos = 0;

        // Candidatas: abiertas y con un mensaje del cliente en las últimas
        // 24 h. Si además el último mensaje es suyo se mira en PHP: la consulta
        // queda simple y son pocas filas (una ventana de 24 h).
        $candidatas = Conversation::query()
            ->where('status', Conversation::STATUS_OPEN)
            ->whereHas('messages', fn ($q) => $q
                ->where('direction', Message::DIRECTION_INBOUND)
                ->where('created_at', '>=', now()->subDay()))
            // reorder(): messages() ya ordena ASCENDENTE y un latest() encima
            // quedaría en segundo lugar (daría el mensaje más viejo).
            ->with(['messages' => fn ($q) => $q->reorder()->latest('created_at')->latest('id')->limit(1)])
            ->get();

        foreach ($candidatas as $conversacion) {
            if ($avisos >= self::MAX_AVISOS) {
                break;
            }

            $ultimo = $conversacion->messages->first();

            if ($ultimo === null || $ultimo->direction !== Message::DIRECTION_INBOUND || $ultimo->created_at === null) {
                continue;
            }

            $espera = (int) floor($ultimo->created_at->diffInMinutes(now(), true));

            // Un aviso dado antes del último mensaje del cliente es de una
            // espera anterior: esta empieza de cero.
            $nivelActual = $conversacion->awaiting_alerted_at !== null
                && $conversacion->awaiting_alerted_at->gte($ultimo->created_at)
                ? (int) $conversacion->awaiting_alert_level
                : 0;

            $nivel = match (true) {
                $espera >= self::VENTANA_POR_CERRAR_HORAS * 60 => 2,
                $espera >= self::AVISO_MINUTOS                 => 1,
                default                                        => 0,
            };

            if ($nivel <= $nivelActual) {
                continue;
            }

            $conversacion->forceFill([
                'awaiting_alert_level' => $nivel,
                'awaiting_alerted_at'  => now(),
            ])->save();

            ConversationAwaiting::dispatch($conversacion, $nivel, $espera);
            $avisos++;
        }

        return $avisos;
    }
}
