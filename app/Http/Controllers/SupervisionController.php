<?php

namespace App\Http\Controllers;

use App\Models\Jornada;
use App\Models\JornadaEvento;
use App\Services\JornadaService;
use App\Services\SupervisionPanelService;
use App\Services\SupervisionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/**
 * Panel de supervisión (Fase 2): estado en vivo de las jornadas, historial de eventos y liberación administrativa.
 * Rutas en web.php con admin.role + can:supervisar (fuera de /api, que no lleva CSRF).
 */
class SupervisionController extends Controller
{
    public function __construct(private SupervisionPanelService $panel)
    {
    }

    public function index()
    {
        return view('admin.supervision', [
            'datos' => $this->panel->estado(),
            'tipos' => self::tiposDeEvento(),
            'asesores' => self::listaAsesores(),
        ]);
    }

    /**
     * JSON para el refresco del panel. Antes evalúa incidencias (como mucho una vez cada 30 s, aunque haya varios
     * administradores mirando), así el panel no depende de la limpieza de 5 min ni de un cron.
     */
    public function estado(SupervisionService $supervision)
    {
        // Misma llave que el latido de los asesores: como mucho una evaluación cada 10 s entre todos.
        if (JornadaService::activo() && Cache::add('supervision_evaluar', true, 10)) {
            try {
                $supervision->evaluar();
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()
            ->json($this->panel->estado(), 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            ->header('Cache-Control', 'no-store');
    }

    public function eventos(Request $request)
    {
        $filtros = $request->validate([
            'user_id' => ['nullable', 'integer'],
            'tipo' => ['nullable', 'string', 'in:' . implode(',', array_keys(self::tiposDeEvento()))],
            'fecha' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'limite' => ['nullable', 'integer', 'min:1', 'max:500'],
        ], ['fecha.before_or_equal' => 'Elige hoy o un día anterior.']);

        // Con un asesor elegido se cuenta su día en orden (de la mañana a la tarde) y con resumen.
        $deAsesor = !empty($filtros['user_id']);
        if ($deAsesor) {
            $filtros['orden'] = 'asc';
        }
        $fecha = $filtros['fecha'] ?? now()->toDateString();

        return response()
            ->json([
                'fecha' => $fecha,
                'eventos' => $this->panel->eventos($filtros),
                'resumen' => $deAsesor ? $this->panel->resumenDia((int) $filtros['user_id'], $fecha) : null,
            ], 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            ->header('Cache-Control', 'no-store');
    }

    // ================================================================== asesores bajo control

    public function guardarControl(Request $request, \App\Services\SalidaService $salidas)
    {
        $datos = $request->validate(['user_ids' => ['present', 'array'], 'user_ids.*' => ['integer', 'distinct']]);
        $r = $salidas->definirControlados(array_map('intval', $datos['user_ids']), Auth::user());

        return response()->json(['success' => true, 'message' => 'Asesores bajo control actualizados.', 'asesores' => self::listaAsesores()] + $r);
    }

    /** Todos los asesores (para el historial y el control de salida), con si están bajo control. */
    private static function listaAsesores(): array
    {
        $controlados = array_flip(app(\App\Services\SalidaService::class)->controlados());

        return \App\Models\User::where('rol', 'Asesor')->orderBy('nombre_completo')
            ->get(['id', 'nombre_completo', 'nombre_usuario'])
            ->map(fn ($u) => [
                'id' => (int) $u->id,
                'nombre' => trim((string) ($u->nombre_completo ?: $u->nombre_usuario)),
                'usuario' => $u->nombre_usuario,
                'controlado' => isset($controlados[$u->id]),
            ])->values()->all();
    }

    // ================================================================== tiempos y avisos

    public function guardarAjustes(Request $request, \App\Services\AjustesSupervision $ajustes)
    {
        $reglas = $mensajes = [];
        foreach (\App\Services\AjustesSupervision::CAMPOS as $campo => [, , $min, $max, $unidad]) {
            $reglas["tiempos.$campo"] = ['required', 'integer', "between:$min,$max"];
            $mensajes["tiempos.$campo.between"] = "Usa entre $min y $max " . ($unidad === 's' ? 'segundos' : 'minutos') . '.';
        }
        $datos = $request->validate($reglas + ['correos' => ['nullable', 'string', 'max:2000']], $mensajes);

        $t = $datos['tiempos'];
        $errores = [];
        if ($t['posible_abandono'] <= $t['desconexion']) {
            $errores['tiempos.posible_abandono'] = 'El posible abandono debe ser mayor que la desconexión.';
        }
        if ($t['incidencia_prolongada'] <= $t['posible_abandono']) {
            $errores['tiempos.incidencia_prolongada'] = 'La incidencia prolongada debe ser mayor que el posible abandono.';
        }
        $texto = trim((string) ($datos['correos'] ?? ''));
        $correos = \App\Services\AjustesSupervision::correos($texto);
        $invalidos = array_filter(preg_split('/[\s,;]+/', mb_strtolower($texto), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            fn ($c) => !filter_var($c, FILTER_VALIDATE_EMAIL));
        if ($invalidos) {
            $errores['correos'] = 'Revisa estos correos: ' . implode(', ', $invalidos) . '.';
        }
        if ($errores) {
            return response()->json(['message' => reset($errores), 'errors' => array_map(fn ($m) => [$m], $errores)], 422);
        }

        $ajustes->guardar($t, $correos, Auth::user());

        return response()->json(['success' => true, 'message' => 'Tiempos y avisos guardados.', 'ajustes' => $this->panel->ajustes()]);
    }

    /**
     * Liberar módulo (regla 8): suelta el módulo del asesor y deja quién, cuándo y por qué. NO es un logout: la
     * sesión del asesor sigue abierta (si está frente al equipo, vuelve a «elegir módulo»). Cerrar sesión es solo
     * el logout del asesor.
     * «Abandono» es la única forma de declarar un abandono confirmado: el sistema nunca lo deduce solo.
     * No toca turnos (regla 12, D9): si había uno en atención, se avisa en la respuesta.
     */
    public function liberar(Request $request, Jornada $jornada, JornadaService $jornadas)
    {
        $datos = $request->validate([
            'clasificacion' => ['required', 'in:abandono,otro'],
            'motivo' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'motivo.required' => 'Escribe por qué liberas el módulo.',
            'motivo.min' => 'El motivo debe tener al menos 5 caracteres.',
        ]);

        if (!$jornada->estaAbierta()) {
            return response()->json(['success' => false, 'message' => 'Este módulo ya estaba liberado.'], 409);
        }

        $asesor = $jornada->user;
        $turnoEnAtencion = \App\Models\Turno::where('estado', 'llamado')
            ->where('asesor_id', $asesor->id)
            ->where('created_at', '>=', today())
            ->orderByDesc('fecha_llamado')
            ->first();

        $cerrada = $jornadas->cerrar(
            $asesor,
            Jornada::CIERRE_LIBERACION_ADMIN,
            Auth::id(),
            trim($datos['motivo']),
            'admin',
            ['clasificacion' => $datos['clasificacion'], 'turno_en_atencion' => $turnoEnAtencion?->codigo_completo]
        );

        if (!$cerrada) {
            return response()->json(['success' => false, 'message' => 'Este módulo ya estaba liberado.'], 409);
        }

        return response()->json([
            'success' => true,
            'message' => 'Módulo de ' . $asesor->nombre_completo . ' liberado. Su sesión sigue abierta.',
            'turno_en_atencion' => $turnoEnAtencion?->codigo_completo,
        ]);
    }

    // ================================================================== permiso de salida (Fase 3)

    public function aprobar(Request $request, int $solicitud, \App\Services\SalidaService $salidas)
    {
        $datos = $request->validate(['observacion' => ['nullable', 'string', 'max:500']]);

        return $this->decidir(fn () => $salidas->aprobar($solicitud, Auth::user(), $datos['observacion'] ?? null), 'Salida aprobada.');
    }

    public function rechazar(Request $request, int $solicitud, \App\Services\SalidaService $salidas)
    {
        $datos = $request->validate(['observacion' => ['required', 'string', 'min:3', 'max:500']], [
            'observacion.required' => 'Escribe por qué rechazas la salida: el asesor lo verá.',
            'observacion.min' => 'Escribe por qué rechazas la salida: el asesor lo verá.',
        ]);

        return $this->decidir(fn () => $salidas->rechazar($solicitud, Auth::user(), $datos['observacion']), 'Salida rechazada.');
    }

    private function decidir(callable $accion, string $mensaje)
    {
        try {
            $accion();
        } catch (\App\Services\SalidaException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->estadoHttp);
        }

        return response()->json(['success' => true, 'message' => $mensaje]);
    }

    // ================================================================== horario de control (Fase 4)

    public function horario(\App\Services\SalidaService $salidas)
    {
        return response()->json($salidas->horario())->header('Cache-Control', 'no-store');
    }

    public function guardarHorario(Request $request, \App\Services\SalidaService $salidas)
    {
        $datos = $request->validate([
            'modalidad' => ['required', 'in:desactivado,franja,permanente'],
            'dias' => ['required', 'array', 'size:7'],
            'dias.*.dia' => ['required', 'integer', 'between:1,7', 'distinct'],
            'dias.*.activo' => ['required', 'boolean'],
            'dias.*.inicio' => ['required', 'date_format:H:i'],
            'dias.*.fin' => ['required', 'date_format:H:i'],
        ]);

        $errores = [];
        foreach ($datos['dias'] as $i => $d) {
            if ($d['activo'] && $d['fin'] <= $d['inicio']) {
                $errores["dias.$i.fin"] = 'La hora de fin debe ser posterior a la de inicio.';
            }
        }
        if ($datos['modalidad'] === 'franja' && !collect($datos['dias'])->contains(fn ($d) => $d['activo'])) {
            $errores['dias'] = 'Activa al menos un día para usar la franja horaria.';
        }
        if ($errores) {
            return response()->json(['message' => reset($errores), 'errors' => array_map(fn ($m) => [$m], $errores)], 422);
        }

        $salidas->configurarHorario($datos['modalidad'], $datos['dias'], Auth::user());

        return response()->json(['success' => true, 'message' => 'Horario de control guardado.'] + $salidas->horario());
    }

    /** Tipos de evento con su texto para el panel. */
    public static function tiposDeEvento(): array
    {
        return [
            JornadaEvento::INICIO => 'Entró en servicio',
            JornadaEvento::CAMBIO_CAJA => 'Cambio de módulo',
            JornadaEvento::SALIDA_CAJA => 'Dejó el módulo',
            JornadaEvento::DESCONEXION => 'Desconexión detectada',
            JornadaEvento::POSIBLE_ABANDONO => 'Posible abandono',
            JornadaEvento::RECONEXION => 'Reconexión',
            JornadaEvento::SESION_REEMPLAZADA => 'Entró desde otro equipo',
            JornadaEvento::LIMPIEZA_SESION => 'Limpieza de sesión',
            JornadaEvento::CIERRE => 'Fin del servicio',
            JornadaEvento::SOLICITUD_CREADA => 'Pidió permiso para salir',
            JornadaEvento::SOLICITUD_APROBADA => 'Salida aprobada',
            JornadaEvento::SOLICITUD_RECHAZADA => 'Salida rechazada',
            JornadaEvento::SOLICITUD_CANCELADA => 'Solicitud cancelada',
            JornadaEvento::SOLICITUD_VENCIDA => 'Permiso vencido sin usar',
            JornadaEvento::SALIDA_BLOQUEADA => 'Intentó salir sin permiso',
            JornadaEvento::SIN_MODULO => 'Conectado sin módulo',
            JornadaEvento::CONTROL_ACTIVADO => 'Quedó bajo control de salida',
            JornadaEvento::CONTROL_DESACTIVADO => 'Salió del control de salida',
        ];
    }
}
