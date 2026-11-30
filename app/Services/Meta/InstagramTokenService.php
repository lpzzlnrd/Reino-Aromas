<?php

declare(strict_types=1);

namespace App\Services\Meta;

use App\Models\InstagramCommentReply;
use App\Models\InstagramDmReply;
use App\Models\Message;
use App\Models\MetaToken;
use DateTimeInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Mantiene vivo el token de "Instagram API con login de Instagram".
 *
 * ## Por qué existe
 *
 * El 2026-11-02 el token se venció y el bot de Instagram quedó mudo cuatro
 * semanas sin que nadie se enterara. Meta NO ofrece un token que no venza para
 * este producto (los de usuario del sistema son de la otra API, la de login con
 * Facebook): los de larga duración valen 60 días. Lo que sí permite es
 * renovarlos —60 días más cada vez— mientras sigan vigentes y tengan al menos
 * 24 horas. Un token ya vencido NO se puede renovar: hay que generar otro.
 *
 * Así que "un token que no vence" se construye renovándolo a tiempo, y eso hace
 * este servicio, llamado dos veces al día por el comando `meta:instagram:token`.
 *
 * ## Cuándo renueva
 *
 * Cuando al token le quedan menos de {@see self::RENOVAR_SI_QUEDAN_DIAS} días y
 * ya tiene 24 h. Con 60 días por renovación sale una vez cada ~2 semanas, y deja
 * más de 40 días de reintentos diarios si un día Meta o el cron fallan.
 *
 * ## Las dos fuentes
 *
 * El token renovado vive en la tabla `meta_tokens` (cifrado). El del .env sigue
 * valiendo como respaldo: si la tabla está vacía o su token ya no sirve,
 * MetaCredentials cae al .env, y la siguiente verificación lo "adopta" para
 * empezar a renovarlo.
 */
class InstagramTokenService
{
    /** Renovar cuando queden menos de estos días (de 60). */
    public const RENOVAR_SI_QUEDAN_DIAS = 45;

    /** Avisar en la UI cuando queden menos de estos días: la renovación viene fallando. */
    public const AVISAR_SI_QUEDAN_DIAS = 14;

    /**
     * Horas sin verificar a partir de las que se asume que el cron no corre.
     * El comando corre cada 12 h; 36 deja margen para un fallo suelto.
     */
    public const HORAS_SIN_VERIFICAR = 36;

    /**
     * Envíos fallidos en una hora a partir de los que se avisa en el CRM. Uno
     * suelto es normal (una ventana de 24 h cerrada); cinco seguidos, no.
     */
    public const FALLOS_PARA_AVISAR = 5;

    /** Código de Meta para token inválido, vencido o revocado (OAuthException). */
    public const CODIGO_TOKEN_INVALIDO = 190;

    public function __construct(
        private readonly MetaCredentials $credentials = new MetaCredentials(),
    ) {}

    /**
     * Lo que corre el cron: verifica el token y lo renueva si toca.
     *
     * @return array{ok: bool, renovado: bool, mensaje: string}
     */
    public function mantener(bool $forzarRenovacion = false): array
    {
        $verificacion = $this->verificar();

        if (! $verificacion['ok']) {
            return ['ok' => false, 'renovado' => false, 'mensaje' => $verificacion['error']];
        }

        $fila = MetaToken::instagram();

        if ($fila === null || ! $this->necesitaRenovarse($fila, $forzarRenovacion)) {
            return [
                'ok'       => true,
                'renovado' => false,
                'mensaje'  => 'Token válido de @' . ($verificacion['username'] ?? '?') . '; todavía no toca renovarlo.',
            ];
        }

        $renovacion = $this->renovar($fila);

        return [
            'ok'       => $renovacion['ok'],
            'renovado' => $renovacion['ok'],
            'mensaje'  => $renovacion['ok']
                ? 'Token renovado; vence el ' . $renovacion['expires_at']
                : 'No se pudo renovar: ' . $renovacion['error'],
        ];
    }

