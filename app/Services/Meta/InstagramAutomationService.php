<?php

namespace App\Services\Meta;

use App\Models\InstagramAutomation;
use App\Models\InstagramBotSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sincroniza los Ice Breakers y el Persistent Menu del CRM con Instagram.
 *
 * Instagram no tiene Flows; estos dos mecanismos son lo más cercano. Se
 * configuran en `/me/messenger_profile` sobre graph.instagram.com (NO
 * graph.facebook.com: ver MetaCredentials::urlGraphInstagram()).
 *
 * La sincronización es de reemplazo total, no incremental: Meta no permite
 * editar un botón suelto, hay que mandar el conjunto completo. Por eso
 * `sincronizar()` siempre envía todos los activos de ese tipo.
 */
class InstagramAutomationService
{
    public function __construct(private readonly MetaCredentials $credentials) {}

    /**
     * Sube los Ice Breakers activos a Meta.
     *
     * @return array{success: bool, error?: mixed}
     */
    public function sincronizarIceBreakers(): array
    {
        $botones = InstagramAutomation::query()
            ->active()
            ->ofKind(InstagramAutomation::KIND_ICE_BREAKER)
            ->ordered()
            ->limit(InstagramAutomation::MAX_ICE_BREAKERS)
            ->get();

        // Sin botones activos se BORRA la configuración en Meta. Si solo se
        // omitiera la llamada, quedarían vivos en Instagram los que el CRM ya
        // no conoce, y al tocarlos llegaría un postback huérfano.
        if ($botones->isEmpty()) {
            $resultado = $this->borrarCampo('ice_breakers');

            if ($resultado['success']) {
                $this->marcarSincronizados(InstagramAutomation::KIND_ICE_BREAKER);
            }

            return $resultado;
        }

        $payload = [
            'platform'     => 'instagram',
            'ice_breakers' => [[
                'locale'          => 'default',
                'call_to_actions' => $botones->map(fn (InstagramAutomation $b): array => [
                    'question' => $b->title,
                    'payload'  => $b->payload,
                ])->all(),
            ]],
        ];

        $resultado = $this->enviar($payload);

        if ($resultado['success']) {
            $this->marcarSincronizados(InstagramAutomation::KIND_ICE_BREAKER);
        }

        return $resultado;
    }

    /**
     * Sube el Persistent Menu activo a Meta.
     *
     * @return array{success: bool, error?: mixed}
     */
    public function sincronizarMenu(): array
    {
        $items = InstagramAutomation::query()
            ->active()
            ->ofKind(InstagramAutomation::KIND_MENU_ITEM)
            ->ordered()
            ->limit(InstagramAutomation::MAX_MENU_ITEMS)
            ->get();

        if ($items->isEmpty()) {
            $resultado = $this->borrarCampo('persistent_menu');

            if ($resultado['success']) {
                $this->marcarSincronizados(InstagramAutomation::KIND_MENU_ITEM);
            }

            return $resultado;
        }

        $payload = [
            'platform'        => 'instagram',
            'persistent_menu' => [[
                'locale' => 'default',
                // composer_input_disabled no está disponible en Instagram
                // (sí en Messenger). Se manda en false por claridad.
                'composer_input_disabled' => false,
                'call_to_actions'         => $items->map(function (InstagramAutomation $i): array {
                    // En el menú fijo, "WhatsApp" es un enlace directo: un
                    // toque y se abre el chat, sin pasar por un mensaje
                    // intermedio. Los ice breakers no admiten enlaces, por eso
                    // allá se responde con un mensaje que lo lleva.
                    if ($i->response_type === InstagramAutomation::RESPONSE_WHATSAPP
                        && InstagramBotSetting::actual()->whatsappListo()) {
                        return [
                            'type'  => 'web_url',
                            'title' => $i->title,
                            'url'   => InstagramBotSetting::actual()->enlace($i->response_text),
                        ];
                    }

                    // Un item con url es un enlace; sin url, un postback que
                    // llega al webhook.
                    if ($i->url !== null && $i->url !== '') {
                        return [
                            'type'  => 'web_url',
                            'title' => $i->title,
                            'url'   => $i->url,
                        ];
                    }

                    return [
                        'type'    => 'postback',
                        'title'   => $i->title,
                        'payload' => $i->payload,
                    ];
                })->all(),
            ]],
        ];

        $resultado = $this->enviar($payload);

        if ($resultado['success']) {
            $this->marcarSincronizados(InstagramAutomation::KIND_MENU_ITEM);
        }

        return $resultado;
    }

