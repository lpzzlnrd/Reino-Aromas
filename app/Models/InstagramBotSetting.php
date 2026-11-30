<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Configuración del flujo del bot de Instagram: adónde se deriva a WhatsApp.
 *
 * Una sola fila, igual que InstagramDmSetting y por el mismo motivo: es UNA
 * configuración del negocio, no una lista.
 */
class InstagramBotSetting extends Model
{
    /** Lo que se usa si el negocio deja vacío el texto que llega a WhatsApp. */
    public const TEXTO_POR_DEFECTO = 'Hola 👋 vengo de Instagram y me interesa: {{interes}}';

    /** Lo que se usa si deja vacío el mensaje que acompaña al enlace. */
    public const INTRO_POR_DEFECTO = '¡Perfecto! 🙌 Escríbenos por WhatsApp y te atendemos al momento 👇';

    /** Qué poner en {{interes}} cuando la persona no tocó ningún tema antes. */
    public const INTERES_GENERICO = 'los cursos';

    protected $fillable = [
        'whatsapp_number',
        'whatsapp_intro',
        'whatsapp_text',
        'followup_active',
        'followup_hours',
        'followup_text',
        'followup_menu_id',
    ];

    protected $casts = [
        'followup_active' => 'boolean',
        'followup_hours'  => 'integer',
    ];

    /** Las burbujas que acompañan al recordatorio (Fase 3). */
    public function followupMenu(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(InstagramQuickReplyMenu::class, 'followup_menu_id');
    }

    public static function actual(): self
    {
        return static::query()->firstOrCreate([], [
            'whatsapp_intro' => self::INTRO_POR_DEFECTO,
            'whatsapp_text'  => self::TEXTO_POR_DEFECTO,
        ]);
    }

    /**
     * El número tal como lo pide wa.me: solo dígitos y con el 58 delante.
     *
     * La gente lo escribe como lo dice en voz alta ("0424-4549563"), y wa.me
     * con ese formato abre WhatsApp con un número que no existe. Se normaliza
     * al guardar para que el enlace salga bien siempre.
     */
    public static function normalizarNumero(?string $numero): ?string
    {
        $digitos = preg_replace('/\D+/', '', (string) $numero) ?? '';

        if ($digitos === '') {
            return null;
        }

        // 0424... (formato local venezolano) → 58424...
        if (str_starts_with($digitos, '0')) {
            $digitos = '58' . substr($digitos, 1);
        }

        return $digitos;
    }

    public function whatsappListo(): bool
    {
        return is_string($this->whatsapp_number) && strlen($this->whatsapp_number) >= 10;
    }

    /**
     * El enlace a WhatsApp con el texto ya escrito.
     *
     * @param string|null $texto Lo que la persona verá escrito al abrir el chat.
     *                           Admite {{interes}}.
     */
    public function enlace(?string $texto, ?string $interes = null): string
    {
        $mensaje = trim((string) $texto) !== '' ? (string) $texto : ($this->whatsapp_text ?: self::TEXTO_POR_DEFECTO);
        $mensaje = str_replace('{{interes}}', $interes ?: self::INTERES_GENERICO, $mensaje);

        return 'https://wa.me/' . $this->whatsapp_number . '?text=' . rawurlencode($mensaje);
    }

    /**
     * El mensaje completo que se manda por Instagram: la invitación y el enlace.
     *
     * El enlace va en su propia línea: Instagram lo vuelve tocable, y pegado
     * al texto a veces se corta la detección.
     */
    public function mensaje(?string $texto, ?string $interes = null): string
    {
        $intro = trim((string) $this->whatsapp_intro) !== '' ? $this->whatsapp_intro : self::INTRO_POR_DEFECTO;

        return $intro . "\n\n" . $this->enlace($texto, $interes);
    }
}
