<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un botón automático de Instagram: Ice Breaker o entrada del Persistent Menu.
 *
 * Ver la migración para el porqué de una sola tabla para los dos tipos.
 */
class InstagramAutomation extends Model
{
    /** Pregunta frecuente que aparece ANTES de que el usuario escriba. */
    public const KIND_ICE_BREAKER = 'ice_breaker';

    /** Entrada del menú siempre visible dentro del chat. */
    public const KIND_MENU_ITEM = 'menu_item';

    /**
     * Opción de un menú de respuestas rápidas (Quick Reply).
     *
     * A diferencia de los otros dos, no se publica en el perfil de Meta: viaja
     * dentro de un mensaje concreto y por eso pertenece a un `menu_group_id`.
     * El retorno es idéntico — Meta manda el mismo webhook de postback — así
     * que handlePostback() las resuelve sin saber de qué kind vienen.
     */
    public const KIND_QUICK_REPLY = 'quick_reply';

    public const RESPONSE_TEMPLATE = 'template';
    public const RESPONSE_TEXT     = 'text';
    public const RESPONSE_HANDOFF  = 'handoff';

    /** Responde abriendo un menú de opciones: su mensaje y sus burbujas. */
    public const RESPONSE_MENU = 'menu';

    /**
     * Responde con el enlace a WhatsApp, con el tema ya escrito, y marca el
     * caso como interesado. Es la salida del flujo: donde el negocio cierra.
     */
    public const RESPONSE_WHATSAPP = 'whatsapp';

    /**
     * Límites que impone Meta. Se validan en el Request, pero viven acá para
     * que la UI los muestre y no haya dos sitios inventando el mismo número.
     *
     * El de Ice Breakers es un tope duro de la API: un quinto se rechaza. El
     * del menú es la recomendación de la doc ("limit your menu to 5 items for
     * best user experience"), no un error.
     */
    public const MAX_ICE_BREAKERS = 4;
    public const MAX_MENU_ITEMS    = 5;

    protected $fillable = [
        'kind',
        'menu_group_id',
        'title',
        'payload',
        'response_type',
        'template_id',
        'response_text',
        'target_menu_id',
        'sets_city',
        'sets_course',
        'url',
        'position',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'synced_at' => 'datetime',
            'hits'      => 'integer',
            'position'  => 'integer',
        ];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(Template::class);
    }

    /**
     * Todos los tipos de respuesta, para validar.
     *
     * @return list<string>
     */
    public static function tiposDeRespuesta(): array
    {
        return [
            self::RESPONSE_TEMPLATE,
            self::RESPONSE_TEXT,
            self::RESPONSE_MENU,
            self::RESPONSE_WHATSAPP,
            self::RESPONSE_HANDOFF,
        ];
    }

    /**
     * El menú adonde LLEVA el botón: sus burbujas acompañan a la respuesta, o
     * son la respuesta en el tipo 'menu'. No confundir con menuGroup(), que es
     * el menú al que PERTENECE una opción.
     */
    public function targetMenu(): BelongsTo
    {
        return $this->belongsTo(InstagramQuickReplyMenu::class, 'target_menu_id');
    }

    /** El menú al que pertenece, si es una opción de menú. */
    public function menuGroup(): BelongsTo
    {
        return $this->belongsTo(InstagramQuickReplyMenu::class, 'menu_group_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOfKind(Builder $query, string $kind): Builder
    {
        return $query->where('kind', $kind);
    }

    /** En el orden en que Meta los va a mostrar. */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('position')->orderBy('id');
    }

    /**
     * Hay cambios locales que Meta todavía no conoce.
     *
     * Se compara contra updated_at porque cualquier edición lo mueve: así la
     * UI puede avisar sin guardar un flag aparte que habría que mantener a
     * mano en cada save.
     */
    public function necesitaSincronizar(): bool
    {
        return $this->synced_at === null
            || $this->updated_at?->greaterThan($this->synced_at) === true;
    }

    /**
     * El texto con el que responder cuando alguien toca este botón.
     *
     * Devuelve null en handoff (a propósito: no se responde nada, el caso pasa
     * a un agente) y también si la plantilla se borró o se desactivó — el botón
     * sigue existiendo en Meta y hay que sobrevivir a eso sin reventar.
     */
    public function respuesta(): ?string
    {
        return match ($this->response_type) {
            self::RESPONSE_TEXT     => $this->response_text,
            self::RESPONSE_TEMPLATE => $this->template?->is_active === true
                ? $this->template->body
                : null,
            // El mensaje del menú; sin burbujas no sirve, se trata como roto.
            self::RESPONSE_MENU => $this->targetMenu?->estaCompleto() === true
                ? $this->targetMenu->body
                : null,
            // El texto real lo arma InstagramBotSetting::mensaje() con el tema
            // que tocó la persona. Acá solo importa que haya un número.
            self::RESPONSE_WHATSAPP => InstagramBotSetting::actual()->whatsappListo()
                ? InstagramBotSetting::actual()->whatsapp_intro
                : null,
            default => null,
        };
    }

    /**
     * Las burbujas que acompañan a la respuesta, listas para Meta.
     *
     * Es lo que encadena el flujo: la persona toca "Curso Valencia", recibe la
     * info Y las opciones para seguir ("Inscribirme", "Otras sedes"), en vez de
     * quedarse con un texto y tener que escribir a mano.
     *
     * @return list<array{content_type: string, title: string, payload: string}>
     */
    public function burbujasDeSeguimiento(): array
    {
        if (! in_array($this->response_type, [self::RESPONSE_TEMPLATE, self::RESPONSE_TEXT, self::RESPONSE_MENU], strict: true)) {
            return [];
        }

        $menu = $this->targetMenu;

        return $menu !== null && $menu->estaCompleto() ? $menu->opcionesParaMeta() : [];
    }

    /**
     * El botón existe pero no puede responder nada.
     *
     * Pasa cuando apunta a una plantilla que se borró o se desactivó: la
     * persona lo toca y no recibe nada, y el caso queda esperando a un agente
     * que no sabe que existe. handoff NO cuenta como roto — ahí no responder
     * es justamente lo configurado.
     */
    public function estaRota(): bool
    {
        return $this->response_type !== self::RESPONSE_HANDOFF
            && ($this->respuesta() === null || trim((string) $this->respuesta()) === '');
    }
}
