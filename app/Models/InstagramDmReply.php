<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un intento de respuesta automática a un DM entrante.
 *
 * Sostiene el cooldown y el tope diario, y deja auditar por qué un mensaje no
 * recibió respuesta. Ver la migración para por qué acá no hay clave única de
 * idempotencia como sí la tiene {@see InstagramCommentReply}.
 */
class InstagramDmReply extends Model
{
    public const STATUS_SENT    = 'sent';
    public const STATUS_SKIPPED = 'skipped';
    public const STATUS_FAILED  = 'failed';

    protected $fillable = [
        'sender_igsid',
        'sender_username',
        'incoming_text',
        'status',
        'skip_reason',
        'message_id',
    ];

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    /**
     * Enviados de verdad: 'sent' cuyo mensaje NO terminó fallando.
     *
     * Las respuestas de texto o plantilla salen por la cola, y se registran como
     * 'sent' al ENCOLARLAS. Si el envío falla después (como todo noviembre de
     * 2026, con el token vencido), la fila seguía diciendo 'sent' y el panel
     * contaba 331 enviadas que nadie recibió. El estado real está en el mensaje.
     *
     * @param  Builder<self> $query
     * @return Builder<self>
     */
    public function scopeEnviadosDeVerdad(Builder $query): Builder
    {
        return $query
            ->where('status', self::STATUS_SENT)
            ->whereDoesntHave('message', fn (Builder $m) => $m->where('status', Message::STATUS_FAILED));
    }

    /**
     * Fallidos: los que fallaron al enviar directo (menú) y los que se
     * encolaron como 'sent' pero cuyo mensaje terminó en 'failed'.
     *
     * @param  Builder<self> $query
     * @return Builder<self>
     */
    public function scopeFallidosDeVerdad(Builder $query): Builder
    {
        return $query->where(function (Builder $q): void {
            $q->where('status', self::STATUS_FAILED)
                ->orWhere(function (Builder $q): void {
                    $q->where('status', self::STATUS_SENT)
                        ->whereHas('message', fn (Builder $m) => $m->where('status', Message::STATUS_FAILED));
                });
        });
    }

    /** El estado que hay que mostrar, mirando el mensaje real (ver scopeEnviadosDeVerdad). */
    public function estadoReal(): string
    {
        if ($this->status === self::STATUS_SENT && $this->message?->status === Message::STATUS_FAILED) {
            return self::STATUS_FAILED;
        }

        return $this->status;
    }

    /** El motivo a mostrar: el del registro o, si el mensaje falló, el de Meta. */
    public function motivoReal(): ?string
    {
        if ($this->status === self::STATUS_SENT && $this->message?->status === Message::STATUS_FAILED) {
            return $this->message->failed_reason ?? 'El envío falló';
        }

        return $this->skip_reason;
    }

    /**
     * Cuándo se le envió la última respuesta automática a este contacto.
     *
     * Solo cuenta los ENVIADOS: si un intento se omitió por cooldown, tomarlo
     * como referencia extendería el silencio indefinidamente cada vez que la
     * persona escribe de nuevo.
     */
    public static function ultimoEnvioA(string $igsid): ?self
    {
        return static::query()
            ->where('sender_igsid', $igsid)
            ->where('status', self::STATUS_SENT)
            ->latest()
            ->first();
    }

    /** Cuántas respuestas automáticas salieron hoy. */
    public static function enviadosHoy(): int
    {
        return static::query()
            ->where('status', self::STATUS_SENT)
            ->whereDate('created_at', today())
            ->count();
    }
}
