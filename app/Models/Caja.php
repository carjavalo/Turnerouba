<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Caja extends Model
{
    protected $fillable = [
        'nombre',
        'descripcion',
        'estado',
        'ubicacion',
        'numero_caja',
        'asesor_activo_id',
        'session_id',
        'fecha_asignacion',
        'ip_asesor',
    ];

    protected $casts = [
        'estado' => 'string',
        'fecha_asignacion' => 'datetime',
    ];

    // Scope para cajas activas
    public function scopeActivas($query)
    {
        return $query->where('estado', 'activa');
    }

    // Scope para cajas inactivas
    public function scopeInactivas($query)
    {
        return $query->where('estado', 'inactiva');
    }

    /**
     * Relación uno a muchos con turnos
     */
    public function turnos()
    {
        return $this->hasMany(Turno::class);
    }

    /**
     * Obtener turnos atendidos en esta caja
     */
    public function turnosAtendidos()
    {
        return $this->turnos()->where('estado', 'atendido');
    }

    /**
     * Obtener turnos llamados en esta caja
     */
    public function turnosLlamados()
    {
        return $this->turnos()->where('estado', 'llamado');
    }

    /**
     * Relación con el asesor activo
     */
    public function asesorActivo()
    {
        return $this->belongsTo(User::class, 'asesor_activo_id');
    }

    /**
     * Verificar si la caja está ocupada por un asesor.
     *
     * La caja está ocupada mientras el asesor asignado siga activo. Nos basamos en
     * last_activity del asesor (que el middleware UpdateUserActivity refresca en CADA
     * petición del asesor, incluidas las del polling AJAX del dashboard), NO en
     * fecha_asignacion (que solo se refresca al recargar la página por completo). Así
     * esta verificación coincide con la liberación automática de CleanExpiredBoxes
     * (30 min) y con lo que ve el administrador, en vez de mostrar como libres cajas
     * que en realidad están en uso por un asesor activo.
     */
    public function estaOcupada()
    {
        // Supervisión activa: la caja de una jornada abierta sigue siendo de su asesor aunque haya perdido la conexión
        // o la sesión (documentation/Modulo_supervision_jornadas.md, regla 5). Nadie más puede tomarla.
        if ($this->reservadaPorJornada()) {
            return true;
        }

        if (empty($this->asesor_activo_id) || empty($this->session_id)) {
            return false;
        }

        $asesor = $this->asesorActivo;

        return $asesor
            && $asesor->last_activity
            && $asesor->last_activity->gte(now()->subMinutes(30));
    }

    /**
     * Verificar si la caja está ocupada por un asesor específico
     */
    public function estaOcupadaPor($asesorId, $sessionId = null)
    {
        if (!$this->estaOcupada()) {
            return false;
        }

        $ocupadaPorAsesor = $this->asesor_activo_id == $asesorId;

        // La caja reservada por la jornada abierta del asesor es suya aunque vuelva con otra sesión (reconexión).
        if ($sessionId && !($ocupadaPorAsesor && $this->reservadaPorJornada())) {
            return $ocupadaPorAsesor && $this->session_id === $sessionId;
        }

        return $ocupadaPorAsesor;
    }

    /**
     * ¿La retiene la jornada abierta de su asesor? Solo con el módulo de supervisión activo.
     */
    public function reservadaPorJornada(): bool
    {
        if (!\App\Services\JornadaService::activo() || empty($this->asesor_activo_id)) {
            return false;
        }

        return Jornada::abiertas()
            ->where('user_id', $this->asesor_activo_id)
            ->where('caja_id', $this->id)
            ->exists();
    }

    /**
     * Asignar caja a un asesor
     */
    public function asignarAsesor($asesorId, $sessionId, $ip = null)
    {
        $this->update([
            'asesor_activo_id' => $asesorId,
            'session_id' => $sessionId,
            'fecha_asignacion' => now(),
            'ip_asesor' => $ip ?: request()->ip()
        ]);
    }

    /**
     * Liberar caja del asesor
     */
    public function liberarAsesor()
    {
        $this->update([
            'asesor_activo_id' => null,
            'session_id' => null,
            'fecha_asignacion' => null,
            'ip_asesor' => null
        ]);
    }

    /**
     * Verificar si la sesión de la caja es diferente a la actual
     */
    public function esDiferenteSession($sessionId)
    {
        return $this->session_id && $this->session_id !== $sessionId;
    }

    /**
     * Scope para cajas disponibles (no ocupadas)
     */
    public function scopeDisponibles($query)
    {
        return $query->where(function($q) {
            $q->whereNull('asesor_activo_id')
              ->orWhereNull('session_id')
              ->orWhere('fecha_asignacion', '<', now()->subMinutes(15));
        })->where('estado', 'activa');
    }

    /**
     * Scope para cajas ocupadas
     */
    public function scopeOcupadas($query)
    {
        return $query->whereNotNull('asesor_activo_id')
                    ->whereNotNull('session_id')
                    ->where('fecha_asignacion', '>=', now()->subMinutes(15));
    }
}
