<?php

namespace App\Services\Barbershop;

use App\Models\Appointment;
use App\Models\BarberWhatsappLink;
use App\Models\WhatsappTemplate;
use App\Services\Crm\MessageTemplates;
use App\Services\Whatsapp\InboxService;
use App\Services\Whatsapp\WhatsappSchema;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * WhatsApp notices of an appointment (F5), sent from the barbershop's own number with its
 * Meta-approved templates, through the inbox (each one is logged in the customer's chat and CRM).
 *
 * Only notices, never a conversation: the booking (right away, also while its deposit is pending), the confirmation (as soon as the appointment is confirmed,
 * e.g. when its deposit is paid), ONE reminder at the time the barbershop chose in Horario → Avisos
 * por WhatsApp (or none), and "te toca volver". Nothing is sent without the customer's consent
 * (notify_whatsapp), and "te toca volver" is a marketing template: it also needs the customer to
 * have accepted offers (Ley 29733).
 *
 * When the barber linked their own WhatsApp (LinkedWhatsapp, Evolution API) that channel takes
 * over the confirmation and the reminder. "Te toca volver" never goes through it: only through
 * Meta's API, if connected.
 */
class AppointmentNotifier
{
    public const BOOKED = 'cita_reservada';
    public const CONFIRMED = 'cita_confirmada';
    public const REMINDER = 'cita_recordatorio';
    public const COME_BACK = 'te_toca_volver';

    /** When the single reminder goes out, in minutes before the appointment (0 = no reminder). */
    public const REMINDER_OPTIONS = [
        0    => 'Sin recordatorio',
        30   => '30 minutos antes',
        60   => '1 hora antes',
        120  => '2 horas antes',
        180  => '3 horas antes',
        1440 => 'El día antes (24 h antes)',
    ];

    /** No day-before reminders or "te toca volver" at night (shop time). Confirmations answer a booking: any time. */
    public const QUIET_BEFORE = 8;
    public const QUIET_AFTER = 21;

    public function __construct(private InboxService $inbox, private MessageTemplates $templates, private WhatsappSchema $schema, private LinkedWhatsapp $linked)
    {
    }

    /** Called whenever an appointment ends up confirmed (online, paid deposit, booked at the shop). */
    public function confirmed(Appointment $appointment): bool
    {
        if ($appointment->status !== Appointment::CONFIRMED || $appointment->confirmation_sent_at) {
            return false;
        }
        // Booked for right now (walk-in): they're already at the shop. Otherwise, e.g. a deposit paid
        // 40 minutes before, the confirmation goes out at once.
        if ($appointment->starts_at->lte(now()->addMinutes(15))) {
            return false;
        }
        if ($appointment->store && $this->linked->activeFor($appointment->store)) {
            return $this->sendLinked($appointment, LinkedWhatsapp::CONFIRMED, 'confirmation_sent_at');
        }
        // Booked at the shop for within the hour: the customer is standing there, no template needed.
        if ($appointment->source !== Appointment::SOURCE_WEB && $appointment->starts_at->lte(now()->addHour())) {
            return false;
        }

        return $this->send($appointment, self::CONFIRMED, 'confirmation_sent_at');
    }

    /**
     * Booked online with a deposit still to pay: the customer gets their appointment at once
     * ("recibimos tu reserva… paga el anticipo"), and the confirmation later when it is paid.
     */
    public function booked(Appointment $appointment): bool
    {
        if ($appointment->status !== Appointment::PENDING_PAYMENT || $appointment->starts_at->lte(now()->addMinutes(15))) {
            return false;
        }
        if ($appointment->store && $this->linked->activeFor($appointment->store)) {
            return $this->sendLinked($appointment, LinkedWhatsapp::BOOKED);
        }

        return $this->send($appointment, self::BOOKED);
    }

    /** Checks every linked number, so a dropped session shows in the barber's panel. */
    public function checkLinks(): void
    {
        if ($this->linked->available()) {
            // Linked numbers, and QR codes shown in the last day (scanned with the page already closed).
            BarberWhatsappLink::where('status', BarberWhatsappLink::OPEN)
                ->orWhere(fn ($q) => $q->where('status', BarberWhatsappLink::PENDING)->where('created_at', '>=', now()->subDay()))
                ->get()->each(fn (BarberWhatsappLink $link) => $this->linked->refresh($link));
        }
    }

    /**
     * The one reminder of each confirmed appointment, at the time its barbershop chose (30 min, 1 h,
     * 2 h, 3 h or the day before; none if it chose "Sin recordatorio"). From the barber's own
     * WhatsApp when linked, otherwise with the Meta template. Runs every 5 minutes.
     *
     * Skipped when the customer was told shortly before the reminder time anyway (the confirmation
     * went out, or they booked, less than 30 minutes before it): it already has the date and time.
     */
    public function sendReminders(): int
    {
        $sent = 0;
        $linkedUp = $this->linked->available();
        Appointment::with('store', 'contact')->where('status', Appointment::CONFIRMED)->where('notify_whatsapp', true)
            ->whereNull('reminder_sent_at')->whereNotNull('contact_id')
            ->whereBetween('starts_at', [now()->addMinutes(5), now()->addMinutes(max(array_keys(self::REMINDER_OPTIONS)) + 5)])
            ->orderBy('starts_at')->limit(500)->get()
            ->filter(fn (Appointment $a) => $this->reminderDue($a))
            ->each(function (Appointment $a) use (&$sent, $linkedUp) {
                $sent += (int) ($linkedUp && $this->linked->activeFor($a->store)
                    ? $this->sendLinked($a, LinkedWhatsapp::REMINDER, 'reminder_sent_at')
                    : $this->send($a, self::REMINDER, 'reminder_sent_at'));
            });

        return $sent;
    }

    /** The barbershop's choice, in minutes before (0 = no reminder). */
    public static function reminderMinutes(?\App\Models\Store $store): int
    {
        $minutes = $store ? $store->bookingSetting('reminder_minutes') : 0;

        return array_key_exists($minutes, self::REMINDER_OPTIONS) ? $minutes : 30;
    }

    private function reminderDue(Appointment $a): bool
    {
        $minutes = self::reminderMinutes($a->store);
        if ($minutes <= 0 || !$a->store || $a->starts_at->gt(now()->addMinutes($minutes + 5))) {
            return false;
        }
        // Last time they heard about it: the confirmation (with date and time), or else when they booked.
        $told = $a->confirmation_sent_at ?? $a->created_at;
        if ($told && $told->gt($a->starts_at->copy()->subMinutes($minutes + 30))) {
            return false;
        }

        // A day-before reminder waits for the morning; a same-day one goes out on time.
        return $minutes < 720 || $this->awake();
    }

    /**
     * "Te toca volver": once per attended appointment, when the service's return_after_days have
     * passed and the customer hasn't booked again. Looked at once: sent or not, it is not retried.
     */
    public function sendComeBack(): int
    {
        if (!$this->awake()) {
            return 0;
        }
        $sent = 0;
        Appointment::with('store', 'contact', 'service')->where('status', Appointment::COMPLETED)->where('notify_whatsapp', true)
            ->whereNull('return_reminded_at')->whereNotNull('contact_id')
            ->where('ends_at', '>=', now()->subDays(120))
            ->whereHas('service', fn ($q) => $q->where('return_after_days', '>', 0))
            ->orderBy('ends_at')->limit(200)->get()
            ->filter(fn (Appointment $a) => $a->ends_at->copy()->addDays((int) $a->service->return_after_days)->lte(now()))
            ->each(function (Appointment $a) use (&$sent) {
                $a->forceFill(['return_reminded_at' => now()])->saveQuietly();
                $tooLate = $a->ends_at->copy()->addDays((int) $a->service->return_after_days + 14)->isPast();
                $booked = Appointment::where('store_id', $a->store_id)->where('contact_id', $a->contact_id)->whereKeyNot($a->id)
                    ->where('starts_at', '>', $a->starts_at)
                    ->whereIn('status', [Appointment::PENDING_PAYMENT, Appointment::CONFIRMED, Appointment::IN_SERVICE, Appointment::COMPLETED])
                    ->exists();
                if (!$tooLate && !$booked && $a->contact?->accepts_marketing) {
                    $sent += (int) $this->send($a, self::COME_BACK);
                }
            });

        return $sent;
    }

    /** Whether the barbershop can send this notice: its number connected and the template approved by Meta. */
    public function template(Appointment $appointment, string $key): ?WhatsappTemplate
    {
        if (!$this->schema->templatesReady() || !$appointment->store?->isBarbershop()) {
            return null;
        }
        $connection = $appointment->store->whatsappConnection()->first();
        if (!$connection?->isConnected()) {
            return null;
        }
        $template = WhatsappTemplate::where('connection_id', $connection->id)->where('source_key', $key)->where('status', 'APPROVED')->latest('id')->first();

        return $template?->isSendable() ? $template : null;
    }

    private function sendLinked(Appointment $appointment, string $kind, ?string $stamp = null): bool
    {
        if (!$this->consented($appointment, $kind) || !$this->linked->queue($appointment, $kind)) {
            return false;
        }
        if ($stamp) {
            $appointment->forceFill([$stamp => now()])->saveQuietly();
        }

        return true;
    }

    /** The customer accepted WhatsApp notices and hasn't withdrawn it from the Tribio Pass (offers too for "te toca volver"). */
    private function consented(Appointment $appointment, string $key): bool
    {
        if (!$appointment->notify_whatsapp || !$appointment->contact || !($appointment->customer_phone ?: $appointment->contact->phone)) {
            return false;
        }

        return !$appointment->user_id || \App\Models\User::whereKey($appointment->user_id)->whereNotNull('whatsapp_opt_in_at')
            ->when($key === self::COME_BACK, fn ($q) => $q->whereNotNull('marketing_opt_in_at'))->exists();
    }

    private function send(Appointment $appointment, string $key, ?string $stamp = null): bool
    {
        $contact = $appointment->contact;
        if (!$this->consented($appointment, $key) || !($template = $this->template($appointment, $key))) {
            return false;
        }

        $values = $this->templates->values($contact, appointment: $appointment);
        $variables = [];
        foreach ($template->variables() as $variable) {
            $param = $template->params && ctype_digit($variable) ? ($template->params[(int) $variable - 1] ?? null) : $variable;
            $variables[$variable] = $param ? ($values[$param] ?? '') : '';
        }

        try {
            $conversation = $this->inbox->conversationFor($appointment->store->whatsappConnection()->first(), $contact);
            $this->inbox->sendTemplate($conversation, $template, $variables, null);
        } catch (ValidationException $e) {
            Log::info('Aviso de cita no enviado', ['appointment' => $appointment->id, 'template' => $key, 'reason' => $e->validator->errors()->first()]);

            return false;
        }
        if ($stamp) {
            $appointment->forceFill([$stamp => now()])->saveQuietly();
        }

        return true;
    }

    private function awake(): bool
    {
        $hour = CarbonImmutable::now(Availability::tz())->hour;

        return $hour >= self::QUIET_BEFORE && $hour < self::QUIET_AFTER;
    }
}
