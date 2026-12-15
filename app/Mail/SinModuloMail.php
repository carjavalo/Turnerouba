<?php

namespace App\Mail;

use App\Models\JornadaEvento;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Lleva más del tiempo permitido conectado al turnero sin tomar un módulo: se asume que no está atendiendo. */
class SinModuloMail extends Mailable
{
    public function __construct(public JornadaEvento $evento)
    {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Conectado sin módulo: ' . $this->evento->user->nombre_completo);
    }

    public function content(): Content
    {
        $d = $this->evento->detalle ?? [];

        return new Content(markdown: 'emails.supervision.sin-modulo', with: [
            'nombre' => $this->evento->user->nombre_completo,
            'minutos' => (int) ($d['minutos_sin_modulo'] ?? 0),
            'desde' => !empty($d['desde']) ? \Carbon\Carbon::parse($d['desde'])->format('g:i a') : null,
            'hora' => ($this->evento->ocurrido_at ?? now())->format('g:i a'),
            'url' => route('admin.supervision'),
        ]);
    }
}
