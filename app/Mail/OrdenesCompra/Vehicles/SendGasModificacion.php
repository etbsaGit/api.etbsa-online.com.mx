<?php

namespace App\Mail\OrdenesCompra\Vehicles;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class SendGasModificacion extends Mailable
{
    use Queueable, SerializesModels;

    public $orden;
    public $modificaciones;
    public $solicitante;

    /**
     * Create a new message instance.
     */
    public function __construct($orden, $modificaciones, $solicitante = null)
    {
        $this->orden = $orden;
        $this->modificaciones = $modificaciones;
        $this->solicitante = $solicitante;
    }

    /**
     * Get the message envelope.
     */
    public function envelope(): Envelope
    {
        $isBidon = ($this->orden->tipo_destino ?? 'vehiculo') === 'bidon'
            || (empty($this->orden->vehicle_id) && !empty($this->orden->bidon_id));
        $destino = $isBidon
            ? ('Bidón: ' . ($this->orden->bidon?->bidon ?: 'Sin bidón'))
            : ($this->orden->vehicle?->placas ?? 'S/P');

        return new Envelope(
            subject: "Solicitud de Modificación en Gasolina #{$this->orden->id} ({$destino}) — Pendiente de autorización",
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        return new Content(
            view: 'emails.OrdenesCompra.gas_modificacion',
        );
    }

    /**
     * Get the attachments for the message.
     *
     * @return array<int, \Illuminate\Mail\Mailables\Attachment>
     */
    public function attachments(): array
    {
        return [];
    }
}
