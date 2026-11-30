<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ProcessMetaWebhookJob;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Los leads de Messenger, como los de cualquier otro canal.
 *
 * Hasta el 2026-11-30 ningún camino de Messenger creaba ticket: la conversación
 * se veía en la bandeja y nunca en el Tablero, los reportes ni "sin asignar".
 * Y los mensajes que mandaba la propia página (los ecos) se guardaban como si
 * los hubiera escrito el cliente.
 */
class MessengerLeadTest extends TestCase
{
    use RefreshDatabase;

    private const PAGINA = 'id-de-la-pagina';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.meta.facebook.page_id', self::PAGINA);
        // Sin page token no se pide el perfil a Meta: el test no sale a la red.
        config()->set('services.meta.facebook.page_access_token', '');
    }

    private function procesar(string $de, string $para, array $mensaje): void
    {
        app()->call([new ProcessMetaWebhookJob([
            'object' => 'page',
            'entry'  => [[
                'messaging' => [[
                    'sender'    => ['id' => $de],
                    'recipient' => ['id' => $para],
                    'timestamp' => 1700000000000,
                    'message'   => $mensaje,
                ]],
            ]],
        ]), 'handle']);
    }

    public function test_un_mensaje_del_cliente_abre_su_caso(): void
    {
        $this->procesar('psid-cliente', self::PAGINA, ['mid' => 'mid.1', 'text' => 'Hola, quiero info']);

        $conversacion = Conversation::query()->sole();

        $this->assertNotNull($conversacion->ticket);
        $this->assertSame(Ticket::STATUS_NUEVO, $conversacion->ticket->status);
    }

    public function test_un_eco_de_la_pagina_se_guarda_como_saliente_y_no_abre_caso(): void
    {
        $this->procesar(self::PAGINA, 'psid-cliente', ['mid' => 'mid.2', 'text' => 'Te respondemos', 'is_echo' => true]);

        $mensaje = Message::query()->sole();

        $this->assertSame(Message::DIRECTION_OUTBOUND, $mensaje->direction);
        $this->assertSame(Message::STATUS_SENT, $mensaje->status);
        $this->assertSame(0, Ticket::query()->count());
    }

    /** El eco de un mensaje que el CRM ya guardó no se duplica. */
    public function test_el_eco_de_un_mensaje_ya_guardado_no_se_duplica(): void
    {
        $this->procesar('psid-cliente', self::PAGINA, ['mid' => 'mid.3', 'text' => 'Hola']);
        $this->procesar('psid-cliente', self::PAGINA, ['mid' => 'mid.3', 'text' => 'Hola']);

        $this->assertSame(1, Message::query()->count());
    }
}
