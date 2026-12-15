<?php

namespace App\Services;

use App\Mail\SalidaSinPermisoMail;
use App\Mail\SinModuloMail;
use App\Mail\SolicitudSalidaMail;
use App\Models\JornadaEvento;
use App\Models\SolicitudSalida;
use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Correos de supervisión (Fase 5): solicitud de salida nueva, salida sin permiso y conectado sin módulo (estos dos,
 * solo dentro del horario de control, D10). Van a los correos que el administrador definió en el panel («Tiempos y
 * avisos»); si no definió ninguno, a los administradores habilitados con correo_electronico (D6). Siempre se suma
 * supervision.correo.copia (.env).
 *
 * Se envían al terminar la respuesta en curso (app()->terminating): el asesor no espera al servidor de correo y no
 * hace falta worker de colas. Un fallo de correo se registra en el log y nunca rompe la petición.
 */
class NotificadorSupervision
{
    public function solicitudCreada(SolicitudSalida $solicitud): void
    {
        $this->enviar(fn () => new SolicitudSalidaMail($solicitud->fresh(['user', 'caja'])));
    }

    public function salidaSinPermiso(JornadaEvento $evento): void
    {
        $this->enviar(fn () => new SalidaSinPermisoMail($evento->fresh(['user', 'caja', 'jornada'])));
    }

    public function sinModulo(JornadaEvento $evento): void
    {
        $this->enviar(fn () => new SinModuloMail($evento->fresh(['user'])));
    }

    /** @return list<string> */
    public function destinatarios(): array
    {
        $base = app(AjustesSupervision::class)->todos()['correos_destino'];
        if (!$base) {
            $base = User::query()->habilitados()->where('rol', 'Administrador')
                ->whereNotNull('correo_electronico')->where('correo_electronico', '!=', '')
                ->pluck('correo_electronico')->all();
        }

        return array_values(array_unique(array_filter(
            array_map(fn ($c) => mb_strtolower(trim($c)), array_merge($base, config('supervision.correo.copia', []))),
            fn ($c) => filter_var($c, FILTER_VALIDATE_EMAIL)
        )));
    }

    /** @param \Closure(): Mailable $crear */
    private function enviar(\Closure $crear): void
    {
        if (!config('supervision.correo.activo', true)) {
            return;
        }

        $tarea = function () use ($crear) {
            try {
                $para = $this->destinatarios();
                if ($para) {
                    Mail::to($para)->send($crear());
                }
            } catch (\Throwable $e) {
                Log::warning('Supervisión: no se pudo enviar el correo', ['error' => $e->getMessage()]);
            }
        };

        app()->runningUnitTests() ? $tarea() : app()->terminating($tarea);
    }
}
