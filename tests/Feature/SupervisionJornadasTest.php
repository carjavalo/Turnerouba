<?php

namespace Tests\Feature;

use App\Http\Middleware\CleanExpiredBoxes;
use App\Models\Caja;
use App\Models\Jornada;
use App\Models\JornadaEvento;
use App\Models\User;
use App\Services\JornadaService;
use App\Services\SupervisionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Fase 1 del módulo de supervisión (documentation/Modulo_supervision_jornadas.md, sección 8).
 *
 * Las migraciones del proyecto usan SQL propio de MySQL: estas pruebas corren sobre una base MySQL de pruebas.
 *   DB_CONNECTION=mysql DB_DATABASE=turnero_huvuba_test php artisan test --filter=SupervisionJornadasTest
 */
class SupervisionJornadasTest extends TestCase
{
    use RefreshDatabase;

    /** RefreshDatabase borra la base: nunca contra una que no sea de pruebas. */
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

        config(['supervision.activo' => true]);
        Cache::flush();
    }

    private function asesor(string $usuario = 'asesor1'): User
    {
        return User::create([
            'nombre_completo' => 'Asesor ' . $usuario,
            'nombre_usuario' => $usuario,
            'correo_electronico' => $usuario . '@example.test',
            'rol' => 'Asesor',
            'password' => Hash::make('secreto123'),
        ]);
    }

    private function admin(): User
    {
        return User::create([
            'nombre_completo' => 'Administrador',
            'nombre_usuario' => 'admin',
            'rol' => 'Administrador',
            'password' => Hash::make('secreto123'),
        ]);
    }

    private function caja(int $numero): Caja
    {
        return Caja::create(['nombre' => 'Caja ' . $numero, 'numero_caja' => $numero, 'estado' => 'activa']);
    }

    private function tomarCaja(User $user, Caja $caja)
    {
        return $this->actingAs($user)->post(route('asesor.procesar-seleccion-caja'), ['caja_id' => $caja->id]);
    }

    private function eventos(User $user, string $tipo)
    {
        return JornadaEvento::where('user_id', $user->id)->where('tipo', $tipo)->get();
    }

    /** Sesión viva en la tabla sessions: sin ella CleanExpiredBoxes limpia al usuario antes de cada petición. */
    private function sesionViva(User $user, string $id, int $minutosSinActividad = 0): void
    {
        DB::table('sessions')->insert([
            'id' => $id, 'user_id' => $user->id, 'ip_address' => '10.0.0.1', 'user_agent' => 'test',
            'payload' => '', 'last_activity' => now()->subMinutes($minutosSinActividad)->timestamp,
        ]);
        $user->update(['session_id' => $id, 'last_activity' => now()->subMinutes($minutosSinActividad)]);
    }

    // ------------------------------------------------------------------ interruptor apagado

    public function test_con_el_modulo_apagado_no_se_crean_jornadas_y_el_logout_libera_como_antes(): void
    {
        config(['supervision.activo' => false]);
        $asesor = $this->asesor();
        $caja = $this->caja(1);

        $this->tomarCaja($asesor, $caja)->assertRedirect(route('asesor.dashboard'));
        $this->assertSame(0, Jornada::count());

        $this->post(route('logout'))->assertRedirect(route('admin.login'));
        $this->assertNull($caja->fresh()->asesor_activo_id);
        $this->assertSame(0, JornadaEvento::count());
    }

    // ------------------------------------------------------------------ apertura y unicidad

    public function test_tomar_caja_abre_una_jornada_y_cambiar_de_caja_la_reutiliza(): void
    {
        $asesor = $this->asesor();
        $c1 = $this->caja(1);
        $c2 = $this->caja(2);

        $this->tomarCaja($asesor, $c1)->assertRedirect(route('asesor.dashboard'));
        $this->tomarCaja($asesor, $c2)->assertRedirect(route('asesor.dashboard'));

        $this->assertSame(1, Jornada::where('user_id', $asesor->id)->count());
        $jornada = Jornada::where('user_id', $asesor->id)->first();
        $this->assertTrue($jornada->estaAbierta());
        $this->assertSame($c2->id, (int) $jornada->caja_id);
        $this->assertCount(1, $this->eventos($asesor, JornadaEvento::INICIO));
        $this->assertCount(1, $this->eventos($asesor, JornadaEvento::CAMBIO_CAJA));
    }

    public function test_asegurar_jornada_nunca_abre_una_segunda_y_tras_cerrar_abre_una_nueva(): void
    {
        $asesor = $this->asesor();
        $servicio = app(JornadaService::class);
        $c1 = $this->caja(1);

        $primera = $servicio->asegurarJornada($asesor, $c1);
        $this->assertSame($primera->id, $servicio->asegurarJornada($asesor, $c1)->id);
        $this->assertSame($primera->id, $servicio->asegurarJornada($asesor, $this->caja(2))->id);
        $this->assertSame(1, Jornada::abiertas()->where('user_id', $asesor->id)->count());

        $servicio->cerrar($asesor, Jornada::CIERRE_SALIDA_SIN_CONTROL);
        $nueva = $servicio->asegurarJornada($asesor, $c1);
        $this->assertNotSame($primera->id, $nueva->id);
        $this->assertSame(1, Jornada::abiertas()->where('user_id', $asesor->id)->count());
        $this->assertSame(2, Jornada::where('user_id', $asesor->id)->count());
    }

    public function test_borrar_un_usuario_con_jornadas_sigue_funcionando(): void
    {
        $asesor = $this->asesor();
        app(JornadaService::class)->asegurarJornada($asesor, $this->caja(1));

        $asesor->delete();

        $this->assertSame(0, Jornada::count());
        $this->assertSame(0, JornadaEvento::count());
    }

    // ------------------------------------------------------------------ detección

    public function test_desconexion_posible_abandono_y_reconexion_se_registran_una_vez_y_enlazados(): void
    {
        $asesor = $this->asesor();
        $caja = $this->caja(1);
        app(JornadaService::class)->asegurarJornada($asesor, $caja);
        $supervision = app(SupervisionService::class);

        $asesor->update(['last_activity' => now()->subMinutes(4)]);
        $supervision->evaluar();
        $supervision->evaluar();
        $desconexiones = $this->eventos($asesor, JornadaEvento::DESCONEXION);
        $this->assertCount(1, $desconexiones);
        $this->assertSame('desconexion', Jornada::first()->incidencia);

        $asesor->update(['last_activity' => now()->subMinutes(16)]);
        $supervision->evaluar();
        $supervision->evaluar();
        $abandonos = $this->eventos($asesor, JornadaEvento::POSIBLE_ABANDONO);
        $this->assertCount(1, $abandonos);
        $this->assertSame($desconexiones->first()->id, (int) $abandonos->first()->evento_relacionado_id);

        $asesor->update(['last_activity' => now()]);
        $supervision->registrarActividad($asesor->fresh());
        $supervision->registrarActividad($asesor->fresh());
        $reconexiones = $this->eventos($asesor, JornadaEvento::RECONEXION);
        $this->assertCount(1, $reconexiones);
        $this->assertSame($desconexiones->first()->id, (int) $reconexiones->first()->evento_relacionado_id);
        $this->assertSame('ninguna', Jornada::first()->incidencia);
        $this->assertTrue(Jornada::first()->estaAbierta());
    }

    public function test_sin_actividad_previa_salta_a_posible_abandono_registrando_ambos_eventos(): void
    {
        $asesor = $this->asesor();
        app(JornadaService::class)->asegurarJornada($asesor, $this->caja(1));
        $asesor->update(['last_activity' => now()->subMinutes(20)]);

        $this->assertSame(2, app(SupervisionService::class)->evaluar());
        $this->assertSame('posible_abandono', Jornada::first()->incidencia);
    }

    public function test_actividad_reciente_no_genera_eventos(): void
    {
        $asesor = $this->asesor();
        app(JornadaService::class)->asegurarJornada($asesor, $this->caja(1));
        $asesor->update(['last_activity' => now()->subMinutes(1)]);

        $this->assertSame(0, app(SupervisionService::class)->evaluar());
    }

    // ------------------------------------------------------------------ cajas que no se liberan

    public function test_la_limpieza_automatica_no_libera_la_caja_de_una_jornada_abierta(): void
    {
        $asesor = $this->asesor();
        $caja = $this->caja(1);
        $caja->asignarAsesor($asesor->id, 'sesion-vieja', '10.0.0.1');
        app(JornadaService::class)->asegurarJornada($asesor, $caja);
        $this->sesionViva($asesor, 'sesion-vieja', 40);

        (new CleanExpiredBoxes())->handle(request(), fn () => response('ok'));

        $this->assertSame($asesor->id, (int) $caja->fresh()->asesor_activo_id);
        $this->assertCount(1, $this->eventos($asesor, JornadaEvento::DESCONEXION));
        $this->assertCount(1, $this->eventos($asesor, JornadaEvento::POSIBLE_ABANDONO));
    }

    public function test_la_limpieza_automatica_libera_como_antes_con_el_modulo_apagado(): void
    {
        config(['supervision.activo' => false]);
        $asesor = $this->asesor();
        $caja = $this->caja(1);
        $caja->asignarAsesor($asesor->id, 'sesion-vieja', '10.0.0.1');
        $this->sesionViva($asesor, 'sesion-vieja', 40);

        (new CleanExpiredBoxes())->handle(request(), fn () => response('ok'));

        $this->assertNull($caja->fresh()->asesor_activo_id);
    }

    public function test_el_comando_de_limpieza_no_libera_la_caja_de_una_jornada_abierta(): void
    {
        $asesor = $this->asesor();
        $caja = $this->caja(1);
        $caja->asignarAsesor($asesor->id, 'sesion-vieja', '10.0.0.1');
        app(JornadaService::class)->asegurarJornada($asesor, $caja);
        $asesor->update(['session_id' => 'sesion-vieja', 'last_activity' => now()->subMinutes(30)]);

        $this->artisan('sessions:clean-expired')->assertSuccessful();

        $this->assertSame($asesor->id, (int) $caja->fresh()->asesor_activo_id);
    }

    public function test_limpiar_todas_las_sesiones_conserva_la_caja_y_lo_registra(): void
    {
        $admin = $this->admin();
        $asesor = $this->asesor();
        $caja = $this->caja(1);
        $caja->asignarAsesor($asesor->id, 'sesion-asesor', '10.0.0.1');
        app(JornadaService::class)->asegurarJornada($asesor, $caja);
        $this->sesionViva($asesor, 'sesion-asesor');

        $this->actingAs($admin)->postJson(route('admin.clean-all-sessions'))->assertOk();

        $this->assertSame($asesor->id, (int) $caja->fresh()->asesor_activo_id);
        $this->assertTrue(Jornada::first()->estaAbierta());
        $this->assertCount(1, $this->eventos($asesor, JornadaEvento::LIMPIEZA_SESION));
    }

    public function test_otro_asesor_no_puede_tomar_una_caja_reservada_por_jornada(): void
    {
        $a = $this->asesor('asesor1');
        $b = $this->asesor('asesor2');
        $caja = $this->caja(1);
        $this->tomarCaja($a, $caja);
        // A pierde la sesión: su caja queda sin sesión válida, pero la jornada sigue abierta
        $caja->update(['session_id' => null]);
        $a->update(['session_id' => null, 'last_activity' => now()->subMinutes(45)]);

        $this->tomarCaja($b, $caja)->assertSessionHasErrors('caja_ocupada');
        $this->assertSame($a->id, (int) $caja->fresh()->asesor_activo_id);
    }

    public function test_entrar_desde_otro_equipo_conserva_caja_y_jornada_y_lo_registra(): void
    {
        $asesor = $this->asesor();
        $caja = $this->caja(1);
        $caja->asignarAsesor($asesor->id, 'sesion-equipo-1', '10.0.0.1');
        app(JornadaService::class)->asegurarJornada($asesor, $caja);
        DB::table('sessions')->insert([
            'id' => 'sesion-equipo-1', 'user_id' => $asesor->id, 'ip_address' => '10.0.0.1',
            'user_agent' => 'test', 'payload' => '', 'last_activity' => now()->timestamp,
        ]);
        $asesor->update(['session_id' => 'sesion-equipo-1', 'last_activity' => now()]);

        $this->post(route('admin.login.post'), ['usuario' => 'asesor1', 'password' => 'secreto123'])
            ->assertRedirect(route('asesor.dashboard'));

        $this->assertSame($asesor->id, (int) $caja->fresh()->asesor_activo_id);
        $this->assertTrue(Jornada::first()->estaAbierta());
        $this->assertCount(1, $this->eventos($asesor, JornadaEvento::SESION_REEMPLAZADA));
        $this->assertFalse(DB::table('sessions')->where('id', 'sesion-equipo-1')->exists());
    }

    // ------------------------------------------------------------------ cierres

    public function test_cambiar_caja_deja_la_jornada_abierta_sin_caja(): void
    {
        $asesor = $this->asesor();
        $caja = $this->caja(1);
        $this->tomarCaja($asesor, $caja);

        $this->get(route('asesor.cambiar-caja'))->assertRedirect(route('asesor.seleccionar-caja'));

        $jornada = Jornada::first();
        $this->assertTrue($jornada->estaAbierta());
        $this->assertNull($jornada->caja_id);
        $this->assertNull($caja->fresh()->asesor_activo_id);
        $this->assertCount(1, $this->eventos($asesor, JornadaEvento::SALIDA_CAJA));
    }

    public function test_logout_cierra_la_jornada_sin_control_y_libera_la_caja(): void
    {
        $asesor = $this->asesor();
        $caja = $this->caja(1);
        $this->tomarCaja($asesor, $caja);

        $this->post(route('logout'))->assertRedirect(route('admin.login'));

        $jornada = Jornada::first();
        $this->assertFalse($jornada->estaAbierta());
        $this->assertSame(Jornada::CIERRE_SALIDA_SIN_CONTROL, $jornada->motivo_cierre);
        $this->assertNull($caja->fresh()->asesor_activo_id);
        $this->assertCount(1, $this->eventos($asesor, JornadaEvento::CIERRE));
    }

    public function test_limpiar_la_sesion_de_un_asesor_es_una_liberacion_administrativa_con_responsable(): void
    {
        $admin = $this->admin();
        $asesor = $this->asesor();
        $caja = $this->caja(1);
        $caja->asignarAsesor($asesor->id, 'sesion-asesor', '10.0.0.1');
        app(JornadaService::class)->asegurarJornada($asesor, $caja);
        $this->sesionViva($asesor, 'sesion-asesor');

        $this->actingAs($admin)
            ->postJson(route('admin.clean-user-session'), ['user_id' => $asesor->id, 'motivo' => 'No regresó del almuerzo'])
            ->assertOk()->assertJson(['success' => true]);

        $jornada = Jornada::first();
        $this->assertFalse($jornada->estaAbierta());
        $this->assertSame(Jornada::CIERRE_LIBERACION_ADMIN, $jornada->motivo_cierre);
        $this->assertSame($admin->id, (int) $jornada->cerrada_por);
        $this->assertSame('No regresó del almuerzo', $jornada->observacion_cierre);
        $this->assertNull($caja->fresh()->asesor_activo_id);
    }
}