    /**
     * Pregunta a Meta si el token en uso sirve, y deja constancia.
     *
     * Si el token en uso viene del .env y funciona, se adopta en la tabla para
     * que a partir de ahora se renueve solo.
     *
     * @return array{ok: bool, error: string|null, username: string|null}
     */
    public function verificar(): array
    {
        try {
            $token = $this->credentials->obtener(MetaToken::INSTAGRAM);
        } catch (RuntimeException) {
            return $this->resultado(false, 'No hay token de Instagram configurado.');
        }

        $respuesta = $this->consultarCuenta($token);
        $fila      = MetaToken::query()->firstOrNew(['name' => MetaToken::INSTAGRAM]);

        $fila->checked_at = now();

        if (! $respuesta['ok']) {
            if ($respuesta['rechazado']) {
                $fila->last_error    = $respuesta['error'];
                $fila->last_error_at = now();
            }

            $fila->save();

            return $this->resultado(false, $respuesta['error']);
        }

        // Adopción: el token en uso no es el de la tabla (vino del .env).
        if ($fila->access_token !== $token) {
            $fila->access_token  = $token;
            $fila->obtained_at   = now();
            $fila->refreshed_at  = null;
            $fila->expires_at    = null;
        }

        $fila->last_error       = null;
        $fila->last_error_at    = null;
        $fila->account_username = $respuesta['username'];
        $fila->account_id       = $respuesta['user_id'];
        $fila->save();

        return $this->resultado(true, null, $respuesta['username']);
    }

    /**
     * Pide a Meta 60 días más para el token guardado.
     *
     * @return array{ok: bool, error: string|null, expires_at: string|null}
     */
    public function renovar(MetaToken $fila): array
    {
        if (! $fila->vigente()) {
            return ['ok' => false, 'error' => 'El token guardado ya no sirve; hay que generar uno nuevo.', 'expires_at' => null];
        }

        // Se comprueba acá también y no solo en necesitaRenovarse(): si Meta
        // contestara con un 190 a un token "demasiado nuevo", se marcaría como
        // rechazado un token que funciona.
        if (! $this->tieneEdadParaRenovar($fila)) {
            return ['ok' => false, 'error' => 'Meta solo deja renovar un token con más de 24 horas.', 'expires_at' => null];
        }

        try {
            // Sin versión en la ruta: así lo documenta Meta para este endpoint.
            $respuesta = Http::timeout(20)->get('https://graph.instagram.com/refresh_access_token', [
                'grant_type'   => 'ig_refresh_token',
                'access_token' => $fila->access_token,
            ]);
        } catch (ConnectionException $e) {
            return ['ok' => false, 'error' => 'Sin conexión con Meta: ' . $e->getMessage(), 'expires_at' => null];
        }

        $nuevo     = $respuesta->json('access_token');
        $expiresIn = $respuesta->json('expires_in');

        if ($respuesta->failed() || ! is_string($nuevo) || $nuevo === '') {
            $error = $this->textoDeError($respuesta);

            Log::error('[Instagram] No se pudo renovar el token', ['error' => $respuesta->json('error')]);

            if ($this->esRechazo($respuesta)) {
                $fila->forceFill(['last_error' => $error, 'last_error_at' => now()])->save();
            }

            return ['ok' => false, 'error' => $error, 'expires_at' => null];
        }

        $fila->forceFill([
            'access_token'  => $nuevo,
            'refreshed_at'  => now(),
            // Si Meta no manda expires_in, se asumen los 60 días documentados.
            'expires_at'    => now()->addSeconds(is_numeric($expiresIn) ? (int) $expiresIn : 60 * 86400),
            'last_error'    => null,
            'last_error_at' => null,
        ])->save();

        Log::info('[Instagram] Token renovado', ['expires_at' => $fila->expires_at?->toIso8601String()]);

        return ['ok' => true, 'error' => null, 'expires_at' => $fila->expires_at?->format('d/m/Y')];
    }

    /**
     * Guarda un token recién generado en el panel de Meta, tras comprobarlo.
     *
     * Es la salida cuando el token ya venció: no hay renovación posible y hay
     * que generar otro ("Generate token" en el panel de la app de Instagram).
     * Se pega desde Ajustes y no hace falta entrar al servidor a tocar el .env.
     *
     * @return array{ok: bool, error: string|null, username: string|null}
     */
    public function guardarNuevo(string $token): array
    {
        $token = trim($token);

        if ($token === '') {
            return $this->resultado(false, 'Pega el token que generaste en el panel de Meta.');
        }

        $respuesta = $this->consultarCuenta($token);

        if (! $respuesta['ok']) {
            return $this->resultado(false, 'Meta rechazó ese token: ' . $respuesta['error']);
        }

        MetaToken::query()->updateOrCreate(['name' => MetaToken::INSTAGRAM], [
            'access_token'     => $token,
            'obtained_at'      => now(),
            'refreshed_at'     => null,
            // Los del panel valen 60 días, pero Meta no dice desde cuándo: puede
            // haberse generado hace días. Se sabe exacto en la primera
            // renovación, mañana.
            'expires_at'       => null,
            'checked_at'       => now(),
            'last_error'       => null,
            'last_error_at'    => null,
            'account_username' => $respuesta['username'],
            'account_id'       => $respuesta['user_id'],
        ]);

        Log::info('[Instagram] Token nuevo cargado desde el CRM', ['cuenta' => $respuesta['username']]);

        return $this->resultado(true, null, $respuesta['username']);
    }

