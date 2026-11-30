<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Seguimiento automático: un recordatorio a quien recibió la info del bot y no
 * contestó, antes de que se cierre su ventana de 24 h.
 *
 * El embudo de prod del 2026-11-30 lo pide a gritos: 396 clientes recibieron
 * respuesta y solo 4 mostraron interés. En Instagram, pasadas 24 h desde el
 * último mensaje del cliente ya no se le puede escribir: o se le recuerda a
 * tiempo, o ese lead se pierde.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('instagram_bot_settings', function (Blueprint $table): void {
            // Arranca apagado: manda mensajes solo, así que lo enciende el
            // negocio cuando revisó el texto.
            $table->boolean('followup_active')->default(false);
            // Horas desde el último mensaje del cliente. Tope 23: después la
            // ventana de Meta se cierra y el envío se rechazaría.
            $table->unsignedTinyInteger('followup_hours')->default(20);
            $table->string('followup_text', 1000)->nullable();
            $table->foreignId('followup_menu_id')
                ->nullable()
                ->constrained('instagram_quick_reply_menus')
                ->nullOnDelete();
        });

        // Un seguimiento por ventana: si el cliente vuelve a escribir, la
        // ventana se renueva y puede recibir otro.
        Schema::table('conversations', function (Blueprint $table): void {
            $table->timestamp('followup_sent_at')->nullable();
        });

        DB::table('instagram_bot_settings')->update([
            'followup_text' => '¡Hola! 👋 ¿Pudiste ver la información? Si quieres, te ayudo a apartar tu cupo 👇',
        ]);
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->dropColumn('followup_sent_at');
        });

        Schema::table('instagram_bot_settings', function (Blueprint $table): void {
            $table->dropForeign(['followup_menu_id']);
            $table->dropColumn(['followup_active', 'followup_hours', 'followup_text', 'followup_menu_id']);
        });
    }
};
