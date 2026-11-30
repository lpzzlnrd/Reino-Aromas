<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\InstagramAutomation;
use App\Models\InstagramBotSetting;
use App\Models\InstagramQuickReplyMenu;
use App\Models\Message;
use App\Models\Template;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Meta\InstagramFollowUpService;
use App\Services\Meta\WhatsAppService;
use App\Services\TicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Fase 3 (2026-11-30): seguimiento automático por Instagram y plantillas
 * aprobadas de WhatsApp.
 *
 * El embudo de prod: 396 clientes recibieron respuesta y solo 4 mostraron
 * interés. Un recordatorio antes de que se cierre la ventana de 24 h es la
 * última oportunidad de escribirles. Y en WhatsApp, fuera de esa ventana, solo
 * pasan las plantillas aprobadas: antes se mandaban como texto y Meta las
 * rechazaba.
 */
class Phase3AutomationTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.meta.instagram_account_id', '17841407844220949');
        config()->set('services.meta.instagram_access_token', 'token-de-prueba');
        config()->set('services.meta.access_token', 'token-de-sistema');
        config()->set('services.meta.whatsapp_phone_number_id', '1267122713154406');
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Ana Medina', 'email' => 'a' . uniqid() . '@x.test',
            'password' => bcrypt('secreto123'), 'is_active' => true,
        ]);
    }

    private function conversacion(string $canal = 'instagram'): Conversation
    {
        $this->n++;

        $contacto = Contact::create([
            'channel'       => $canal,
            'channel_id'    => $canal === 'whatsapp' ? '58412' . str_pad((string) $this->n, 7, '0', STR_PAD_LEFT) : 'igsid-' . $this->n,
            'display_name'  => 'María González',
            'first_seen_at' => now(),
            'last_seen_at'  => now(),
        ]);

        $conversacion = $contacto->conversations()->create(['status' => 'open', 'within_24h_window' => true]);
        app(TicketService::class)->ensureTicketExists($conversacion);

        return $conversacion->fresh();
    }

    private function mensaje(Conversation $c, string $direccion, float $horasAtras, array $extra = []): Message
    {
        $m = new Message(array_merge([
            'conversation_id' => $c->id,
            'direction'       => $direccion,
            'channel'         => $c->contact->channel,
            'type'            => 'text',
            'body'            => 'hola',
            'status'          => $direccion === 'inbound' ? 'delivered' : 'sent',
        ], $extra));
        $m->created_at = now()->subMinutes((int) round($horasAtras * 60));
        $m->save();

        return $m;
    }

    private function activarSeguimiento(?int $menuId = null): void
    {
        InstagramBotSetting::actual()->update([
            'followup_active'  => true,
            'followup_hours'   => 20,
            'followup_text'    => '¡Hola {{nombre}}! ¿Pudiste ver la info?',
            'followup_menu_id' => $menuId,
        ]);
    }

    /** Cliente que pidió info hace 21 h, el bot le respondió y no volvió a escribir. */
    private function clienteCallado(): Conversation
    {
        $c = $this->conversacion();
        $this->mensaje($c, 'inbound', 21);
        $this->mensaje($c, 'outbound', 20.9, ['body' => 'menú del bot']);

        return $c;
    }

    private function seguimiento(): InstagramFollowUpService
    {
        return app(InstagramFollowUpService::class);
    }

    private function metaAcepta(): void
    {
        Http::fake(['graph.instagram.com/*' => Http::response(['message_id' => 'mid.' . uniqid()], 200)]);
    }

    // -----------------------------------------------------------------
    // Seguimiento automático
    // -----------------------------------------------------------------

    public function test_manda_el_recordatorio_antes_de_que_cierre_la_ventana(): void
    {
        $this->metaAcepta();
        $this->activarSeguimiento();
        $c = $this->clienteCallado();

        $this->assertSame(1, $this->seguimiento()->enviarPendientes());

        $enviado = Message::query()->where('meta_payload->trigger', 'seguimiento')->sole();
        $this->assertSame('¡Hola María! ¿Pudiste ver la info?', $enviado->body);
        $this->assertSame(Message::STATUS_SENT, $enviado->status);
        $this->assertNotNull($c->fresh()->followup_sent_at);
    }

    public function test_el_recordatorio_lleva_las_burbujas_del_menu_elegido(): void
    {
        $this->metaAcepta();
        $menu = InstagramQuickReplyMenu::create(['name' => 'SEGUIR', 'body' => '¿Qué hacemos?', 'is_active' => true]);
        InstagramAutomation::create([
            'kind' => InstagramAutomation::KIND_QUICK_REPLY, 'menu_group_id' => $menu->id, 'title' => 'Inscribirme',
            'payload' => 'QR_INSC', 'response_type' => 'text', 'response_text' => 'x', 'is_active' => true,
        ]);
        $this->activarSeguimiento($menu->id);
        $this->clienteCallado();

        $this->seguimiento()->enviarPendientes();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/messages')
            && array_column($r['message']['quick_replies'] ?? [], 'title') === ['Inscribirme']);
    }

    public function test_uno_solo_por_ventana(): void
    {
        $this->metaAcepta();
        $this->activarSeguimiento();
        $this->clienteCallado();

        $this->seguimiento()->enviarPendientes();
        $this->seguimiento()->enviarPendientes();

        $this->assertSame(1, Message::query()->where('meta_payload->trigger', 'seguimiento')->count());
    }

    public function test_apagado_no_manda_nada(): void
    {
        $this->metaAcepta();
        $this->clienteCallado();

        $this->assertSame(0, $this->seguimiento()->enviarPendientes());
    }

    public function test_respeta_las_razones_para_no_mandarlo(): void
    {
        $this->activarSeguimiento();
        $horas = 20;

        // Todavía es temprano.
        $temprano = $this->conversacion();
        $this->mensaje($temprano, 'inbound', 10);
        $this->mensaje($temprano, 'outbound', 9.9);
        $this->assertSame('Todavía es temprano', $this->seguimiento()->motivoParaNoEnviar($temprano, $horas));

        // La ventana está por cerrar.
        $tarde = $this->conversacion();
        $this->mensaje($tarde, 'inbound', 23.5);
        $this->mensaje($tarde, 'outbound', 23.4);
        $this->assertSame('La ventana de 24 h está por cerrar', $this->seguimiento()->motivoParaNoEnviar($tarde, $horas));

        // Nadie le respondió: eso es un aviso para el agente, no un recordatorio.
        $sinRespuesta = $this->conversacion();
        $this->mensaje($sinRespuesta, 'inbound', 21);
        $this->assertSame('Nadie le respondió todavía', $this->seguimiento()->motivoParaNoEnviar($sinRespuesta, $horas));

        // Un agente ya le escribió.
        $humano = $this->conversacion();
        $this->mensaje($humano, 'inbound', 21);
        $this->mensaje($humano, 'outbound', 20.5, ['sender_user_id' => $this->admin()->id]);
        $this->assertSame('Un agente ya le escribió', $this->seguimiento()->motivoParaNoEnviar($humano, $horas));

        // Ya reservó.
        $reservo = $this->clienteCallado();
        $reservo->ticket->update(['status' => Ticket::STATUS_RESERVADO]);
        $this->assertSame('El caso ya avanzó o lo atiende un agente', $this->seguimiento()->motivoParaNoEnviar($reservo->fresh(), $horas));
    }

    public function test_las_estadisticas_cuentan_quien_contesto_despues(): void
    {
        $this->metaAcepta();
        $this->activarSeguimiento();
        $c = $this->clienteCallado();
        $this->seguimiento()->enviarPendientes();

        $this->travel(1)->hours();
        $this->mensaje($c, 'inbound', 0, ['body' => 'sí, quiero inscribirme']);

        $this->actingAs($this->admin())->getJson('/api/instagram/bot-settings')
            ->assertOk()
            ->assertJsonPath('stats.followup_sent_30d', 1)
            ->assertJsonPath('stats.followup_replied_30d', 1);
    }

    public function test_no_deja_activarlo_sin_mensaje_ni_despues_de_las_22_horas(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->patchJson('/api/instagram/bot-settings', ['followup_active' => true, 'followup_text' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors('followup_text');

        $this->actingAs($admin)
            ->patchJson('/api/instagram/bot-settings', ['followup_hours' => 23])
            ->assertStatus(422)
            ->assertJsonValidationErrors('followup_hours');
    }

    // -----------------------------------------------------------------
    // Plantillas aprobadas de WhatsApp
    // -----------------------------------------------------------------

    private function plantilla(?string $nombreEnMeta): Template
    {
        return Template::create([
            'name'               => 'Seguimiento curso',
            'body'               => 'Hola {{nombre}}, ¿sigues interesada en el curso de {{curso}}?',
            'meta_template_name' => $nombreEnMeta,
            'is_active'          => true,
        ]);
    }

    public function test_fuera_de_la_ventana_whatsapp_manda_la_plantilla_aprobada(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.x']]], 200)]);

        $c = $this->conversacion('whatsapp');
        $c->ticket->update(['course_interest' => 'Velas']);
        $this->mensaje($c, 'inbound', 30);
        $t = $this->plantilla('seguimiento_curso');

        $this->actingAs($this->admin())
            ->postJson("/api/meta/conversations/{$c->id}/messages/template/{$t->id}")
            ->assertStatus(202)
            ->assertJsonPath('message.type', 'template');

        Http::assertSent(fn (Request $r) => $r['type'] === 'template'
            && $r['template']['name'] === 'seguimiento_curso'
            && array_column($r['template']['components'][0]['parameters'], 'text') === ['María', 'Velas']);
    }

    public function test_fuera_de_la_ventana_una_plantilla_sin_nombre_de_meta_se_rechaza_claro(): void
    {
        Queue::fake();
        $c = $this->conversacion('whatsapp');
        $this->mensaje($c, 'inbound', 30);
        $t = $this->plantilla(null);

        $this->actingAs($this->admin())
            ->postJson("/api/meta/conversations/{$c->id}/messages/template/{$t->id}")
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $m) => str_contains($m, 'plantillas aprobadas por Meta'));
    }

    public function test_dentro_de_la_ventana_se_manda_como_texto(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.y']]], 200)]);

        $c = $this->conversacion('whatsapp');
        $this->mensaje($c, 'inbound', 2);
        $t = $this->plantilla('seguimiento_curso');

        $this->actingAs($this->admin())
            ->postJson("/api/meta/conversations/{$c->id}/messages/template/{$t->id}")
            ->assertStatus(202)
            ->assertJsonPath('message.type', 'text');

        Http::assertSent(fn (Request $r) => $r['type'] === 'text');
    }

    // -----------------------------------------------------------------
    // Respuestas interactivas de WhatsApp (Flows, botones)
    // -----------------------------------------------------------------

    private function webhookWhatsApp(array $mensaje): void
    {
        Queue::fake();

        app(WhatsAppService::class)->processWebhookPayload([
            'object' => 'whatsapp_business_account',
            'entry'  => [[
                'id'      => '227976370407025',
                'changes' => [['field' => 'messages', 'value' => [
                    'contacts' => [['wa_id' => '584121234567', 'profile' => ['name' => 'Ana']]],
                    'messages' => [array_merge(['from' => '584121234567', 'id' => 'wamid.' . uniqid(), 'timestamp' => '1756200000'], $mensaje)],
                ]]],
            ]],
        ]);
    }

    public function test_el_cierre_de_un_flow_se_ve_con_lo_que_eligio(): void
    {
        $this->webhookWhatsApp([
            'type'        => 'interactive',
            'interactive' => ['type' => 'nfm_reply', 'nfm_reply' => [
                'name'          => 'flow',
                'body'          => 'Sent',
                'response_json' => json_encode(['flow_token' => 'secreto', 'ciudad' => 'valencia', 'interesado' => 'si']),
            ]],
        ]);

        $this->assertSame(
            'Completó el formulario: ciudad: valencia, interesado: si',
            Message::query()->where('direction', 'inbound')->sole()->body,
        );
    }

    public function test_tocar_un_boton_se_ve_con_su_texto(): void
    {
        $this->webhookWhatsApp([
            'type'        => 'interactive',
            'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'b1', 'title' => 'Quiero inscribirme']],
        ]);

        $this->assertSame('Quiero inscribirme', Message::query()->where('direction', 'inbound')->sole()->body);
    }
}
