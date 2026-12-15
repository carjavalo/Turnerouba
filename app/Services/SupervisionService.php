<?php

namespace App\Services;

use App\Models\Caja;
use App\Models\Jornada;
use App\Models\JornadaEvento;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Detección de desconexiones, posibles abandonos y reconexiones de jornadas abiertas
 * (documentation/Modulo_supervision_jornadas.md, 3.2 y 3.3).
 *
 * El heartbeat es users.last_activity, que UpdateUserActivity ya guarda con las peticiones normales (no se genera
 * tráfico nuevo). Cada cambio de nivel de incidencia registra UN evento: la jornada guarda su nivel actual y la fila
 * se bloquea antes de compararlo, así dos evaluaciones simultáneas no duplican eventos.
 *
 * La ausencia de comunicación no prueba un abandono voluntario: el nivel máximo automático es "posible_abandono".
 */
class SupervisionService
{
    public function __construct(private JornadaService $jornadas)
    {
    }

    /**
     * Revisa todas las jornadas abiertas. Devuelve cuántos eventos registró.
     */
    public function evaluar(?CarbonInterface $ahora = null): int
    {
        if (!JornadaService::activo()) {
            return 0;
        }

        $ahora = $ahora ?: now();
        $eventos = 0;

        $ids = Jornada::abiertas()->pluck('id');
        foreach ($ids as $id) {
            $eventos += DB::transaction(fn () => $this->evaluarJornada($id, $ahora));
        }

        return $eventos + $this->evaluarSinModulo($ahora);
    }

    private const CLAVE_SIN_MODULO = 'supervision_sin_modulo';

    /**
     * Asesores conectados (sesión iniciada y dando señales) que no tienen módulo, desde cuándo y si ya se avisó:
     * [user_id => ['desde' => timestamp, 'avisado' => bool]]. Lo mantiene cada evaluación.
     */
    public static function sinModulo(): array
    {
        return (array) Cache::get(self::CLAVE_SIN_MODULO, []);
    }

    /**
     * Conectado sin módulo más de `sin_modulo` minutos: se asume que no está trabajando. Un evento por racha (se
     * reinicia al tomar un módulo o al desconectarse) y correo solo si el asesor está bajo control y el horario de
     * control está vigente (como D10).
     */
    private function evaluarSinModulo(CarbonInterface $ahora): int
    {
        $ajustes = app(AjustesSupervision::class);
        $limite = $ajustes->get('sin_modulo');
        $conCaja = Caja::whereNotNull('asesor_activo_id')->pluck('asesor_activo_id')->flip();
        $conectados = User::query()->habilitados()->where('rol', 'Asesor')->whereNotNull('session_id')
            ->where('last_activity', '>=', $ahora->copy()->subMinutes($ajustes->get('desconexion')))
            ->pluck('id');

        $previo = self::sinModulo();
        $actual = [];
        $registrados = 0;
        foreach ($conectados as $id) {
            if ($conCaja->has($id)) {
                continue;
            }
            $racha = $previo[$id] ?? ['desde' => $ahora->getTimestamp(), 'avisado' => false];
            $minutos = intdiv(max(0, $ahora->getTimestamp() - $racha['desde']), 60);
            if (!$racha['avisado'] && $minutos >= $limite) {
                $evento = $this->jornadas->registrar(JornadaEvento::SIN_MODULO, $id, $this->jornadas->jornadaAbierta($id), [
                    'caja_id' => null,
                    'detalle' => [
                        'minutos_sin_modulo' => $minutos,
                        'desde' => \Carbon\Carbon::createFromTimestamp($racha['desde'], config('app.timezone'))->toDateTimeString(),
                    ],
                ]);
                if (app(SalidaService::class)->exigePermiso($ahora, (int) $id)) {
                    app(NotificadorSupervision::class)->sinModulo($evento);
                }
                $racha['avisado'] = true;
                $registrados++;
            }
            $actual[$id] = $racha;
        }

        Cache::put(self::CLAVE_SIN_MODULO, $actual, now()->addDay());

        return $registrados;
    }

