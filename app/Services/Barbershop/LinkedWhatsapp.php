<?php

namespace App\Services\Barbershop;

use App\Jobs\SendLinkedWhatsapp;
use App\Models\Appointment;
use App\Models\BarberWhatsappLink;
use App\Models\Store;
use App\Models\User;
use App\Services\Crm\ContactResolver;
use App\Services\Crm\ContactService;
use App\Services\Crm\MessageTemplates;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Appointment notices from the barber's own WhatsApp (linked as a device with Evolution API).
 *
 * Only appointment notices, to customers who accepted them: the booking (when a deposit is still
 * due), the confirmation and one reminder (at the
 * time the barbershop chose). Never promotions. Each message is worded a little differently, shows "escribiendo…"
 * first, goes out after a short random pause and there is an hourly cap per barbershop: they look
 * and pace like the barber writing. Tribio only sends: it never reads or stores the barber's chats.
 */
class LinkedWhatsapp
{
    public const BOOKED = 'booked';
    public const CONFIRMED = 'confirmed';
    public const REMINDER = 'reminder';

    private const TEXTS = [
        // Booked online, deposit still to pay: the customer has their appointment right away.
        self::BOOKED => [
            'Hola {nombre} 👋 Recibimos tu reserva en {tienda}: {servicio}, el {fecha} a las {hora}. Tu turno queda separado; para confirmarlo paga el anticipo de {anticipo}. Apenas lo recibamos te aviso por aquí.',
            '¡Hola {nombre}! Ya tienes tu cita en {tienda} el {fecha} a las {hora} ({servicio}) 💈 Solo falta el anticipo de {anticipo} para dejarla confirmada; te escribo apenas llegue.',
            '{nombre}, separamos tu turno en {tienda}: {servicio} · {fecha}, {hora}. Queda confirmado cuando pagues el anticipo de {anticipo}. Cualquier duda, respóndeme este mensaje.',
        ],
        self::CONFIRMED => [
            'Hola {nombre} 👋 Tu cita en {tienda} quedó confirmada: {servicio}, el {fecha} a las {hora}. Si no puedes venir, avísame por aquí y libero tu turno.',
            '¡Listo, {nombre}! Te esperamos en {tienda} el {fecha} a las {hora} para tu {servicio}. Cualquier cambio, me escribes por aquí.',
            '{nombre}, tu reserva en {tienda} está confirmada ✅ {servicio} · {fecha}, {hora}. Si se te complica, respóndeme este mensaje.',
        ],
        self::REMINDER => [
            'Hola {nombre}, te recuerdo tu cita en {tienda}: {cuando} ({servicio}). ¡Te esperamos! 💈',
            '{nombre}, no olvides tu cita en {tienda}, {cuando}. Te esperamos 👊',
            '¡Hola {nombre}! Tu turno en {tienda} es {cuando}. Si vas a llegar tarde o no puedes venir, avísame por aquí.',
        ],
    ];

    /** Booked with a promotion: the message says so, with the promo's name and price. */
    private const PROMO_TEXTS = [
        self::BOOKED => [
            'Hola {nombre} 👋 Recibimos tu reserva con la promo 🎉 «{promo}» en {tienda}: {servicio} a {precio}, el {fecha} a las {hora}. Tu turno queda separado; para confirmarlo paga el anticipo de {anticipo}. Apenas lo recibamos te aviso por aquí.',
            '¡Hola {nombre}! Separaste la promo «{promo}» en {tienda} 🎉 {servicio} a {precio}, el {fecha} a las {hora}. Solo falta el anticipo de {anticipo} para dejarla confirmada; te escribo apenas llegue.',
            '{nombre}, tu turno con la promo «{promo}» en {tienda} está separado: {servicio} a {precio} · {fecha}, {hora}. Queda confirmado cuando pagues el anticipo de {anticipo}.',
        ],
        self::CONFIRMED => [
            'Hola {nombre} 👋 Tu cita en {tienda} quedó confirmada con la promo 🎉 «{promo}»: {servicio} a {precio}, el {fecha} a las {hora}. Si no puedes venir, avísame por aquí y libero tu turno.',
            '¡Listo, {nombre}! Separaste la promo «{promo}» en {tienda} 🎉 Te esperamos el {fecha} a las {hora} para tu {servicio} a {precio}. Cualquier cambio, me escribes por aquí.',
            '{nombre}, tu reserva con la promo «{promo}» en {tienda} está confirmada ✅ {servicio} a {precio} · {fecha}, {hora}. Si se te complica, respóndeme este mensaje.',
        ],
        self::REMINDER => [
            'Hola {nombre}, te recuerdo tu cita en {tienda}: {cuando}, con tu promo «{promo}» ({servicio} a {precio}). ¡Te esperamos! 💈',
            '{nombre}, no olvides tu cita en {tienda}, {cuando}. Tu promo «{promo}» ya está separada: {precio} 👊',
            '¡Hola {nombre}! Tu turno en {tienda} es {cuando}, con la promo «{promo}» a {precio}. Si vas a llegar tarde o no puedes venir, avísame por aquí.',
        ],
    ];

