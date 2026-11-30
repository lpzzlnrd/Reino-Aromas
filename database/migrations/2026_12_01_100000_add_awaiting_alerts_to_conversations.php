<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Avisos de "este cliente lleva rato sin respuesta".
 *
 * En prod, el 2026-11-30, 935 de 1.115 conversaciones terminaban con un mensaje
 * del cliente y 810 llevaban así más de un mes: en Instagram y Messenger, a las
 * 24 h ya no se le puede escribir, así que esos leads se perdieron en silencio.
 *
 * Dos columnas para avisar UNA vez por nivel y por espera:
 *  - awaiting_alert_level: 0 nada, 1 "lleva 15 min", 2 "la ventana se cierra".
 *  - awaiting_alerted_at: cuándo se avisó. Si el cliente escribe de nuevo, la
 *    espera empieza otra vez y un aviso anterior a ese mensaje ya no cuenta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->unsignedTinyInteger('awaiting_alert_level')->default(0);
            $table->timestamp('awaiting_alerted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table): void {
            $table->dropColumn(['awaiting_alert_level', 'awaiting_alerted_at']);
        });
    }
};
