<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Un token de Meta que el CRM guarda y renueva solo.
 *
 * Ver la migración `create_meta_tokens_table` para el porqué: el de Instagram
 * dura 60 días y el .env no se puede reescribir desde la app.
 */
class MetaToken extends Model
{
    /** La clave de MetaCredentials que este registro sustituye. */
    public const INSTAGRAM = 'instagram_access_token';

    protected $fillable = [
        'name',
        'access_token',
        'expires_at',
        'obtained_at',
        'refreshed_at',
        'checked_at',
        'last_error',
        'last_error_at',
        'account_username',
        'account_id',
    ];

    /**
     * Cifrado en reposo, igual que en MetaAccount: con este token se escribe a
     * los clientes en nombre del negocio. Rotar la APP_KEY lo deja ilegible y
     * hay que volver a pegarlo desde Ajustes.
     */
    protected $casts = [
        'access_token'  => 'encrypted',
        'expires_at'    => 'datetime',
        'obtained_at'   => 'datetime',
        'refreshed_at'  => 'datetime',
        'checked_at'    => 'datetime',
        'last_error_at' => 'datetime',
    ];

    /** Nunca sale en una respuesta de la API, aunque un serializador se olvide. */
    protected $hidden = [
        'access_token',
    ];

    public static function instagram(): ?self
    {
        return static::query()->where('name', self::INSTAGRAM)->first();
    }

    /**
     * ¿Tiene un token que todavía se puede usar?
     *
     * Un vencimiento desconocido (null) cuenta como vigente: es el caso de un
     * token recién pegado, que dura 60 días.
     *
     * Un token que Meta ya rechazó (last_error posterior a cuando se obtuvo o se
     * renovó) NO cuenta: si alguien pega uno nuevo en el .env, tiene que poder
     * usarse en vez de este, aunque la fecha diga que este sigue vigente.
     */
    public function vigente(): bool
    {
        if (! is_string($this->access_token) || trim($this->access_token) === '') {
            return false;
        }

        if ($this->expires_at !== null && ! $this->expires_at->isFuture()) {
            return false;
        }

        return ! $this->rechazado();
    }

    /** Meta rechazó ESTE token (no uno anterior). */
    public function rechazado(): bool
    {
        if ($this->last_error_at === null) {
            return false;
        }

        $desde = $this->refreshed_at ?? $this->obtained_at;

        return $desde === null || $this->last_error_at->gte($desde);
    }
}
