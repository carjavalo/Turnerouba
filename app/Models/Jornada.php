<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Jornada de trabajo de un asesor. Ver documentation/Modulo_supervision_jornadas.md.
 * La ocupación viva de la caja sigue en cajas.asesor_activo_id; caja_id es la caja de la jornada.
 */
class Jornada extends Model
{
    public const ABIERTA = 'abierta';
    public const CERRADA = 'cerrada';

    public const INCIDENCIA_NINGUNA = 'ninguna';
    public const INCIDENCIA_DESCONEXION = 'desconexion';
    public const INCIDENCIA_POSIBLE_ABANDONO = 'posible_abandono';

    public const CIERRE_SALIDA_AUTORIZADA = 'salida_autorizada';
    public const CIERRE_FUERA_HORARIO = 'fuera_horario';
    public const CIERRE_LIBERACION_ADMIN = 'liberacion_admin';
    public const CIERRE_SALIDA_SIN_CONTROL = 'salida_sin_control';

    protected $table = 'jornadas';

    protected $fillable = [
        'user_id',
        'caja_id',
        'estado',
        'iniciada_at',
        'cerrada_at',
        'motivo_cierre',
        'cerrada_por',
        'observacion_cierre',
        'incidencia',
        'incidencia_desde',
        'incidencia_evento_id',
        'ultima_notificacion_at',
    ];

    protected $casts = [
        'iniciada_at' => 'datetime',
        'cerrada_at' => 'datetime',
        'incidencia_desde' => 'datetime',
        'ultima_notificacion_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function caja()
    {
        return $this->belongsTo(Caja::class);
    }

    public function cerradaPor()
    {
        return $this->belongsTo(User::class, 'cerrada_por');
    }

    public function eventos()
    {
        return $this->hasMany(JornadaEvento::class);
    }

    public function scopeAbiertas($query)
    {
        return $query->where('estado', self::ABIERTA);
    }

    public function estaAbierta(): bool
    {
        return $this->estado === self::ABIERTA;
    }
}