    /**
     * El asesor acaba de mostrar actividad (UpdateUserActivity, login): si su jornada tenía una incidencia abierta,
     * la cierra con un evento "reconexion" enlazado al evento que la abrió.
     */
    public function registrarActividad(User $user, ?CarbonInterface $ahora = null): void
    {
        if (!JornadaService::activo()) {
            return;
        }

        $ahora = $ahora ?: now();

        $hayIncidencia = Jornada::abiertas()
            ->where('user_id', $user->id)
            ->where('incidencia', '!=', Jornada::INCIDENCIA_NINGUNA)
            ->exists();
        if (!$hayIncidencia) {
            return;
        }

        DB::transaction(function () use ($user, $ahora) {
            $jornada = Jornada::abiertas()->where('user_id', $user->id)->lockForUpdate()->first();
            if ($jornada && $jornada->incidencia !== Jornada::INCIDENCIA_NINGUNA) {
                $this->reconectar($jornada, $ahora);
            }
        });
    }

    /**
     * Latido de las pantallas del asesor: guarda la actividad al instante (sin el límite de una vez por minuto de
     * UpdateUserActivity) y cierra la incidencia si la había.
     */
    public function latido(User $user, ?string $ip = null): void
    {
        $user->forceFill(['last_activity' => now()] + ($ip ? ['last_ip' => $ip] : []))->saveQuietly();
        $this->registrarActividad($user);
    }

    /** El navegador avisó que se cerró la pestaña (sendBeacon al ocultarse la página). */
    public static function avisarCierre(int $userId): void
    {
        Cache::put(self::claveCierre($userId), now()->getTimestamp(), now()->addMinutes(30));
    }

    public static function olvidarCierre(int $userId): void
    {
        Cache::forget(self::claveCierre($userId));
    }

    private static function claveCierre(int $userId): string
    {
        return 'supervision_cierre_' . $userId;
    }

