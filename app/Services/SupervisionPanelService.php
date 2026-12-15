<?php

namespace App\Services;

use App\Models\Caja;
use App\Models\Jornada;
use App\Models\JornadaEvento;
use App\Models\Turno;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Datos del panel de supervisión (Fase 2): una fila por asesor con cada dimensión de estado por separado
 * (documentation/Modulo_supervision_jornadas.md, 1.1). Ninguna dimensión se deduce de otra: un asesor puede tener
 * la sesión viva y estar desconectado, o tener jornada abierta sin sesión.
 *
 * Solo lee. Las consultas no crecen con el número de asesores (7 como mucho).
 */
class SupervisionPanelService
{
    /** Eventos que lista el panel debajo de la tabla. */
    private const EVENTOS_RECIENTES = 25;

    public function estado(?CarbonInterface $ahora = null): array
    {
        $ahora = $ahora ? Carbon::instance($ahora) : Carbon::now();
        $umbrales = app(AjustesSupervision::class)->todos()['tiempos'];

        // Con el módulo apagado no hay jornadas que leer (y sus tablas pueden no existir aún): el panel muestra
        // sesión, conexión, módulo y atención, que no dependen del módulo.
        $activo = JornadaService::activo();
        $jornadas = $activo ? Jornada::abiertas()->get()->keyBy('user_id') : collect();

        // Asesores que importan: con jornada abierta, con sesión iniciada o con un módulo ocupado.
        $idsConCaja = Caja::whereNotNull('asesor_activo_id')->pluck('asesor_activo_id');
        $ids = $jornadas->keys()
            ->merge(User::where('rol', 'Asesor')->whereNotNull('session_id')->pluck('id'))
            ->merge($idsConCaja)
            ->unique()->values();

        $usuarios = $ids->isEmpty() ? collect() : User::whereIn('id', $ids)->where('rol', 'Asesor')->get()->keyBy('id');
        $sesionesVivas = $usuarios->isEmpty() ? collect() : DB::table('sessions')
            ->whereIn('id', $usuarios->pluck('session_id')->filter()->values())
            ->pluck('id')->flip();
        $cajaDe = Caja::whereIn('asesor_activo_id', $usuarios->keys())->get()->keyBy('asesor_activo_id');
        $cajasPorId = Caja::whereIn('id', $jornadas->pluck('caja_id')->filter()->values())->get()->keyBy('id');
        $sinModulo = SupervisionService::sinModulo();
        $controlados = array_flip(app(SalidaService::class)->controlados());

        // Atención en curso: el turno 'llamado' de hoy más reciente de cada asesor (misma regla del Inicio).
        $llamados = $usuarios->isEmpty() ? collect() : Turno::query()
            ->where('estado', 'llamado')
            ->whereIn('asesor_id', $usuarios->keys())
            ->where('created_at', '>=', $ahora->copy()->startOfDay())
            ->orderByDesc('fecha_llamado')
            ->get()
            ->unique('asesor_id')
            ->keyBy('asesor_id');

        // Fase 3: la última solicitud de salida de cada servicio abierto (pendiente, aprobada, rechazada…).
        $salidas = app(SalidaService::class);
        $solicitudes = collect();
        if ($activo && $jornadas->isNotEmpty()) {
            $salidas->vencerAprobaciones();
            $solicitudes = \App\Models\SolicitudSalida::with('decisor:id,nombre_completo,nombre_usuario')
                ->whereIn('jornada_id', $jornadas->pluck('id'))->orderBy('id')->get()->keyBy('jornada_id');
        }

        $filas = [];
        foreach ($usuarios as $u) {
            $jornada = $jornadas->get($u->id);
            $caja = $cajaDe->get($u->id);
            $turno = $llamados->get($u->id);
            $minSinActividad = $u->last_activity ? $this->minutos($u->last_activity, $ahora) : null;
            $conectado = $minSinActividad !== null && $minSinActividad < (int) $umbrales['desconexion'];

            $incidencia = null;
            if ($jornada && $jornada->incidencia !== Jornada::INCIDENCIA_NINGUNA) {
                $min = $jornada->incidencia_desde ? $this->minutos($jornada->incidencia_desde, $ahora) : null;
                $incidencia = [
                    'nivel' => $jornada->incidencia,
                    'desde' => $jornada->incidencia_desde?->toIso8601String(),
                    'minutos' => $min,
                    'prolongada' => $min !== null && $min >= (int) $umbrales['incidencia_prolongada'],
                ];
            }

            $cajaJornada = $jornada && $jornada->caja_id ? $cajasPorId->get($jornada->caja_id) : null;

            $filas[] = [
                'id' => (int) $u->id,
                'nombre' => trim((string) ($u->nombre_completo ?: $u->nombre_usuario)) ?: 'Asesor #' . $u->id,
                'usuario' => $u->nombre_usuario,
                'controlado' => isset($controlados[$u->id]),
                'autenticado' => $u->session_id !== null && $sesionesVivas->has($u->session_id),
                'conexion' => [
                    'conectado' => $conectado,
                    'minutos_sin_actividad' => $minSinActividad,
                    'ultima' => $u->last_activity?->toIso8601String(),
                ],
                'jornada' => $jornada ? [
                    'id' => (int) $jornada->id,
                    'iniciada' => $jornada->iniciada_at?->toIso8601String(),
                    'minutos' => $jornada->iniciada_at ? $this->minutos($jornada->iniciada_at, $ahora) : null,
                    'caja' => $cajaJornada ? (int) $cajaJornada->numero_caja : null,
                ] : null,
                'caja' => $caja ? ['id' => (int) $caja->id, 'numero' => (int) $caja->numero_caja, 'nombre' => $caja->nombre] : null,
                // Conectado sin módulo: desde cuándo y si ya pasó el tiempo permitido (evento + correo)
                'sin_modulo' => !$caja && $conectado && isset($sinModulo[$u->id]) ? [
                    'minutos' => intdiv(max(0, $ahora->getTimestamp() - $sinModulo[$u->id]['desde']), 60),
                    'excedido' => (bool) $sinModulo[$u->id]['avisado'],
                ] : null,
                'atencion' => $turno ? [
                    'codigo' => $turno->codigo_completo,
                    'minutos' => $turno->fecha_llamado ? $this->minutos($turno->fecha_llamado, $ahora) : null,
                ] : null,
                'operativo' => $u->estado_asesor === 'descanso' ? 'descanso'
                    : (method_exists($u, 'estaEnCanalNoPresencial') && $u->estaEnCanalNoPresencial() ? 'canal' : 'disponible'),
                'incidencia' => $incidencia,
                'solicitud' => $jornada && $solicitudes->has($jornada->id) ? $salidas->resumen($solicitudes->get($jornada->id), $ahora) : null,
            ];
        }

        // Primero lo que pide atención: solicitud pendiente, posible abandono, desconexión; luego módulo y nombre.
        $peso = fn ($f) => ($f['solicitud']['estado'] ?? null) === 'pendiente' ? 0 : match ($f['incidencia']['nivel'] ?? null) {
            Jornada::INCIDENCIA_POSIBLE_ABANDONO => 1,
            Jornada::INCIDENCIA_DESCONEXION => 2,
            default => 3,
        };
        usort($filas, fn ($a, $b) => [$peso($a), $a['caja'] === null, $a['caja']['numero'] ?? 0, $a['nombre']]
                                    <=> [$peso($b), $b['caja'] === null, $b['caja']['numero'] ?? 0, $b['nombre']]);

        $cuenta = fn (callable $f) => count(array_filter($filas, $f));

        return [
            'generado' => $ahora->toIso8601String(),
            'activo' => $activo,
            'umbrales' => $umbrales,
            'ajustes' => $this->ajustes(),
            'resumen' => [
                'jornadas_abiertas' => $cuenta(fn ($f) => $f['jornada'] !== null),
                'conectados' => $cuenta(fn ($f) => $f['conexion']['conectado']),
                'atendiendo' => $cuenta(fn ($f) => $f['atencion'] !== null),
                'desconexiones' => $cuenta(fn ($f) => ($f['incidencia']['nivel'] ?? null) === Jornada::INCIDENCIA_DESCONEXION),
                'posibles_abandonos' => $cuenta(fn ($f) => ($f['incidencia']['nivel'] ?? null) === Jornada::INCIDENCIA_POSIBLE_ABANDONO),
                'solicitudes_pendientes' => $cuenta(fn ($f) => ($f['solicitud']['estado'] ?? null) === 'pendiente'),
                'sin_modulo' => $cuenta(fn ($f) => $f['sin_modulo'] !== null),
            ],
            'control' => $activo ? $salidas->horario() + ['controlados' => count($controlados)] : null,
            'asesores' => $filas,
            'eventos' => $activo ? $this->eventos(['limite' => self::EVENTOS_RECIENTES], $ahora) : [],
        ];
    }

