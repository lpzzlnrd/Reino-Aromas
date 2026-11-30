<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Conversation;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Un cliente lleva rato esperando respuesta.
 *
 * Va por su propio canal ('alerts') y no por 'inbox': el aviso tiene que llegar
 * en cualquier pantalla del CRM, y la bandeja se da de baja de 'inbox' al
 * cerrarse. Compartir canal haría que salir de Mensajería apagara los avisos.
 */
class ConversationAwaiting implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly Conversation $conversation,
        public readonly int $level,
        public readonly int $waitingMinutes,
    ) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('alerts')];
    }

    public function broadcastAs(): string
    {
        return 'conversation.awaiting';
    }

    public function broadcastWith(): array
    {
        $this->conversation->loadMissing('contact');

        return [
            'conversation_id' => $this->conversation->id,
            'contact_name'    => $this->conversation->contact?->display_name ?? 'Cliente',
            'channel'         => $this->conversation->contact?->channel,
            // 1 = lleva rato sin respuesta; 2 = la ventana de 24 h está por cerrar.
            'level'           => $this->level,
            'waiting_minutes' => $this->waitingMinutes,
        ];
    }
}
