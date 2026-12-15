<?php

namespace App\Services;

use App\Models\Jornada;
use App\Models\JornadaEvento;
use App\Models\SolicitudSalida;
use App\Models\Turno;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Permiso para cerrar sesión (Fase 3) y horario de control de salidas (Fase 4).
 *
 * Reglas (documentation/Modulo_supervision_jornadas.md, 10.1):
 *  - Solo el logout del asesor pide permiso, solo si el asesor está BAJO CONTROL (lo marca el administrador; por
 *    defecto nadie) y solo mientras el horario de control lo exige (franja o permanente).
 *  - El permiso es del asesor, de su servicio actual y de su módulo; se usa una vez y vence (vigencia_aprobacion).
 *  - Como mucho una solicitud viva (pendiente o aprobada) por servicio.
 *  - Nadie decide su propia solicitud. Con un turno en atención no se sale, aunque haya permiso (regla 7).
 *  - Fuera del horario el logout es directo y las solicitudes vivas se cancelan solas (D4).
 * Crear, decidir y consumir bloquea la fila del asesor (JornadaService::bloquearAsesor) para evitar carreras.
 */
class SalidaService
{
    public const MODO_DESACTIVADO = 'desactivado';
    public const MODO_FRANJA = 'franja';
    public const MODO_PERMANENTE = 'permanente';

