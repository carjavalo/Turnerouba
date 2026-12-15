<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Asesores bajo control de salida: solo ellos piden permiso para cerrar sesión y generan correos de supervisión.
 * Por defecto ninguno (nadie queda bajo control sin que un administrador lo decida). El historial es para todos.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('supervision_asesores')) {
            Schema::create('supervision_asesores', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
                $table->foreignId('agregado_por')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('supervision_asesores');
    }
};
