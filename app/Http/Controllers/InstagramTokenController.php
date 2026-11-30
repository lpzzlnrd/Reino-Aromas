<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\MetaToken;
use App\Models\User;
use App\Services\ActivityLogService;
use App\Services\Meta\InstagramTokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Estado y recambio del token de Instagram desde el CRM.
 *
 * Antes, cambiar el token era entrar por SSH, editar el .env y correr
 * config:cache. Con el bot caído nadie del negocio podía hacerlo, y nadie se
 * enteraba de que hacía falta. Ahora la vista de Automatizar IG muestra si el
 * token sirve y deja pegar uno nuevo.
 */
class InstagramTokenController extends Controller
{
    public function __construct(
        private readonly InstagramTokenService $tokens,
        private readonly ActivityLogService $activityLog,
    ) {}

    /** GET /api/instagram/token */
    public function show(): JsonResponse
    {
        return response()->json(['token' => $this->tokens->estado()]);
    }

    /**
     * POST /api/instagram/token/verify
     *
     * Pregunta a Meta en el momento, sin esperar al cron.
     */
    public function verify(): JsonResponse
    {
        $resultado = $this->tokens->verificar();

        return response()->json([
            'ok'    => $resultado['ok'],
            'error' => $resultado['error'],
            'token' => $this->tokens->estado(),
        ]);
    }

    /**
     * POST /api/instagram/token
     *
     * Guarda un token recién generado en el panel de Meta. Se comprueba contra
     * Meta ANTES de guardarlo: uno que no sirve no puede reemplazar a otro.
     */
    public function store(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'access_token' => ['required', 'string', 'min:20', 'max:2000'],
        ], [
            'access_token.required' => 'Pega el token que generaste en el panel de Meta.',
            'access_token.min'      => 'Eso no parece un token completo: cópialo entero.',
        ]);

        $resultado = $this->tokens->guardarNuevo($datos['access_token']);

        if (! $resultado['ok']) {
            return response()->json([
                'message' => $resultado['error'],
                'errors'  => ['access_token' => [$resultado['error']]],
            ], 422);
        }

        $this->activityLog->log(
            causerType: User::class,
            causerId: $request->user()?->id,
            targetType: MetaToken::class,
            targetId: MetaToken::instagram()?->id,
            action: 'instagram_token.replaced',
            metadata: ['cuenta' => $resultado['username']],
        );

        return response()->json(['token' => $this->tokens->estado()]);
    }
}
