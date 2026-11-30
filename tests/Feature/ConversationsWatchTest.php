<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\ConversationAwaiting;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * Que ningún cliente se quede esperando sin que nadie se entere.
 *
 * En prod, 935 de 1.115 conversaciones terminaban con un mensaje del cliente y
 * la ventana de 24 h nunca se vencía en el CRM. Lo que se fija acá: la ventana
 * se cierra sola, el aviso sale a los 15 min y cuando la ventana está por
 * cerrar, una sola vez por nivel, y la bandeja puede filtrar "Sin responder".
 */
class ConversationsWatchTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function conversacion(): Conversation
    {
        $this->n++;

        $contacto = Contact::create([
            'channel'       => 'instagram',
            'channel_id'    => 'igsid-' . $this->n,
            'display_name'  => 'cliente ' . $this->n,
            'first_seen_at' => now(),
            'last_seen_at'  => now(),
        ]);

        return $contacto->conversations()->create(['status' => 'open', 'within_24h_window' => true]);
    }

    private function mensaje(Conversation $c, string $direccion, int $minutosAtras): Message
    {
        $m = new Message([
            'conversation_id' => $c->id,
            'direction'       => $direccion,
            'channel'         => 'instagram',
            'type'            => 'text',
            'body'            => 'hola',
            'status'          => $direccion === Message::DIRECTION_INBOUND ? 'delivered' : 'sent',
        ]);
        $m->created_at = now()->subMinutes($minutosAtras);
        $m->save();

        return $m;
    }

    private function vigilar(): void
    {
        $this->artisan('crm:vigilar-conversaciones')->assertSuccessful();
    }

    public function test_cierra_las_ventanas_vencidas(): void
    {
        $vieja  = $this->conversacion();
        $fresca = $this->conversacion();
        $this->mensaje($vieja, Message::DIRECTION_INBOUND, 25 * 60);
        $this->mensaje($fresca, Message::DIRECTION_INBOUND, 60);

        $this->vigilar();

        $this->assertFalse($vieja->fresh()->within_24h_window);
        $this->assertTrue($fresca->fresh()->within_24h_window);
    }

    public function test_avisa_a_los_15_minutos_y_una_sola_vez(): void
    {
        Event::fake([ConversationAwaiting::class]);
        $c = $this->conversacion();
        $this->mensaje($c, Message::DIRECTION_INBOUND, 20);

        $this->vigilar();
        $this->vigilar();

        Event::assertDispatchedTimes(ConversationAwaiting::class, 1);
        Event::assertDispatched(ConversationAwaiting::class, fn ($e) => $e->level === 1 && $e->conversation->is($c));
    }

    public function test_no_avisa_antes_de_los_15_minutos(): void
    {
        Event::fake([ConversationAwaiting::class]);
        $this->mensaje($this->conversacion(), Message::DIRECTION_INBOUND, 5);

        $this->vigilar();

        Event::assertNotDispatched(ConversationAwaiting::class);
    }

    public function test_no_avisa_si_el_ultimo_mensaje_es_nuestro(): void
    {
        Event::fake([ConversationAwaiting::class]);
        $c = $this->conversacion();
        $this->mensaje($c, Message::DIRECTION_INBOUND, 60);
        $this->mensaje($c, Message::DIRECTION_OUTBOUND, 30);

        $this->vigilar();

        Event::assertNotDispatched(ConversationAwaiting::class);
    }

    public function test_avisa_otra_vez_cuando_la_ventana_esta_por_cerrar(): void
    {
        Event::fake([ConversationAwaiting::class]);
        $c = $this->conversacion();
        $this->mensaje($c, Message::DIRECTION_INBOUND, 21 * 60);
        $c->forceFill(['awaiting_alert_level' => 1, 'awaiting_alerted_at' => now()->subHours(20)])->save();

        $this->vigilar();

        Event::assertDispatched(ConversationAwaiting::class, fn ($e) => $e->level === 2);
    }

    /** Si el cliente vuelve a escribir, la espera empieza de cero y se avisa de nuevo. */
    public function test_un_mensaje_nuevo_del_cliente_reinicia_los_avisos(): void
    {
        Event::fake([ConversationAwaiting::class]);
        $c = $this->conversacion();
        $c->forceFill(['awaiting_alert_level' => 1, 'awaiting_alerted_at' => now()->subHours(3)])->save();
        $this->mensaje($c, Message::DIRECTION_INBOUND, 20);

        $this->vigilar();

        Event::assertDispatched(ConversationAwaiting::class, fn ($e) => $e->level === 1);
    }

    /** Pasadas las 24 h ya no hay nada que hacer a tiempo: no se avisa. */
    public function test_no_avisa_esperas_de_mas_de_24_horas(): void
    {
        Event::fake([ConversationAwaiting::class]);
        $this->mensaje($this->conversacion(), Message::DIRECTION_INBOUND, 30 * 60);

        $this->vigilar();

        Event::assertNotDispatched(ConversationAwaiting::class);
    }

    /**
     * Un cliente que vuelve días después tiene la ventana ABIERTA. Antes se
     * calculaba con su entrante más viejo (la relación ordena ascendente) y se
     * marcaba cerrada justo cuando acababa de escribir.
     */
    public function test_la_ventana_se_calcula_con_el_ultimo_mensaje_del_cliente(): void
    {
        $c = $this->conversacion();
        $this->mensaje($c, Message::DIRECTION_INBOUND, 3 * 24 * 60);
        $this->mensaje($c, Message::DIRECTION_INBOUND, 1);

        app(\App\Services\ConversationService::class)->refreshWindowStatus($c);

        $this->assertTrue($c->fresh()->within_24h_window);
    }

    /** La vista previa de la bandeja muestra el ÚLTIMO mensaje, no el primero. */
    public function test_la_vista_previa_es_el_ultimo_mensaje(): void
    {
        $c = $this->conversacion();
        $this->mensaje($c, Message::DIRECTION_INBOUND, 60)->update(['body' => 'primero']);
        $this->mensaje($c, Message::DIRECTION_INBOUND, 5)->update(['body' => 'ultimo']);
        $c->update(['last_message_at' => now()]);

        $usuario = User::create(['name' => 'B', 'email' => 'b' . uniqid() . '@x.test', 'password' => bcrypt('secreto123')]);

        $this->actingAs($usuario)->getJson('/api/meta/chats')
            ->assertOk()
            ->assertJsonPath('0.last_message', 'ultimo');
    }

    public function test_la_bandeja_filtra_las_que_esperan_respuesta(): void
    {
        $esperando = $this->conversacion();
        $respondida = $this->conversacion();
        $this->mensaje($esperando, Message::DIRECTION_INBOUND, 30);
        $this->mensaje($respondida, Message::DIRECTION_INBOUND, 60);
        $this->mensaje($respondida, Message::DIRECTION_OUTBOUND, 10);
        $esperando->update(['last_message_at' => now()]);
        $respondida->update(['last_message_at' => now()]);

        $usuario = User::create(['name' => 'A', 'email' => 'a' . uniqid() . '@x.test', 'password' => bcrypt('secreto123')]);

        $todas = $this->actingAs($usuario)->getJson('/api/meta/chats')->assertOk()->json();
        $this->assertCount(2, $todas);
        $this->assertNotNull(collect($todas)->firstWhere('id', $esperando->id)['awaiting_since']);
        $this->assertNull(collect($todas)->firstWhere('id', $respondida->id)['awaiting_since']);

        $soloEsperando = $this->actingAs($usuario)->getJson('/api/meta/chats?awaiting=1')->assertOk()->json();
        $this->assertSame([$esperando->id], array_column($soloEsperando, 'id'));
    }
}