    /**
     * Evalúa como mucho una vez cada 10 s, al terminar la respuesta en curso (el latido de cualquier asesor y el panel
     * lo disparan; así no hace falta cron).
     */
    public function evaluarPronto(): void
    {
        if (!JornadaService::activo() || !Cache::add('supervision_evaluar', true, 10)) {
            return;
        }
        app()->terminating(function () {
            try {
                $this->evaluar();
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * Nivel de incidencia que corresponde a $minutos sin actividad.
     */
    public static function nivelPara(?float $minutos): string
    {
        $u = app(AjustesSupervision::class)->todos()['tiempos'];
        if ($minutos === null) {
            return Jornada::INCIDENCIA_DESCONEXION;
        }
        if ($minutos >= $u['posible_abandono']) {
            return Jornada::INCIDENCIA_POSIBLE_ABANDONO;
        }
        if ($minutos >= $u['desconexion']) {
            return Jornada::INCIDENCIA_DESCONEXION;
        }

        return Jornada::INCIDENCIA_NINGUNA;
    }

    private function evaluarJornada(int $id, CarbonInterface $ahora): int
    {
        $jornada = Jornada::whereKey($id)->lockForUpdate()->first();
        if (!$jornada || !$jornada->estaAbierta()) {
            return 0;
        }

        $user = User::find($jornada->user_id);
        if (!$user) {
            return 0;
        }

        // Referencia de la última comunicación. limpiarSession() borra last_activity cuando expira la sesión: en ese
        // caso se toma el inicio de la incidencia ya registrada o, si no la hay, el momento de esta evaluación.
        $referencia = $user->last_activity ?? $jornada->incidencia_desde ?? $ahora;
        $minutos = $referencia->diffInSeconds($ahora) / 60;
        $nivel = self::nivelPara($minutos);

        // Pestaña cerrada: el navegador avisó y no volvió a dar señales en la gracia → desconexión ya, sin esperar.
        $cierre = Cache::get(self::claveCierre($jornada->user_id));
        $pestanaCerrada = $cierre !== null
            && (!$user->last_activity || $user->last_activity->getTimestamp() <= $cierre + 2)
            && $ahora->getTimestamp() - $cierre >= app(AjustesSupervision::class)->get('gracia_cierre');
        if ($pestanaCerrada && $nivel === Jornada::INCIDENCIA_NINGUNA) {
            $nivel = Jornada::INCIDENCIA_DESCONEXION;
        }

        $actual = $jornada->incidencia;
        if ($nivel === $actual) {
            return 0;
        }

        if ($nivel === Jornada::INCIDENCIA_NINGUNA) {
            $this->reconectar($jornada, $ahora);

            return 1;
        }

        // Solo se sube de nivel (desconexión → posible abandono); bajar sin volver a "ninguna" no ocurre, porque la
        // referencia de actividad solo avanza con actividad real.
        if ($actual === Jornada::INCIDENCIA_POSIBLE_ABANDONO) {
            return 0;
        }

        $registrados = 0;
        $desde = $jornada->incidencia_desde ?? $referencia;

        // D10: ¿se fue cuando cerrar sesión exigía permiso y sin un permiso aprobado? Solo eso es «salida sin
        // permiso» (y lo único que se avisará por correo en la Fase 5). Fuera del horario se registra igual, sin etiqueta.
        $salidas = app(SalidaService::class);
        $sinPermiso = $salidas->exigePermiso($referencia, (int) $jornada->user_id)
            && !\App\Models\SolicitudSalida::where('jornada_id', $jornada->id)->where('estado', \App\Models\SolicitudSalida::APROBADA)->exists();
        $origenId = $jornada->incidencia_evento_id;

        if ($actual === Jornada::INCIDENCIA_NINGUNA) {
            $evento = $this->jornadas->registrar(JornadaEvento::DESCONEXION, $jornada->user_id, $jornada, [
                'detalle' => [
                    'ultima_actividad' => $user->last_activity?->toDateTimeString(),
                    'minutos_sin_actividad' => (int) floor($minutos),
                    'salida_sin_permiso' => $sinPermiso,
                    'pestana_cerrada' => $pestanaCerrada,
                ],
            ]);
            $origenId = $evento->id;
            // Cerró la pestaña cuando se exigía permiso: aviso por correo de una vez (D10: fuera del horario no).
            if ($pestanaCerrada && $sinPermiso) {
                app(NotificadorSupervision::class)->salidaSinPermiso($evento);
            }
            $desde = $referencia;
            $registrados++;
        }

        if ($nivel === Jornada::INCIDENCIA_POSIBLE_ABANDONO) {
            $abandono = $this->jornadas->registrar(JornadaEvento::POSIBLE_ABANDONO, $jornada->user_id, $jornada, [
                'evento_relacionado_id' => $origenId,
                'detalle' => ['minutos_sin_actividad' => (int) floor($minutos), 'salida_sin_permiso' => $sinPermiso],
            ]);
            // Se fue sin aviso de cierre (apagó el equipo, se cayó la red) y no volvió: correo ahora, si no se envió ya.
            $yaAvisado = $origenId && (JornadaEvento::find($origenId)?->detalle['pestana_cerrada'] ?? false);
            if ($sinPermiso && !$yaAvisado) {
                app(NotificadorSupervision::class)->salidaSinPermiso($abandono);
            }
            $registrados++;
        }

        $jornada->update([
            'incidencia' => $nivel,
            'incidencia_desde' => $desde,
            'incidencia_evento_id' => $origenId,
        ]);

        return $registrados;
    }

    private function reconectar(Jornada $jornada, CarbonInterface $ahora): void
    {
        self::olvidarCierre($jornada->user_id);
        $this->jornadas->registrar(JornadaEvento::RECONEXION, $jornada->user_id, $jornada, [
            'evento_relacionado_id' => $jornada->incidencia_evento_id,
            'detalle' => [
                'nivel_previo' => $jornada->incidencia,
                'minutos_ausente' => $jornada->incidencia_desde ? (int) floor($jornada->incidencia_desde->diffInSeconds($ahora) / 60) : null,
            ],
        ]);

        $jornada->update([
            'incidencia' => Jornada::INCIDENCIA_NINGUNA,
            'incidencia_desde' => null,
            'incidencia_evento_id' => null,
        ]);
    }
}
