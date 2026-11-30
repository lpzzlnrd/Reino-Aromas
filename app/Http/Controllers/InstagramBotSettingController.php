<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\InstagramAutomation;
use App\Models\InstagramBotSetting;
use App\Models\User;
use App\Services\ActivityLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Adónde manda el bot de Instagram a los interesados: el WhatsApp del negocio.
 *
 * Una sola configuración (como dm-settings): se lee y se actualiza.
 */
class InstagramBotSettingController extends Controller
{
    public function __construct(
        private readonly ActivityLogService $activityLog,
    ) {}

    /** GET /api/instagram/bot-settings */
    public function show(): JsonResponse
    {
        return response()->json($this->respuesta(InstagramBotSetting::actual()));
    }

    /** PATCH /api/instagram/bot-settings */
    public function update(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'whatsapp_number' => ['sometimes', 'nullable', 'string', 'max:30'],
            'whatsapp_intro'  => ['sometimes', 'nullable', 'string', 'max:500'],
            'whatsapp_text'   => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        if (array_key_exists('whatsapp_number', $datos)) {
            $numero = InstagramBotSetting::normalizarNumero($datos['whatsapp_number']);

            if ($numero !== null && strlen($numero) < 10) {
                return response()->json([
                    'message' => 'Ese número está incompleto. Escríbelo con el código de área, ej: 0424-4549563.',
                    'errors'  => ['whatsapp_number' => ['Número incompleto.']],
                ], 422);
            }

            $datos['whatsapp_number'] = $numero;
        }

        $config = InstagramBotSetting::actual();
        $config->update($datos);

        $this->activityLog->log(
            causerType: User::class,
            causerId: $request->user()?->id,
            targetType: InstagramBotSetting::class,
            targetId: $config->id,
            action: 'instagram_bot_setting.updated',
            metadata: ['whatsapp_number' => $config->whatsapp_number],
        );

        return response()->json($this->respuesta($config->fresh()));
    }

    /**
     * @return array<string, mixed>
     */
    private function respuesta(InstagramBotSetting $config): array
    {
        return [
            'settings' => [
                'whatsapp_number' => $config->whatsapp_number,
                'whatsapp_intro'  => $config->whatsapp_intro,
                'whatsapp_text'   => $config->whatsapp_text,
                'ready'           => $config->whatsappListo(),
                // Para que el admin pruebe el enlace antes de que lo reciba un
                // cliente.
                'example_link'    => $config->whatsappListo() ? $config->enlace(null, 'Curso Valencia') : null,
            ],
            'stats' => [
                // Cuántas veces alguien tocó un botón de WhatsApp: los leads que
                // el bot llevó hasta la puerta. En el menú fijo es un enlace
                // directo y Meta no avisa de esos toques, así que no cuentan.
                'derived_total' => (int) InstagramAutomation::query()
                    ->where('response_type', InstagramAutomation::RESPONSE_WHATSAPP)
                    ->sum('hits'),
            ],
        ];
    }
}
