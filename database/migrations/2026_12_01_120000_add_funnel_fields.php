<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El embudo de clientes potenciales: de dónde vino cada uno, por qué etapas
 * pasó y cómo terminó.
 *
 * El análisis de prod del 2026-11-30 lo dejó claro: 1.224 de 1.228 casos en
 * "Nuevo", sin origen, sin fechas por etapa y con "cerrado" sin distinguir si
 * se ganó o se perdió. No había forma de saber qué publicación o qué entrada del
 * bot trae clientes, ni dónde se caen.
 */
return new class extends Migration
{
    /** Estados que cuentan como "calificado" (pasó de Nuevo con interés real). */
    private const CALIFICADOS = ['interesado', 'alta_prioridad', 'en_seguimiento', 'reservado'];

    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table): void {
            // Primer contacto: por dónde entró (comment, dm, ice_breaker, menu,
            // quick_reply, ad, link, messenger, whatsapp, manual), qué lo
            // identifica (el media_id del post, el payload del botón, el id del
            // anuncio) y una etiqueta legible para la UI.
            $table->string('source', 30)->nullable()->index();
            $table->string('source_ref', 191)->nullable();
            $table->string('source_label', 255)->nullable();

            // Fechas por etapa, para medir tiempos sin reconstruir el log.
            $table->timestamp('qualified_at')->nullable();
            $table->timestamp('first_response_at')->nullable();

            // Cómo terminó un caso cerrado. VARCHAR y no ENUM: los motivos los
            // define el negocio y van a cambiar (ver Ticket::lostReasons()).
            $table->string('closed_outcome', 10)->nullable();
            $table->string('lost_reason', 40)->nullable();
        });

        // Cada cambio de estado con su fecha: lo que permite contar cuántos
        // casos ALCANZARON cada etapa (y no solo dónde están hoy) y cuánto
        // tardaron.
        Schema::create('ticket_status_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->foreignId('causer_user_id')->nullable()->constrained('users')->nullOnDelete();
            // manual, sistema, instagram_whatsapp, whatsapp_flow, migracion...
            $table->string('origin', 40)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['ticket_id', 'created_at']);
        });

        // Los botones del bot que dicen sede y curso los registran en el caso:
        // antes course_interest recibía el título del botón ("Que incluye") y
        // la sede quedaba vacía.
        Schema::table('instagram_automations', function (Blueprint $table): void {
            $table->string('sets_city', 20)->nullable();
            $table->string('sets_course', 120)->nullable();
        });

        $this->rellenarCasosExistentes();
    }

    public function down(): void
    {
        Schema::table('instagram_automations', function (Blueprint $table): void {
            $table->dropColumn(['sets_city', 'sets_course']);
        });

        Schema::dropIfExists('ticket_status_history');

        Schema::table('tickets', function (Blueprint $table): void {
            $table->dropIndex(['source']);
            $table->dropColumn([
                'source', 'source_ref', 'source_label', 'qualified_at',
                'first_response_at', 'closed_outcome', 'lost_reason',
            ]);
        });
    }

    /**
     * Origen, fechas e historial inicial de los casos que ya existen, para que
     * el embudo no arranque vacío.
     *
     * Con DB y no con los modelos: una migración no debe depender de cómo se
     * vean los modelos el día que alguien la corra.
     */
    private function rellenarCasosExistentes(): void
    {
        DB::table('tickets')->orderBy('id')->chunkById(200, function ($tickets): void {
            foreach ($tickets as $ticket) {
                $canal = DB::table('conversations')
                    ->join('contacts', 'contacts.id', '=', 'conversations.contact_id')
                    ->where('conversations.id', $ticket->conversation_id)
                    ->value('contacts.channel');

                $primero = DB::table('messages')
                    ->where('conversation_id', $ticket->conversation_id)
                    ->orderBy('created_at')
                    ->orderBy('id')
                    ->first(['direction', 'meta_payload']);

                $meta = $primero !== null && is_string($primero->meta_payload)
                    ? (json_decode($primero->meta_payload, true) ?: [])
                    : [];

                $origen = [
                    'source'       => match ($canal) {
                        'instagram' => 'dm',
                        'facebook'  => 'messenger',
                        'whatsapp'  => 'whatsapp',
                        default     => null,
                    },
                    'source_ref'   => null,
                    'source_label' => null,
                ];

                if (($meta['trigger'] ?? null) === 'instagram_comment') {
                    $origen = [
                        'source'       => 'comment',
                        'source_ref'   => is_string($meta['media_id'] ?? null) ? $meta['media_id'] : null,
                        'source_label' => is_string($meta['comment_text'] ?? null) ? mb_substr($meta['comment_text'], 0, 255) : null,
                    ];
                } elseif ($primero?->direction === 'inbound' && is_string($meta['payload'] ?? null)) {
                    $boton = DB::table('instagram_automations')->where('payload', $meta['payload'])->first(['kind', 'title']);

                    if ($boton !== null) {
                        $origen = [
                            'source'       => match ($boton->kind) {
                                'ice_breaker' => 'ice_breaker',
                                'menu_item'   => 'menu',
                                default       => 'quick_reply',
                            },
                            'source_ref'   => $meta['payload'],
                            'source_label' => mb_substr((string) $boton->title, 0, 255),
                        ];
                    }
                }

                $primeraRespuestaHumana = DB::table('messages')
                    ->where('conversation_id', $ticket->conversation_id)
                    ->where('direction', 'outbound')
                    ->whereNotNull('sender_user_id')
                    ->min('created_at');

                DB::table('tickets')->where('id', $ticket->id)->update($origen + [
                    'first_response_at' => $primeraRespuestaHumana,
                    // Aproximado: el log no guarda cuándo entró a esa etapa.
                    'qualified_at'      => in_array($ticket->status, self::CALIFICADOS, true) ? $ticket->updated_at : null,
                ]);

                DB::table('ticket_status_history')->insert([
                    'ticket_id'   => $ticket->id,
                    'from_status' => null,
                    'to_status'   => $ticket->status,
                    'origin'      => 'migracion',
                    'created_at'  => $ticket->created_at,
                ]);
            }
        });
    }
};