    private const DIAS = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];

    public function __construct(private JornadaService $jornadas)
    {
    }

    // ================================================================== horario de control

    public function modalidad(): string
    {
        return (string) (DB::table('supervision_configuracion')->orderBy('id')->value('modalidad') ?? self::MODO_DESACTIVADO);
    }

    /**
     * ¿Cerrar sesión pide permiso en este momento? Con $userId, además, solo si ese asesor está bajo control. Sin él
     * responde por el horario (lo que muestra el panel).
     */
    public function exigePermiso(?CarbonInterface $momento = null, ?int $userId = null): bool
    {
        if (!JornadaService::activo()) {
            return false;
        }
        if ($userId !== null && !$this->bajoControl($userId)) {
            return false;
        }

        $modalidad = $this->modalidad();
        if ($modalidad !== self::MODO_FRANJA) {
            return $modalidad === self::MODO_PERMANENTE;
        }

        $momento = $momento ? Carbon::instance($momento)->setTimezone(config('app.timezone')) : Carbon::now();
        $dia = DB::table('supervision_horarios')->where('dia_semana', $momento->isoWeekday())->first();
        if (!$dia || !$dia->activo) {
            return false;
        }
        $hora = $momento->format('H:i:s');

        return $hora >= $dia->hora_inicio && $hora < $dia->hora_fin;
    }

    // ================================================================== asesores bajo control

    /**
     * Asesor bajo control con sesión: su servicio empieza al iniciar sesión, no al tomar un módulo. Sin esto podía
     * entrar, no tomar módulo y cerrar sesión sin permiso. Se llama al iniciar sesión, en el latido y al salir.
     */
    public function asegurarServicio(User $user): ?Jornada
    {
        if (!JornadaService::activo() || !$user->esAsesor() || !$this->bajoControl($user->id)) {
            return null;
        }

        return $this->jornadas->jornadaAbierta($user->id) ?? $this->jornadas->abrirSinCaja($user);
    }

    public function bajoControl(int $userId): bool
    {
        try {
            return DB::table('supervision_asesores')->where('user_id', $userId)->exists();
        } catch (\Throwable $e) {
            return false; // sin la tabla (migración pendiente) nadie queda bajo control
        }
    }

    /** @return list<int> */
    public function controlados(): array
    {
        try {
            return DB::table('supervision_asesores')->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Deja bajo control exactamente a estos asesores. Queda en el historial de cada uno quién lo agregó o lo quitó;
     * al quitarlo se cancelan sus solicitudes vivas (ya no necesita permiso).
     *
     * @param list<int> $ids
     * @return array{agregados: int, quitados: int}
     */
    public function definirControlados(array $ids, User $admin): array
    {
        $ids = User::whereIn('id', $ids)->where('rol', 'Asesor')->pluck('id')->map(fn ($id) => (int) $id)->all();

        return DB::transaction(function () use ($ids, $admin) {
            $actuales = DB::table('supervision_asesores')->lockForUpdate()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
            $agregar = array_values(array_diff($ids, $actuales));
            $quitar = array_values(array_diff($actuales, $ids));

            foreach ($agregar as $id) {
                DB::table('supervision_asesores')->insert(['user_id' => $id, 'agregado_por' => $admin->id, 'created_at' => now(), 'updated_at' => now()]);
                $this->jornadas->registrar(JornadaEvento::CONTROL_ACTIVADO, $id, $this->jornadas->jornadaAbierta($id),
                    ['origen' => 'admin', 'actor_id' => $admin->id]);
            }
            if ($quitar) {
                DB::table('supervision_asesores')->whereIn('user_id', $quitar)->delete();
                foreach ($quitar as $id) {
                    $this->jornadas->registrar(JornadaEvento::CONTROL_DESACTIVADO, $id, $this->jornadas->jornadaAbierta($id),
                        ['origen' => 'admin', 'actor_id' => $admin->id]);
                }
                $this->cancelarVivas(SolicitudSalida::vivas()->whereIn('user_id', $quitar)->pluck('id')->all(), 'sin_control');
            }

            return ['agregados' => count($agregar), 'quitados' => count($quitar)];
        });
    }

    /** Configuración para el panel: modalidad, los siete días y si ahora mismo se exige permiso. */
    public function horario(): array
    {
        $dias = DB::table('supervision_horarios')->orderBy('dia_semana')->get()->keyBy('dia_semana');

        return [
            'modalidad' => $this->modalidad(),
            'exige_ahora' => $this->exigePermiso(),
            'zona_horaria' => config('app.timezone'),
            'dias' => collect(self::DIAS)->map(fn ($nombre, $n) => [
                'dia' => $n,
                'nombre' => $nombre,
                'activo' => (bool) ($dias[$n]->activo ?? false),
                'inicio' => substr((string) ($dias[$n]->hora_inicio ?? '07:00:00'), 0, 5),
                'fin' => substr((string) ($dias[$n]->hora_fin ?? '17:00:00'), 0, 5),
            ])->values()->all(),
        ];
    }

    /** Guarda el horario (ya validado). Al quitar la exigencia, las solicitudes vivas se cancelan. */
    public function configurarHorario(string $modalidad, array $dias, User $admin): void
    {
        DB::transaction(function () use ($modalidad, $dias, $admin) {
            DB::table('supervision_configuracion')->updateOrInsert(['id' => 1], [
                'modalidad' => $modalidad, 'actualizado_por' => $admin->id, 'updated_at' => now(),
            ]);
            foreach ($dias as $d) {
                DB::table('supervision_horarios')->updateOrInsert(['dia_semana' => (int) $d['dia']], [
                    'activo' => (bool) $d['activo'], 'hora_inicio' => $d['inicio'] . ':00', 'hora_fin' => $d['fin'] . ':00',
                    'updated_at' => now(),
                ]);
            }
        });

        if (!$this->exigePermiso()) {
            $this->cancelarVivas(SolicitudSalida::vivas()->pluck('id')->all(), 'sin_control');
        }
    }

    // ================================================================== asesor

    /** Lo que ve el asesor al querer cerrar sesión. */
    public function estadoPara(User $user): array
    {
        if (!JornadaService::activo()) {
            return ['en_servicio' => false, 'requiere_permiso' => false, 'solicitud' => null, 'turno_en_atencion' => null];
        }
        $this->vencerAprobaciones();
        $jornada = $this->jornadas->jornadaAbierta($user->id);
        $exige = $jornada !== null && $this->exigePermiso(null, $user->id);
        $solicitud = $jornada ? $this->ultimaDe($jornada) : null;
        $turno = $this->turnoEnAtencion($user->id);

        return [
            'en_servicio' => $jornada !== null,
            'requiere_permiso' => $exige,
            'solicitud' => $exige && $solicitud ? $this->resumen($solicitud) : null,
            'turno_en_atencion' => $turno?->codigo_completo,
        ];
    }

    public function solicitar(User $user, ?string $motivo): SolicitudSalida
    {
        $solicitud = DB::transaction(function () use ($user, $motivo) {
            $this->jornadas->bloquearAsesor($user->id);
            $jornada = $this->jornadas->jornadaAbierta($user->id);
            if (!$jornada || !$this->exigePermiso(null, $user->id)) {
                throw new SalidaException('Ahora no necesitas permiso: puedes cerrar sesión directamente.', 409, 'sin_control');
            }
            $this->vencerAprobaciones();
            if (SolicitudSalida::vivas()->where('jornada_id', $jornada->id)->exists()) {
                throw new SalidaException('Ya tienes una solicitud en curso.', 409, 'duplicada');
            }

            $motivo = $motivo !== null ? trim($motivo) : null;
            $solicitud = SolicitudSalida::create([
                'jornada_id' => $jornada->id, 'user_id' => $user->id, 'caja_id' => $jornada->caja_id,
                'motivo' => $motivo !== '' ? mb_substr($motivo, 0, 200) : null, 'estado' => SolicitudSalida::PENDIENTE,
            ]);
            $this->evento(JornadaEvento::SOLICITUD_CREADA, $solicitud, 'asesor', $user->id, array_filter(['motivo' => $solicitud->motivo]));

            return $solicitud;
        });

        app(NotificadorSupervision::class)->solicitudCreada($solicitud);

        return $solicitud;
    }

    public function cancelar(User $user): void
    {
        DB::transaction(function () use ($user) {
            $this->jornadas->bloquearAsesor($user->id);
            $ids = SolicitudSalida::vivas()->where('user_id', $user->id)->lockForUpdate()->pluck('id')->all();
            $this->cancelarVivas($ids, 'asesor', $user->id);
        });
    }

    /**
     * Logout del asesor. Sin servicio abierto o sin exigencia sale directo; con exigencia necesita un permiso
     * aprobado y vigente, que se consume aquí (una sola vez). Cierra el servicio y libera el módulo.
     *
     * @return array{permitido: bool, mensaje: ?string}
     */
    public function salir(User $user): array
    {
        return DB::transaction(function () use ($user) {
            $this->jornadas->bloquearAsesor($user->id);
            $jornada = Jornada::abiertas()->where('user_id', $user->id)->lockForUpdate()->first();
            if (!$jornada && $this->exigePermiso(null, $user->id)) {
                // Bajo control y en horario, pero sin servicio abierto (nunca tomó módulo): también necesita permiso.
                $jornada = $this->jornadas->abrirSinCaja($user);
            }
            if (!$jornada) {
                return ['permitido' => true, 'mensaje' => null];
            }

            if (!$this->exigePermiso(null, $user->id)) {
                // Sin control (modo desactivado o asesor no marcado) o fuera de la franja
                $sinControl = $this->modalidad() === self::MODO_DESACTIVADO || !$this->bajoControl($user->id);
                $this->cancelarVivas(SolicitudSalida::vivas()->where('jornada_id', $jornada->id)->pluck('id')->all(), 'fuera_horario');
                $this->jornadas->cerrar($user, $sinControl ? Jornada::CIERRE_SALIDA_SIN_CONTROL : Jornada::CIERRE_FUERA_HORARIO, $user->id, null, 'asesor');

                return ['permitido' => true, 'mensaje' => null];
            }

            $this->vencerAprobaciones();
            $permiso = SolicitudSalida::where('jornada_id', $jornada->id)->where('estado', SolicitudSalida::APROBADA)
                ->lockForUpdate()->latest('id')->first();

            $bloqueo = null;
            if (!$permiso) {
                $bloqueo = 'Necesitas el permiso de un administrador para cerrar sesión.';
            } elseif ($turno = $this->turnoEnAtencion($user->id)) {
                $bloqueo = 'Termina o aplaza el turno ' . $turno->codigo_completo . ' antes de salir.';
            }
            if ($bloqueo) {
                $this->jornadas->registrar(JornadaEvento::SALIDA_BLOQUEADA, $user->id, $jornada, [
                    'origen' => 'asesor', 'actor_id' => $user->id, 'solicitud_id' => $permiso?->id, 'detalle' => ['razon' => $bloqueo],
                ]);

                return ['permitido' => false, 'mensaje' => $bloqueo];
            }

            $permiso->update(['estado' => SolicitudSalida::CONSUMIDA, 'consumida_at' => now()]);
            $this->jornadas->cerrar($user, Jornada::CIERRE_SALIDA_AUTORIZADA, $user->id, null, 'asesor', ['solicitud_id' => $permiso->id]);

            return ['permitido' => true, 'mensaje' => null];
        });
    }

    // ================================================================== administrador

    public function aprobar(int $solicitudId, User $admin, ?string $observacion, string $canal = 'panel'): SolicitudSalida
    {
        return $this->decidir($solicitudId, $admin, true, $observacion, $canal);
    }

    public function rechazar(int $solicitudId, User $admin, string $observacion, string $canal = 'panel'): SolicitudSalida
    {
        return $this->decidir($solicitudId, $admin, false, $observacion, $canal);
    }

    private function decidir(int $solicitudId, User $admin, bool $aprobar, ?string $observacion, string $canal): SolicitudSalida
    {
        $userId = SolicitudSalida::whereKey($solicitudId)->value('user_id');
        if (!$userId) {
            throw new SalidaException('La solicitud no existe.', 404, 'no_existe');
        }
        if ((int) $userId === (int) $admin->id) {
            throw new SalidaException('No puedes decidir tu propia solicitud.', 403, 'propia');
        }

        return DB::transaction(function () use ($solicitudId, $userId, $admin, $aprobar, $observacion, $canal) {
            $this->jornadas->bloquearAsesor((int) $userId);
            $s = SolicitudSalida::whereKey($solicitudId)->lockForUpdate()->first();
            if ($s->estado !== SolicitudSalida::PENDIENTE) {
                throw new SalidaException('Esta solicitud ya fue decidida o cancelada.', 409, 'decidida');
            }
            if (!Jornada::whereKey($s->jornada_id)->where('estado', Jornada::ABIERTA)->exists()) {
                $this->cancelarVivas([$s->id], 'servicio_cerrado');
                throw new SalidaException('El asesor ya no está en servicio: la solicitud se canceló.', 409, 'servicio_cerrado');
            }

            $observacion = $observacion !== null ? trim($observacion) : null;
            $s->update([
                'estado' => $aprobar ? SolicitudSalida::APROBADA : SolicitudSalida::RECHAZADA,
                'decidida_por' => $admin->id,
                'decidida_at' => now(),
                'canal_decision' => $canal,
                'observacion' => $observacion !== '' ? mb_substr((string) $observacion, 0, 500) : null,
                'aprobacion_vence_at' => $aprobar ? now()->addMinutes(app(AjustesSupervision::class)->get('vigencia_aprobacion')) : null,
            ]);
            $this->evento($aprobar ? JornadaEvento::SOLICITUD_APROBADA : JornadaEvento::SOLICITUD_RECHAZADA, $s,
                $canal === 'correo' ? 'correo' : 'admin', $admin->id, array_filter(['observacion' => $s->observacion]));

            return $s;
        });
    }

    // ================================================================== consultas del panel

    /** Última solicitud del servicio (la que ve el asesor y el panel). */
    public function ultimaDe(Jornada $jornada): ?SolicitudSalida
    {
        return SolicitudSalida::where('jornada_id', $jornada->id)->latest('id')->first();
    }

    public function resumen(SolicitudSalida $s, ?CarbonInterface $ahora = null): array
    {
        $ahora = $ahora ?? now();

        return [
            'id' => (int) $s->id,
            'estado' => $s->estado,
            'motivo' => $s->motivo,
            'creada' => $s->created_at?->toIso8601String(),
            'minutos' => $s->created_at ? intdiv(max(0, $ahora->getTimestamp() - $s->created_at->getTimestamp()), 60) : null,
            'observacion' => $s->observacion,
            'decidida_por' => $s->decisor ? trim((string) ($s->decisor->nombre_completo ?: $s->decisor->nombre_usuario)) : null,
            'vence' => $s->aprobacion_vence_at?->toIso8601String(),
        ];
    }

    /** Vence los permisos aprobados que no se usaron a tiempo. */
    public function vencerAprobaciones(): int
    {
        $vencidas = SolicitudSalida::where('estado', SolicitudSalida::APROBADA)->where('aprobacion_vence_at', '<', now())->get();
        foreach ($vencidas as $s) {
            $s->update(['estado' => SolicitudSalida::VENCIDA]);
            $this->evento(JornadaEvento::SOLICITUD_VENCIDA, $s, 'sistema', null);
        }

        return $vencidas->count();
    }

    public function turnoEnAtencion(int $userId): ?Turno
    {
        return Turno::where('estado', 'llamado')->where('asesor_id', $userId)
            ->where('created_at', '>=', today())->orderByDesc('fecha_llamado')->first();
    }

    // ================================================================== internos

    private function cancelarVivas(array $ids, string $motivo, ?int $actorId = null): void
    {
        foreach (SolicitudSalida::whereIn('id', $ids)->vivas()->get() as $s) {
            $s->update(['estado' => SolicitudSalida::CANCELADA, 'cancelada_por_motivo' => $motivo]);
            $this->evento(JornadaEvento::SOLICITUD_CANCELADA, $s, $actorId ? 'asesor' : 'sistema', $actorId, ['motivo' => $motivo]);
        }
    }

    private function evento(string $tipo, SolicitudSalida $s, string $origen, ?int $actorId, array $detalle = []): void
    {
        $this->jornadas->registrar($tipo, $s->user_id, Jornada::find($s->jornada_id), [
            'origen' => $origen, 'actor_id' => $actorId, 'solicitud_id' => $s->id, 'caja_id' => $s->caja_id,
            'detalle' => $detalle ?: null,
        ]);
    }
}