    private const LABELS = [self::BOOKED => 'aviso de reserva', self::CONFIRMED => 'confirmación de la cita', self::REMINDER => 'recordatorio de la cita'];

    /** @var array<int, ?BarberWhatsappLink> */
    private array $active = [];

    public function __construct(private EvolutionClient $client, private MessageTemplates $templates)
    {
    }

    /** Evolution API configured for this server and the table migrated. */
    public function available(): bool
    {
        static $table = null;
        if (!$this->client->configured() || !BarbershopSchema::ready()) {
            return false;
        }

        return $table ??= Schema::hasTable('barber_whatsapp_links');
    }

    public function linkFor(Store $store): ?BarberWhatsappLink
    {
        return $this->available() ? $store->barberWhatsappLink()->first() : null;
    }

    /** The barbershop's linked number, when it is connected: then notices go out through it. */
    public function activeFor(Store $store): ?BarberWhatsappLink
    {
        if (!array_key_exists($store->id, $this->active)) {
            $link = $this->linkFor($store);
            $this->active[$store->id] = $link?->isOpen() ? $link : null;
        }

        return $this->active[$store->id];
    }

    /** Starts (or restarts) the link: a fresh instance whose QR the barber scans from their phone. */
    public function start(Store $store, User $user): BarberWhatsappLink
    {
        if ($old = $store->barberWhatsappLink()->first()) {
            $this->client->remove($old->instance);
            $old->delete();
        }
        $instance = 'tribio-' . $store->id . '-' . Str::lower(Str::random(8));
        $this->client->create($instance);
        unset($this->active[$store->id]);

        return BarberWhatsappLink::create([
            'store_id'    => $store->id,
            'instance'    => $instance,
            'status'      => BarberWhatsappLink::PENDING,
            'accepted_by' => $user->id,
            'accepted_at' => now(),
            'checked_at'  => now(),
        ]);
    }

    public function qr(BarberWhatsappLink $link): ?string
    {
        return $link->status === BarberWhatsappLink::PENDING ? $this->client->qr($link->instance) : null;
    }

