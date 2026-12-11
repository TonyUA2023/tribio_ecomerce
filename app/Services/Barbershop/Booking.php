<?php

namespace App\Services\Barbershop;

use App\Models\Appointment;
use App\Models\BarberPromotion;
use App\Models\BarberService;
use App\Models\Store;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Takes a slot. The store row is locked while checking and inserting, so two customers (or a customer
 * and the barber) can never take the last free chair at the same time.
 */
class Booking
{
    public function __construct(private Availability $availability, private DepositPayments $deposits)
    {
    }

    /**
     * Online booking by a customer with a complete Tribio Pass. With a deposit the slot is held for
     * hold_minutes while it is paid (pending_payment); without one it is confirmed straight away.
     */
    public function bookOnline(Store $store, BarberService $service, string $date, string $time, User $customer, ?BarberPromotion $promotion = null, ?int $barberId = null): Appointment
    {
        $this->guardService($store, $service);
        $start = $this->parse($date, $time);
        if ($promotion) {
            $this->guardPromotion($store, $service, $promotion, $customer);
        }

        return DB::transaction(function () use ($store, $service, $start, $customer, $promotion, $barberId) {
            $store = Store::whereKey($store->id)->lockForUpdate()->firstOrFail();
            $barber = null;
            if ($store->bookingTeam()->isNotEmpty()) {
                // The barber the customer picked, or "Cualquiera": whoever is free, least busy that day first.
                $free = $this->availability->freeBarbers($store, $service, $start);
                $barber = $barberId ? $free->firstWhere('id', $barberId) : $free->first();
                if (!$barber) {
                    throw new BookingException($barberId && $free->isNotEmpty()
                        ? 'Ese barbero ya no está libre a esa hora. Elige otra hora o reserva con «Cualquiera».'
                        : 'Ese horario ya no está disponible. Elige otro, por favor.');
                }
            } elseif (!in_array($start->format('H:i'), $this->availability->slots($store, $service, $start->startOfDay()), true)) {
                throw new BookingException('Ese horario ya no está disponible. Elige otro, por favor.');
            }
            if (Appointment::where('store_id', $store->id)->where('user_id', $customer->id)
                ->where('starts_at', '>', now())->occupying()->count() >= 3) {
                throw new BookingException('Ya tienes 3 citas próximas en esta barbería. Para reservar otra, cancela o espera a que pase alguna.');
            }

            $price = $promotion ? min((float) $promotion->promo_price, (float) $service->price) : (float) $service->price;
            // A shop with no way to collect online can't ask for a deposit: the booking is confirmed.
            $deposit = $this->deposits->canCollect($store) ? $service->depositAmount($price) : 0.0;

            return $this->create($store, $service, $start, [
                'user_id'         => $customer->id,
                'customer_name'   => $customer->name,
                'customer_phone'  => $customer->phone,
                // Avisos de su cita solo si aceptó WhatsApp en su Tribio Pass.
                'notify_whatsapp' => $customer->whatsapp_opt_in_at !== null,
                'source'          => Appointment::SOURCE_WEB,
                'price'           => $price,
                'deposit_amount'  => $deposit,
                'status'          => $deposit > 0 ? Appointment::PENDING_PAYMENT : Appointment::CONFIRMED,
                'hold_expires_at' => $deposit > 0 ? now()->addMinutes($store->bookingSetting('hold_minutes')) : null,
                'promo_applied'       => $promotion !== null,
                'barber_promotion_id' => $promotion?->id,
            ] + ($barber ? ['barber_id' => $barber->id] : []));
        });
    }

