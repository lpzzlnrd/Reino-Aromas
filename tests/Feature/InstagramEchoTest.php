<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\InstagramDmSetting;
use App\Models\Message;
use App\Services\Meta\InstagramService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Lo que el equipo responde desde la app de Instagram del teléfono.
 *
 * Antes los ecos se descartaban todos: esas respuestas no existían para el CRM,
 * y el 75% de las conversaciones figuraba "sin respuesta" sin poder saber
 * cuánto era real. Lo que se fija acá: que se guarden, que no se dupliquen los
 * que mandó el propio CRM, y que el bot no le hable encima a un humano.
 */
class InstagramEchoTest extends TestCase
{
    use RefreshDatabase;

    private const CUENTA = '17841407844220949';

    private const CLIENTE = '9988776655';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.meta.instagram_account_id', self::CUENTA);
        config()->set('services.meta.instagram_access_token', 'token-de-prueba');
    }

    private function conversacion(): Conversation
    {
        $contacto = Contact::create([
            'channel'       => 'instagram',
            'channel_id'    => self::CLIENTE,
            'display_name'  => 'clienta',
            'first_seen_at' => now(),
            'last_seen_at'  => now(),
        ]);

        return $contacto->conversations()->create(['status' => 'open', 'within_24h_window' => true]);
    }

    /** El eco va de la cuenta al cliente: sender = cuenta, recipient = cliente. */
    private function eco(string $texto, ?string $mid = 'mid.eco1'): array
    {
        return [
            'object' => 'instagram',
            'entry'  => [[
                'id'        => self::CUENTA,
                'time'      => 1757500000,
                'messaging' => [[
                    'sender'    => ['id' => self::CUENTA],
                    'recipient' => ['id' => self::CLIENTE],
                    'timestamp' => 1757500000,
                    'message'   => array_filter(['mid' => $mid, 'text' => $texto, 'is_echo' => true]),
                ]],
            ]],
        ];
    }

    private function procesar(array $payload): void
    {
        app(InstagramService::class)->processWebhookPayload($payload);
    }

    public function test_guarda_lo_que_se_respondio_desde_el_telefono(): void
    {
        $conversacion = $this->conversacion();

        $this->procesar($this->eco('Hola! el curso cuesta 50$'));

        $mensaje = $conversacion->messages()->sole();
        $this->assertSame(Message::DIRECTION_OUTBOUND, $mensaje->direction);
        $this->assertSame('Hola! el curso cuesta 50$', $mensaje->body);
        $this->assertSame('app_instagram', $mensaje->meta_payload['origen']);
    }

    public function test_no_duplica_lo_que_mando_el_crm(): void
    {
        $conversacion = $this->conversacion();
        $conversacion->messages()->create([
            'direction' => Message::DIRECTION_OUTBOUND, 'channel' => 'instagram', 'type' => 'text',
            'body' => 'Menu', 'status' => Message::STATUS_SENT, 'external_id' => 'mid.eco1',
        ]);

        $this->procesar($this->eco('Menu'));

        $this->assertSame(1, $conversacion->messages()->count());
    }

    /** Si el envío del CRM todavía no anotó su mid, el eco se lo pone en vez de duplicar. */
    public function test_le_pone_el_mid_al_envio_del_crm_que_no_lo_tenia(): void
    {
        $conversacion = $this->conversacion();
        $enviado = $conversacion->messages()->create([
            'direction' => Message::DIRECTION_OUTBOUND, 'channel' => 'instagram', 'type' => 'text',
            'body' => 'Info del curso', 'status' => Message::STATUS_PENDING,
        ]);

        $this->procesar($this->eco('Info del curso', 'mid.tardio'));

        $this->assertSame(1, $conversacion->messages()->count());
        $this->assertSame('mid.tardio', $enviado->fresh()->external_id);
    }

    public function test_ignora_el_eco_a_alguien_que_no_esta_en_el_crm(): void
    {
        $this->procesar($this->eco('Hola'));

        $this->assertSame(0, Message::query()->count());
    }

    /** Si un humano ya contestó desde el teléfono, el bot no le habla encima. */
    public function test_despues_de_una_respuesta_desde_el_telefono_el_bot_no_responde(): void
    {
        Http::fake(['graph.instagram.com/*' => Http::response(['username' => 'clienta', 'message_id' => 'mid.x'], 200)]);

        InstagramDmSetting::actual()->update([
            'is_active'     => true,
            'response_type' => InstagramDmSetting::RESPONSE_TEXT,
            'response_text' => '¡Hola! Gracias por escribirnos',
        ]);

        $conversacion = $this->conversacion();
        $this->procesar($this->eco('Hola, ¿en qué te ayudo?'));

        $this->procesar([
            'object' => 'instagram',
            'entry'  => [[
                'id'        => self::CUENTA,
                'time'      => 1757500000,
                'messaging' => [[
                    'sender'    => ['id' => self::CLIENTE],
                    'recipient' => ['id' => self::CUENTA],
                    'timestamp' => 1757500000,
                    'message'   => ['mid' => 'mid.cliente', 'text' => 'quiero info del curso'],
                ]],
            ]],
        ]);

        $this->assertSame(1, $conversacion->messages()->where('direction', Message::DIRECTION_OUTBOUND)->count());
    }
}
