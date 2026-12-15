<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Horario de control de salidas («jornada» en el negocio). Solo decide si el logout del asesor pide permiso:
 *  - desactivado: logout directo;
 *  - franja: pide permiso dentro de la franja del día;
 *  - permanente: pide permiso 24/7.
 * La detección de desconexiones y el panel funcionan siempre.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('supervision_configuracion')) {
            Schema::create('supervision_configuracion', function (Blueprint $table) {
                $table->id();
                $table->enum('modalidad', ['desactivado', 'franja', 'permanente'])->default('desactivado');
                $table->foreignId('actualizado_por')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
            DB::table('supervision_configuracion')->insert(['modalidad' => 'desactivado', 'created_at' => now(), 'updated_at' => now()]);
        }

        if (!Schema::hasTable('supervision_horarios')) {
            Schema::create('supervision_horarios', function (Blueprint $table) {
                $table->id();
                $table->unsignedTinyInteger('dia_semana')->unique(); // 1 = lunes … 7 = domingo (ISO-8601)
                $table->boolean('activo')->default(false);
                $table->time('hora_inicio')->default('07:00:00');
                $table->time('hora_fin')->default('17:00:00');
                $table->timestamps();
            });
            $filas = [];
            foreach (range(1, 7) as $dia) {
                $filas[] = ['dia_semana' => $dia, 'activo' => $dia <= 5, 'hora_inicio' => '07:00:00', 'hora_fin' => '17:00:00',
                            'created_at' => now(), 'updated_at' => now()];
            }
            DB::table('supervision_horarios')->insert($filas);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('supervision_horarios');
        Schema::dropIfExists('supervision_configuracion');
    }
};
