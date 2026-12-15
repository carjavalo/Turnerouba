<?php

namespace App\Mail;

use App\Models\SolicitudSalida;
use App\Services\SalidaService;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Un asesor pide permiso para cerrar sesión. La decisión se toma en el panel, con sesión de administrador (D5). */
class SolicitudSalidaMail extends Mailable
{
    public function __construct(public SolicitudSalida $solicitud)
    {
    }

    public function envelope(): Envelope
    {
        $modulo = $this->solicitud->caja ? ' · Módulo ' . $this->solicitud->caja->numero_caja : '';

        return new Envelope(subject: 'Pide permiso para salir: ' . $this->solicitud->user->nombre_completo . $modulo);
    }

    public function content(): Content
    {
        return new Content(markdown: 'emails.supervision.solicitud', with: [
            'nombre' => $this->solicitud->user->nombre_completo,
            'modulo' => $this->solicitud->caja?->numero_caja,
            'motivo' => $this->solicitud->motivo,
            'hora' => $this->solicitud->created_at->format('g:i a'),
            'turno' => app(SalidaService::class)->turnoEnAtencion($this->solicitud->user_id)?->codigo_completo,
            'vigencia' => app(\App\Services\AjustesSupervision::class)->get('vigencia_aprobacion'),
            'url' => route('admin.supervision'),
        ]);
    }
}
