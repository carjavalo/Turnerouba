<?php

namespace App\Http\Controllers;

use App\Services\SalidaException;
use App\Services\JornadaService;
use App\Services\SalidaService;
use App\Services\SupervisionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Permiso para cerrar sesión, lado del asesor (Fase 3). El logout sigue siendo POST /logout: allí se exige y se
 * consume el permiso (AuthController::logout + SalidaService::salir).
 */
class SalidaController extends Controller
{
    public function __construct(private SalidaService $salidas)
    {
    }

    /**
     * Estado para el banner: si hace falta permiso, la solicitud actual y si hay un turno en atención. Es también el
     * latido de las pantallas del asesor (cada 15 s): marca la actividad al instante y dispara la evaluación.
     */
    public function estado(Request $request, SupervisionService $supervision)
    {
        $user = Auth::user();
        // Una sesión vieja (otro equipo) la expulsa UpdateUserActivity en esta misma petición.
        if (JornadaService::activo()) {
            try {
                $this->salidas->asegurarServicio($user);
                $supervision->latido($user, $request->ip());
                $supervision->evaluarPronto();
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->json($this->salidas->estadoPara($user))->header('Cache-Control', 'no-store');
    }

    /** sendBeacon al cerrar u ocultar definitivamente la pestaña (no espera respuesta). */
    public function cierre()
    {
        if (JornadaService::activo()) {
            SupervisionService::avisarCierre(Auth::id());
        }

        return response()->noContent();
    }

    public function solicitar(Request $request)
    {
        $datos = $request->validate(['motivo' => ['nullable', 'string', 'max:200']]);

        try {
            $this->salidas->solicitar(Auth::user(), $datos['motivo'] ?? null);
        } catch (SalidaException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'clave' => $e->clave], $e->estadoHttp);
        }

        return response()->json(['success' => true] + $this->salidas->estadoPara(Auth::user()));
    }

    public function cancelar()
    {
        $this->salidas->cancelar(Auth::user());

        return response()->json(['success' => true] + $this->salidas->estadoPara(Auth::user()));
    }
}
