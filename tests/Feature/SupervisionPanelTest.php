<?php

namespace Tests\Feature;

use App\Models\Caja;
use App\Models\Jornada;
use App\Models\JornadaEvento;
use App\Models\Servicio;
use App\Models\Turno;
use App\Models\User;
use App\Services\JornadaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Fase 2: panel de supervisión. Corre sobre MySQL de pruebas, como SupervisionJornadasTest:
 *   DB_CONNECTION=mysql DB_DATABASE=turnero_huvuba_test php artisan test --filter=Supervision
 */
class SupervisionPanelTest extends TestCase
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

    private function usuario(string $usuario, string $rol = 'Asesor'): User
    {
        return User::create([
            'nombre_completo' => ucfirst($usuario),
            'nombre_usuario' => $usuario,
            'rol' => $rol,
            'password' => Hash::make('secreto123'),
        ]);
    }

    private function caja(int $numero): Caja
    {
        return Caja::create(['nombre' => 'Caja ' . $numero, 'numero_caja' => $numero, 'estado' => 'activa']);
    }

    /** Asesor trabajando: sesión viva, caja tomada y jornada abierta. */
    private function trabajando(User $asesor, Caja $caja, int $minutosSinActividad = 0): Jornada
    {
        $sesion = 'sesion-' . $asesor->id;
        DB::table('sessions')->insert([
            'id' => $sesion, 'user_id' => $asesor->id, 'ip_address' => '10.0.0.1', 'user_agent' => 'test',
            'payload' => '', 'last_activity' => now()->timestamp,
        ]);
        $asesor->update(['session_id' => $sesion, 'last_activity' => now()->subMinutes($minutosSinActividad)]);
        $caja->asignarAsesor($asesor->id, $sesion, '10.0.0.1');

        return app(JornadaService::class)->asegurarJornada($asesor, $caja);
    }

    /** Turno en atención del asesor (estado 'llamado'), como lo deja llamarSiguienteTurno. */
    private function turnoLlamado(User $asesor, Caja $caja, int $numero, int $hace = 0): Turno
    {
        $servicio = Servicio::firstOrCreate(['codigo' => 'CT'], ['nombre' => 'CITAS TEST', 'estado' => 'activo', 'nivel' => 'servicio', 'orden' => 1]);

        return Turno::forceCreate([
            'codigo' => 'CT', 'numero' => $numero, 'servicio_id' => $servicio->id, 'caja_id' => $caja->id,
            'asesor_id' => $asesor->id, 'estado' => 'llamado', 'prioridad' => 1, 'fecha_creacion' => now()->subMinutes($hace + 5),
            'fecha_llamado' => now()->subMinutes($hace),
        ]);
    }

    public function test_solo_un_administrador_entra_al_panel(): void
    {
        $asesor = $this->usuario('asesor1');
        $this->actingAs($asesor)->get(route('admin.supervision'))->assertRedirect();
        // El grupo admin.role ya expulsa al asesor (redirección); el permiso supervisar es la segunda barrera.
        $this->actingAs($asesor)->getJson(route('admin.supervision.estado'))->assertRedirect();
        $this->assertFalse($asesor->can('supervisar'));

        $admin = $this->usuario('admin', 'Administrador');
        $this->actingAs($admin)->get(route('admin.supervision'))->assertOk()->assertSee('Asesores');
    }

    public function test_el_estado_muestra_cada_dimension_por_separado(): void
    {
        $admin = $this->usuario('admin', 'Administrador');
        $conectado = $this->usuario('conectado');
        $ausente = $this->usuario('ausente');
        $this->trabajando($conectado, $this->caja(1));
        $this->trabajando($ausente, $this->caja(2), 20);

        $this->turnoLlamado($conectado, Caja::where('numero_caja', 1)->first(), 7, 4);

        $d = $this->actingAs($admin)->getJson(route('admin.supervision.estado'))->assertOk()->json();

        $porNombre = collect($d['asesores'])->keyBy('usuario');
        // El que lleva 20 min sin actividad sale primero: es lo que pide atención.
        $this->assertSame('ausente', $d['asesores'][0]['usuario']);

        $a = $porNombre['ausente'];
        $this->assertTrue($a['autenticado'], 'la sesión sigue viva aunque esté desconectado');
        $this->assertFalse($a['conexion']['conectado']);
        $this->assertSame('posible_abandono', $a['incidencia']['nivel']);
        $this->assertSame(2, $a['caja']['numero']);
        $this->assertNotNull($a['jornada']);

        $c = $porNombre['conectado'];
        $this->assertTrue($c['conexion']['conectado']);
        $this->assertNull($c['incidencia']);
        $this->assertSame(4, $c['atencion']['minutos']);
        $this->assertSame('disponible', $c['operativo']);

        $this->assertSame(2, $d['resumen']['jornadas_abiertas']);
        $this->assertSame(1, $d['resumen']['posibles_abandonos']);
        $this->assertSame(1, $d['resumen']['atendiendo']);
        $this->assertNotEmpty($d['eventos']);
    }

    public function test_liberar_cierra_la_jornada_con_responsable_motivo_y_clasificacion(): void
    {
        $admin = $this->usuario('admin', 'Administrador');
        $asesor = $this->usuario('asesor1');
        $caja = $this->caja(1);
        $jornada = $this->trabajando($asesor, $caja, 20);

        $this->actingAs($admin)
            ->postJson(route('admin.supervision.liberar', $jornada), ['clasificacion' => 'abandono', 'motivo' => 'No volvió del almuerzo'])
            ->assertOk()->assertJson(['success' => true]);

        $jornada->refresh();
        $this->assertFalse($jornada->estaAbierta());
        $this->assertSame(Jornada::CIERRE_LIBERACION_ADMIN, $jornada->motivo_cierre);
        $this->assertSame($admin->id, (int) $jornada->cerrada_por);
        $this->assertSame('No volvió del almuerzo', $jornada->observacion_cierre);
        $this->assertNull($caja->fresh()->asesor_activo_id);
        // Liberar el módulo no es un logout: la sesión del asesor sigue abierta.
        $this->assertSame('sesion-' . $asesor->id, $asesor->fresh()->session_id);
        $this->assertTrue(DB::table('sessions')->where('id', 'sesion-' . $asesor->id)->exists());

        $cierre = JornadaEvento::where('tipo', JornadaEvento::CIERRE)->where('user_id', $asesor->id)->firstOrFail();
        $this->assertSame('abandono', $cierre->detalle['clasificacion']);
        $this->assertSame('admin', $cierre->origen);
    }

    public function test_el_modulo_viene_activo_sin_configurar_nada(): void
    {
        $this->assertTrue((require base_path('config/supervision.php'))['activo']);
    }

    public function test_tras_liberar_el_asesor_puede_tomar_otro_modulo_sin_volver_a_entrar(): void
    {
        $admin = $this->usuario('admin', 'Administrador');
        $asesor = $this->usuario('asesor1');
        $jornada = $this->trabajando($asesor, $this->caja(1));

        $this->actingAs($admin)->postJson(route('admin.supervision.liberar', $jornada), ['clasificacion' => 'otro', 'motivo' => 'Reasignación'])
            ->assertOk();

        $this->assertNull(Caja::where('numero_caja', 1)->value('asesor_activo_id'));
        $this->assertNotNull($asesor->fresh()->session_id);

        // Con la misma sesión toma otro módulo: empieza un servicio nuevo (el liberado quedó cerrado).
        $nueva = app(JornadaService::class)->asegurarJornada($asesor->fresh(), $this->caja(2));
        $this->assertNotSame($jornada->id, $nueva->id);
        $this->assertSame(1, Jornada::abiertas()->where('user_id', $asesor->id)->count());
    }

    public function test_liberar_exige_motivo_y_no_cierra_dos_veces(): void
    {
        $admin = $this->usuario('admin', 'Administrador');
        $asesor = $this->usuario('asesor1');
        $jornada = $this->trabajando($asesor, $this->caja(1));
        $url = route('admin.supervision.liberar', $jornada);

        $this->actingAs($admin)->postJson($url, ['clasificacion' => 'otro', 'motivo' => ''])->assertStatus(422);
        $this->assertTrue($jornada->fresh()->estaAbierta());

        $this->actingAs($admin)->postJson($url, ['clasificacion' => 'otro', 'motivo' => 'Cambio de turno'])->assertOk();
        $this->actingAs($admin)->postJson($url, ['clasificacion' => 'otro', 'motivo' => 'Cambio de turno'])->assertStatus(409);
        $this->assertSame(1, JornadaEvento::where('tipo', JornadaEvento::CIERRE)->count());
    }

    public function test_liberar_no_modifica_el_turno_en_atencion(): void
    {
        $admin = $this->usuario('admin', 'Administrador');
        $asesor = $this->usuario('asesor1');
        $caja = $this->caja(1);
        $jornada = $this->trabajando($asesor, $caja);
        $turno = $this->turnoLlamado($asesor, $caja, 9);

        $this->actingAs($admin)
            ->postJson(route('admin.supervision.liberar', $jornada), ['clasificacion' => 'otro', 'motivo' => 'Se fue sin avisar'])
            ->assertOk()->assertJsonPath('turno_en_atencion', $turno->fresh()->codigo_completo);

        $this->assertSame('llamado', $turno->fresh()->estado);
        $this->assertSame($asesor->id, (int) $turno->fresh()->asesor_id);
    }

    public function test_el_historial_filtra_por_tipo_y_asesor(): void
    {
        $admin = $this->usuario('admin', 'Administrador');
        $a = $this->usuario('asesor1');
        $b = $this->usuario('asesor2');
        $this->trabajando($a, $this->caja(1));
        $this->trabajando($b, $this->caja(2));

        $todos = $this->actingAs($admin)->getJson(route('admin.supervision.eventos'))->assertOk()->json('eventos');
        $this->assertCount(2, $todos);

        $deA = $this->actingAs($admin)->getJson(route('admin.supervision.eventos', ['user_id' => $a->id, 'tipo' => 'inicio']))->json('eventos');
        $this->assertCount(1, $deA);

        $this->actingAs($admin)->getJson(route('admin.supervision.eventos', ['tipo' => 'inventado']))->assertStatus(422);
    }

    public function test_el_menu_solo_muestra_supervision_con_el_modulo_encendido(): void
    {
        $admin = $this->usuario('admin', 'Administrador');
        $this->actingAs($admin)->get(route('admin.turnos'))->assertSee(route('admin.supervision'), false);

        config(['supervision.activo' => false]);
        $this->actingAs($admin)->get(route('admin.turnos'))->assertDontSee(route('admin.supervision'), false);
    }
}
