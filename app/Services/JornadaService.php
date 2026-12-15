<?php

namespace App\Services;

use App\Models\Caja;
use App\Models\Jornada;
use App\Models\JornadaEvento;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Único punto que abre, cierra y registra eventos de jornadas (documentation/Modulo_supervision_jornadas.md).
 *
 * Si activo() es false los integradores no lo llaman y la aplicación se comporta como antes del módulo.
 * Abrir y cerrar jornadas bloquea la fila del asesor en users (lockForUpdate) dentro de una transacción: así hay
 * como mucho una jornada abierta por asesor aunque lleguen peticiones simultáneas.
 */
class JornadaService
{
    /** Tablas del módulo presentes (se consulta una vez por proceso). */
    private static ?bool $tablasListas = null;

    /**
     * El módulo funciona si no se apagó (SUPERVISION_ACTIVO=false) y sus tablas existen. Si se despliega el código
     * sin correr las migraciones, se queda apagado en lugar de romper el login y el panel.
     */
    public static function activo(): bool
    {
        if (!config('supervision.activo', true)) {
            return false;
        }

        if (self::$tablasListas !== true) {
            try {
                self::$tablasListas = \Illuminate\Support\Facades\Schema::hasTable('jornadas')
                    && \Illuminate\Support\Facades\Schema::hasTable('jornada_eventos')
                    && \Illuminate\Support\Facades\Schema::hasTable('solicitudes_salida')
                    && \Illuminate\Support\Facades\Schema::hasTable('supervision_horarios');
            } catch (\Throwable $e) {
                return false;
            }
        }

        return self::$tablasListas;
    }

    public function jornadaAbierta(int $userId): ?Jornada
    {
        return Jornada::abiertas()->where('user_id', $userId)->first();
    }

    /**
     * ¿La caja de este asesor debe conservarse aunque pierda la conexión o la sesión? Solo con el módulo activo y una
     * jornada abierta que tenga caja.
     */
    public function protegeCajaDe(int $userId): bool
    {
        return self::activo()
            && Jornada::abiertas()->where('user_id', $userId)->whereNotNull('caja_id')->exists();
    }

    /**
     * Abre la jornada del asesor en esta caja o reutiliza la que ya tiene abierta (registrando el cambio de caja).
     * Nunca crea dos: bloquea la fila del asesor en users, así dos peticiones simultáneas del mismo asesor se
     * ejecutan una tras otra y la segunda encuentra la jornada que abrió la primera.
     */
    public function asegurarJornada(User $user, Caja $caja, string $origen = 'asesor'): Jornada
    {
        return DB::transaction(function () use ($user, $caja, $origen) {
            $this->bloquearAsesor($user->id);

            return $this->asegurarEnTransaccion($user, $caja, $origen);
        });
    }

    /** Serializa las operaciones que abren o cierran jornadas de un mismo asesor. */
    public function bloquearAsesor(int $userId): void
    {
        User::whereKey($userId)->lockForUpdate()->value('id');
    }

    private function asegurarEnTransaccion(User $user, Caja $caja, string $origen): Jornada
    {
        $jornada = Jornada::abiertas()->where('user_id', $user->id)->lockForUpdate()->first();

        if (!$jornada) {
            $jornada = Jornada::create([
                'user_id' => $user->id,
                'caja_id' => $caja->id,
                'estado' => Jornada::ABIERTA,
                'iniciada_at' => now(),
                'incidencia' => Jornada::INCIDENCIA_NINGUNA,
            ]);
            $this->registrar(JornadaEvento::INICIO, $user->id, $jornada, [
                'origen' => $origen,
                'actor_id' => $user->id,
                'detalle' => ['caja' => $caja->numero_caja],
            ]);

            return $jornada;
        }

        if ((int) $jornada->caja_id !== (int) $caja->id) {
            $anterior = $jornada->caja_id;
            $jornada->update(['caja_id' => $caja->id]);
            $this->registrar(JornadaEvento::CAMBIO_CAJA, $user->id, $jornada, [
                'origen' => $origen,
                'actor_id' => $user->id,
                'detalle' => ['caja_anterior_id' => $anterior, 'caja' => $caja->numero_caja],
            ]);
        }

        return $jornada;
    }