    /**
     * Booking made by the barber at the shop (walk-in or someone who came to book in person / called).
     * Opening hours and the online rules don't apply; a full slot needs $overbook (sobreturno).
     *
     * @param  array{name: string, phone?: ?string, user_id?: ?int, contact_id?: ?int, notify?: bool}  $customer  notify: el cliente aceptó avisos por WhatsApp
     * @param  string  $deposit  'paid' (cobrado en el local) | 'waived' (sin anticipo) | 'pending' (se le enviará el enlace)
     */
    public function bookAtShop(Store $store, BarberService $service, CarbonImmutable $start, array $customer, User $by, string $source = Appointment::SOURCE_LOCAL, string $deposit = 'waived', ?string $depositMethod = null, bool $overbook = false, ?string $notes = null, ?int $barberId = null): Appointment
    {
        $this->guardService($store, $service, activeOnly: false);
        $start = $start->setTimezone(Availability::tz())->setSeconds(0);

        return DB::transaction(function () use ($store, $service, $start, $customer, $by, $source, $deposit, $depositMethod, $overbook, $notes, $barberId) {
            $store = Store::whereKey($store->id)->lockForUpdate()->firstOrFail();
            $team = $store->bookingTeam();
            $barber = null;
            if ($team->isNotEmpty()) {
                $barber = $this->availability->barberWithRoom($store, $start, (int) $service->duration_minutes, null, $barberId);
                if (!$barber && !$overbook) {
                    throw new BookingException(($barberId ? 'Ese barbero ya tiene una cita a esa hora.' : 'Todos los barberos están ocupados a esa hora.')
                        . ' Marca "Sobreturno" si igual quieres agendarlo.');
                }
                $barber ??= $barberId ? $team->firstWhere('id', $barberId) : $team->first();
            } elseif (!$overbook && !$this->availability->hasRoom($store, $start, (int) $service->duration_minutes)) {
                throw new BookingException('Ese horario ya está ocupado. Marca "Sobreturno" si igual quieres agendarlo.');
            }

            $amount = $deposit === 'waived' ? 0 : $service->depositAmount();

            return $this->create($store, $service, $start, [
                'user_id'         => $customer['user_id'] ?? null,
                'contact_id'      => $customer['contact_id'] ?? null,
                'customer_name'   => $customer['name'],
                'customer_phone'  => $customer['phone'] ?? null,
                'notify_whatsapp' => !empty($customer['notify']) && !empty($customer['phone']),
                'source'          => $source,
                'price'           => (float) $service->price,
                'deposit_amount'  => $amount,
                'deposit_paid_at' => $deposit === 'paid' && $amount > 0 ? now() : null,
                'deposit_method'  => $deposit === 'paid' && $amount > 0 ? ($depositMethod ?: 'efectivo') : null,
                'status'          => $deposit === 'pending' && $amount > 0 ? Appointment::PENDING_PAYMENT : Appointment::CONFIRMED,
                // A link sent by the barber gets a whole day to be paid, not the online quarter hour.
                'hold_expires_at' => $deposit === 'pending' && $amount > 0 ? now()->addDay() : null,
                'created_by'      => $by->id,
                'notes'           => $notes,
            ] + ($barber ? ['barber_id' => $barber->id] : []));
        });
    }

    private function create(Store $store, BarberService $service, CarbonImmutable $start, array $attributes): Appointment
    {
        $appTz = config('app.timezone');

        $appointment = Appointment::create($attributes + [
            'store_id'          => $store->id,
            'barber_service_id' => $service->id,
            'service_name'      => $service->name,
            'duration_minutes'  => $service->duration_minutes,
            'starts_at'         => $start->setTimezone($appTz),
            'ends_at'           => $start->addMinutes((int) $service->duration_minutes)->setTimezone($appTz),
        ]);
        app(AppointmentContacts::class)->link($appointment);

        return $appointment;
    }

    /** The promo price is decided here, never by the page: running, for this service, and for members if so. */
    private function guardPromotion(Store $store, BarberService $service, BarberPromotion $promotion, User $customer): void
    {
        if ((int) $promotion->store_id !== (int) $store->id || (int) $promotion->barber_service_id !== (int) $service->id || !$promotion->isRunning()) {
            throw new BookingException('Esa promoción ya no está vigente. Puedes reservar con el precio normal.');
        }
        if ($promotion->members_only && !app(Club::class)->membershipOfUser($store, $customer)?->isActive()) {
            throw new BookingException('Esta promoción es solo para miembros del club.');
        }
    }

    private function guardService(Store $store, BarberService $service, bool $activeOnly = true): void
    {
        if (!$store->isBarbershop() || (int) $service->store_id !== (int) $store->id || ($activeOnly && !$service->is_active)) {
            throw new BookingException('Ese servicio no está disponible.');
        }
    }

    private function parse(string $date, string $time): CarbonImmutable
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}$/', $time)) {
            throw new BookingException('Fecha u hora no válida.');
        }

        try {
            return Availability::at($date, $time);
        } catch (\Throwable) {
            throw new BookingException('Fecha u hora no válida.');
        }
    }
}
