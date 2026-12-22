<x-mail::message>
@if($kind === \App\Mail\AppointmentBookedStore::PAYMENT_REPORTED)
# 💸 Un cliente reportó su anticipo

**{{ $appointment->customer_name }}** dice que ya pagó el anticipo de su cita. Revisa que el dinero haya llegado y confírmalo en tu agenda: recién entonces le llega la confirmación por WhatsApp.

**Operación:** {{ $appointment->deposit_reference }}<br>
@else
# ✂️ Nueva reserva en línea

**{{ $appointment->customer_name }}** reservó una cita.
@endif

**Servicio:** {{ $appointment->service_name }}<br>
**Cuándo:** {{ $when }}<br>
@if($appointment->barber_id && $appointment->barber)
**Con:** {{ $appointment->barber->name }}<br>
@endif
**Celular:** {{ $appointment->customer_phone }}<br>
**Precio:** S/ {{ number_format((float) $appointment->price, 2) }}@if((float) $appointment->deposit_amount > 0) · **Anticipo:** S/ {{ number_format((float) $appointment->deposit_amount, 2) }}@endif

@if($kind === \App\Mail\AppointmentBookedStore::BOOKED && $appointment->status === \App\Models\Appointment::PENDING_PAYMENT)
El turno queda apartado mientras el cliente paga el anticipo. Si lo paga por Yape/Plin, te avisaremos para que lo verifiques.
@endif

<x-mail::button :url="$agendaUrl">
{{ $kind === \App\Mail\AppointmentBookedStore::PAYMENT_REPORTED ? 'Verificar el pago' : 'Ver mi agenda' }}
</x-mail::button>

{{ config('app.name') }}
</x-mail::message>
