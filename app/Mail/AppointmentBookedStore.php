<?php

namespace App\Mail;

use App\Models\Appointment;
use App\Services\Barbershop\Availability;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * To the barbershop: someone booked online, or reported their Yape/Plin deposit (then it waits for
 * "Sí llegó" in Agenda → Pagos por verificar, and the customer's confirmation goes out after that).
 */
class AppointmentBookedStore extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public const BOOKED = 'booked';
    public const PAYMENT_REPORTED = 'payment_reported';

    public function __construct(public Appointment $appointment, public string $kind = self::BOOKED)
    {
    }

    public function envelope(): Envelope
    {
        $when = $this->startsAt();

        return new Envelope(
            from: new Address(config('mail.from.address'), config('app.name')),
            subject: $this->kind === self::PAYMENT_REPORTED
                ? "💸 Verifica el anticipo de {$this->appointment->customer_name} — {$when}"
                : "✂️ Nueva reserva: {$this->appointment->customer_name} — {$when}",
        );
    }

    public function content(): Content
    {
        $day = $this->appointment->starts_at->copy()->setTimezone(Availability::tz());

        return new Content(
            markdown: 'emails.barberia.booked',
            with: [
                'appointment' => $this->appointment,
                'kind'        => $this->kind,
                'when'        => $this->startsAt(),
                'agendaUrl'   => route('dashboard.barberia.agenda.index', ['fecha' => $day->format('Y-m-d')]),
            ],
        );
    }

    private function startsAt(): string
    {
        return $this->appointment->starts_at->copy()->setTimezone(Availability::tz())->locale('es')->isoFormat('ddd D MMM, h:mm a');
    }
}