    /**
     * Abre el servicio sin módulo si el asesor no tiene uno abierto (asesor bajo control que inició sesión: su salida
     * se controla aunque nunca tome un módulo). Devuelve la jornada abierta.
     */
    public function abrirSinCaja(User $user, string $origen = 'asesor'): Jornada
    {
        return DB::transaction(function () use ($user, $origen) {
            $this->bloquearAsesor($user->id);
            $jornada = Jornada::abiertas()->where('user_id', $user->id)->lockForUpdate()->first();
            if ($jornada) {
                return $jornada;
            }

            $jornada = Jornada::create([
                'user_id' => $user->id,
                'caja_id' => null,
                'estado' => Jornada::ABIERTA,
                'iniciada_at' => now(),
                'incidencia' => Jornada::INCIDENCIA_NINGUNA,
            ]);
            $this->registrar(JornadaEvento::INICIO, $user->id, $jornada, [
                'origen' => $origen,
                'actor_id' => $user->id,
                'caja_id' => null,
                'detalle' => ['sin_modulo' => true],
            ]);

            return $jornada;
        });
    }

    /**
     * El asesor dejó su caja a propósito ("Cambiar caja"): la jornada sigue abierta, sin caja, y queda registrado.
     */
    public function salirDeCaja(User $user): void
    {
        DB::transaction(function () use ($user) {
            $jornada = Jornada::abiertas()->where('user_id', $user->id)->lockForUpdate()->first();
            if (!$jornada || !$jornada->caja_id) {
                return;
            }
            $cajaId = $jornada->caja_id;
            $jornada->update(['caja_id' => null]);
            $this->registrar(JornadaEvento::SALIDA_CAJA, $user->id, $jornada, [
                'origen' => 'asesor',
                'actor_id' => $user->id,
                'caja_id' => $cajaId,
            ]);
        });
    }

    /**
     * Cierra la jornada abierta del asesor y libera sus cajas. Devuelve la jornada cerrada, o null si no había.
     */
    public function cerrar(User $user, string $motivo, ?int $actorId = null, ?string $observacion = null, string $origen = 'sistema', array $detalle = []): ?Jornada
    {
        return DB::transaction(function () use ($user, $motivo, $actorId, $observacion, $origen, $detalle) {
            $this->bloquearAsesor($user->id);
            $jornada = Jornada::abiertas()->where('user_id', $user->id)->lockForUpdate()->first();
            if (!$jornada) {
                return null;
            }

            $jornada->update([
                'estado' => Jornada::CERRADA,
                'cerrada_at' => now(),
                'motivo_cierre' => $motivo,
                'cerrada_por' => $actorId,
                'observacion_cierre' => $observacion !== null ? mb_substr($observacion, 0, 500) : null,
                'incidencia' => Jornada::INCIDENCIA_NINGUNA,
                'incidencia_desde' => null,
                'incidencia_evento_id' => null,
            ]);

            $this->registrar(JornadaEvento::CIERRE, $user->id, $jornada, [
                'origen' => $origen,
                'actor_id' => $actorId,
                'detalle' => array_filter([
                    'motivo' => $motivo,
                    'observacion' => $observacion,
                    'duracion_minutos' => $jornada->iniciada_at ? (int) $jornada->iniciada_at->diffInMinutes(now()) : null,
                ] + $detalle, fn ($v) => $v !== null),
            ]);

            Caja::where('asesor_activo_id', $user->id)->update([
                'asesor_activo_id' => null,
                'session_id' => null,
                'fecha_asignacion' => null,
                'ip_asesor' => null,
            ]);

            return $jornada;
        });
    }

    /**
     * Inserta un evento de trazabilidad. $datos admite caja_id, solicitud_id, origen, actor_id,
     * evento_relacionado_id y detalle.
     */
    public function registrar(string $tipo, int $userId, ?Jornada $jornada = null, array $datos = []): JornadaEvento
    {
        return JornadaEvento::create([
            'jornada_id' => $jornada?->id,
            'user_id' => $userId,
            'caja_id' => array_key_exists('caja_id', $datos) ? $datos['caja_id'] : $jornada?->caja_id,
            'solicitud_id' => $datos['solicitud_id'] ?? null,
            'tipo' => $tipo,
            'origen' => $datos['origen'] ?? 'sistema',
            'actor_id' => $datos['actor_id'] ?? null,
            'evento_relacionado_id' => $datos['evento_relacionado_id'] ?? null,
            'detalle' => $datos['detalle'] ?? null,
            'ocurrido_at' => now(),
        ]);
    }
}
