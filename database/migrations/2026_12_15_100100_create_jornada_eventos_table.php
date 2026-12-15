<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Trazabilidad de la jornada (documentation/Modulo_supervision_jornadas.md, 4.2). Solo se inserta, nunca se edita.
 * evento_relacionado_id enlaza, por ejemplo, una reconexión con la desconexión que la originó.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('jornada_eventos')) {
            return;
        }

        Schema::create('jornada_eventos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('jornada_id')->nullable()->constrained('jornadas')->nullOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('caja_id')->nullable();
            $table->unsignedBigInteger('solicitud_id')->nullable();
            $table->string('tipo', 40);
            $table->enum('origen', ['sistema', 'asesor', 'admin', 'correo'])->default('sistema');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('evento_relacionado_id')->nullable();
            $table->json('detalle')->nullable();
            $table->timestamp('ocurrido_at')->useCurrent();

            $table->index(['user_id', 'ocurrido_at']);
            $table->index(['tipo', 'ocurrido_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jornada_eventos');
    }
};
