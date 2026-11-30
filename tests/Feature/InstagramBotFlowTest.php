<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\InstagramAutomation;
use App\Models\InstagramBotSetting;
use App\Models\InstagramQuickReplyMenu;
use App\Models\Message;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Meta\InstagramAutomationService;
use App\Services\Meta\InstagramService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * El flujo del bot de Instagram: cada respuesta lleva a la siguiente, y todo
 * termina en WhatsApp.
 *
 * Antes cada botón respondía un texto y la conversación moría ahí. Lo que se
 * fija acá:
 *
 *  - Que una respuesta pueda llevar burbujas para seguir, en el MISMO mensaje.
 *  - Que un botón pueda abrir otro menú (encadenar pasos).
 *  - Que "WhatsApp" mande el enlace con el tema que la persona tocó antes, y
 *    pase el caso a Interesado sin hacer retroceder uno más avanzado.
 *  - Que en el menú fijo el WhatsApp sea un enlace directo.
 *  - Que la vista de "qué tiene publicado Instagram" no diga que no hay ice
 *    breakers cuando sí los hay.
 */
class InstagramBotFlowTest extends TestCase
{
    use RefreshDatabase;

    private const CUENTA = '17841407844220949';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.meta.instagram_account_id', self::CUENTA);
        config()->set('services.meta.instagram_access_token', 'token-de-prueba');
    }

    /** Meta acepta el envío; el resto del host devuelve un perfil. */
    private function metaResponde(): void
    {
        Http::fake([
            'graph.instagram.com/*/messages' => Http::response(['message_id' => 'mid.salida'], 200),
            'graph.instagram.com/*'          => Http::response(['username' => 'clienta'], 200),
        ]);
    }

    /** Toque de una burbuja (quick reply): llega como message, no como postback. */
    private function toque(string $payload, string $texto, string $mid): array
    {
        return [
            'object' => 'instagram',
            'entry'  => [[
                'id'        => self::CUENTA,
                'time'      => 1757500000,
                'messaging' => [[
                    'sender'    => ['id' => '9988776655'],
                    'recipient' => ['id' => self::CUENTA],
                    'timestamp' => 1757500000,
                    'message'   => ['mid' => $mid, 'text' => $texto, 'quick_reply' => ['payload' => $payload]],
                ]],
            ]],
        ];
    }

    /** Toque de un ice breaker: ese sí llega como postback. */
    private function postback(string $payload, string $titulo): array
    {
        return [
            'object' => 'instagram',
            'entry'  => [[
                'id'        => self::CUENTA,
                'time'      => 1757500000,
                'messaging' => [[
                    'sender'    => ['id' => '9988776655'],
                    'recipient' => ['id' => self::CUENTA],
                    'timestamp' => 1757500000,
                    'postback'  => ['payload' => $payload, 'title' => $titulo],
                ]],
            ]],
        ];
    }

    private function procesar(array $payload): void
    {
        app(InstagramService::class)->processWebhookPayload($payload);
    }

    private function menu(string $nombre, string $cuerpo): InstagramQuickReplyMenu
    {
        return InstagramQuickReplyMenu::create(['name' => $nombre, 'body' => $cuerpo, 'is_active' => true]);
    }

    private function opcion(InstagramQuickReplyMenu $menu, string $titulo, string $payload, array $extra = []): InstagramAutomation
    {
        return InstagramAutomation::create(array_merge([
            'kind'          => InstagramAutomation::KIND_QUICK_REPLY,
            'menu_group_id' => $menu->id,
            'title'         => $titulo,
            'payload'       => $payload,
            'response_type' => InstagramAutomation::RESPONSE_TEXT,
            'response_text' => 'Info de ' . $titulo,
            'is_active'     => true,
        ], $extra));
    }

    /**
     * El flujo que pidió el negocio: menú principal → sede (con burbujas para
     * seguir) → WhatsApp.
     *
     * @return array{principal: InstagramQuickReplyMenu, seguir: InstagramQuickReplyMenu}
     */
    private function flujo(): array
    {
        $principal = $this->menu('INFO CURSOS', '¿Qué te gustaría saber?');
        $seguir    = $this->menu('SEGUIR', '¿Qué hacemos ahora?');

        $this->opcion($principal, 'Curso Valencia', 'QR_VALENCIA', ['target_menu_id' => $seguir->id]);
        $this->opcion($seguir, 'Inscribirme', 'QR_INSCRIBIRME', [
            'response_type' => InstagramAutomation::RESPONSE_WHATSAPP,
            'response_text' => null,
        ]);
        $this->opcion($seguir, 'Otras sedes', 'QR_OTRAS', [
            'response_type'  => InstagramAutomation::RESPONSE_MENU,
            'response_text'  => null,
            'target_menu_id' => $principal->id,
        ]);

        return ['principal' => $principal, 'seguir' => $seguir];
    }

    // -----------------------------------------------------------------
    // Encadenar pasos
    // -----------------------------------------------------------------

    public function test_la_respuesta_lleva_las_burbujas_para_seguir_en_el_mismo_mensaje(): void
    {
        $this->metaResponde();
        ['seguir' => $seguir] = $this->flujo();

        $this->procesar($this->toque('QR_VALENCIA', 'Curso Valencia', 'mid.1'));

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/messages')
            && $r['message']['text'] === 'Info de Curso Valencia'
            && array_column($r['message']['quick_replies'], 'title') === ['Inscribirme', 'Otras sedes']);

        $saliente = Message::query()->where('direction', Message::DIRECTION_OUTBOUND)->sole();
        $this->assertSame(Message::STATUS_SENT, $saliente->status);
        $this->assertSame(1, $seguir->fresh()->sends);
    }

    public function test_un_boton_puede_abrir_otro_menu(): void
    {
        $this->metaResponde();
        $this->flujo();

        $this->procesar($this->toque('QR_OTRAS', 'Otras sedes', 'mid.1'));

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/messages')
            && $r['message']['text'] === '¿Qué te gustaría saber?'
            && array_column($r['message']['quick_replies'], 'title') === ['Curso Valencia']);
    }

    public function test_un_ice_breaker_puede_responder_con_texto_y_burbujas(): void
    {
        $this->metaResponde();
        ['principal' => $principal] = $this->flujo();

        InstagramAutomation::create([
            'kind'           => InstagramAutomation::KIND_ICE_BREAKER,
            'title'          => '¿Dónde se dicta?',
            'payload'        => 'DONDE',
            'response_type'  => InstagramAutomation::RESPONSE_TEXT,
            'response_text'  => 'En Valencia y Caracas',
            'target_menu_id' => $principal->id,
            'is_active'      => true,
        ]);

        $this->procesar($this->postback('DONDE', '¿Dónde se dicta?'));

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/messages')
            && $r['message']['text'] === 'En Valencia y Caracas'
            && count($r['message']['quick_replies']) === 1);
    }

    /** Un menú sin opciones activas no puede dejar a la persona sin respuesta. */
    public function test_si_el_menu_de_seguimiento_no_tiene_opciones_responde_solo_el_texto(): void
    {
        Queue::fake();
        $this->metaResponde();

        $vacio = $this->menu('VACIO', 'Nada');
        $principal = $this->menu('INFO', '¿Qué?');
        $this->opcion($principal, 'Curso Valencia', 'QR_VALENCIA', ['target_menu_id' => $vacio->id]);

        $this->procesar($this->toque('QR_VALENCIA', 'Curso Valencia', 'mid.1'));

        $saliente = Message::query()->where('direction', Message::DIRECTION_OUTBOUND)->sole();
        $this->assertSame('Info de Curso Valencia', $saliente->body);
        $this->assertSame(Message::STATUS_PENDING, $saliente->status);
    }

    // -----------------------------------------------------------------
    // WhatsApp
    // -----------------------------------------------------------------

    public function test_whatsapp_manda_el_enlace_con_el_tema_que_toco_antes(): void
    {
        $this->metaResponde();
        $this->flujo();

        $this->procesar($this->toque('QR_VALENCIA', 'Curso Valencia', 'mid.1'));

        Queue::fake();
        $this->procesar($this->toque('QR_INSCRIBIRME', 'Inscribirme', 'mid.2'));

        $enlace = Message::query()
            ->where('direction', Message::DIRECTION_OUTBOUND)
            ->latest('id')
            ->first();

        $this->assertStringContainsString('https://wa.me/584244549563?text=', $enlace->body);
        $this->assertStringContainsString(rawurlencode('me interesa: Curso Valencia'), $enlace->body);
    }

    /** Con varios temas tocados, va el ÚLTIMO (la relación ordena ascendente). */
    public function test_whatsapp_lleva_el_ultimo_tema_tocado_no_el_primero(): void
    {
        // Un mid distinto por envío: aquí salen dos menús con burbujas y
        // external_id es único (Meta nunca repite un mid).
        Http::fake([
            'graph.instagram.com/*/messages' => fn () => Http::response(['message_id' => 'mid.' . uniqid()], 200),
            'graph.instagram.com/*'          => Http::response(['username' => 'clienta'], 200),
        ]);
        ['principal' => $principal, 'seguir' => $seguir] = $this->flujo();
        $this->opcion($principal, 'Curso Caracas', 'QR_CARACAS', ['target_menu_id' => $seguir->id]);

        // Minutos de diferencia, como en la vida real: en el mismo segundo el
        // desempate por id escondía el bug del orden ascendente.
        $this->procesar($this->toque('QR_VALENCIA', 'Curso Valencia', 'mid.1'));
        $this->travel(2)->minutes();
        $this->procesar($this->toque('QR_CARACAS', 'Curso Caracas', 'mid.2'));
        $this->travel(2)->minutes();

        Queue::fake();
        $this->procesar($this->toque('QR_INSCRIBIRME', 'Inscribirme', 'mid.3'));

        $enlace = Message::query()->where('direction', Message::DIRECTION_OUTBOUND)->latest('id')->first();
        $this->assertStringContainsString(rawurlencode('me interesa: Curso Caracas'), $enlace->body);
    }

    public function test_whatsapp_sin_tema_previo_usa_el_texto_generico(): void
    {
        Queue::fake();
        $this->metaResponde();
        $this->flujo();

        $this->procesar($this->toque('QR_INSCRIBIRME', 'Inscribirme', 'mid.1'));

        $enlace = Message::query()->where('direction', Message::DIRECTION_OUTBOUND)->sole();
        $this->assertStringContainsString(rawurlencode('me interesa: los cursos'), $enlace->body);
    }

    public function test_whatsapp_pasa_el_caso_a_interesado_y_guarda_el_curso(): void
    {
        $this->metaResponde();
        $this->flujo();

        $this->procesar($this->toque('QR_VALENCIA', 'Curso Valencia', 'mid.1'));
        Queue::fake();
        $this->procesar($this->toque('QR_INSCRIBIRME', 'Inscribirme', 'mid.2'));

        $ticket = Ticket::query()->sole();
        $this->assertSame(Ticket::STATUS_INTERESADO, $ticket->status);
        $this->assertSame('Curso Valencia', $ticket->course_interest);
    }

    /** Volver a tocar el botón no puede hacer retroceder un caso ya reservado. */
    public function test_whatsapp_no_hace_retroceder_un_caso_mas_avanzado(): void
    {
        $this->metaResponde();
        $this->flujo();

        $this->procesar($this->toque('QR_VALENCIA', 'Curso Valencia', 'mid.1'));
        Ticket::query()->sole()->update(['status' => Ticket::STATUS_RESERVADO]);

        Queue::fake();
        $this->procesar($this->toque('QR_INSCRIBIRME', 'Inscribirme', 'mid.2'));

        $this->assertSame(Ticket::STATUS_RESERVADO, Ticket::query()->sole()->status);
    }

    public function test_en_el_menu_fijo_whatsapp_es_un_enlace_directo(): void
    {
        Http::fake(['graph.instagram.com/*' => Http::response(['result' => 'success'], 200)]);

        InstagramAutomation::create([
            'kind'          => InstagramAutomation::KIND_MENU_ITEM,
            'title'         => 'Escríbenos por WhatsApp',
            'payload'       => 'WS',
            'response_type' => InstagramAutomation::RESPONSE_WHATSAPP,
            'is_active'     => true,
        ]);

        $this->assertTrue(app(InstagramAutomationService::class)->sincronizarMenu()['success']);

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'messenger_profile')
            && ($r['persistent_menu'][0]['call_to_actions'][0]['type'] ?? null) === 'web_url'
            && str_starts_with($r['persistent_menu'][0]['call_to_actions'][0]['url'] ?? '', 'https://wa.me/584244549563'));
    }

    // -----------------------------------------------------------------
    // Validación y configuración
    // -----------------------------------------------------------------

    private function admin(): User
    {
        return User::create([
            'name'     => 'Admin',
            'email'    => 'admin' . uniqid() . '@reinoaromas.test',
            'password' => bcrypt('secreto123'),
        ]);
    }

    public function test_no_deja_guardar_un_boton_de_whatsapp_sin_numero(): void
    {
        InstagramBotSetting::actual()->update(['whatsapp_number' => null]);
        $menu = $this->menu('INFO', '¿Qué?');

        $this->actingAs($this->admin())
            ->postJson("/api/instagram/quick-reply-menus/{$menu->id}/options", [
                'title'         => 'Inscribirme',
                'response_type' => 'whatsapp',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('response_type');
    }

    public function test_abrir_un_menu_exige_elegir_cual(): void
    {
        $menu = $this->menu('INFO', '¿Qué?');

        $this->actingAs($this->admin())
            ->postJson("/api/instagram/quick-reply-menus/{$menu->id}/options", [
                'title'         => 'Otras sedes',
                'response_type' => 'menu',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('target_menu_id');
    }

    public function test_el_numero_se_guarda_como_lo_pide_wa_me(): void
    {
        $this->actingAs($this->admin())
            ->patchJson('/api/instagram/bot-settings', ['whatsapp_number' => '0424-4549563'])
            ->assertOk()
            ->assertJsonPath('settings.whatsapp_number', '584244549563')
            ->assertJsonPath('settings.ready', true);
    }

    /**
     * Meta puede mandar cada campo en su propio elemento de `data`. Leer solo
     * el primero hacía que la vista dijera "no hay ice breakers" con los ice
     * breakers publicados.
     */
    public function test_lo_publicado_en_meta_junta_todos_los_elementos(): void
    {
        Http::fake(['graph.instagram.com/*' => Http::response(['data' => [
            ['persistent_menu' => [['locale' => 'default', 'call_to_actions' => []]]],
            ['ice_breakers' => [['locale' => 'default', 'call_to_actions' => [['question' => '¿Dónde?', 'payload' => 'DONDE']]]]],
        ]], 200)]);

        $estado = app(InstagramAutomationService::class)->estadoEnMeta();

        $this->assertTrue($estado['success']);
        $this->assertCount(1, $estado['ice_breakers']);
        $this->assertCount(1, $estado['persistent_menu']);
    }

    /** Como lo muestra la doc: un campo por consulta. Pedidos juntos, Meta devolvía solo el menú. */
    public function test_consulta_cada_campo_por_separado(): void
    {
        Http::fake(['graph.instagram.com/*' => Http::response(['data' => []], 200)]);

        app(InstagramAutomationService::class)->estadoEnMeta();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'fields=ice_breakers')
            && ! str_contains($r->url(), 'persistent_menu'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'fields=persistent_menu')
            && ! str_contains($r->url(), 'ice_breakers'));
    }

    /**
     * La forma que muestra la doc de Instagram para los ice breakers: cada
     * idioma como elemento suelto {call_to_actions, locale}, sin la envoltura
     * {ice_breakers: [...]}. Con esa forma la vista decía "vacío" aunque
     * estuvieran publicados.
     */
    public function test_entiende_los_ice_breakers_sin_envoltura(): void
    {
        Http::fake(['graph.instagram.com/*' => Http::response(['data' => [
            ['persistent_menu' => [['locale' => 'default', 'call_to_actions' => [['type' => 'postback', 'title' => 'Precio', 'payload' => 'P']]]]],
            ['locale' => 'default', 'call_to_actions' => [['question' => '¿Dónde?', 'payload' => 'DONDE']]],
        ]], 200)]);

        $estado = app(InstagramAutomationService::class)->estadoEnMeta();

        $this->assertCount(1, $estado['ice_breakers']);
        $this->assertSame('¿Dónde?', $estado['ice_breakers'][0]['call_to_actions'][0]['question']);
        $this->assertCount(1, $estado['persistent_menu']);
    }
}
