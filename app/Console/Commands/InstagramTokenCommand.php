<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Meta\InstagramTokenService;
use Illuminate\Console\Command;

/**
 * Verifica el token de Instagram y lo renueva antes de que venza.
 *
 * Lo corre el scheduler dos veces al día (routes/console.php). Es lo que evita
 * otro apagón como el del 2026-11-02, cuando el token de 60 días se venció y el
 * bot de Instagram quedó mudo cuatro semanas. Ver InstagramTokenService.
 *
 * A mano sirve para diagnosticar desde el servidor:
 *
 *   php8.4 artisan meta:instagram:token           → verifica, y renueva si toca
 *   php8.4 artisan meta:instagram:token --forzar  → renueva aunque falten días
 */
class InstagramTokenCommand extends Command
{
    protected $signature = 'meta:instagram:token
        {--forzar : Renueva aunque todavía le queden muchos días (respeta las 24 h que exige Meta)}';

    protected $description = 'Verifica el token de Instagram y lo renueva antes de que venza';

    public function handle(InstagramTokenService $tokens): int
    {
        $resultado = $tokens->mantener((bool) $this->option('forzar'));

        if (! $resultado['ok']) {
            $this->error($resultado['mensaje']);

            return self::FAILURE;
        }

        $this->info($resultado['mensaje']);

        return self::SUCCESS;
    }
}
