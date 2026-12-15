<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Solicitudes de permiso para cerrar sesión (Fase 3, documentation/Modulo_supervision_jornadas.md).
 *
 * Una solicitud viva (pendiente o aprobada) por servicio como máximo: lo garantiza SalidaService, que crea y decide
 * con la fila del asesor bloqueada (como JornadaService). Una aprobación se usa una sola vez (consumida_at).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('solicitudes_salida')) {
            return;
        }

        Schema::create('solicitudes_salida', function (Blueprint $table) {
            $table->id();
            $table->foreignId('jornada_id')->constrained('jornadas')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('caja_id')->nullable()->constrained('cajas')->nullOnDelete();
            $table->string('motivo', 200)->nullable();
            $table->enum('estado', ['pendiente', 'aprobada', 'rechazada', 'consumida', 'cancelada', 'vencida'])->default('pendiente');
            $table->foreignId('decidida_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decidida_at')->nullable();
            $table->enum('canal_decision', ['panel', 'correo'])->nullable();
            $table->string('observacion', 500)->nullable();
            $table->timestamp('aprobacion_vence_at')->nullable();
            $table->timestamp('consumida_at')->nullable();
            $table->string('cancelada_por_motivo', 40)->nullable();
            $table->timestamps();

            $table->index(['jornada_id', 'estado']);
            $table->index(['estado', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('solicitudes_salida');
    }
};
