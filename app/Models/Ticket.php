<?php

namespace App\Models;

use App\Events\TicketUpdated;
use App\Models\Concerns\HasActivityLogs;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\SoftDeletes;

class Ticket extends Model
{
    use HasActivityLogs;
    use SoftDeletes;

    // Estados y prioridades EN ESPAÑOL: así están los enum en la migración de
    // tickets y así los escribe TicketService. No confundir con los enum de
    // messages, que sí están en inglés.
    public const STATUS_NUEVO          = 'nuevo';
    public const STATUS_INTERESADO     = 'interesado';
    public const STATUS_ALTA_PRIORIDAD = 'alta_prioridad';
    public const STATUS_EN_SEGUIMIENTO = 'en_seguimiento';
    public const STATUS_RESERVADO      = 'reservado';
    public const STATUS_CERRADO        = 'cerrado';

    public const PRIORITY_BAJA     = 'baja';
    public const PRIORITY_MEDIA    = 'media';
    public const PRIORITY_ALTA     = 'alta';
    public const PRIORITY_MUY_ALTA = 'muy_alta';

    /** Cómo terminó un caso cerrado. */
    public const OUTCOME_GANADO  = 'ganado';
    public const OUTCOME_PERDIDO = 'perdido';

    /** Estados que cuentan como "calificado": pasó de Nuevo con interés real. */
    public const ESTADOS_CALIFICADOS = [
        self::STATUS_INTERESADO,
        self::STATUS_ALTA_PRIORIDAD,
        self::STATUS_EN_SEGUIMIENTO,
        self::STATUS_RESERVADO,
    ];

    /**
     * Por qué se perdió un caso. Lo elige el agente al cerrarlo; es lo que dice
     * qué arreglar (precios, fechas, sedes) en vez de adivinarlo.
     *
     * @return array<string, string>
     */
    public static function lostReasons(): array
    {
        return [
            'precio'      => 'Le pareció caro',
            'fecha'       => 'La fecha u horario no le sirve',
            'sede'        => 'No hay sede cerca',
            'sin_respuesta' => 'Dejó de responder',
            'solo_info'   => 'Solo quería información',
            'otro_lugar'  => 'Se inscribió en otro lado',
            'otro'        => 'Otro motivo',
        ];
    }

    /**
     * Por dónde entró el cliente, en palabras del negocio.
     *
     * @return array<string, string>
     */
    public static function sourceLabels(): array
    {
        return [
            'comment'     => 'Comentario en un post',
            'dm'          => 'Mensaje al privado',
            'ice_breaker' => 'Pregunta frecuente',
            'menu'        => 'Menú del chat',
            'quick_reply' => 'Burbuja de un menú',
            'ad'          => 'Anuncio',
            'link'        => 'Enlace directo',
            'messenger'   => 'Messenger',
            'whatsapp'    => 'WhatsApp',
            'manual'      => 'Cargado a mano',
        ];
    }

    /**
     * Quién o qué hizo el próximo cambio de estado, para el historial.
     *
     * Propiedad PHP declarada y no atributo: Eloquent no la guarda en la base.
     * La pone TicketService antes de un cambio automático ('instagram_whatsapp',
     * 'whatsapp_flow'); sin ella, el cambio es 'manual' si hay un usuario con
     * sesión y 'sistema' si no.
     */
    public ?string $origenCambio = null;

    /**
     * Etiquetas que espera el enum CaseStatus.ts del frontend.
     *
     * El Vue compara por el valor literal ('Urgente', 'En seguimiento'…), así
     * que este mapa es el contrato con la UI. Ojo con 'alta_prioridad' →
     * 'Urgente': es el único par donde la etiqueta no es la traducción directa
     * del estado, y por eso vive aquí en vez de derivarse con str_replace.
     *
     * @return array<string, string>
     */
    public static function statusLabels(): array
    {
        return [
            self::STATUS_NUEVO          => 'Nuevo',
            self::STATUS_INTERESADO     => 'Interesado',
            self::STATUS_ALTA_PRIORIDAD => 'Urgente',
            self::STATUS_EN_SEGUIMIENTO => 'En seguimiento',
            self::STATUS_RESERVADO      => 'Reservado',
            self::STATUS_CERRADO        => 'Cerrado',
        ];
    }

    /**
     * @return list<string>
     */
    public static function statuses(): array
    {
        return array_keys(self::statusLabels());
    }

