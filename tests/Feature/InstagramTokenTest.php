<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\InstagramDmSetting;
use App\Models\MetaToken;
use App\Models\User;
use App\Services\Meta\InstagramService;
use App\Services\Meta\InstagramTokenService;
use App\Services\Meta\MetaCredentials;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * El token de Instagram que se renueva solo.
 *
 * Existe por el apagón del 2026-11-02: el token de 60 días se venció, todo lo
 * que el bot mandaba por Instagram falló durante cuatro semanas, y el CRM seguía
 * diciendo "Conectado". Lo que se fija acá:
 *
 *  - Que el token guardado por el CRM gane sobre el del .env, y que uno
 *    rechazado por Meta deje pasar al del .env.
 *  - Que se renueve cuando toca y NO antes de las 24 h que exige Meta.
 *  - Que un token nuevo se compruebe contra Meta antes de reemplazar al viejo,
 *    y que no se acepte uno de otra cuenta.
 *  - Que el primer envío rechazado encienda la alarma, y que las métricas de la
 *    respuesta automática dejen de contar como enviado lo que falló.
 */
class InstagramTokenTest extends TestCase
{
    use RefreshDatabase;

    private const CUENTA = '17841407844220949';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.meta.instagram_account_id', self::CUENTA);
        config()->set('services.meta.instagram_access_token', 'token-del-env');

