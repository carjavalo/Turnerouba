<?php

namespace Tests\Feature;

use App\Mail\SalidaSinPermisoMail;
use App\Mail\SinModuloMail;
use App\Models\Caja;
use App\Models\JornadaEvento;
use App\Models\SolicitudSalida;
use App\Models\User;
use App\Services\SupervisionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Control de salida solo para los asesores que marca el administrador (por defecto ninguno).
 *   DB_CONNECTION=mysql DB_DATABASE=turnero_huvuba_test php artisan test --filter=Supervision
 */
class SupervisionControlAsesoresTest extends TestCase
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
        DB::table('supervision_configuracion')->update(['modalidad' => 'permanente']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function usuario(string $usuario, string $rol = 'Asesor'): User
    {
        return User::create(['nombre_completo' => ucfirst($usuario), 'nombre_usuario' => $usuario, 'rol' => $rol,
            'password' => Hash::make('secreto123'), 'correo_electronico' => $rol === 'Administrador' ? 'jefe@example.test' : null]);
    }

    private function enServicio(User $asesor, int $modulo): void
    {
        $caja = Caja::create(['nombre' => 'Caja ' . $modulo, 'numero_caja' => $modulo, 'estado' => 'activa']);
        $this->actingAs($asesor)->post(route('asesor.procesar-seleccion-caja'), ['caja_id' => $caja->id]);
    }

    private function controlar(User $admin, array $asesores)
    {
        return $this->actingAs($admin)->putJson(route('admin.supervision.control.guardar'), ['user_ids' => array_map(fn ($a) => $a->id, $asesores)]);
    }

    public function test_por_defecto_nadie_pide_permiso_aunque_el_horario_lo_exija(): void
    {
        $asesor = $this->usuario('asesor2');
        $this->enServicio($asesor, 1);

        $this->actingAs($asesor)->getJson(route('asesor.salida.estado'))->assertOk()->assertJson(['requiere_permiso' => false]);
        $this->actingAs($asesor)->postJson(route('asesor.salida.solicitar'))->assertStatus(409);

        $this->actingAs($asesor)->post(route('logout'));
        $this->assertGuest();
        $this->assertDatabaseHas('jornadas', ['user_id' => $asesor->id, 'estado' => 'cerrada', 'motivo_cierre' => 'salida_sin_control']);
    }

    public function test_solo_el_asesor_marcado_pide_permiso(): void
    {
        $admin = $this->usuario('jefe', 'Administrador');
        $honrado = $this->usuario('asesor2');
        $vigilado = $this->usuario('asesor3');
        $this->controlar($admin, [$vigilado])->assertOk()->assertJson(['agregados' => 1, 'quitados' => 0]);

        $this->enServicio($honrado, 1);
        $this->enServicio($vigilado, 2);

        $this->actingAs($honrado)->getJson(route('asesor.salida.estado'))->assertJson(['requiere_permiso' => false]);
        $this->actingAs($vigilado)->getJson(route('asesor.salida.estado'))->assertJson(['requiere_permiso' => true]);

        $this->actingAs($vigilado)->post(route('logout'));
        $this->assertAuthenticatedAs($vigilado);
        $this->assertSame(1, JornadaEvento::where('tipo', JornadaEvento::SALIDA_BLOQUEADA)->where('user_id', $vigilado->id)->count());

        $filas = collect(app(\App\Services\SupervisionPanelService::class)->estado()['asesores'])->keyBy('id');
        $this->assertFalse($filas[$honrado->id]['controlado']);
        $this->assertTrue($filas[$vigilado->id]['controlado']);
    }

    /** Bug: un asesor bajo control entraba, no tomaba módulo y cerraba sesión sin permiso. */
    public function test_bajo_control_sin_tomar_modulo_tampoco_sale_sin_permiso(): void
    {
        $admin = $this->usuario('jefe', 'Administrador');
        $vigilado = $this->usuario('asesor3');
        $this->controlar($admin, [$vigilado])->assertOk();
        $this->post('/logout');

        // Inicia sesión de verdad: queda en servicio sin módulo
        $this->post(route('login.post'), ['usuario' => 'asesor3', 'password' => 'secreto123'])->assertRedirect(route('asesor.seleccionar-caja'));
        $this->assertAuthenticatedAs($vigilado);
        $jornada = \App\Models\Jornada::where('user_id', $vigilado->id)->where('estado', 'abierta')->sole();
        $this->assertNull($jornada->caja_id);

        $this->getJson(route('asesor.salida.estado'))->assertJson(['en_servicio' => true, 'requiere_permiso' => true]);
        $this->post(route('logout'));
        $this->assertAuthenticatedAs($vigilado);
        $this->assertSame(1, JornadaEvento::where('tipo', JornadaEvento::SALIDA_BLOQUEADA)->count());

        // Con permiso aprobado sí sale
        $this->postJson(route('asesor.salida.solicitar'), ['motivo' => 'Diligencia'])->assertOk();
        $this->actingAs($admin)->postJson(route('admin.supervision.salidas.aprobar', SolicitudSalida::sole()->id))->assertOk();
        $this->actingAs($vigilado)->post(route('logout'));
        $this->assertGuest();
        $this->assertSame('salida_autorizada', $jornada->fresh()->motivo_cierre);
    }

    public function test_bajo_control_sin_servicio_abierto_no_sale_aunque_no_haya_pasado_por_el_login(): void
    {
        $admin = $this->usuario('jefe', 'Administrador');
        $vigilado = $this->usuario('asesor3');
        $this->controlar($admin, [$vigilado])->assertOk();

        // Sesión que ya existía antes de marcarlo (sin servicio abierto): el logout también lo detiene
        $this->actingAs($vigilado)->post(route('logout'));
        $this->assertAuthenticatedAs($vigilado);
        $this->assertSame(1, \App\Models\Jornada::where('user_id', $vigilado->id)->where('estado', 'abierta')->count());
    }

    public function test_el_no_marcado_no_abre_servicio_al_entrar(): void
    {
        $this->usuario('asesor2');
        $this->post(route('login.post'), ['usuario' => 'asesor2', 'password' => 'secreto123'])->assertRedirect(route('asesor.seleccionar-caja'));
        $this->assertDatabaseCount('jornadas', 0);
        $this->post(route('logout'));
        $this->assertGuest();
    }

    public function test_el_no_marcado_se_registra_en_el_historial_pero_sin_correos(): void
    {
        $this->usuario('jefe', 'Administrador');
        $asesor = $this->usuario('asesor2');
        $this->enServicio($asesor, 1);
        $asesor->refresh()->forceFill(['last_activity' => now()])->saveQuietly();
        $this->actingAs($asesor)->post(route('asesor.salida.cierre'))->assertNoContent();

        $this->travel(25)->seconds();
        app(SupervisionService::class)->evaluar();
        $evento = JornadaEvento::where('tipo', JornadaEvento::DESCONEXION)->sole();
        $this->assertTrue($evento->detalle['pestana_cerrada']);
        $this->assertFalse($evento->detalle['salida_sin_permiso'], 'no le aplica el permiso');

        $libre = $this->usuario('asesor4');
        $libre->forceFill(['session_id' => 'sesion-libre', 'last_activity' => now()])->saveQuietly();
        app(SupervisionService::class)->evaluar();
        $this->travel(11)->minutes();
        $libre->forceFill(['last_activity' => now()])->saveQuietly();
        app(SupervisionService::class)->evaluar();
        $this->assertSame(1, JornadaEvento::where('tipo', JornadaEvento::SIN_MODULO)->where('user_id', $libre->id)->count());

        Mail::assertNotSent(SalidaSinPermisoMail::class);
        Mail::assertNotSent(SinModuloMail::class);
    }

    public function test_quitar_del_control_cancela_su_solicitud_y_queda_registrado(): void
    {
        $admin = $this->usuario('jefe', 'Administrador');
        $asesor = $this->usuario('asesor3');
        $this->controlar($admin, [$asesor])->assertOk();
        $this->enServicio($asesor, 1);
        $this->actingAs($asesor)->postJson(route('asesor.salida.solicitar'), ['motivo' => 'Almuerzo'])->assertOk();

        $this->controlar($admin, [])->assertOk()->assertJson(['agregados' => 0, 'quitados' => 1])
            ->assertJsonPath('asesores.0.controlado', false);

        $this->assertSame(SolicitudSalida::CANCELADA, SolicitudSalida::sole()->estado);
        $this->assertDatabaseCount('supervision_asesores', 0);
        $this->assertSame([JornadaEvento::CONTROL_ACTIVADO, JornadaEvento::CONTROL_DESACTIVADO],
            JornadaEvento::whereIn('tipo', [JornadaEvento::CONTROL_ACTIVADO, JornadaEvento::CONTROL_DESACTIVADO])->orderBy('id')->pluck('tipo')->all());
        $this->assertSame($admin->id, (int) JornadaEvento::where('tipo', JornadaEvento::CONTROL_DESACTIVADO)->value('actor_id'));
    }

    public function test_solo_se_pueden_marcar_asesores_y_solo_un_admin(): void
    {
        $admin = $this->usuario('jefe', 'Administrador');
        $asesor = $this->usuario('asesor3');
        $this->controlar($admin, [$asesor, $admin])->assertOk()->assertJson(['agregados' => 1]);
        $this->assertSame([$asesor->id], DB::table('supervision_asesores')->pluck('user_id')->map(fn ($i) => (int) $i)->all());

        $this->controlar($asesor, [])->assertRedirect();
        $this->assertDatabaseCount('supervision_asesores', 1);
    }
}
