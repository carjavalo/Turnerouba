<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Evento de trazabilidad de una jornada. Solo se inserta (JornadaService::registrar); nunca se edita ni se borra.
 */
class JornadaEvento extends Model
{
    public const INICIO = 'inicio';
    public const CAMBIO_CAJA = 'cambio_caja';
    public const DESCONEXION = 'desconexion';
    public const POSIBLE_ABANDONO = 'posible_abandono';
    public const RECONEXION = 'reconexion';
    public const SESION_REEMPLAZADA = 'sesion_reemplazada';
    public const SALIDA_CAJA = 'salida_caja';
    public const LIMPIEZA_SESION = 'limpieza_sesion';
    public const CIERRE = 'cierre';
    // Fase 3: permiso para cerrar sesión
    public const SOLICITUD_CREADA = 'solicitud_creada';
    public const SOLICITUD_APROBADA = 'solicitud_aprobada';
    public const SOLICITUD_RECHAZADA = 'solicitud_rechazada';
    public const SOLICITUD_CANCELADA = 'solicitud_cancelada';
    public const SOLICITUD_VENCIDA = 'solicitud_vencida';
    public const SALIDA_BLOQUEADA = 'salida_bloqueada';
    // Conectado sin módulo más tiempo del permitido (AjustesSupervision: sin_modulo)
    public const SIN_MODULO = 'sin_modulo';
    // Un administrador puso o quitó al asesor del control de salida
    public const CONTROL_ACTIVADO = 'control_activado';
    public const CONTROL_DESACTIVADO = 'control_desactivado';

    protected $table = 'jornada_eventos';

    public $timestamps = false;

    protected $fillable = [
        'jornada_id',
        'user_id',
        'caja_id',
        'solicitud_id',
        'tipo',
        'origen',
        'actor_id',
        'evento_relacionado_id',
        'detalle',
        'ocurrido_at',
    ];

    protected $casts = [
        'detalle' => 'array',
        'ocurrido_at' => 'datetime',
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

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function relacionado()
    {
        return $this->belongsTo(self::class, 'evento_relacionado_id');
    }
}
