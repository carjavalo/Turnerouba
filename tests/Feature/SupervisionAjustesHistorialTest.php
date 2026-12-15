<?php

namespace Tests\Feature;

use App\Mail\SinModuloMail;
use App\Mail\SolicitudSalidaMail;
use App\Models\Caja;
use App\Models\Jornada;
use App\Models\JornadaEvento;
use App\Models\User;
use App\Services\AjustesSupervision;
use App\Services\NotificadorSupervision;
use App\Services\SupervisionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Tiempos configurables desde el panel, «conectado sin módulo», destinatarios de correo e historial por día.
 *   DB_CONNECTION=mysql DB_DATABASE=turnero_huvuba_test php artisan test --filter=Supervision
 */
class SupervisionAjustesHistorialTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase()
    {
        $base = (string) config('database.connections.' . config('database.default') . '.database');
        if (!str_ends_with($base, '_test') && $base !== ':memory:') {
            throw new \RuntimeException("Pruebas abortadas: la base '{$base}' no es de pruebas (*_test).");
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requiere MySQL (DB_CONNECTION=mysql DB_DATABASE=turnero_huvuba_test).');
        }
        config(['supervision.activo' => true, 'supervision.correo.copia' => []]);
        Cache::flush();
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function usuario(string $usuario, string $rol = 'Asesor', ?string $correo = null): User
    {
        $u = User::create(['nombre_completo' => ucfirst($usuario), 'nombre_usuario' => $usuario, 'rol' => $rol,
            'password' => Hash::make('secreto123'), 'correo_electronico' => $correo]);
        if ($rol === 'Asesor') {
            // Estas pruebas asumen al asesor bajo control de salida (por defecto nadie lo está)
            DB::table('supervision_asesores')->insert(['user_id' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $u;
    }

    private function admin(): User
    {
        return $this->usuario('jefe', 'Administrador', 'jefe@example.test');
    }

    private function modo(string $modalidad): void
    {
        DB::table('supervision_configuracion')->update(['modalidad' => $modalidad]);
    }

    private function tiempos(array $cambios = []): array
    {
        return $cambios + ['desconexion' => 2, 'posible_abandono' => 15, 'incidencia_prolongada' => 60,
            'sin_modulo' => 10, 'gracia_cierre' => 20, 'vigencia_aprobacion' => 15];
    }

    /** Asesor con sesión iniciada, dando señales y sin módulo. */
    private function conectadoSinModulo(string $usuario = 'asesor1'): User
    {
        $u = $this->usuario($usuario);
        $u->forceFill(['session_id' => 'sesion-' . $usuario, 'last_activity' => now()])->saveQuietly();

        return $u;
    }

    private function evaluar(): void
    {
        app(SupervisionService::class)->evaluar();
    }

    // ------------------------------------------------------------------ tiempos

    public function test_el_admin_cambia_los_tiempos_y_se_aplican(): void
    {
        $this->actingAs($this->admin())
            ->putJson(route('admin.supervision.ajustes.guardar'), ['tiempos' => $this->tiempos(['desconexion' => 5, 'posible_abandono' => 30]), 'correos' => ''])
            ->assertOk()->assertJsonPath('ajustes.tiempos.desconexion', 5);

        app()->forgetScopedInstances();
        $this->assertSame(Jornada::INCIDENCIA_NINGUNA, SupervisionService::nivelPara(4));
        $this->assertSame(Jornada::INCIDENCIA_DESCONEXION, SupervisionService::nivelPara(5));
        $this->assertSame(Jornada::INCIDENCIA_DESCONEXION, SupervisionService::nivelPara(20));
        $this->assertSame(Jornada::INCIDENCIA_POSIBLE_ABANDONO, SupervisionService::nivelPara(30));
        $this->assertSame(5, app(\App\Services\SupervisionPanelService::class)->estado()['umbrales']['desconexion']);
    }

    public function test_los_tiempos_se_validan(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->putJson(route('admin.supervision.ajustes.guardar'), ['tiempos' => $this->tiempos(['desconexion' => 1])])
            ->assertStatus(422)->assertJsonValidationErrors('tiempos.desconexion');
        $this->actingAs($admin)->putJson(route('admin.supervision.ajustes.guardar'), ['tiempos' => $this->tiempos(['posible_abandono' => 2])])
            ->assertStatus(422)->assertJsonValidationErrors('tiempos.posible_abandono');
        $this->actingAs($admin)->putJson(route('admin.supervision.ajustes.guardar'), ['tiempos' => $this->tiempos(), 'correos' => 'bien@example.test, mal-correo'])
            ->assertStatus(422)->assertJsonValidationErrors('correos');

        $this->assertNull(DB::table('supervision_configuracion')->value('min_desconexion'), 'nada se guardó');
    }

    public function test_un_asesor_no_puede_cambiar_los_tiempos(): void
    {
        $this->actingAs($this->usuario('asesor1'))
            ->putJson(route('admin.supervision.ajustes.guardar'), ['tiempos' => $this->tiempos(['desconexion' => 9])])
            ->assertRedirect(); // el middleware de administrador lo saca del panel

        $this->assertNull(DB::table('supervision_configuracion')->value('min_desconexion'));
    }

    // ------------------------------------------------------------------ destinatarios

    public function test_los_correos_del_panel_reemplazan_a_los_administradores(): void
    {
        $admin = $this->admin();
        $this->assertSame(['jefe@example.test'], app(NotificadorSupervision::class)->destinatarios());

        $this->actingAs($admin)->putJson(route('admin.supervision.ajustes.guardar'),
            ['tiempos' => $this->tiempos(), 'correos' => "Pruebas@Example.test;\notro@example.test, pruebas@example.test"])->assertOk();
        app()->forgetScopedInstances();
        config(['supervision.correo.copia' => ['copia@example.test']]);

        $this->assertSame(['pruebas@example.test', 'otro@example.test', 'copia@example.test'],
            app(NotificadorSupervision::class)->destinatarios());
    }

    public function test_la_solicitud_de_salida_llega_a_los_correos_del_panel(): void
    {
        DB::table('supervision_configuracion')->update(['correos_destino' => 'pruebas@example.test']);
        $this->admin();
        $this->modo('permanente');
        $asesor = $this->usuario('asesor1');
        $caja = Caja::create(['nombre' => 'Caja 1', 'numero_caja' => 1, 'estado' => 'activa']);
        $this->actingAs($asesor)->post(route('asesor.procesar-seleccion-caja'), ['caja_id' => $caja->id]);

        $this->actingAs($asesor)->postJson(route('asesor.salida.solicitar'), ['motivo' => 'Almuerzo'])->assertOk();

        Mail::assertSent(SolicitudSalidaMail::class, fn ($m) => $m->hasTo('pruebas@example.test') && !$m->hasTo('jefe@example.test'));
    }

    // ------------------------------------------------------------------ conectado sin módulo

    public function test_conectado_sin_modulo_registra_evento_y_correo_una_vez(): void
    {
        $this->admin();
        $this->modo('permanente');
        $asesor = $this->conectadoSinModulo();

        $this->evaluar();
        $this->travel(9)->minutes();
        $asesor->forceFill(['last_activity' => now()])->saveQuietly();
        $this->evaluar();
        $this->assertSame(0, JornadaEvento::where('tipo', JornadaEvento::SIN_MODULO)->count(), 'aún no cumple los 10 min');

        $this->travel(2)->minutes();
        $asesor->forceFill(['last_activity' => now()])->saveQuietly();
        $this->evaluar();
        $evento = JornadaEvento::where('tipo', JornadaEvento::SIN_MODULO)->sole();
        $this->assertSame(11, $evento->detalle['minutos_sin_modulo']);
        Mail::assertSent(SinModuloMail::class, 1);

        $this->travel(5)->minutes();
        $asesor->forceFill(['last_activity' => now()])->saveQuietly();
        $this->evaluar();
        $this->assertSame(1, JornadaEvento::where('tipo', JornadaEvento::SIN_MODULO)->count(), 'una vez por racha');
        Mail::assertSent(SinModuloMail::class, 1);

        $fila = collect(app(\App\Services\SupervisionPanelService::class)->estado()['asesores'])->firstWhere('id', $asesor->id);
        $this->assertTrue($fila['sin_modulo']['excedido']);
    }

    public function test_tomar_un_modulo_reinicia_la_cuenta(): void
    {
        $this->modo('permanente');
        $asesor = $this->conectadoSinModulo();
        $this->evaluar();

        $this->travel(8)->minutes();
        $caja = Caja::create(['nombre' => 'Caja 1', 'numero_caja' => 1, 'estado' => 'activa', 'asesor_activo_id' => $asesor->id]);
        $asesor->forceFill(['last_activity' => now()])->saveQuietly();
        $this->evaluar();

        $caja->update(['asesor_activo_id' => null]);
        $this->travel(8)->minutes();
        $asesor->forceFill(['last_activity' => now()])->saveQuietly();
        $this->evaluar();

        $this->assertSame(0, JornadaEvento::where('tipo', JornadaEvento::SIN_MODULO)->count(), '8 min de la racha nueva, no 16');
    }

    public function test_sin_modulo_fuera_del_horario_se_registra_sin_correo(): void
    {
        $this->admin();
        $this->modo('desactivado');
        $asesor = $this->conectadoSinModulo();
        $this->evaluar();
        $this->travel(11)->minutes();
        $asesor->forceFill(['last_activity' => now()])->saveQuietly();
        $this->evaluar();

        $this->assertSame(1, JornadaEvento::where('tipo', JornadaEvento::SIN_MODULO)->count());
        Mail::assertNothingSent();
    }

    public function test_desconectado_no_cuenta_como_sin_modulo(): void
    {
        $this->modo('permanente');
        $asesor = $this->conectadoSinModulo();
        $this->evaluar();
        $this->travel(11)->minutes(); // sin señales: está desconectado, no «conectado sin módulo»
        $this->evaluar();

        $this->assertSame(0, JornadaEvento::where('tipo', JornadaEvento::SIN_MODULO)->count());
    }

    // ------------------------------------------------------------------ historial por día

    public function test_historial_de_un_dia_pasado_con_resumen_del_asesor(): void
    {
        $admin = $this->admin();
        $asesor = $this->usuario('asesor1');
        $otro = $this->usuario('asesor2');
        $caja = Caja::create(['nombre' => 'Caja 3', 'numero_caja' => 3, 'estado' => 'activa']);

        // Martes pasado: entró 7:00, se desconectó 9:00, cerró sesión con permiso 14:30
        $martes = now()->subWeek()->startOfWeek()->addDay();
        Carbon::setTestNow($martes->copy()->setTime(7, 0));
        $servicios = app(\App\Services\JornadaService::class);
        $jornada = $servicios->asegurarJornada($asesor, $caja);
        Carbon::setTestNow($martes->copy()->setTime(9, 0));
        $servicios->registrar(JornadaEvento::DESCONEXION, $asesor->id, $jornada, ['detalle' => ['salida_sin_permiso' => true]]);
        $servicios->registrar(JornadaEvento::INICIO, $otro->id, null);
        Carbon::setTestNow($martes->copy()->setTime(14, 30));
        $servicios->cerrar($asesor, Jornada::CIERRE_SALIDA_AUTORIZADA, $asesor->id, null, 'asesor');
        Carbon::setTestNow();

        $r = $this->actingAs($admin)->getJson(route('admin.supervision.eventos', ['fecha' => $martes->toDateString(), 'user_id' => $asesor->id]))
            ->assertOk()->json();

        $this->assertSame(['inicio', 'desconexion', 'cierre'], array_column($r['eventos'], 'tipo'), 'en orden del día y solo de ese asesor');
        $this->assertSame(3, $r['eventos'][0]['modulo']);
        $this->assertSame(450, $r['resumen']['minutos_en_servicio']);
        $this->assertSame('salida_autorizada', $r['resumen']['servicios'][0]['motivo_cierre']);
        $this->assertFalse($r['resumen']['sigue_en_servicio']);
        $this->assertSame(1, $r['resumen']['conteos']['salidas_sin_permiso']);

        $todos = $this->actingAs($admin)->getJson(route('admin.supervision.eventos', ['fecha' => $martes->toDateString()]))->json();
        $this->assertCount(4, $todos['eventos']);
        $this->assertNull($todos['resumen']);
        $this->assertSame([], $this->actingAs($admin)->getJson(route('admin.supervision.eventos'))->json('eventos'), 'hoy no hay nada');

        $this->actingAs($admin)->getJson(route('admin.supervision.eventos', ['fecha' => now()->addDay()->toDateString()]))
            ->assertStatus(422);
    }
}