    /**
     * Anota que Meta rechazó el token en un envío real.
     *
     * Lo llaman los envíos de InstagramService cuando fallan: así el apagón se
     * ve en la UI al primer mensaje rechazado, no al día siguiente cuando corra
     * la verificación. Solo cuenta el código 190; cualquier otro error (mensaje
     * largo, ventana de 24 h cerrada) no dice nada del token.
     *
     * Nunca lanza: está en el camino de un envío y un fallo acá no puede tapar
     * el error original.
     */
    public function anotarRechazo(mixed $error): void
    {
        if (! is_array($error) || ($error['code'] ?? null) !== self::CODIGO_TOKEN_INVALIDO) {
            return;
        }

        try {
            $fila = MetaToken::query()->firstOrNew(['name' => MetaToken::INSTAGRAM]);
            $fila->last_error    = mb_substr((string) ($error['message'] ?? 'Token rechazado por Meta'), 0, 1000);
            $fila->last_error_at = now();
            $fila->save();
        } catch (\Throwable $e) {
            Log::warning('[Instagram] No se pudo anotar el rechazo del token', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Estado del token para la UI, sin el token.
     *
     * @return array<string, mixed>
     */
    public function estado(): array
    {
        $fila     = MetaToken::instagram();
        $hayEnv   = is_string(config('services.meta.instagram_access_token'))
            && trim((string) config('services.meta.instagram_access_token')) !== '';
        $diasRest = $fila?->expires_at !== null
            ? (int) floor(now()->diffInDays($fila->expires_at, false))
            : null;

        $status = match (true) {
            $fila !== null && $fila->rechazado()                         => 'rejected',
            $fila?->expires_at !== null && ! $fila->expires_at->isFuture() => 'expired',
            $fila !== null && $fila->vigente()
                && $diasRest !== null && $diasRest < self::AVISAR_SI_QUEDAN_DIAS => 'expiring',
            $fila !== null && $fila->vigente()                           => 'ok',
            $hayEnv                                                      => 'unverified',
            default                                                      => 'missing',
        };

        return [
            'status'           => $status,
            'healthy'          => in_array($status, ['ok', 'expiring', 'unverified'], strict: true),
            'source'           => $fila !== null && $fila->vigente() ? 'crm' : ($hayEnv ? 'env' : null),
            'account_username' => $fila?->account_username,
            'expires_at'       => $fila?->expires_at?->toIso8601String(),
            'days_left'        => $diasRest,
            'obtained_at'      => $fila?->obtained_at?->toIso8601String(),
            'refreshed_at'     => $fila?->refreshed_at?->toIso8601String(),
            'checked_at'       => $fila?->checked_at?->toIso8601String(),
            'error'            => $fila !== null && $fila->rechazado() ? $fila->last_error : null,
            'error_at'         => $fila !== null && $fila->rechazado() ? $fila->last_error_at?->toIso8601String() : null,
            // null = nunca se verificó, no se puede saber si el cron corre.
            'scheduler_ok'     => $fila?->checked_at !== null
                ? $fila->checked_at->gt(now()->subHours(self::HORAS_SIN_VERIFICAR))
                : null,
            ...$this->fallos(),
        ];
    }

    /**
     * Cuántos envíos del bot fallaron: lo que enciende el aviso "el bot está
     * fallando" aunque el token esté sano (un permiso perdido, Meta caído, un
     * límite de envío).
     *
     * Se suman tres fuentes porque fallan por caminos distintos: los mensajes
     * que pasan por la cola (texto, plantillas, respuestas de los agentes), los
     * DM por comentario y los menús de la respuesta automática, que se mandan
     * directo y no dejan mensaje cuando fallan.
     *
     * @return array{failures: array{last_hour: int, today: int}, failing: bool}
     */
    private function fallos(): array
    {
        $contar = function (DateTimeInterface $desde): int {
            return Message::query()
                ->where('direction', Message::DIRECTION_OUTBOUND)
                ->where('channel', 'instagram')
                ->where('status', Message::STATUS_FAILED)
                // created_at y NO updated_at: messages no tiene esa columna
                // (Message::UPDATED_AT = null). En SQLite el error no se ve —un
                // "updated_at" que no existe se lee como texto— y en MySQL da 500.
                ->where('created_at', '>=', $desde)
                ->count()
                + InstagramCommentReply::query()
                    ->where('status', InstagramCommentReply::STATUS_FAILED)
                    ->where('created_at', '>=', $desde)
                    ->count()
                + InstagramDmReply::query()
                    ->where('status', InstagramDmReply::STATUS_FAILED)
                    ->where('created_at', '>=', $desde)
                    ->count();
        };

        $ultimaHora = $contar(now()->subHour());

        return [
            'failures' => ['last_hour' => $ultimaHora, 'today' => $contar(now()->startOfDay())],
            'failing'  => $ultimaHora >= self::FALLOS_PARA_AVISAR,
        ];
    }

    /**
     * ¿Toca pedir la renovación?
     *
     * $forzar se salta el "todavía le quedan muchos días", pero NO la regla de
     * las 24 h: esa la impone Meta, y pedir antes solo devuelve un error.
     */
    public function necesitaRenovarse(MetaToken $fila, bool $forzar = false): bool
    {
        if (! $fila->vigente() || ! $this->tieneEdadParaRenovar($fila)) {
            return false;
        }

        // Vencimiento desconocido (token pegado a mano): renovar para saberlo.
        return $forzar
            || $fila->expires_at === null
            || $fila->expires_at->lt(now()->addDays(self::RENOVAR_SI_QUEDAN_DIAS));
    }

    /** Meta no deja renovar un token de menos de 24 h. */
    private function tieneEdadParaRenovar(MetaToken $fila): bool
    {
        $desde = $fila->refreshed_at ?? $fila->obtained_at;

        return $desde !== null && $desde->lte(now()->subDay());
    }

    /**
     * GET /me con un token: ¿sirve, y de qué cuenta es?
     *
     * @return array{ok: bool, rechazado: bool, error: string|null, username: string|null, user_id: string|null}
     */
    private function consultarCuenta(string $token): array
    {
        try {
            $respuesta = Http::timeout(15)
                ->withToken($token)
                ->get($this->credentials->urlGraphInstagram('me'), ['fields' => 'user_id,username']);
        } catch (ConnectionException $e) {
            return $this->cuenta(false, false, 'Sin conexión con Meta: ' . $e->getMessage());
        }

        if ($respuesta->failed()) {
            return $this->cuenta(false, $this->esRechazo($respuesta), $this->textoDeError($respuesta));
        }

        $userId   = $respuesta->json('user_id');
        $username = $respuesta->json('username');
        $userId   = is_scalar($userId) ? (string) $userId : null;

        // Un token válido pero de OTRA cuenta mandaría los mensajes desde ella.
        // user_id es el id de la cuenta profesional, el mismo que llega en los
        // webhooks y el que está en META_INSTAGRAM_ACCOUNT_ID.
        if ($this->credentials->tiene('instagram_account_id')
            && $userId !== null
            && $userId !== $this->credentials->obtener('instagram_account_id')) {
            return $this->cuenta(
                false,
                false,
                'El token es de la cuenta @' . (is_string($username) ? $username : '?')
                . ', no de la que usa el CRM. Genéralo iniciando sesión con la cuenta del negocio.',
            );
        }

        return $this->cuenta(true, false, null, is_string($username) ? $username : null, $userId);
    }

    /** ¿Meta dijo que el token no sirve (y no un fallo de red o de otro tipo)? */
    private function esRechazo(Response $respuesta): bool
    {
        return $respuesta->json('error.code') === self::CODIGO_TOKEN_INVALIDO;
    }

    private function textoDeError(Response $respuesta): string
    {
        $mensaje = $respuesta->json('error.message');

        return is_string($mensaje) && trim($mensaje) !== ''
            ? mb_substr($mensaje, 0, 1000)
            : 'Meta respondió ' . $respuesta->status();
    }

    /** @return array{ok: bool, error: string|null, username: string|null} */
    private function resultado(bool $ok, ?string $error, ?string $username = null): array
    {
        return ['ok' => $ok, 'error' => $error, 'username' => $username];
    }

    /** @return array{ok: bool, rechazado: bool, error: string|null, username: string|null, user_id: string|null} */
    private function cuenta(bool $ok, bool $rechazado, ?string $error, ?string $username = null, ?string $userId = null): array
    {
        return ['ok' => $ok, 'rechazado' => $rechazado, 'error' => $error, 'username' => $username, 'user_id' => $userId];
    }
}
