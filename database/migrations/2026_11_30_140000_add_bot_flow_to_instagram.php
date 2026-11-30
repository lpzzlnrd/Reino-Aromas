<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El flujo del bot de Instagram: cada respuesta puede llevar a la siguiente, y
 * todas terminan en WhatsApp.
 *
 * Hasta ahora cada botón respondía un texto y ahí moría la conversación: el
 * ice breaker contestaba "dictamos en Valencia, Caracas..." y la persona
 * tenía que escribir a mano para seguir. Y nada llevaba a WhatsApp, que es
 * donde el negocio cierra las inscripciones.
 *
 *  - `target_menu_id`: el menú cuyas burbujas acompañan a la respuesta (o que
 *    ES la respuesta, en el tipo 'menu'). Es lo que encadena los pasos. No se
 *    reutiliza `menu_group_id`: ese dice a qué menú PERTENECE una opción; este
 *    dice adónde LLEVA.
 *  - `instagram_bot_settings`: una sola fila con el WhatsApp al que se deriva.
 */
return new class extends Migration
{
    public function up(): void
    {
        // response_type es un ENUM en MySQL y no admitía los dos tipos nuevos:
        // guardar un botón de WhatsApp reventaba con "Data truncated". Solo en
        // MySQL: SQLite no tiene ENUM (por eso los tests no lo veían) y el
        // ALTER le daría error de sintaxis. Mismo patrón que
        // add_menu_to_instagram_comment_settings.
        if (DB::getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE instagram_automations
                 MODIFY COLUMN response_type ENUM('template', 'text', 'handoff', 'menu', 'whatsapp')
                 NOT NULL DEFAULT 'template'"
            );
        }

        Schema::table('instagram_automations', function (Blueprint $table): void {
            // nullOnDelete: borrar un menú no puede borrar los botones que
            // apuntaban a él. Quedan sin burbujas (y el tipo 'menu' se marca
            // como roto en la UI), que es recuperable.
            $table->foreignId('target_menu_id')
                ->nullable()
                ->after('menu_group_id')
                ->constrained('instagram_quick_reply_menus')
                ->nullOnDelete();
        });

        Schema::create('instagram_bot_settings', function (Blueprint $table): void {
            $table->id();

            // Solo dígitos, con código de país: es lo que pide wa.me.
            $table->string('whatsapp_number', 20)->nullable();

            // El mensaje que acompaña al enlace en Instagram.
            $table->string('whatsapp_intro', 500)->nullable();

            // Lo que le aparece ya escrito a la persona al abrir WhatsApp, si
            // el botón no trae uno propio. Admite {{interes}}.
            $table->string('whatsapp_text', 500)->nullable();

            $table->timestamps();
        });

        // La fila se crea con el número que eligió el negocio el 2026-11-30
        // (0424-4549563, el que ya aparece en sus plantillas). Se edita desde
        // Automatizar IG; acá solo evita arrancar con el flujo cojo.
        DB::table('instagram_bot_settings')->insert([
            'whatsapp_number' => '584244549563',
            'whatsapp_intro'  => '¡Perfecto! 🙌 Escríbenos por WhatsApp y te atendemos al momento 👇',
            'whatsapp_text'   => 'Hola 👋 vengo de Instagram y me interesa: {{interes}}',
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('instagram_bot_settings');

        Schema::table('instagram_automations', function (Blueprint $table): void {
            $table->dropForeign(['target_menu_id']);
            $table->dropColumn('target_menu_id');
        });

        // Los botones de los tipos nuevos pasan a 'handoff' antes de estrechar
        // el enum: si quedara alguno, MySQL lo vaciaría en silencio.
        DB::table('instagram_automations')
            ->whereIn('response_type', ['menu', 'whatsapp'])
            ->update(['response_type' => 'handoff']);

        if (DB::getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE instagram_automations
                 MODIFY COLUMN response_type ENUM('template', 'text', 'handoff')
                 NOT NULL DEFAULT 'template'"
            );
        }
    }
};
