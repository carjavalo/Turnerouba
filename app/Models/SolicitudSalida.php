<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Permiso para cerrar sesión que pide un asesor (Fase 3). Ver App\Services\SalidaService. */
class SolicitudSalida extends Model
{
    protected $table = 'solicitudes_salida';

    public const PENDIENTE = 'pendiente';
    public const APROBADA = 'aprobada';
    public const RECHAZADA = 'rechazada';
    public const CONSUMIDA = 'consumida';
    public const CANCELADA = 'cancelada';
    public const VENCIDA = 'vencida';

    /** Estados que impiden crear otra solicitud en el mismo servicio. */
    public const VIVAS = [self::PENDIENTE, self::APROBADA];

    protected $fillable = [
        'jornada_id', 'user_id', 'caja_id', 'motivo', 'estado', 'decidida_por', 'decidida_at', 'canal_decision',
        'observacion', 'aprobacion_vence_at', 'consumida_at', 'cancelada_por_motivo',
    ];

    protected $casts = [
        'decidida_at' => 'datetime',
        'aprobacion_vence_at' => 'datetime',
        'consumida_at' => 'datetime',
    ];

    public function jornada()
    {
        return $this->belongsTo(Jornada::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function caja()
    {
        return $this->belongsTo(Caja::class);
    }

    public function decisor()
    {
        return $this->belongsTo(User::class, 'decidida_por');
    }

    public function scopeVivas($query)
    {
        return $query->whereIn('estado', self::VIVAS);
    }
}