    /** Tiempos y destinatarios para el modal «Tiempos y avisos». */
    public function ajustes(): array
    {
        $a = app(AjustesSupervision::class)->todos();

        return [
            'tiempos' => $a['tiempos'],
            'por_defecto' => $a['por_defecto'],
            'limites' => array_map(fn ($c) => ['min' => $c[2], 'max' => $c[3], 'unidad' => $c[4]], AjustesSupervision::CAMPOS),
            'correos' => implode(', ', $a['correos_destino']),
            'destinatarios' => app(NotificadorSupervision::class)->destinatarios(),
        ];
    }

    /**
     * Resumen del día de un asesor para el historial: cuándo entró y salió, tiempo en servicio, cómo terminó cada
     * servicio y cuántas incidencias tuvo.
     */
    public function resumenDia(int $userId, string $fecha, ?CarbonInterface $ahora = null): array
    {
        $ahora = $ahora ? Carbon::instance($ahora) : Carbon::now();
        $inicio = Carbon::parse($fecha)->startOfDay();
        $fin = $inicio->copy()->endOfDay();
        $tope = $fin->lessThan($ahora) ? $fin : $ahora;

        $jornadas = Jornada::where('user_id', $userId)
            ->where('iniciada_at', '<=', $fin)
            ->where(fn ($q) => $q->whereNull('cerrada_at')->orWhere('cerrada_at', '>=', $inicio))
            ->orderBy('iniciada_at')
            ->with('cerradaPor:id,nombre_completo,nombre_usuario')
            ->get();

        $minutos = 0;
        $servicios = [];
        foreach ($jornadas as $j) {
            $desde = $j->iniciada_at->greaterThan($inicio) ? $j->iniciada_at : $inicio;
            $hasta = $j->cerrada_at && $j->cerrada_at->lessThan($tope) ? $j->cerrada_at : $tope;
            $minutos += intdiv(max(0, $hasta->getTimestamp() - $desde->getTimestamp()), 60);
            $servicios[] = [
                'inicio' => $j->iniciada_at->toIso8601String(),
                'fin' => $j->cerrada_at?->toIso8601String(),
                'abierto' => $j->estaAbierta(),
                'motivo_cierre' => $j->motivo_cierre,
                'cerrado_por' => $j->cerradaPor && $j->cerrada_por !== $j->user_id
                    ? trim((string) ($j->cerradaPor->nombre_completo ?: $j->cerradaPor->nombre_usuario)) : null,
                'observacion' => $j->observacion_cierre,
            ];
        }

        $tipos = JornadaEvento::where('user_id', $userId)->whereBetween('ocurrido_at', [$inicio, $fin])
            ->get(['tipo', 'detalle']);
        $n = fn (string $tipo) => $tipos->where('tipo', $tipo)->count();

        $u = User::find($userId);

        return [
            'asesor' => $u ? trim((string) ($u->nombre_completo ?: $u->nombre_usuario)) : null,
            'primera_entrada' => $servicios[0]['inicio'] ?? null,
            'ultima_salida' => $servicios && !end($servicios)['abierto'] ? end($servicios)['fin'] : null,
            'sigue_en_servicio' => $servicios && end($servicios)['abierto'],
            'minutos_en_servicio' => $minutos,
            'servicios' => $servicios,
            'conteos' => [
                'desconexiones' => $n(JornadaEvento::DESCONEXION),
                'posibles_abandonos' => $n(JornadaEvento::POSIBLE_ABANDONO),
                'salidas_sin_permiso' => $tipos->where('tipo', JornadaEvento::DESCONEXION)->filter(fn ($e) => $e->detalle['salida_sin_permiso'] ?? false)->count(),
                'solicitudes' => $n(JornadaEvento::SOLICITUD_CREADA),
                'aprobadas' => $n(JornadaEvento::SOLICITUD_APROBADA),
                'rechazadas' => $n(JornadaEvento::SOLICITUD_RECHAZADA),
                'sin_modulo' => $n(JornadaEvento::SIN_MODULO),
            ],
        ];
    }