    /**
     * @return list<string>
     */
    public static function priorities(): array
    {
        return [
            self::PRIORITY_BAJA,
            self::PRIORITY_MEDIA,
            self::PRIORITY_ALTA,
            self::PRIORITY_MUY_ALTA,
        ];
    }

    /**
     * Etiqueta de este ticket para el frontend. 'Nuevo' como respaldo si la
     * columna trae un valor inesperado.
     */
    public function statusLabel(): string
    {
        return self::statusLabels()[$this->status] ?? 'Nuevo';
    }

    protected $fillable = [
        'conversation_id',
        'assigned_user_id',
        'created_by_user_id',
        'status',
        'priority',
        'city',
        'state',
        'course_interest',
        'notes',
        'reserved_at',
        'closed_at',
        'source',
        'source_ref',
        'source_label',
        'qualified_at',
        'first_response_at',
        'closed_outcome',
        'lost_reason',
    ];

    protected $casts = [
        'qualified_at'      => 'datetime',
        'first_response_at' => 'datetime',
        'reserved_at' => 'datetime',
        'closed_at'   => 'datetime',
    ];

    /**
     * Difusión por WebSocket de los cambios que mueven el tablero.
     *
     * Solo status, priority y assigned_user_id: guardar una nota o corregir la
     * ciudad no debe hacer saltar ninguna tarjeta del Kanban.
     *
     * Se difunden los valores ANTERIORES junto al ticket para que el front sepa
     * de qué columna sacarlo — con solo el estado nuevo tendría que buscar la
     * tarjeta por todo el tablero.
     */
    protected static function booted(): void
    {
        // La fecha en que se calificó va en el MISMO guardado que el cambio de
        // estado: así no hace falta un segundo save (que dispararía los
        // eventos otra vez). Un caso ganado también cuenta como calificado.
        $marcarCalificado = function (Ticket $ticket): void {
            $califica = in_array($ticket->status, self::ESTADOS_CALIFICADOS, true)
                || $ticket->closed_outcome === self::OUTCOME_GANADO;

            if ($califica && $ticket->qualified_at === null) {
                $ticket->qualified_at = now();
            }
        };

        static::creating($marcarCalificado);
        static::updating(function (Ticket $ticket) use ($marcarCalificado): void {
            if ($ticket->isDirty('status') || $ticket->isDirty('closed_outcome')) {
                $marcarCalificado($ticket);
            }
        });

        // El historial de etapas: una fila al nacer y otra por cada cambio de
        // estado. Es lo que permite contar cuántos casos ALCANZARON cada etapa
        // y cuánto tardaron, no solo dónde están hoy.
        static::created(function (Ticket $ticket): void {
            $ticket->registrarCambioDeEstado(null);
        });

        static::updated(function (Ticket $ticket): void {
            if ($ticket->wasChanged('status')) {
                $ticket->registrarCambioDeEstado($ticket->getOriginal('status'));
            }
        });

        static::updated(function (Ticket $ticket): void {
            $relevantes = ['status', 'priority', 'assigned_user_id'];

            if (! $ticket->wasChanged($relevantes)) {
                return;
            }

            // getOriginal() devuelve el valor de antes del save().
            $previos = [];
            foreach ($relevantes as $campo) {
                if ($ticket->wasChanged($campo)) {
                    $previos[$campo] = $ticket->getOriginal($campo);
                }
            }

            TicketUpdated::dispatch($ticket, $previos);
        });
    }

    public function statusHistory(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(TicketStatusHistory::class)->orderBy('created_at')->orderBy('id');
    }

    private function registrarCambioDeEstado(?string $desde): void
    {
        $usuario = auth()->id();

        TicketStatusHistory::create([
            'ticket_id'      => $this->id,
            'from_status'    => $desde,
            'to_status'      => $this->status,
            'causer_user_id' => $usuario,
            'origin'         => $this->origenCambio ?? ($usuario !== null ? 'manual' : 'sistema'),
            'created_at'     => now(),
        ]);

        // Se consume: el próximo cambio dice su propio origen.
        $this->origenCambio = null;
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function contact(): HasOneThrough
    {
        return $this->hasOneThrough(Contact::class, Conversation::class, 'id', 'id', 'conversation_id', 'contact_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'ticket_tag');
    }
}
