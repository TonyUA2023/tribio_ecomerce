<?php

namespace App\Services\Barbershop;

use App\Models\Appointment;
use App\Models\Contact;
use App\Services\Crm\ContactResolver;
use App\Services\Crm\ContactService;
use App\Services\Crm\CrmSchema;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Every appointment belongs to a customer of the shop's CRM ("Clientes"): matched by phone, then by
 * the Tribio Pass e-mail, or created. Only name, phone and e-mail are copied — nothing more is asked.
 * Marketing consent is copied only when the customer gave it in their Tribio Pass.
 */
class AppointmentContacts
{
    public function __construct(private CrmSchema $crm)
    {
    }

    public function link(Appointment $appointment): ?Contact
    {
        if (!$this->crm->ready()) {
            return null;
        }

        try {
            $contact = $this->resolve($appointment);
        } catch (UniqueConstraintViolationException) {
            $contact = $this->resolve($appointment);
        } catch (\Throwable $e) {
            // The booking is what matters: a CRM hiccup never undoes it.
            report($e);

            return null;
        }
        if (!$contact) {
            return null;
        }

        Appointment::whereKey($appointment->id)->update(['contact_id' => $contact->id]);
        $appointment->setAttribute('contact_id', $contact->id);
        $this->log($contact, $appointment);

        return $contact;
    }

    private function resolve(Appointment $appointment): ?Contact
    {
        if ($appointment->contact_id) {
            return Contact::where('store_id', $appointment->store_id)->find($appointment->contact_id);
        }

        $user = $appointment->user;
        $phone = ContactResolver::normalizePhone($appointment->customer_phone);
        $email = ContactResolver::normalizeEmail($user?->email);
        if (!$phone && !$email) {
            return null;
        }

        return DB::transaction(function () use ($appointment, $user, $phone, $email) {
            $contact = null;
            foreach (['phone' => $phone, 'email' => $email] as $column => $value) {
                if ($value && !$contact) {
                    $contact = Contact::where('store_id', $appointment->store_id)->where($column, $value)->lockForUpdate()->first();
                }
            }

            $marketing = $user?->marketing_opt_in_at;
            if (!$contact) {
                return Contact::create(array_filter([
                    'store_id' => $appointment->store_id,
                    'name'     => trim((string) $appointment->customer_name) ?: 'Cliente',
                    'phone'    => $phone,
                    'email'    => $email,
                    'source'   => $appointment->source === Appointment::SOURCE_WEB ? 'store' : 'manual',
                    'accepts_marketing'    => $marketing ? true : null,
                    'marketing_consent_at' => $marketing,
                ], fn ($v) => $v !== null));
            }

            // Fill only what is missing; never overwrite what the barber already has.
            $missing = array_filter(['phone' => $phone, 'email' => $email], fn ($v, $k) => $v && blank($contact->{$k}), ARRAY_FILTER_USE_BOTH);
            if (isset($missing['phone']) && Contact::where('store_id', $appointment->store_id)->where('phone', $missing['phone'])->exists()) {
                unset($missing['phone']);
            }
            if ($marketing && !$contact->accepts_marketing) {
                $missing += ['accepts_marketing' => true, 'marketing_consent_at' => $marketing];
            }
            if ($missing) {
                $contact->update($missing);
            }

            return $contact;
        });
    }

    private function log(Contact $contact, Appointment $appointment): void
    {
        if (!$this->crm->profileReady()) {
            return;
        }
        $start = $appointment->starts_at->copy()->setTimezone(Availability::tz());
        $how = ['web' => 'reservó en línea', 'local' => 'agendado en el local', 'phone' => 'agendado por teléfono'][$appointment->source] ?? 'agendado';
        try {
            app(ContactService::class)->log($contact, 'appointment',
                "{$appointment->service_name} · " . $start->locale('es')->isoFormat('ddd D MMM, HH:mm') . " ({$how})", $appointment->created_by);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