    /**
     * Lo que Meta tiene configurado ahora mismo.
     *
     * Sirve para detectar divergencias: alguien pudo configurar botones por
     * fuera del CRM, o quedar restos de una sincronización a medias.
     *
     * @return array{success: bool, ice_breakers?: array<mixed>, persistent_menu?: array<mixed>, error?: mixed}
     */
    public function estadoEnMeta(): array
    {
        $token = $this->token();

        if ($token === null) {
            return ['success' => false, 'error' => 'Falta META_INSTAGRAM_ACCESS_TOKEN.'];
        }

        try {
            $response = Http::timeout(20)
                ->withToken($token)
                ->get($this->credentials->urlGraphInstagram('me/messenger_profile'), [
                    'platform' => 'instagram',
                    'fields'   => 'ice_breakers,persistent_menu',
                ]);
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        if ($response->failed()) {
            $this->vigilarToken($response->json('error'));

            return ['success' => false, 'error' => $response->json('error.message')];
        }

        // Meta devuelve los campos dentro de `data`, pero no siempre en UN
        // elemento: puede mandar cada campo en el suyo. Leer solo data.0 hacía
        // que la vista dijera "no hay ice breakers" con los ice breakers
        // publicados y funcionando. Se juntan todos los elementos.
        //
        // Y los ice breakers vienen con OTRA forma: la doc de Instagram muestra
        // cada idioma como un elemento suelto {call_to_actions, locale}, sin la
        // envoltura {ice_breakers: [...]}. Buscar solo la clave 'ice_breakers'
        // daba "vacío" con los ice breakers publicados. Se aceptan las dos
        // formas, y un elemento suelto se clasifica por sus botones: los de un
        // ice breaker traen 'question'; los del menú, 'type'.
        $iceBreakers = [];
        $menu        = [];

        foreach ((array) $response->json('data', []) as $elemento) {
            if (! is_array($elemento)) {
                continue;
            }

            if (is_array($elemento['ice_breakers'] ?? null)) {
                $iceBreakers = array_merge($iceBreakers, $elemento['ice_breakers']);
            }

            if (is_array($elemento['persistent_menu'] ?? null)) {
                $menu = array_merge($menu, $elemento['persistent_menu']);
            }

            if (is_array($elemento['call_to_actions'] ?? null)) {
                $primero = $elemento['call_to_actions'][0] ?? [];

                if (is_array($primero) && array_key_exists('question', $primero)) {
                    $iceBreakers[] = $elemento;
                } else {
                    $menu[] = $elemento;
                }
            }
        }

        return [
            'success'         => true,
            'ice_breakers'    => $iceBreakers,
            'persistent_menu' => $menu,
        ];
    }

    /**
     * @param  array<string, mixed> $payload
     * @return array{success: bool, error?: mixed}
     */
    private function enviar(array $payload): array
    {
        $token = $this->token();

        if ($token === null) {
            return ['success' => false, 'error' => 'Falta META_INSTAGRAM_ACCESS_TOKEN.'];
        }

        try {
            $response = Http::timeout(30)
                ->withToken($token)
                ->post($this->credentials->urlGraphInstagram('me/messenger_profile'), $payload);
        } catch (\Throwable $e) {
            Log::error('[Instagram] Falló la sincronización de automatizaciones', [
                'error' => $e->getMessage(),
            ]);

            return ['success' => false, 'error' => $e->getMessage()];
        }

        if ($response->failed()) {
            $this->vigilarToken($response->json('error'));

            Log::error('[Instagram] Meta rechazó la configuración', [
                'error'  => $response->json('error'),
                'campos' => array_keys($payload),
            ]);

            return ['success' => false, 'error' => $response->json('error.message')];
        }

        Log::info('[Instagram] Automatizaciones sincronizadas', [
            'campos' => array_keys($payload),
        ]);

        return ['success' => true];
    }

    /**
     * @return array{success: bool, error?: mixed}
     */
    private function borrarCampo(string $campo): array
    {
        $token = $this->token();

        if ($token === null) {
            return ['success' => false, 'error' => 'Falta META_INSTAGRAM_ACCESS_TOKEN.'];
        }

        try {
            $response = Http::timeout(20)
                ->withToken($token)
                ->delete($this->credentials->urlGraphInstagram('me/messenger_profile'), [
                    'fields' => [$campo],
                ]);
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }

        // Un token rechazado SÍ es un fallo: no se borró nada, y darlo por
        // bueno marcaba la configuración como publicada sin haberla tocado.
        if ($response->failed() && $response->json('error.code') === InstagramTokenService::CODIGO_TOKEN_INVALIDO) {
            $this->vigilarToken($response->json('error'));

            return ['success' => false, 'error' => $response->json('error.message')];
        }

        // Borrar algo que no existe no es un fallo: el estado final es el
        // deseado igual.
        if ($response->failed()) {
            Log::info('[Instagram] No se pudo borrar la configuración (puede que no existiera)', [
                'campo' => $campo,
                'error' => $response->json('error.message'),
            ]);
        }

        return ['success' => true];
    }

    /**
     * Marca como sincronizados TODOS los botones de un tipo, activos o no.
     *
     * La sincronización es de reemplazo total: tras ella Meta refleja el CRM
     * entero. Marcar solo los activos dejaba los desactivados (y los que pasan
     * del tope) con synced_at viejo para siempre, y el aviso "Hay cambios sin
     * publicar" no se iba por mucho que se publicara.
     */
    private function marcarSincronizados(string $kind): void
    {
        // toBase() y no el update() de Eloquent: ese añade updated_at = now(),
        // que es justo lo que se compara para saber si hay cambios pendientes,
        // y a veces cae un segundo después de synced_at.
        InstagramAutomation::query()
            ->ofKind($kind)
            ->toBase()
            ->update(['synced_at' => now()]);
    }

    /** Ver InstagramService::vigilarToken(): que el rechazo se note en el CRM. */
    private function vigilarToken(mixed $error): void
    {
        app(InstagramTokenService::class)->anotarRechazo($error);
    }

    private function token(): ?string
    {
        $token = $this->credentials->obtener('instagram_access_token')
            ?: $this->credentials->obtener('access_token');

        return $token !== null && $token !== '' ? (string) $token : null;
    }
}
