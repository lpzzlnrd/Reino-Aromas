<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\InstagramAutomation;
use App\Models\InstagramQuickReplyMenu;
use App\Models\Message;
use App\Models\Ticket;
use App\Models\TicketStatusHistory;
use App\Models\User;
use App\Services\Meta\InstagramService;
use App\Services\TicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * El embudo de clientes potenciales (Fase 2, 2026-11-30).
 *
 * En prod, 1.224 de 1.228 casos estaban en "Nuevo", sin origen, sin fechas por
 * etapa y con "cerrado" mezclando inscritos y perdidos. Lo que se fija acá: de
 * dónde vino cada cliente, el historial de etapas, la primera respuesta humana,
 * el cierre con resultado, la sede y el curso desde el bot, y el reporte.
 */
class TicketFunnelTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.meta.instagram_account_id', '17841407844220949');
        config()->set('services.meta.instagram_access_token', 'token-de-prueba');
    }

    private function conversacion(string $canal = 'instagram'): Conversation
    {
        $this->n++;

        $contacto = Contact::create([
            'channel'       => $canal,
            'channel_id'    => 'id-' . $this->n,
            'display_name'  => 'cliente ' . $this->n,
            'first_seen_at' => now(),
            'last_seen_at'  => now(),
        ]);

        return $contacto->conversations()->create(['status' => 'open', 'within_24h_window' => true]);
    }

    private function servicio(): TicketService
    {
        return app(TicketService::class);
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Ana Medina', 'email' => 'a' . uniqid() . '@x.test',
            'password' => bcrypt('secreto123'), 'is_active' => true,
        ]);
    }

    // -----------------------------------------------------------------
    // Origen
    // -----------------------------------------------------------------

    public function test_el_caso_guarda_por_donde_entro_el_cliente(): void
    {
        $ticket = $this->servicio()->ensureTicketExists($this->conversacion(), [
            'source' => 'comment', 'ref' => 'media-123', 'label' => 'info porfa',
        ]);

        $this->assertSame('comment', $ticket->source);
        $this->assertSame('media-123', $ticket->source_ref);
        $this->assertSame('info porfa', $ticket->source_label);
    }

    /** Cuenta el PRIMER contacto: un DM después de comentar no pisa "comentario". */
    public function test_el_origen_no_se_pisa_con_contactos_posteriores(): void
    {
        $conversacion = $this->conversacion();
        $this->servicio()->ensureTicketExists($conversacion, ['source' => 'comment', 'ref' => 'media-1']);
        $ticket = $this->servicio()->ensureTicketExists($conversacion->fresh(), ['source' => 'dm']);

        $this->assertSame('comment', $ticket->fresh()->source);
    }

    public function test_un_anuncio_queda_como_origen(): void
    {
        $origen = TicketService::origenDesdeReferral(
            ['source_type' => 'ad', 'source_id' => '120000', 'headline' => 'Curso de velas'],
            'whatsapp',
        );

        $this->assertSame(['source' => 'ad', 'ref' => '120000', 'label' => 'Curso de velas'], $origen);
        $this->assertSame(['source' => 'whatsapp'], TicketService::origenDesdeReferral(null, 'whatsapp'));
    }

    public function test_un_ice_breaker_como_primer_contacto_queda_como_origen(): void
    {
        Http::fake(['graph.instagram.com/*' => Http::response(['username' => 'clienta'], 200)]);
        Queue::fake();

        InstagramAutomation::create([
            'kind' => InstagramAutomation::KIND_ICE_BREAKER, 'title' => '¿Dónde se dicta?', 'payload' => 'DONDE',
            'response_type' => InstagramAutomation::RESPONSE_TEXT, 'response_text' => 'En Valencia', 'is_active' => true,
        ]);

        app(InstagramService::class)->processWebhookPayload(['object' => 'instagram', 'entry' => [[
            'id' => '17841407844220949', 'time' => 1,
            'messaging' => [['sender' => ['id' => '555'], 'recipient' => ['id' => '17841407844220949'], 'timestamp' => 1,
                'postback' => ['payload' => 'DONDE', 'title' => '¿Dónde se dicta?']]],
        ]]]);

        $ticket = Ticket::query()->sole();
        $this->assertSame('ice_breaker', $ticket->source);
        $this->assertSame('¿Dónde se dicta?', $ticket->source_label);
    }

    // -----------------------------------------------------------------
    // Historial de etapas y fechas
    // -----------------------------------------------------------------

    public function test_cada_cambio_de_estado_queda_en_el_historial(): void
    {
        $ticket = $this->servicio()->ensureTicketExists($this->conversacion());
        $admin = $this->admin();

        $this->actingAs($admin)->patchJson("/api/tickets/{$ticket->id}", ['status' => 'interesado'])->assertOk();

        $historial = TicketStatusHistory::query()->where('ticket_id', $ticket->id)->orderBy('id')->get();

        $this->assertCount(2, $historial);
        $this->assertNull($historial[0]->from_status);
        $this->assertSame('nuevo', $historial[0]->to_status);
        $this->assertSame('sistema', $historial[0]->origin);
        $this->assertSame('interesado', $historial[1]->to_status);
        $this->assertSame('manual', $historial[1]->origin);
        $this->assertSame($admin->id, $historial[1]->causer_user_id);
    }

    public function test_un_cambio_automatico_dice_que_automatizacion_lo_hizo(): void
    {
        $ticket = $this->servicio()->ensureTicketExists($this->conversacion());

        $this->servicio()->qualifyAutomatically($ticket, Ticket::STATUS_INTERESADO, 'media', 'instagram_whatsapp');

        $this->assertSame('instagram_whatsapp', TicketStatusHistory::query()->latest('id')->first()->origin);
    }

    public function test_se_anota_cuando_se_califico_y_no_se_mueve_despues(): void
    {
        $ticket = $this->servicio()->ensureTicketExists($this->conversacion());
        $this->assertNull($ticket->qualified_at);

        $ticket->update(['status' => 'interesado']);
        $primera = $ticket->fresh()->qualified_at;
        $this->assertNotNull($primera);

        $this->travel(2)->days();
        $ticket->fresh()->update(['status' => 'reservado']);

        $this->assertTrue($ticket->fresh()->qualified_at->equalTo($primera));
    }

    public function test_la_primera_respuesta_humana_se_anota_y_la_del_bot_no(): void
    {
        $conversacion = $this->conversacion();
        $ticket = $this->servicio()->ensureTicketExists($conversacion);

        $conversacion->messages()->create(['direction' => 'outbound', 'channel' => 'instagram', 'type' => 'text', 'body' => 'menu del bot', 'status' => 'sent']);
        $this->assertNull($ticket->fresh()->first_response_at);

        $conversacion->messages()->create([
            'direction' => 'outbound', 'channel' => 'instagram', 'type' => 'text', 'body' => 'desde el telefono',
            'status' => 'sent', 'meta_payload' => ['origen' => 'app_instagram'],
        ]);
        $this->assertNotNull($ticket->fresh()->first_response_at);
    }

    // -----------------------------------------------------------------
    // Cierre ganado / perdido
    // -----------------------------------------------------------------

    public function test_cerrar_exige_decir_como_termino(): void
    {
        $ticket = $this->servicio()->ensureTicketExists($this->conversacion());

        $this->actingAs($this->admin())
            ->patchJson("/api/tickets/{$ticket->id}", ['status' => 'cerrado'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('closed_outcome');
    }

    public function test_un_caso_perdido_exige_el_motivo(): void
    {
        $ticket = $this->servicio()->ensureTicketExists($this->conversacion());

        $this->actingAs($this->admin())
            ->patchJson("/api/tickets/{$ticket->id}", ['status' => 'cerrado', 'closed_outcome' => 'perdido'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('lost_reason');
    }

    public function test_cierra_con_resultado_y_reabrir_lo_limpia(): void
    {
        $ticket = $this->servicio()->ensureTicketExists($this->conversacion());
        $admin = $this->admin();

        $this->actingAs($admin)
            ->patchJson("/api/tickets/{$ticket->id}", ['status' => 'cerrado', 'closed_outcome' => 'perdido', 'lost_reason' => 'precio'])
            ->assertOk()
            ->assertJsonPath('ticket.closed_outcome', 'perdido')
            ->assertJsonPath('ticket.lost_reason_label', 'Le pareció caro');

        $this->actingAs($admin)->patchJson("/api/tickets/{$ticket->id}", ['status' => 'en_seguimiento'])->assertOk();

        $this->assertNull($ticket->fresh()->closed_outcome);
        $this->assertNull($ticket->fresh()->lost_reason);
    }

    public function test_un_caso_ganado_cuenta_como_calificado(): void
    {
        $ticket = $this->servicio()->ensureTicketExists($this->conversacion());

        $this->actingAs($this->admin())
            ->patchJson("/api/tickets/{$ticket->id}", ['status' => 'cerrado', 'closed_outcome' => 'ganado'])
            ->assertOk();

        $this->assertNotNull($ticket->fresh()->qualified_at);
    }

    // -----------------------------------------------------------------
    // Sede y curso desde el bot
    // -----------------------------------------------------------------

    private function tocar(string $payload, string $texto, string $mid): void
    {
        app(InstagramService::class)->processWebhookPayload(['object' => 'instagram', 'entry' => [[
            'id' => '17841407844220949', 'time' => 1,
            'messaging' => [['sender' => ['id' => '777'], 'recipient' => ['id' => '17841407844220949'], 'timestamp' => 1,
                'message' => ['mid' => $mid, 'text' => $texto, 'quick_reply' => ['payload' => $payload]]]],
        ]]]);
    }

    public function test_el_boton_registra_sede_y_curso_en_el_caso(): void
    {
        Http::fake(['graph.instagram.com/*' => Http::response(['username' => 'clienta'], 200)]);
        Queue::fake();

        $menu = InstagramQuickReplyMenu::create(['name' => 'INFO', 'body' => '¿Qué?', 'is_active' => true]);
        InstagramAutomation::create([
            'kind' => InstagramAutomation::KIND_QUICK_REPLY, 'menu_group_id' => $menu->id, 'title' => 'Curso Valencia',
            'payload' => 'QR_VAL', 'response_type' => 'text', 'response_text' => 'Info', 'is_active' => true,
            'sets_city' => 'valencia', 'sets_course' => 'Velas',
        ]);

        $this->tocar('QR_VAL', 'Curso Valencia', 'mid.1');

        $ticket = Ticket::query()->sole();
        $this->assertSame('valencia', $ticket->city);
        $this->assertSame('Velas', $ticket->course_interest);
    }

    public function test_despues_de_reservar_el_boton_ya_no_cambia_la_sede(): void
    {
        Http::fake(['graph.instagram.com/*' => Http::response(['username' => 'clienta'], 200)]);
        Queue::fake();

        $menu = InstagramQuickReplyMenu::create(['name' => 'INFO', 'body' => '¿Qué?', 'is_active' => true]);
        InstagramAutomation::create([
            'kind' => InstagramAutomation::KIND_QUICK_REPLY, 'menu_group_id' => $menu->id, 'title' => 'Curso Caracas',
            'payload' => 'QR_CCS', 'response_type' => 'text', 'response_text' => 'Info', 'is_active' => true,
            'sets_city' => 'caracas',
        ]);

        $this->tocar('QR_CCS', 'Curso Caracas', 'mid.1');
        Ticket::query()->sole()->update(['status' => 'reservado', 'city' => 'valencia']);
        $this->tocar('QR_CCS', 'Curso Caracas', 'mid.2');

        $this->assertSame('valencia', Ticket::query()->sole()->city);
    }

    // -----------------------------------------------------------------
    // Reporte
    // -----------------------------------------------------------------

    public function test_el_reporte_cuenta_cuantos_alcanzaron_cada_etapa(): void
    {
        // Lead sin respuesta.
        $this->servicio()->ensureTicketExists($this->conversacion(), ['source' => 'dm']);

        // Atendido por el bot.
        $c2 = $this->conversacion();
        $this->servicio()->ensureTicketExists($c2, ['source' => 'comment', 'ref' => 'post-A']);
        $c2->messages()->create(['direction' => 'outbound', 'channel' => 'instagram', 'type' => 'text', 'body' => 'menu', 'status' => 'sent']);

        // Calificado.
        $c3 = $this->conversacion();
        $this->servicio()->ensureTicketExists($c3, ['source' => 'comment', 'ref' => 'post-A'])->update(['status' => 'interesado']);

        // Pasó por Reservado y terminó ganado: cuenta en todas las etapas aunque hoy esté cerrado.
        $c4 = $this->conversacion();
        $t4 = $this->servicio()->ensureTicketExists($c4, ['source' => 'ice_breaker']);
        $t4->update(['status' => 'reservado', 'reserved_at' => now()]);
        $t4->update(['status' => 'cerrado', 'closed_outcome' => 'ganado']);

        $respuesta = $this->actingAs($this->admin())->getJson('/api/reports/funnel')->assertOk();

        $etapas = collect($respuesta->json('stages'))->pluck('count', 'key');
        $this->assertSame(4, $etapas['leads']);
        $this->assertSame(2, $etapas['calificados']);
        $this->assertSame(1, $etapas['reservados']);
        $this->assertSame(1, $etapas['ganados']);

        $posts = collect($respuesta->json('top_posts'));
        $this->assertSame('post-A', $posts->first()['key']);
        $this->assertSame(2, $posts->first()['leads']);

        $porOrigen = collect($respuesta->json('by_source'))->keyBy('key');
        $this->assertSame('Comentario en un post', $porOrigen['comment']['label']);
    }
}
