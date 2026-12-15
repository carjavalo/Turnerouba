<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tiempos de la supervisión y destinatarios de correo que define el administrador desde el panel («Tiempos y
 * avisos»). Lo que no haya definido toma el valor por defecto de config/supervision.php.
 *
 * Singleton (AppServiceProvider): lee la fila una vez por petición.
 */
class AjustesSupervision
{
    /** Campo → [columna, valor por defecto (config), mínimo, máximo, unidad]. */
    public const CAMPOS = [
        'desconexion' => ['min_desconexion', 'supervision.umbrales.desconexion', 2, 60, 'min'],
        'posible_abandono' => ['min_posible_abandono', 'supervision.umbrales.posible_abandono', 3, 480, 'min'],
        'incidencia_prolongada' => ['min_incidencia_prolongada', 'supervision.umbrales.incidencia_prolongada', 5, 1440, 'min'],
        'sin_modulo' => ['min_sin_modulo', 'supervision.umbrales.sin_modulo', 1, 240, 'min'],
        'gracia_cierre' => ['seg_gracia_cierre', 'supervision.gracia_cierre', 10, 120, 's'],
        'vigencia_aprobacion' => ['min_vigencia_aprobacion', 'supervision.vigencia_aprobacion', 1, 120, 'min'],
    ];

    private ?array $cache = null;

    /** Valor efectivo de un tiempo (minutos, o segundos para gracia_cierre). */
    public function get(string $campo): int
    {
        return $this->todos()['tiempos'][$campo];
    }

    /** @return array{tiempos: array<string,int>, por_defecto: array<string,int>, correos_destino: list<string>} */
    public function todos(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        $fila = $this->fila();
        $tiempos = $defecto = [];
        foreach (self::CAMPOS as $campo => [$columna, $clave]) {
            $defecto[$campo] = (int) config($clave);
            $valor = $fila?->{$columna} ?? null;
            $tiempos[$campo] = $valor !== null ? (int) $valor : $defecto[$campo];
        }

        return $this->cache = [
            'tiempos' => $tiempos,
            'por_defecto' => $defecto,
            'correos_destino' => self::correos((string) ($fila->correos_destino ?? '')),
        ];
    }

    /** Guarda lo que envió el panel (ya validado). */
    public function guardar(array $tiempos, array $correos, User $admin): void
    {
        $datos = ['correos_destino' => $correos ? implode(', ', $correos) : null, 'actualizado_por' => $admin->id, 'updated_at' => now()];
        foreach (self::CAMPOS as $campo => [$columna]) {
            $datos[$columna] = (int) $tiempos[$campo];
        }
        DB::table('supervision_configuracion')->updateOrInsert(['id' => 1], $datos);
        $this->cache = null;
    }

    /** Separa una lista de correos (coma, punto y coma, espacio o salto de línea) y deja los válidos, sin repetir. */
    public static function correos(string $texto): array
    {
        $partes = preg_split('/[\s,;]+/', mb_strtolower(trim($texto)), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique(array_filter($partes, fn ($c) => filter_var($c, FILTER_VALIDATE_EMAIL))));
    }

    private function fila(): ?object
    {
        try {
            if (!Schema::hasColumn('supervision_configuracion', 'min_desconexion')) {
                return null;
            }

            return DB::table('supervision_configuracion')->orderBy('id')->first();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
