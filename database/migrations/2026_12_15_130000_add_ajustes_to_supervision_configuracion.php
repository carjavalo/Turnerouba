<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tiempos de la supervisión y destinatarios de los correos, editables por el administrador desde el panel
 * («Tiempos y avisos»). Vacío (null) = el valor por defecto de config/supervision.php.
 */
return new class extends Migration
{
    private const COLUMNAS = [
        'min_desconexion', 'min_posible_abandono', 'min_incidencia_prolongada',
        'seg_gracia_cierre', 'min_vigencia_aprobacion', 'min_sin_modulo',
    ];

    public function up(): void
    {
        Schema::table('supervision_configuracion', function (Blueprint $table) {
            foreach (self::COLUMNAS as $columna) {
                if (!Schema::hasColumn('supervision_configuracion', $columna)) {
                    $table->unsignedSmallInteger($columna)->nullable();
                }
            }
            if (!Schema::hasColumn('supervision_configuracion', 'correos_destino')) {
                $table->text('correos_destino')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('supervision_configuracion', function (Blueprint $table) {
            $table->dropColumn([...self::COLUMNAS, 'correos_destino']);
        });
    }
};
