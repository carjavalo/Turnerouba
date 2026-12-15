<?php

namespace Tests\Feature;

use App\Mail\SalidaSinPermisoMail;
use App\Mail\SolicitudSalidaMail;
use App\Models\Caja;
use App\Models\Jornada;
use App\Models\JornadaEvento;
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
 * Detección rápida (latido + aviso de pestaña cerrada) y correos de la Fase 5. MySQL de pruebas:
 *   DB_CONNECTION=mysql DB_DATABASE=turnero_huvuba_test php artisan test --filter=Supervision
 */
class SupervisionDeteccionCorreoTest extends TestCase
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

    private function modo(string $modalidad): void
    {
        DB::table('supervision_configuracion')->update(['modalidad' => $modalidad]);
    }

    /** Asesor con sesión real (la del cliente de pruebas) y un módulo tomado. */
    private function enServicio(string $usuario = 'asesor1', int $modulo = 1): User
    {
        $asesor = $this->usuario($usuario);
        $caja = Caja::create(['nombre' => 'Caja ' . $modulo, 'numero_caja' => $modulo, 'estado' => 'activa']);
        $this->actingAs($asesor)->post(route('asesor.procesar-seleccion-caja'), ['caja_id' => $caja->id]);

        return $asesor->fresh();
    }

    private function cerroPestana(User $asesor): void
    {
        $this->actingAs($asesor)->post(route('asesor.salida.cierre'))->assertNoContent();
    }

    private function evaluar(): void
    {
        app(SupervisionService::class)->evaluar();
    }

    // ------------------------------------------------------------------ detección

    public function test_el_latido_marca_actividad_al_instante_y_reconecta(): void
    {
        $asesor = $this->enServicio();
        $asesor->update(['last_activity' => now()->subMinutes(5)]);
        $this->evaluar();
        $this->assertSame(Jornada::INCIDENCIA_DESCONEXION, Jornada::first()->incidencia);

        $this->actingAs($asesor)->getJson(route('asesor.salida.estado'))->assertOk()->assertJson(['en_servicio' => true]);

        $this->assertTrue($asesor->fresh()->last_activity->gt(now()->subSeconds(5)));
        $this->assertSame(Jornada::INCIDENCIA_NINGUNA, Jornada::first()->incidencia);
        $this->assertSame(1, JornadaEvento::where('tipo', JornadaEvento::RECONEXION)->count());
    }

    public function test_cerrar_la_pestana_se_detecta_en_segundos(): void
    {
        $asesor = $this->enServicio();
        $asesor->update(['last_activity' => now()]);
        $this->cerroPestana($asesor);

        $this->travel(10)->seconds();
        $this->evaluar();
        $this->assertSame(0, JornadaEvento::where('tipo', JornadaEvento::DESCONEXION)->count(), 'dentro de la gracia aún puede ser una recarga');

        $this->travel(15)->seconds();
        $this->evaluar();
        $evento = JornadaEvento::where('tipo', JornadaEvento::DESCONEXION)->firstOrFail();
        $this->assertTrue($evento->detalle['pestana_cerrada']);
        $this->assertSame(Jornada::INCIDENCIA_DESCONEXION, Jornada::first()->incidencia);
    }

    public function test_recargar_o_cambiar_de_pantalla_no_es_cerrar(): void
    {
        $asesor = $this->enServicio();
        $asesor->update(['last_activity' => now()]);
        $this->cerroPestana($asesor);

        // Carga la pantalla siguiente (página completa) → el aviso queda anulado
        $this->actingAs($asesor)->get(route('asesor.seleccionar-caja'));

        $this->travel(30)->seconds();
        $this->evaluar();
        $this->assertSame(0, JornadaEvento::where('tipo', JornadaEvento::DESCONEXION)->count());
    }

    public function test_sin_aviso_de_cierre_la_desconexion_llega_a_los_2_minutos(): void
    {
        $asesor = $this->enServicio();
        $asesor->update(['last_activity' => now()->subSeconds(90)]);
        $this->evaluar();
        $this->assertSame(0, JornadaEvento::where('tipo', JornadaEvento::DESCONEXION)->count());

        $asesor->update(['last_activity' => now()->subSeconds(125)]);
        $this->evaluar();
        $this->assertSame(1, JornadaEvento::where('tipo', JornadaEvento::DESCONEXION)->count());
    }

    // ------------------------------------------------------------------ correos

    public function test_la_solicitud_avisa_a_los_administradores_con_correo(): void
    {
        $this->modo('permanente');
        $this->usuario('admin1', 'Administrador', 'admin1@example.test');
        $this->usuario('admin2', 'Administrador');                       // sin correo: no recibe
        $this->usuario('otro', 'Asesor', 'asesor@example.test');          // no es administrador
        config(['supervision.correo.copia' => ['jefe@example.test']]);
        $asesor = $this->enServicio();

        $this->actingAs($asesor)->postJson(route('asesor.salida.solicitar'), ['motivo' => 'Almuerzo'])->assertOk();

        Mail::assertSent(SolicitudSalidaMail::class, function (SolicitudSalidaMail $m) {
            return $m->hasTo('admin1@example.test') && $m->hasTo('jefe@example.test') && !$m->hasTo('asesor@example.test');
        });
        Mail::assertSentCount(1);
    }

    public function test_sin_destinatarios_no_se_envia_nada(): void
    {
        $this->modo('permanente');
        $asesor = $this->enServicio();
        $this->actingAs($asesor)->postJson(route('asesor.salida.solicitar'))->assertOk();

        Mail::assertNothingSent();
    }

    public function test_cerrar_la_pestana_en_horario_sin_permiso_avisa_una_sola_vez(): void
    {
        $this->modo('permanente');
        $this->usuario('admin1', 'Administrador', 'admin1@example.test');
        $asesor = $this->enServicio();
        $asesor->update(['last_activity' => now()]);
        $this->cerroPestana($asesor);

        $this->travel(25)->seconds();
        $this->evaluar();
        Mail::assertSent(SalidaSinPermisoMail::class, fn ($m) => $m->evento->detalle['pestana_cerrada'] === true);

        // Sigue sin volver hasta el posible abandono: no se repite el correo
        $this->travel(20)->minutes();
        $this->evaluar();
        $this->assertSame(1, JornadaEvento::where('tipo', JornadaEvento::POSIBLE_ABANDONO)->count());
        Mail::assertSentCount(1);
    }

    public function test_fuera_del_horario_se_registra_pero_no_se_envia_correo(): void
    {
        $this->modo('franja'); // lunes a viernes 07:00–17:00
        $this->travelTo(Carbon::parse('2026-12-14 19:00:00'));
        $this->usuario('admin1', 'Administrador', 'admin1@example.test');
        $asesor = $this->enServicio();
        $asesor->update(['last_activity' => now()]);
        $this->cerroPestana($asesor);

        $this->travel(25)->seconds();
        $this->evaluar();

        $evento = JornadaEvento::where('tipo', JornadaEvento::DESCONEXION)->firstOrFail();
        $this->assertTrue($evento->detalle['pestana_cerrada']);
        $this->assertFalse($evento->detalle['salida_sin_permiso']);
        Mail::assertNothingSent();
    }

    public function test_apagar_el_equipo_en_horario_avisa_al_llegar_al_posible_abandono(): void
    {
        $this->modo('permanente');
        $this->usuario('admin1', 'Administrador', 'admin1@example.test');
        $asesor = $this->enServicio();

        $asesor->update(['last_activity' => now()->subMinutes(3)]);
        $this->evaluar();
        Mail::assertNothingSent(); // una desconexión sola puede ser la red

        $asesor->update(['last_activity' => now()->subMinutes(16)]);
        $this->evaluar();
        Mail::assertSent(SalidaSinPermisoMail::class, fn ($m) => $m->evento->tipo === JornadaEvento::POSIBLE_ABANDONO);
    }

    public function test_los_correos_se_ven_bien(): void
    {
        $this->modo('permanente');
        $this->usuario('admin1', 'Administrador', 'admin1@example.test');
        $asesor = $this->enServicio('asesor1', 7);
        $this->actingAs($asesor)->postJson(route('asesor.salida.solicitar'), ['motivo' => 'Pausa activa'])->assertOk();

        Mail::assertSent(SolicitudSalidaMail::class, function (SolicitudSalidaMail $m) {
            $m->assertHasSubject('Pide permiso para salir: Asesor1 · Módulo 7');
            $m->assertSeeInHtml('Pausa activa');
            $m->assertSeeInHtml(route('admin.supervision'));

            return true;
        });

        $asesor->update(['last_activity' => now()]);
        $this->cerroPestana($asesor);
        $this->travel(25)->seconds();
        $this->evaluar();
        Mail::assertSent(SalidaSinPermisoMail::class, function (SalidaSinPermisoMail $m) {
            $m->assertHasSubject('Salida sin permiso: Asesor1');
            $m->assertSeeInHtml('Cerró la pantalla del turnero');
            $m->assertSeeInHtml('Módulo:');

            return true;
        });
    }
}
