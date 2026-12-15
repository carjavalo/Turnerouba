<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jornada de trabajo de un asesor (documentation/Modulo_supervision_jornadas.md, 4.1).
 *
 * Una jornada abierta por asesor como máximo: lo garantiza JornadaService, que abre jornadas solo con la fila del
 * asesor en users bloqueada (SELECT … FOR UPDATE). No se usa una columna generada UNIQUE porque MySQL prohíbe
 * ON DELETE CASCADE sobre su columna base, y borrar un usuario depende de esa cascada (AdminController::deleteUser).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('jornadas')) {
            return;
        }

        Schema::create('jornadas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('caja_id')->nullable()->constrained('cajas')->nullOnDelete();
            $table->enum('estado', ['abierta', 'cerrada'])->default('abierta');
            $table->timestamp('iniciada_at')->nullable();
            $table->timestamp('cerrada_at')->nullable();
            $table->string('motivo_cierre', 40)->nullable();
            $table->foreignId('cerrada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('observacion_cierre', 500)->nullable();
            $table->enum('incidencia', ['ninguna', 'desconexion', 'posible_abandono'])->default('ninguna');
            $table->timestamp('incidencia_desde')->nullable();
            $table->unsignedBigInteger('incidencia_evento_id')->nullable();
            $table->timestamp('ultima_notificacion_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'estado']);
            $table->index(['estado', 'incidencia']);
            $table->index(['user_id', 'iniciada_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jornadas');
    }
};