    /** Asks Evolution for the link's state; a dropped session is marked so the barber sees it. */
    public function refresh(BarberWhatsappLink $link): BarberWhatsappLink
    {
        try {
            $state = $this->client->state($link->instance);
        } catch (\Throwable $e) {
            report($e);
            $link->forceFill(['checked_at' => now()])->save();

            return $link;
        }

        $changes = ['checked_at' => now()];
        if ($state === 'open') {
            if (!$link->isOpen()) {
                $changes += ['status' => BarberWhatsappLink::OPEN, 'connected_at' => now(), 'last_error' => null];
                try {
                    $changes['phone'] = $this->client->owner($link->instance);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        } elseif ($state === 'missing' || ($state === 'close' && $link->isOpen())) {
            // 'connecting' is a brief reconnection: left as it is. A pending QR that expired ('close') waits for a new one.
            $changes += ['status' => BarberWhatsappLink::CLOSE,
                'last_error' => 'Tu WhatsApp se desvinculó. Vuelve a conectarlo para seguir enviando avisos.'];
        }
        $link->forceFill($changes)->save();
        unset($this->active[$link->store_id]);

        return $link;
    }

    /** The barber unlinks it: the device is removed from their phone and the link deleted. */
    public function disconnect(BarberWhatsappLink $link): void
    {
        $this->client->remove($link->instance);
        unset($this->active[$link->store_id]);
        $link->delete();
    }

    /** Hands the notice to the queue (after a short random pause). False when the hourly cap is reached. */
    public function queue(Appointment $appointment, string $kind): bool
    {
        $max = max(1, (int) config('services.evolution.max_per_hour', 20));
        $queued = RateLimiter::attempt('linked-wa:' . $appointment->store_id, $max, function () use ($appointment, $kind) {
            SendLinkedWhatsapp::dispatch($appointment->id, $kind)->delay(now()->addSeconds(random_int(5, 45)));
        }, 3600);
        if (!$queued) {
            Log::warning('Aviso por WhatsApp del barbero no enviado: tope por hora', ['appointment' => $appointment->id]);
        }

        return (bool) $queued;
    }

    /** Runs in the queue: sends the notice if the appointment still calls for it. */
    public function deliver(int $appointmentId, string $kind): bool
    {
        $appointment = Appointment::with('store', 'contact')->find($appointmentId);
        // The booking notice only while the deposit is pending (paid meanwhile: the confirmation goes instead).
        $status = $kind === self::BOOKED ? Appointment::PENDING_PAYMENT : Appointment::CONFIRMED;
        if (!$appointment || $appointment->status !== $status || $appointment->starts_at->isPast()
            || !($link = $this->activeFor($appointment->store))
            // The number this booking was made with (the customer's current one), else the CRM card's.
            || !($number = ContactResolver::normalizePhone($appointment->customer_phone ?: $appointment->contact?->phone))) {
            return false;
        }

        $text = $this->compose($appointment, $kind);
        try {
            $this->client->sendText($link->instance, $number, $text, random_int(1500, 3500));
        } catch (RequestException $e) {
            $status = $e->response->status();
            if (in_array($status, [401, 403, 404], true)) {
                $link->forceFill(['status' => BarberWhatsappLink::CLOSE,
                    'last_error' => 'Tu WhatsApp se desvinculó. Vuelve a conectarlo para seguir enviando avisos.'])->save();
                unset($this->active[$link->store_id]);

                return false;
            }
            if ($status === 400) {   // the number has no WhatsApp: nothing to retry
                $this->note($appointment, 'No se envió la ' . self::LABELS[$kind] . ' por WhatsApp: el número no tiene WhatsApp.');

                return false;
            }
            throw $e;   // Evolution down or overloaded: the job retries
        }

        $this->note($appointment, 'Aviso automático por WhatsApp (' . self::LABELS[$kind] . "):\n" . $text);

        return true;
    }

    public function compose(Appointment $appointment, string $kind): string
    {
        $values = $this->templates->values($appointment->contact, appointment: $appointment);
        $values['nombre'] = $values['nombre'] ?: 'hola';
        $values['anticipo'] = 'S/ ' . rtrim(rtrim(number_format((float) $appointment->deposit_amount, 2, '.', ''), '0'), '.');
        // "hoy a las 4:00 p. m.", "mañana a las 10:00 a. m." or "el lunes 15/12 a las …": right whatever the reminder time.
        $start = $appointment->starts_at->copy()->setTimezone(Availability::tz());
        $today = Availability::now()->startOfDay();
        $hour = $values['hora'] ?? $start->format('g:i a');
        $values['cuando'] = match (true) {
            $start->isSameDay($today) => "hoy a las {$hour}",
            $start->isSameDay($today->addDay()) => "mañana a las {$hour}",
            default => 'el ' . ($values['fecha'] ?? $start->format('d/m')) . " a las {$hour}",
        };
        // A shop with a team says who cuts: "Corte clásico con Luis".
        if ($appointment->barber_id && ($barber = $appointment->barber?->name)) {
            $values['servicio'] = trim(($values['servicio'] ?? $appointment->service_name) . ' con ' . $barber);
        }
        $variants = self::TEXTS[$kind];
        if ($appointment->promo_applied) {
            $variants = self::PROMO_TEXTS[$kind];
            $values['promo'] = trim((string) $appointment->promotion?->title) ?: 'del mes';
            $values['precio'] = 'S/ ' . rtrim(rtrim(number_format((float) $appointment->price, 2, '.', ''), '0'), '.');
        }
        $text = $variants[crc32($appointment->id . $kind) % count($variants)];

        return strtr($text, collect($values)->mapWithKeys(fn ($v, $k) => ['{' . $k . '}' => $v])->all());
    }

    private function note(Appointment $appointment, string $body): void
    {
        if ($appointment->contact) {
            try {
                app(ContactService::class)->log($appointment->contact, 'whatsapp', $body, null);
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }
}
