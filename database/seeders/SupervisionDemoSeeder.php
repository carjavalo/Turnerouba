<?php

namespace Database\Seeders;

use App\Models\Caja;
use App\Models\Servicio;
use App\Models\Turno;
use App\Models\User;
use App\Services\JornadaService;
use App\Services\SupervisionService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Escenario para ver el panel de supervisión en local. Solo corre sobre una base de pruebas (*_test):
 *   set DB_DATABASE=turnero_huvuba_test & set SUPERVISION_ACTIVO=true
 *   php artisan migrate:fresh --seeder=SupervisionDemoSeeder
 * Entrar con el usuario «supervisor.demo» y la contraseña «demo-supervision» (solo existe en esa base).
 */
class SupervisionDemoSeeder extends Seeder
{
    public function run(): void
    {
        $base = (string) config('database.connections.' . config('database.default') . '.database');
        if (!str_ends_with($base, '_test')) {
            throw new \RuntimeException("SupervisionDemoSeeder solo corre sobre una base de pruebas (*_test), no sobre '{$base}'.");
        }
        config(['supervision.activo' => true]);

        User::create([
            'nombre_completo' => 'Supervisor Demo', 'nombre_usuario' => 'supervisor.demo',
            'rol' => 'Administrador', 'password' => Hash::make('demo-supervision'), 'correo_electronico' => 'supervisor.demo@example.test',
        ]);

        $servicio = Servicio::create(['nombre' => 'CITAS', 'codigo' => 'C', 'estado' => 'activo', 'nivel' => 'servicio', 'orden' => 1]);
        $jornadas = app(JornadaService::class);

        // [nombre, usuario, módulo, minutos sin actividad, turno en atención (minutos), estado operativo]
        $escenario = [
            ['Ana María Restrepo', 'ana', 1, 0, 6, 'disponible'],
            ['Bruno Castaño', 'bruno', 2, 5, null, 'disponible'],
            ['Carla Ocampo', 'carla', 3, 25, 31, 'disponible'],
            ['Diego Valencia', 'diego', 4, 1, null, 'descanso'],
            ['Elena Muñoz', 'elena', null, 0, null, 'disponible'],
        ];

        foreach ($escenario as $i => [$nombre, $usuario, $modulo, $sinActividad, $atencion, $operativo]) {
            $asesor = User::create([
                'nombre_completo' => $nombre, 'nombre_usuario' => $usuario, 'rol' => 'Asesor',
                'password' => Hash::make('demo-supervision'), 'estado_asesor' => $operativo,
            ]);
            if ($usuario !== 'diego') { // Diego queda fuera del control de salida
                DB::table('supervision_asesores')->insert(['user_id' => $asesor->id, 'created_at' => now(), 'updated_at' => now()]);
            }
            $sesion = 'demo-' . $usuario;
            DB::table('sessions')->insert([
                'id' => $sesion, 'user_id' => $asesor->id, 'ip_address' => '10.0.0.' . ($i + 10), 'user_agent' => 'demo',
                'payload' => '', 'last_activity' => now()->subMinutes($sinActividad)->timestamp,
            ]);
            $asesor->update(['session_id' => $sesion, 'last_activity' => now()->subMinutes($sinActividad)]);

            if ($modulo === null) {
                continue;
            }
            $caja = Caja::create(['nombre' => 'Módulo ' . $modulo, 'numero_caja' => $modulo, 'estado' => 'activa']);
            $caja->asignarAsesor($asesor->id, $sesion, '10.0.0.' . ($i + 10));
            $jornada = $jornadas->asegurarJornada($asesor, $caja);
            $jornada->update(['iniciada_at' => now()->subMinutes(90 + 15 * $i)]);

            if ($atencion !== null) {
                Turno::forceCreate([
                    'codigo' => 'C', 'numero' => 40 + $i, 'servicio_id' => $servicio->id, 'caja_id' => $caja->id,
                    'asesor_id' => $asesor->id, 'estado' => 'llamado', 'prioridad' => 1,
                    'fecha_creacion' => now()->subMinutes($atencion + 10), 'fecha_llamado' => now()->subMinutes($atencion),
                ]);
            }
        }

        app(SupervisionService::class)->evaluar();

        // Permiso para salir a toda hora, y Ana pidiendo salir
        DB::table('supervision_configuracion')->update(['modalidad' => 'permanente']);
        app(\App\Services\SalidaService::class)->solicitar(User::where('nombre_usuario', 'ana')->first(), 'Almuerzo');
    }
}
