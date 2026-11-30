<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tokens de Meta que el CRM renueva solo.
 *
 * Existe por el apagón del 2026-11-02: el token de "Instagram API con login de
 * Instagram" dura 60 días, vivía solo en el .env y nadie lo renovó. Se venció y
 * durante cuatro semanas TODO lo que el bot mandaba por Instagram falló —el DM a
 * quien comenta, las respuestas de los botones, la respuesta automática y hasta
 * lo que escribían los agentes— mientras la vista de Cuentas seguía diciendo
 * "Conectado".
 *
 * Meta no ofrece un token que no venza para ese producto, pero deja renovarlo
 * (60 días más cada vez) mientras siga vigente. El .env no se puede reescribir
 * desde la app, así que el token renovado tiene que vivir acá.
 *
 * Una fila por credencial, con `name` igual a la clave de MetaCredentials
 * ('instagram_access_token'). No es `key` porque es palabra reservada en MySQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meta_tokens', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 64)->unique();

            // Cifrado con el cast 'encrypted' del modelo (usa la APP_KEY). TEXT y
            // no VARCHAR: el texto cifrado mide bastante más que el token.
            // Nullable porque la fila también guarda el ÚLTIMO ERROR aunque el
            // token venga del .env y todavía no se haya adoptado.
            $table->text('access_token')->nullable();

            // null = no se sabe todavía. Un token pegado a mano no dice cuándo
            // vence; se sabe en la primera renovación, que devuelve expires_in.
            $table->timestamp('expires_at')->nullable();

            // Cuándo entró este token al CRM. Meta exige que tenga al menos 24 h
            // para dejar renovarlo, y sin esta marca no se sabría cuándo probar.
            $table->timestamp('obtained_at')->nullable();
            $table->timestamp('refreshed_at')->nullable();

            // Última verificación contra Meta, saliera bien o mal. Si se queda
            // vieja es que el programador de tareas (cron) no está corriendo.
            $table->timestamp('checked_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('last_error_at')->nullable();

            // La cuenta a la que pertenece, según Meta. Se muestra en la UI para
            // confirmar que el token es de @reinoaromas y no de otra cuenta.
            $table->string('account_username', 120)->nullable();
            $table->string('account_id', 64)->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meta_tokens');
    }
};
