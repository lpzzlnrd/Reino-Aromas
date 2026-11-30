<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\InstagramAutomation;
use App\Models\InstagramBotSetting;
use App\Models\Message;
use App\Services\Meta\InstagramFollowUpService;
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

            // Seguimiento automático (Fase 3). Las horas van hasta 22: a las
            // 23 el servicio deja de mandar para no rozar el cierre de la
            // ventana de 24 h de Meta.
            'followup_active'  => ['sometimes', 'boolean'],
            'followup_hours'   => ['sometimes', 'integer', 'min:4', 'max:' . (InstagramFollowUpService::ULTIMA_HORA - 1)],
            'followup_text'    => ['sometimes', 'nullable', 'string', 'max:1000'],
            'followup_menu_id' => ['sometimes', 'nullable', 'integer', 'exists:instagram_quick_reply_menus,id'],
        ], [
            'followup_hours.max' => 'Tiene que salir antes de las 23 horas: después Instagram ya no deja escribirle.',
        ]);

        $config = InstagramBotSetting::actual();

        // Encenderlo sin texto lo dejaría mudo: se rechaza al guardar y no se
        // descubre cuando un cliente no recibe nada.
        $activo = $datos['followup_active'] ?? $config->followup_active;
        $texto  = array_key_exists('followup_text', $datos) ? $datos['followup_text'] : $config->followup_text;

        if ($activo && trim((string) $texto) === '') {
            return response()->json([
                'message' => 'Escribe el mensaje del recordatorio antes de activarlo.',
                'errors'  => ['followup_text' => ['Falta el mensaje del recordatorio.']],
            ], 422);
        }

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

        $config->update($datos);

        $this->activityLog->log(
            causerType: User::class,
            causerId: $request->user()?->id,
            targetType: InstagramBotSetting::class,
            targetId: $config->id,
            action: 'instagram_bot_setting.updated',
            metadata: [
                'whatsapp_number' => $config->whatsapp_number,
                'followup_active' => $config->followup_active,
            ],
        );

        return response()->json($this->respuesta($config->fresh()));
    }

    /**
     * Recordatorios de los últimos 30 días y cuántos clientes contestaron
     * DESPUÉS de recibirlo: es lo que dice si el recordatorio sirve.
     *
     * @return array{followup_sent_30d: int, followup_replied_30d: int}
     */
    private function estadisticasDeSeguimiento(): array
    {
        $base = fn () => Message::query()
            ->where('meta_payload->trigger', 'seguimiento')
            ->where('status', Message::STATUS_SENT)
            ->where('created_at', '>=', now()->subDays(30));

        return [
            'followup_sent_30d'    => $base()->count(),
            'followup_replied_30d' => $base()
                ->whereExists(fn ($q) => $q->selectRaw('1')
                    ->from('messages as respuesta')
                    ->whereColumn('respuesta.conversation_id', 'messages.conversation_id')
                    ->where('respuesta.direction', Message::DIRECTION_INBOUND)
                    ->whereColumn('respuesta.created_at', '>', 'messages.created_at'))
                ->count(),
        ];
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
                'followup_active'  => $config->followup_active,
                'followup_hours'   => $config->followup_hours,
                'followup_text'    => $config->followup_text,
                'followup_menu_id' => $config->followup_menu_id,
            ],
            'stats' => [
                // Cuántas veces alguien tocó un botón de WhatsApp: los leads que
                // el bot llevó hasta la puerta. En el menú fijo es un enlace
                // directo y Meta no avisa de esos toques, así que no cuentan.
                'derived_total' => (int) InstagramAutomation::query()
                    ->where('response_type', InstagramAutomation::RESPONSE_WHATSAPP)
                    ->sum('hits'),
                ...$this->estadisticasDeSeguimiento(),
            ],
        ];
    }
}
