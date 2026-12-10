<?php

namespace App\Services\Barbershop;

use App\Models\Appointment;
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
 * Only notices, never a conversation: confirmation, a reminder the day before, and "te toca
 * volver". Nothing is sent without the customer's consent (notify_whatsapp), and "te toca volver"
 * is a marketing template: it also needs the customer to have accepted offers (Ley 29733).
 */
class AppointmentNotifier
{
    public const CONFIRMED = 'cita_confirmada';
    public const REMINDER = 'cita_recordatorio';
    public const COME_BACK = 'te_toca_volver';

    /** No reminders or "te toca volver" at night (shop time). Confirmations answer a booking: any time. */
    public const QUIET_BEFORE = 8;
    public const QUIET_AFTER = 21;

    public function __construct(private InboxService $inbox, private MessageTemplates $templates, private WhatsappSchema $schema)
    {
    }

    /** Called whenever an appointment ends up confirmed (online, paid deposit, booked at the shop). */
    public function confirmed(Appointment $appointment): bool
    {
        if ($appointment->status !== Appointment::CONFIRMED || $appointment->confirmation_sent_at
            || $appointment->starts_at->lte(now()->addHour())) {
            return false;
        }

        return $this->send($appointment, self::CONFIRMED, 'confirmation_sent_at');
    }

    /** The day before: appointments booked well ahead, still confirmed, not yet reminded. */
    public function sendReminders(): int
    {
        if (!$this->awake()) {
            return 0;
        }
        $sent = 0;
        Appointment::with('store', 'contact')->where('status', Appointment::CONFIRMED)->where('notify_whatsapp', true)
            ->whereNull('reminder_sent_at')->whereNotNull('contact_id')
            ->whereBetween('starts_at', [now()->addHours(2), now()->addHours(24)])
            ->orderBy('starts_at')->limit(200)->get()
            // Booked a few hours ago: the confirmation already told them.
            ->filter(fn (Appointment $a) => $a->created_at->lte($a->starts_at->copy()->subHours(12)))
            ->each(function (Appointment $a) use (&$sent) {
                $sent += (int) $this->send($a, self::REMINDER, 'reminder_sent_at');
            });

        return $sent;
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

    private function send(Appointment $appointment, string $key, ?string $stamp = null): bool
    {
        $contact = $appointment->contact;
        if (!$appointment->notify_whatsapp || !$contact?->phone || !($template = $this->template($appointment, $key))) {
            return false;
        }
        // Consent withdrawn from the Tribio Pass after booking: no more notices (nor promotions).
        if ($appointment->user_id && !\App\Models\User::whereKey($appointment->user_id)->whereNotNull('whatsapp_opt_in_at')
            ->when($key === self::COME_BACK, fn ($q) => $q->whereNotNull('marketing_opt_in_at'))->exists()) {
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
