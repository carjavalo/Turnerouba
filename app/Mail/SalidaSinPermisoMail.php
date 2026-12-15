<?php

namespace App\Mail;

use App\Models\JornadaEvento;
use App\Services\SalidaService;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Se fue durante el horario de control sin permiso aprobado: cerró la pestaña o dejó de dar señales (D10). */
class SalidaSinPermisoMail extends Mailable
{
    public function __construct(public JornadaEvento $evento)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Salida sin permiso: ' . $this->evento->user->nombre_completo);
    }

    public function content(): Content
    {
        $d = $this->evento->detalle ?? [];
        $ultima = $d['ultima_actividad'] ?? null;

        return new Content(markdown: 'emails.supervision.sin-permiso', with: [
            'nombre' => $this->evento->user->nombre_completo,
            'modulo' => $this->evento->caja?->numero_caja ?? $this->evento->jornada?->caja?->numero_caja,
            'cerroPestana' => (bool) ($d['pestana_cerrada'] ?? false),
            'minutos' => (int) ($d['minutos_sin_actividad'] ?? 0),
            'ultima' => $ultima ? \Carbon\Carbon::parse($ultima)->format('g:i a') : null,
            'hora' => ($this->evento->ocurrido_at ?? now())->format('g:i a'),
            'turno' => app(SalidaService::class)->turnoEnAtencion($this->evento->user_id)?->codigo_completo,
            'url' => route('admin.supervision'),
        ]);
    }
}
