<?php

namespace App\Console\Commands;

use App\Services\SupervisionService;
use Illuminate\Console\Command;

/**
 * Evalúa desconexiones y posibles abandonos de las jornadas abiertas. Lo mismo ocurre sin cron dentro de
 * CleanExpiredBoxes (como mucho cada 5 min, con cualquier petición); con cron (`schedule:run` o una línea propia cada
 * minuto) la detección no depende de que alguien esté usando la aplicación.
 */
class EvaluarSupervision extends Command
{
    protected $signature = 'supervision:evaluar';

    protected $description = 'Detecta desconexiones y posibles abandonos de las jornadas abiertas de los asesores';

    public function handle(SupervisionService $supervision): int
    {
        if (!\App\Services\JornadaService::activo()) {
            $this->info('Supervisión desactivada (SUPERVISION_ACTIVO=false o faltan las migraciones): nada que evaluar.');

            return self::SUCCESS;
        }

        $eventos = $supervision->evaluar();
        $this->info("Evaluación completada: {$eventos} evento(s) registrado(s).");

        return self::SUCCESS;
    }
}
