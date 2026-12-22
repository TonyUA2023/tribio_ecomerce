<?php

namespace App\Services\Barbershop;

use App\Mail\AppointmentBookedStore;
use App\Models\Appointment;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * E-mail to the barbershop when a customer books online or reports their deposit. It is the shop's
 * own business (no customer consent involved) and never blocks the booking if mail is down.
 */
class OwnerAlerts
{
    public function send(Appointment $appointment, string $kind = AppointmentBookedStore::BOOKED): bool
    {
        $store = $appointment->store;
        $to = $store?->contact_email ?: $store?->email ?: $store?->user?->email;
        if (!$to) {
            return false;
        }
        try {
            Mail::to($to)->queue((new AppointmentBookedStore($appointment, $kind))->afterCommit());
        } catch (\Throwable $e) {
            Log::error('No se pudo encolar el aviso de reserva para la barbería.', ['appointment' => $appointment->id, 'error' => $e->getMessage()]);

            return false;
        }

        return true;
    }
}