    /**
     * Historial de eventos de un día, el más reciente primero (orden=asc: en orden del día). Filtros: user_id, tipo,
     * fecha (Y-m-d), orden, limite (≤ 500).
     */
    public function eventos(array $filtros = [], ?CarbonInterface $ahora = null): array
    {
        $ahora = $ahora ? Carbon::instance($ahora) : Carbon::now();
        $fecha = isset($filtros['fecha']) ? Carbon::parse($filtros['fecha'])->startOfDay() : $ahora->copy()->startOfDay();

        return JornadaEvento::query()
            ->with(['user:id,nombre_completo,nombre_usuario', 'actor:id,nombre_completo,nombre_usuario', 'caja:id,numero_caja'])
            ->whereBetween('ocurrido_at', [$fecha, $fecha->copy()->endOfDay()])
            ->when($filtros['user_id'] ?? null, fn ($q, $id) => $q->where('user_id', $id))
            ->when($filtros['tipo'] ?? null, fn ($q, $tipo) => $q->where('tipo', $tipo))
            ->orderBy('ocurrido_at', ($filtros['orden'] ?? 'desc') === 'asc' ? 'asc' : 'desc')
            ->orderBy('id', ($filtros['orden'] ?? 'desc') === 'asc' ? 'asc' : 'desc')
            ->limit(min(500, max(1, (int) ($filtros['limite'] ?? 50))))
            ->get()
            ->map(fn (JornadaEvento $e) => [
                'id' => (int) $e->id,
                'tipo' => $e->tipo,
                'origen' => $e->origen,
                'ocurrido' => $e->ocurrido_at?->toIso8601String(),
                'asesor' => $e->user ? (trim((string) ($e->user->nombre_completo ?: $e->user->nombre_usuario))) : null,
                'actor' => $e->actor && $e->actor_id !== $e->user_id
                    ? trim((string) ($e->actor->nombre_completo ?: $e->actor->nombre_usuario)) : null,
                'user_id' => (int) $e->user_id,
                'modulo' => $e->caja ? (int) $e->caja->numero_caja : null,
                'relacionado_id' => $e->evento_relacionado_id ? (int) $e->evento_relacionado_id : null,
                'detalle' => $e->detalle ?? [],
            ])
            ->all();
    }

    /** Minutos enteros transcurridos (nunca negativos). */
    private function minutos(CarbonInterface $desde, CarbonInterface $ahora): int
    {
        return intdiv(max(0, $ahora->getTimestamp() - $desde->getTimestamp()), 60);
    }
}