        // Sin fakes en el setUp: Http::fake() acumula y gana el primero que
        // matchea (ver InstagramDmAutoReplyTest). Cada test registra el suyo.
    }

    private function admin(): User
    {
        return User::create([
            'name'     => 'Admin Prueba',
            'email'    => 'admin' . uniqid() . '@reinoaromas.test',
            'password' => bcrypt('secreto123'),
            'role'     => User::ROLE_ADMINISTRADOR,
        ]);
    }

    /** /me responde que el token es de la cuenta del negocio. */
    private function meDice(string $userId = self::CUENTA, string $username = 'reinoaromas'): array
    {
        return ['user_id' => $userId, 'username' => $username];
    }

    private function token190(): array
    {
        return ['error' => [
            'message' => 'Error validating access token: Session has expired',
            'type'    => 'OAuthException',
            'code'    => 190,
        ]];
    }

    private function tokens(): InstagramTokenService
    {
        return app(InstagramTokenService::class);
    }

    // -----------------------------------------------------------------
    // De dónde sale el token
    // -----------------------------------------------------------------

    public function test_sin_fila_guardada_se_usa_el_del_env(): void
    {
        $this->assertSame('token-del-env', (new MetaCredentials())->obtener('instagram_access_token'));
    }

    public function test_el_token_guardado_gana_sobre_el_del_env(): void
    {
        MetaToken::create([
            'name'         => MetaToken::INSTAGRAM,
            'access_token' => 'token-renovado',
            'obtained_at'  => now()->subDays(3),
        ]);

        $this->assertSame('token-renovado', (new MetaCredentials())->obtener('instagram_access_token'));
    }

    public function test_el_token_va_cifrado_en_la_base(): void
    {
        MetaToken::create(['name' => MetaToken::INSTAGRAM, 'access_token' => 'token-secreto']);

        $crudo = DB::table('meta_tokens')->value('access_token');

        $this->assertNotSame('token-secreto', $crudo);
        $this->assertStringNotContainsString('token-secreto', (string) $crudo);
    }

    /**
     * Si Meta ya rechazó el guardado y alguien pega uno nuevo en el .env, tiene
     * que usarse el nuevo aunque por fecha el guardado parezca vigente.
     */
    public function test_un_token_guardado_rechazado_deja_pasar_al_del_env(): void
    {
        MetaToken::create([
            'name'          => MetaToken::INSTAGRAM,
            'access_token'  => 'token-muerto',
            'obtained_at'   => now()->subDays(10),
            'last_error'    => 'Session has expired',
            'last_error_at' => now()->subHour(),
        ]);

        $this->assertSame('token-del-env', (new MetaCredentials())->obtener('instagram_access_token'));
    }

    public function test_un_token_guardado_vencido_por_fecha_deja_pasar_al_del_env(): void
    {
        MetaToken::create([
            'name'         => MetaToken::INSTAGRAM,
            'access_token' => 'token-vencido',
            'obtained_at'  => now()->subDays(70),
            'expires_at'   => now()->subDay(),
        ]);

        $this->assertSame('token-del-env', (new MetaCredentials())->obtener('instagram_access_token'));
    }

    // -----------------------------------------------------------------
    // Verificación y renovación (lo que corre el cron)
    // -----------------------------------------------------------------

    public function test_la_verificacion_adopta_el_token_del_env_si_sirve(): void
    {
        Http::fake(['graph.instagram.com/*/me*' => Http::response($this->meDice(), 200)]);

        $resultado = $this->tokens()->verificar();

        $this->assertTrue($resultado['ok']);

        $fila = MetaToken::instagram();
        $this->assertSame('token-del-env', $fila->access_token);
        $this->assertSame('reinoaromas', $fila->account_username);
        $this->assertNotNull($fila->obtained_at);
        $this->assertNotNull($fila->checked_at);
    }

    /** Meta exige 24 h: pedir antes solo devuelve un error. */
    public function test_no_renueva_un_token_de_menos_de_24_horas(): void
    {
        Http::fake([
            'graph.instagram.com/refresh_access_token*' => Http::response(['access_token' => 'no-deberia'], 200),
            'graph.instagram.com/*/me*'                 => Http::response($this->meDice(), 200),
        ]);

        $resultado = $this->tokens()->mantener();

        $this->assertTrue($resultado['ok']);
        $this->assertFalse($resultado['renovado']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'refresh_access_token'));
    }

    public function test_renueva_pasadas_24_horas_y_guarda_el_vencimiento_real(): void
    {
        MetaToken::create([
            'name'         => MetaToken::INSTAGRAM,
            'access_token' => 'token-viejo',
            'obtained_at'  => now()->subDays(2),
        ]);

        Http::fake([
            'graph.instagram.com/refresh_access_token*' => Http::response([
                'access_token' => 'token-nuevo',
                'token_type'   => 'bearer',
                'expires_in'   => 5184000,
            ], 200),
            'graph.instagram.com/*/me*' => Http::response($this->meDice(), 200),
        ]);

        $resultado = $this->tokens()->mantener();

        $this->assertTrue($resultado['renovado']);

        $fila = MetaToken::instagram();
        $this->assertSame('token-nuevo', $fila->access_token);
        $this->assertNotNull($fila->refreshed_at);
        $this->assertTrue($fila->expires_at->between(now()->addDays(59), now()->addDays(61)));

        // El envío siguiente ya usa el renovado.
        $this->assertSame('token-nuevo', (new MetaCredentials())->obtener('instagram_access_token'));

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'refresh_access_token')
            && $r['grant_type'] === 'ig_refresh_token'
            && $r['access_token'] === 'token-viejo');
    }

    public function test_no_renueva_si_le_quedan_muchos_dias(): void
    {
        MetaToken::create([
            'name'         => MetaToken::INSTAGRAM,
            'access_token' => 'token-fresco',
            'obtained_at'  => now()->subDays(5),
            'refreshed_at' => now()->subDays(5),
            'expires_at'   => now()->addDays(55),
        ]);

        Http::fake(['graph.instagram.com/*/me*' => Http::response($this->meDice(), 200)]);

        $this->assertFalse($this->tokens()->mantener()['renovado']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'refresh_access_token'));
    }

    public function test_una_verificacion_rechazada_enciende_la_alarma(): void
    {
        Http::fake(['graph.instagram.com/*/me*' => Http::response($this->token190(), 400)]);

        $this->assertFalse($this->tokens()->verificar()['ok']);

        $estado = $this->tokens()->estado();
        $this->assertSame('rejected', $estado['status']);
        $this->assertFalse($estado['healthy']);
        $this->assertStringContainsString('expired', (string) $estado['error']);
    }

    /** Un corte de red no dice nada del token: no puede encender la alarma. */
    public function test_un_error_que_no_es_del_token_no_lo_marca_como_rechazado(): void
    {
        Http::fake(['graph.instagram.com/*/me*' => Http::response(['error' => [
            'message' => 'An unexpected error has occurred',
            'code'    => 2,
        ]], 500)]);

        $this->tokens()->verificar();

        $this->assertNotSame('rejected', $this->tokens()->estado()['status']);
    }

    public function test_el_comando_del_cron_falla_si_el_token_no_sirve(): void
    {
        Http::fake(['graph.instagram.com/*/me*' => Http::response($this->token190(), 400)]);

        $this->artisan('meta:instagram:token')->assertFailed();
    }

    // -----------------------------------------------------------------
    // Pegar un token nuevo desde el CRM
    // -----------------------------------------------------------------

    public function test_guarda_un_token_nuevo_tras_comprobarlo(): void
    {
        Http::fake(['graph.instagram.com/*/me*' => Http::response($this->meDice(), 200)]);

        $this->actingAs($this->admin())
            ->postJson('/api/instagram/token', ['access_token' => str_repeat('A', 40)])
            ->assertOk()
            ->assertJsonPath('token.status', 'ok')
            ->assertJsonPath('token.account_username', 'reinoaromas')
            ->assertJsonMissingPath('token.access_token');

        $this->assertSame(str_repeat('A', 40), (new MetaCredentials())->obtener('instagram_access_token'));
    }

    public function test_no_guarda_un_token_que_meta_rechaza(): void
    {
        Http::fake(['graph.instagram.com/*/me*' => Http::response($this->token190(), 400)]);

        $this->actingAs($this->admin())
            ->postJson('/api/instagram/token', ['access_token' => str_repeat('B', 40)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('access_token');

        $this->assertNull(MetaToken::instagram());
    }

    /** Un token válido pero de otra cuenta mandaría los mensajes desde ella. */
    public function test_no_guarda_un_token_de_otra_cuenta(): void
    {
        Http::fake(['graph.instagram.com/*/me*' => Http::response($this->meDice('999', 'otra.cuenta'), 200)]);

        $this->actingAs($this->admin())
            ->postJson('/api/instagram/token', ['access_token' => str_repeat('C', 40)])
            ->assertStatus(422)
            ->assertJsonPath('message', fn (string $m) => str_contains($m, '@otra.cuenta'));

        $this->assertNull(MetaToken::instagram());
    }

    /** Pegar un token nuevo apaga la alarma del viejo. */
    public function test_un_token_nuevo_reemplaza_al_rechazado(): void
    {
        MetaToken::create([
            'name'          => MetaToken::INSTAGRAM,
            'access_token'  => 'token-muerto',
            'obtained_at'   => now()->subDays(70),
            'last_error'    => 'Session has expired',
            'last_error_at' => now()->subDay(),
        ]);

        Http::fake(['graph.instagram.com/*/me*' => Http::response($this->meDice(), 200)]);

        $this->actingAs($this->admin())
            ->postJson('/api/instagram/token', ['access_token' => str_repeat('D', 40)])
            ->assertOk()
            ->assertJsonPath('token.status', 'ok')
            ->assertJsonPath('token.error', null);
    }

    // -----------------------------------------------------------------
    // Que el apagón se vea
    // -----------------------------------------------------------------

    public function test_un_envio_rechazado_por_token_enciende_la_alarma(): void
    {
        Http::fake(['graph.instagram.com/*' => Http::response($this->token190(), 400)]);

        $resultado = app(InstagramService::class)->sendMessage('123456', 'hola');

        $this->assertFalse($resultado['success']);
        $this->assertSame('rejected', $this->tokens()->estado()['status']);
    }

    /** La ventana de 24 h cerrada o un mensaje largo no dicen nada del token. */
    public function test_un_envio_fallido_por_otra_causa_no_toca_el_token(): void
    {
        Http::fake(['graph.instagram.com/*' => Http::response(['error' => [
            'message' => 'This message is sent outside of allowed window.',
            'code'    => 10,
        ]], 400)]);

        app(InstagramService::class)->sendMessage('123456', 'hola');

        $this->assertNull(MetaToken::instagram());
    }

    /**
     * Con el token sano, cinco envíos fallidos en una hora encienden el aviso
     * "el bot está fallando": el apagón de noviembre pasó cuatro semanas sin
     * que nadie se enterara.
     */
    public function test_avisa_cuando_el_bot_falla_aunque_el_token_este_sano(): void
    {
        foreach (range(1, 5) as $i) {
            \App\Models\InstagramDmReply::create([
                'sender_igsid' => 'igsid-' . $i,
                'status'       => \App\Models\InstagramDmReply::STATUS_FAILED,
                'skip_reason'  => 'Meta rechazó el envío',
            ]);
        }

        $estado = $this->tokens()->estado();

        $this->assertSame(5, $estado['failures']['last_hour']);
        $this->assertTrue($estado['failing']);
    }

    /**
     * Un mensaje que falló hace horas no cuenta en "la última hora". Fija la
     * columna: messages no tiene updated_at, y en SQLite un "updated_at"
     * inexistente se compara como texto y lo contaba igual (en MySQL daba 500).
     */
    public function test_los_fallos_viejos_no_cuentan_en_la_ultima_hora(): void
    {
        $contacto = \App\Models\Contact::create([
            'channel' => 'instagram', 'channel_id' => 'x', 'display_name' => 'x',
            'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);
        $conversacion = $contacto->conversations()->create(['status' => 'open', 'within_24h_window' => true]);

        $viejo = new \App\Models\Message([
            'conversation_id' => $conversacion->id, 'direction' => 'outbound', 'channel' => 'instagram',
            'type' => 'text', 'body' => 'x', 'status' => \App\Models\Message::STATUS_FAILED,
        ]);
        $viejo->created_at = now()->subHours(3);
        $viejo->save();

        $this->assertSame(0, $this->tokens()->estado()['failures']['last_hour']);
    }

    public function test_un_fallo_suelto_no_enciende_el_aviso(): void
    {
        \App\Models\InstagramDmReply::create([
            'sender_igsid' => 'igsid-1',
            'status'       => \App\Models\InstagramDmReply::STATUS_FAILED,
        ]);

        $this->assertFalse($this->tokens()->estado()['failing']);
    }

    /** Cuentas decía "Conectado" con el token vencido. Ya no. */
    public function test_cuentas_muestra_instagram_con_error_si_el_token_no_sirve(): void
    {
        config()->set('services.meta.access_token', 'token-de-sistema');

        MetaToken::create([
            'name'          => MetaToken::INSTAGRAM,
            'last_error'    => 'Session has expired',
            'last_error_at' => now(),
        ]);

        $respuesta = $this->actingAs($this->admin())->getJson('/api/meta/accounts')->assertOk();

        $instagram = collect($respuesta->json('accounts'))->firstWhere('channel', 'instagram');

        $this->assertFalse($instagram['connected']);
        $this->assertSame('error', $instagram['status']);
        $this->assertSame('Session has expired', $instagram['error_message']);
    }

    /**
     * La respuesta automática registraba 'sent' al ENCOLAR. Con el token
     * vencido el envío fallaba después y el panel contaba enviadas que nadie
     * recibió.
     */
    public function test_las_metricas_no_cuentan_como_enviado_lo_que_fallo(): void
    {
        Http::fake(['graph.instagram.com/*' => Http::response($this->token190(), 400)]);

        InstagramDmSetting::actual()->update([
            'is_active'     => true,
            'response_type' => InstagramDmSetting::RESPONSE_TEXT,
            'response_text' => '¡Hola! Gracias por escribirnos',
        ]);

        app(InstagramService::class)->processWebhookPayload([
            'object' => 'instagram',
            'entry'  => [[
                'id'        => self::CUENTA,
                'time'      => 1757500000,
                'messaging' => [[
                    'sender'    => ['id' => '9988776655'],
                    'recipient' => ['id' => self::CUENTA],
                    'timestamp' => 1757500000,
                    'message'   => ['mid' => 'mid.' . uniqid(), 'text' => 'hola, informacion'],
                ]],
            ]],
        ]);

        $this->actingAs($this->admin())
            ->getJson('/api/instagram/dm-settings')
            ->assertOk()
            ->assertJsonPath('stats.sent_today', 0)
            ->assertJsonPath('stats.sent_total', 0)
            ->assertJsonPath('stats.failed_today', 1)
            ->assertJsonPath('recent.0.status', 'failed')
            ->assertJsonPath('recent.0.reason', fn (?string $r) => str_contains((string) $r, 'expired'));
    }
}
