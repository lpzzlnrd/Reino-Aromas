<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un cambio de estado de un caso, con su fecha.
 *
 * Lo escribe Ticket solo (hooks created/updated): nadie tiene que acordarse de
 * registrarlo. Ver la migración add_funnel_fields para el porqué.
 */
class TicketStatusHistory extends Model
{
    protected $table = 'ticket_status_history';

    public const UPDATED_AT = null;

    protected $fillable = [
        'ticket_id',
        'from_status',
        'to_status',
        'causer_user_id',
        'origin',
        'created_at',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }
}
