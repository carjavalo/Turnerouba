<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\Jornada;
use App\Models\JornadaEvento;
use App\Models\Servicio;
use App\Models\SolicitudSalida;
use App\Models\Turno;
use App\Models\User;
use App\Services\SalidaService;
use App\Services\SupervisionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Fase 3 (permiso para cerrar sesión) y horario de control. MySQL de pruebas:
 *   DB_CONNECTION=mysql DB_DATABASE=turnero_huvuba_test php artisan test --filter=Supervision
 */
class SupervisionSalidasTest extends TestCase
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
        config(['supervision.activo' => true]);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------------ ayudas

    private function usuario(string $usuario, string $rol = 'Asesor'): User
    {
        $u = User::create(['nombre_completo' => ucfirst($usuario), 'nombre_usuario' => $usuario, 'rol' => $rol, 'password' => Hash::make('secreto123')]);
        if ($rol === 'Asesor') {
            // Estas pruebas asumen al asesor bajo control de salida (por defecto nadie lo está)
            DB::table('supervision_asesores')->insert(['user_id' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $u;
    }

    private function modo(string $modalidad): void
    {
        DB::table('supervision_configuracion')->update(['modalidad' => $modalidad]);
    }

    /** Asesor con un módulo tomado por la pantalla real (abre su servicio). */
    private function enServicio(string $usuario = 'asesor1', int $modulo = 1): array
    {
        $asesor = $this->usuario($usuario);
        $caja = Caja::create(['nombre' => 'Caja ' . $modulo, 'numero_caja' => $modulo, 'estado' => 'activa']);
        $this->actingAs($asesor)->post(route('asesor.procesar-seleccion-caja'), ['caja_id' => $caja->id])->assertRedirect(route('asesor.dashboard'));

        return [$asesor, $caja];
    }

    private function pedir(User $asesor, ?string $motivo = 'Almuerzo')
    {
        return $this->actingAs($asesor)->postJson(route('asesor.salida.solicitar'), ['motivo' => $motivo]);
    }

    private function aprobar(User $admin, int $id)
    {
        return $this->actingAs($admin)->postJson(route('admin.supervision.salidas.aprobar', $id));
    }

    private function logout(User $asesor)
    {
        return $this->actingAs($asesor)->post(route('logout'));
    }

    private function turnoEnAtencion(User $asesor, Caja $caja): Turno
    {
        $servicio = Servicio::firstOrCreate(['codigo' => 'CT'], ['nombre' => 'CITAS TEST', 'estado' => 'activo', 'nivel' => 'servicio', 'orden' => 1]);

        return Turno::forceCreate(['codigo' => 'CT', 'numero' => 5, 'servicio_id' => $servicio->id, 'caja_id' => $caja->id, 'asesor_id' => $asesor->id,
            'estado' => 'llamado', 'prioridad' => 1, 'fecha_creacion' => now(), 'fecha_llamado' => now()]);
    }

    // ------------------------------------------------------------------ modos

    public function test_desactivado_es_el_modo_de_base_y_el_logout_es_directo(): void
    {
        [$asesor, $caja] = $this->enServicio();

        $this->assertSame('desactivado', app(SalidaService::class)->modalidad());
        $this->actingAs($asesor)->getJson(route('asesor.salida.estado'))->assertJson(['requiere_permiso' => false]);
        $this->logout($asesor)->assertRedirect(route('admin.login'));

        $this->assertSame(Jornada::CIERRE_SALIDA_SIN_CONTROL, Jornada::first()->motivo_cierre);
        $this->assertNull($caja->fresh()->asesor_activo_id);
    }

    public function test_permanente_sin_permiso_no_deja_cerrar_sesion(): void
    {
        $this->modo('permanente');
        [$asesor, $caja] = $this->enServicio();

        $this->logout($asesor)->assertRedirect(route('asesor.seleccionar-caja'))->assertSessionHasErrors('salida');
        $this->actingAs($asesor)->postJson(route('logout'))->assertStatus(409);

        $this->assertTrue(Jornada::first()->estaAbierta());
        $this->assertSame($asesor->id, (int) $caja->fresh()->asesor_activo_id);
        $this->assertSame(2, JornadaEvento::where('tipo', JornadaEvento::SALIDA_BLOQUEADA)->count());
    }

    // ------------------------------------------------------------------ flujo completo

    public function test_pedir_aprobar_y_salir_consume_el_permiso_una_vez(): void
    {
        $this->modo('permanente');
        $admin = $this->usuario('admin', 'Administrador');
        [$asesor, $caja] = $this->enServicio();

        $this->pedir($asesor, 'Fin de mi turno')->assertOk()->assertJsonPath('solicitud.estado', 'pendiente');
        $s = SolicitudSalida::firstOrFail();
        $this->assertSame('Fin de mi turno', $s->motivo);
        $this->assertSame($caja->id, (int) $s->caja_id);

        // El panel la muestra como pendiente
        $estado = $this->actingAs($admin)->getJson(route('admin.supervision.estado'))->json();
        $this->assertSame(1, $estado['resumen']['solicitudes_pendientes']);
        $this->assertTrue($estado['control']['exige_ahora']);

        $this->aprobar($admin, $s->id)->assertOk();
        $this->actingAs($asesor)->getJson(route('asesor.salida.estado'))->assertJsonPath('solicitud.estado', 'aprobada');

        $this->logout($asesor)->assertRedirect(route('admin.login'));
        $s->refresh();
        $this->assertSame(SolicitudSalida::CONSUMIDA, $s->estado);
        $this->assertNotNull($s->consumida_at);
        $jornada = Jornada::first();
        $this->assertSame(Jornada::CIERRE_SALIDA_AUTORIZADA, $jornada->motivo_cierre);
        $this->assertNull($caja->fresh()->asesor_activo_id);

        // Un permiso consumido no sirve para otro servicio: vuelve a tomar módulo y ya necesita uno nuevo.
        $this->actingAs($asesor)->post(route('asesor.procesar-seleccion-caja'), ['caja_id' => $caja->id]);
        $this->logout($asesor)->assertSessionHasErrors('salida');
    }

    public function test_no_hay_dos_solicitudes_vivas_por_servicio(): void
    {
        $this->modo('permanente');
        [$asesor] = $this->enServicio();

        $this->pedir($asesor)->assertOk();
        $this->pedir($asesor)->assertStatus(409)->assertJsonPath('clave', 'duplicada');
        $this->assertSame(1, SolicitudSalida::count());

        // Retirarla permite pedir otra
        $this->actingAs($asesor)->deleteJson(route('asesor.salida.cancelar'))->assertOk();
        $this->pedir($asesor)->assertOk();
        $this->assertSame(1, SolicitudSalida::vivas()->count());
    }

    public function test_con_turno_en_atencion_no_sale_aunque_tenga_permiso(): void
    {
        $this->modo('permanente');
        $admin = $this->usuario('admin', 'Administrador');
        [$asesor, $caja] = $this->enServicio();
        $this->pedir($asesor)->assertOk();
        $this->aprobar($admin, SolicitudSalida::first()->id)->assertOk();
        $turno = $this->turnoEnAtencion($asesor, $caja);

        $this->logout($asesor)->assertSessionHasErrors('salida');
        $this->assertSame(SolicitudSalida::APROBADA, SolicitudSalida::first()->estado, 'el permiso sigue vigente');
        $this->assertTrue(Jornada::first()->estaAbierta());

        // Terminado el turno, sale con el mismo permiso
        $turno->update(['estado' => 'atendido']);
        $this->logout($asesor)->assertRedirect(route('admin.login'));
    }

    public function test_rechazo_con_observacion_y_se_puede_pedir_de_nuevo(): void
    {
        $this->modo('permanente');
        $admin = $this->usuario('admin', 'Administrador');
        [$asesor] = $this->enServicio();
        $this->pedir($asesor)->assertOk();
        $id = SolicitudSalida::first()->id;

        $this->actingAs($admin)->postJson(route('admin.supervision.salidas.rechazar', $id), ['observacion' => ''])->assertStatus(422);
        $this->actingAs($admin)->postJson(route('admin.supervision.salidas.rechazar', $id), ['observacion' => 'Espera tu reemplazo'])->assertOk();

        $this->actingAs($asesor)->getJson(route('asesor.salida.estado'))
            ->assertJsonPath('solicitud.estado', 'rechazada')->assertJsonPath('solicitud.observacion', 'Espera tu reemplazo');
        $this->logout($asesor)->assertSessionHasErrors('salida');
        $this->pedir($asesor)->assertOk();
    }

    public function test_una_solicitud_se_decide_una_sola_vez(): void
    {
        $this->modo('permanente');
        $admin = $this->usuario('admin', 'Administrador');
        $otro = $this->usuario('admin2', 'Administrador');
        [$asesor] = $this->enServicio();
        $this->pedir($asesor)->assertOk();
        $id = SolicitudSalida::first()->id;

        $this->aprobar($admin, $id)->assertOk();
        $this->aprobar($otro, $id)->assertStatus(409);
        $this->actingAs($otro)->postJson(route('admin.supervision.salidas.rechazar', $id), ['observacion' => 'No puede salir aún'])->assertStatus(409);
        $this->assertSame(1, JornadaEvento::where('tipo', JornadaEvento::SOLICITUD_APROBADA)->count());
    }

    public function test_nadie_decide_su_propia_solicitud(): void
    {
        $admin = $this->usuario('admin', 'Administrador');
        $jornada = Jornada::create(['user_id' => $admin->id, 'estado' => 'abierta', 'iniciada_at' => now()]);
        $s = SolicitudSalida::create(['jornada_id' => $jornada->id, 'user_id' => $admin->id, 'estado' => 'pendiente']);

        $this->expectException(\App\Services\SalidaException::class);
        app(SalidaService::class)->aprobar($s->id, $admin, null);
    }

    public function test_el_permiso_vence_si_no_se_usa(): void
    {
        $this->modo('permanente');
        $admin = $this->usuario('admin', 'Administrador');
        [$asesor] = $this->enServicio();
        $this->pedir($asesor)->assertOk();
        $this->aprobar($admin, SolicitudSalida::first()->id)->assertOk();

        $this->travel(16)->minutes();

        $this->actingAs($asesor)->getJson(route('asesor.salida.estado'))->assertJsonPath('solicitud.estado', 'vencida');
        $this->logout($asesor)->assertSessionHasErrors('salida');
        $this->assertSame(1, JornadaEvento::where('tipo', JornadaEvento::SOLICITUD_VENCIDA)->count());
    }

    // ------------------------------------------------------------------ franja horaria

    public function test_franja_a_las_5_05_sale_sin_permiso_y_se_cancela_lo_pendiente(): void
    {
        $this->modo('franja'); // lunes a viernes 07:00–17:00 (valores de la migración)
        $this->travelTo(Carbon::parse('2026-12-14 16:30:00')); // lunes
        [$asesor] = $this->enServicio();
        $this->actingAs($asesor)->getJson(route('asesor.salida.estado'))->assertJson(['requiere_permiso' => true]);
        $this->pedir($asesor)->assertOk();

        $this->travelTo(Carbon::parse('2026-12-14 17:05:00'));
        $this->actingAs($asesor)->getJson(route('asesor.salida.estado'))->assertJson(['requiere_permiso' => false]);
        $this->logout($asesor)->assertRedirect(route('admin.login'));

        $this->assertSame(Jornada::CIERRE_FUERA_HORARIO, Jornada::first()->motivo_cierre);
        $s = SolicitudSalida::first();
        $this->assertSame(SolicitudSalida::CANCELADA, $s->estado);
        $this->assertSame('fuera_horario', $s->cancelada_por_motivo);
    }

    public function test_franja_respeta_los_dias_inactivos(): void
    {
        $this->modo('franja');
        $salidas = app(SalidaService::class);

        $this->assertTrue($salidas->exigePermiso(Carbon::parse('2026-12-15 10:00:00')));   // martes
        $this->assertFalse($salidas->exigePermiso(Carbon::parse('2026-12-15 06:59:00')));  // antes de la franja
        $this->assertFalse($salidas->exigePermiso(Carbon::parse('2026-12-19 10:00:00')));  // sábado
    }

    public function test_guardar_horario_valida_y_al_desactivar_cancela_lo_vivo(): void
    {
        $admin = $this->usuario('admin', 'Administrador');
        $dias = fn ($activo, $inicio = '08:00', $fin = '16:00') => collect(range(1, 7))
            ->map(fn ($d) => ['dia' => $d, 'activo' => $activo && $d <= 5, 'inicio' => $inicio, 'fin' => $fin])->all();
        $url = route('admin.supervision.horario.guardar');

        $this->actingAs($admin)->putJson($url, ['modalidad' => 'franja', 'dias' => $dias(true, '16:00', '08:00')])->assertStatus(422);
        $this->actingAs($admin)->putJson($url, ['modalidad' => 'franja', 'dias' => $dias(false)])->assertStatus(422);
        $this->actingAs($admin)->putJson($url, ['modalidad' => 'permanente', 'dias' => $dias(true)])->assertOk()->assertJson(['exige_ahora' => true]);

        [$asesor] = $this->enServicio();
        $this->pedir($asesor)->assertOk();

        $this->actingAs($admin)->putJson($url, ['modalidad' => 'desactivado', 'dias' => $dias(true)])->assertOk()->assertJson(['exige_ahora' => false]);
        $this->assertSame(SolicitudSalida::CANCELADA, SolicitudSalida::first()->estado);
        $this->assertSame('08:00', app(SalidaService::class)->horario()['dias'][0]['inicio']);
    }

    // ------------------------------------------------------------------ D10

    public function test_cerrar_la_pestana_en_horario_es_salida_sin_permiso_y_fuera_no(): void
    {
        $this->modo('franja');
        $this->travelTo(Carbon::parse('2026-12-14 10:00:00'));
        [$enHorario] = $this->enServicio('asesor1', 1);
        $enHorario->update(['last_activity' => now()->subMinutes(20)]);
        app(SupervisionService::class)->evaluar();

        $abandono = JornadaEvento::where('tipo', JornadaEvento::POSIBLE_ABANDONO)->firstOrFail();
        $this->assertTrue($abandono->detalle['salida_sin_permiso']);

        $this->travelTo(Carbon::parse('2026-12-14 19:00:00'));
        [$fuera] = $this->enServicio('asesor2', 2);
        $fuera->update(['last_activity' => now()->subMinutes(20)]);
        app(SupervisionService::class)->evaluar();

        $abandono2 = JornadaEvento::where('tipo', JornadaEvento::POSIBLE_ABANDONO)->where('user_id', $fuera->id)->firstOrFail();
        $this->assertFalse($abandono2->detalle['salida_sin_permiso'], 'fuera del horario se registra, pero no es salida sin permiso');
    }
}
