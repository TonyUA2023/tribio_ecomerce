<?php

namespace App\Services\Barbershop;

use App\Models\Appointment;
use App\Models\BarberMembership;
use App\Models\Contact;
use App\Models\Store;
use App\Models\User;
use App\Services\Crm\ContactResolver;
use Illuminate\Support\Facades\DB;

/**
 * The barbershop's loyalty club. Exclusive: a customer is in only when they asked and the barber
 * accepted, when they reached the visits the barber set (por frecuencia), or when the barber added
 * them. Each attended visit of a member adds a stamp; a full card is a free service.
 */
class Club
{
    public const DEFAULTS = ['loyalty_enabled' => false, 'loyalty_stamps' => 10, 'loyalty_auto_after' => 0];

    public function settings(Store $store): array
    {
        $saved = is_array($store->booking_settings) ? $store->booking_settings : [];

        return [
            'enabled'    => (bool) ($saved['loyalty_enabled'] ?? self::DEFAULTS['loyalty_enabled']),
            'stamps'     => max(2, (int) ($saved['loyalty_stamps'] ?? self::DEFAULTS['loyalty_stamps'])),
            'auto_after' => max(0, (int) ($saved['loyalty_auto_after'] ?? self::DEFAULTS['loyalty_auto_after'])),
        ];
    }

    public function enabled(Store $store): bool
    {
        return $this->settings($store)['enabled'];
    }

    public function membership(Store $store, ?Contact $contact): ?BarberMembership
    {
        return $contact ? BarberMembership::where('store_id', $store->id)->where('contact_id', $contact->id)->first() : null;
    }

    /** The Tribio Pass holder's card at this shop, found through their contact (phone, then e-mail). */
    public function membershipOfUser(Store $store, User $user): ?BarberMembership
    {
        return BarberMembership::where('store_id', $store->id)->where(function ($q) use ($store, $user) {
            $q->where('user_id', $user->id)->orWhereIn('contact_id', $this->contactsOf($store, $user)->pluck('id'));
        })->first();
    }

    /** The customer asks to join from the shop's page. */
    public function request(Store $store, User $user): BarberMembership
    {
        $existing = $this->membershipOfUser($store, $user);
        if ($existing && in_array($existing->status, [BarberMembership::ACTIVE, BarberMembership::REQUESTED], true)) {
            return $existing;
        }
        $contact = $this->contactsOf($store, $user)->first() ?? Contact::create(array_filter([
            'store_id' => $store->id,
            'name'     => $user->name ?: 'Cliente',
            'phone'    => ContactResolver::normalizePhone($user->phone),
            'email'    => ContactResolver::normalizeEmail($user->email),
            'source'   => 'store',
        ]));

        return BarberMembership::updateOrCreate(['store_id' => $store->id, 'contact_id' => $contact->id], [
            'user_id' => $user->id, 'status' => BarberMembership::REQUESTED, 'source' => 'request', 'requested_at' => now(),
        ]);
    }

    /** The barber adds a customer, or accepts a request. */
    public function activate(Store $store, Contact $contact, string $source = 'manual'): BarberMembership
    {
        $membership = $this->membership($store, $contact) ?? new BarberMembership(['store_id' => $store->id, 'contact_id' => $contact->id, 'source' => $source]);
        if (!$membership->isActive()) {
            $membership->fill(['status' => BarberMembership::ACTIVE, 'joined_at' => now()])->save();
        }

        return $membership;
    }

    /**
     * A finished appointment. A member gets a stamp (not for the free cut itself); a non-member who
     * reaches the barber's visit threshold joins automatically. Each appointment stamps once.
     */
    public function recordVisit(Appointment $appointment): ?BarberMembership
    {
        $store = $appointment->store;
        if ($appointment->status !== Appointment::COMPLETED || $appointment->stamped_at || !$appointment->contact_id || !$this->enabled($store)) {
            return null;
        }
        $settings = $this->settings($store);

        return DB::transaction(function () use ($appointment, $store, $settings) {
            $locked = Appointment::whereKey($appointment->id)->lockForUpdate()->first();
            if ($locked->stamped_at) {
                return null;
            }
            $locked->update(['stamped_at' => now()]);

            $membership = BarberMembership::where('store_id', $store->id)->where('contact_id', $appointment->contact_id)->lockForUpdate()->first();
            if (!$membership || !$membership->isActive()) {
                $visits = Appointment::where('store_id', $store->id)->where('contact_id', $appointment->contact_id)->where('status', Appointment::COMPLETED)->count();
                $declined = $membership && in_array($membership->status, [BarberMembership::DECLINED, BarberMembership::CANCELLED], true);
                if ($declined || !$settings['auto_after'] || $visits < $settings['auto_after']) {
                    return $membership;
                }
                $membership = $this->activate($store, $appointment->contact, 'auto');
            }
            if ($appointment->reward_redeemed) {
                return $membership;
            }

            $stamps = $membership->stamps + 1;
            $rewards = $membership->rewards;
            if ($stamps >= $settings['stamps']) {
                $stamps -= $settings['stamps'];
                $rewards++;
            }
            $membership->update(['stamps' => $stamps, 'rewards' => $rewards]);

            return $membership;
        });
    }

    /** Uses one free service on this appointment. */
    public function redeem(Appointment $appointment): bool
    {
        $membership = $this->membership($appointment->store, $appointment->contact);
        if (!$membership?->isActive() || $membership->rewards < 1 || $appointment->reward_redeemed) {
            return false;
        }
        $membership->update(['rewards' => $membership->rewards - 1, 'rewards_used' => $membership->rewards_used + 1]);
        $appointment->update(['reward_redeemed' => true]);

        return true;
    }

    /** What the customer sees on the page: their card, or how to get one. */
    public function publicCard(Store $store, ?User $user): array
    {
        $settings = $this->settings($store);
        $membership = $user ? $this->membershipOfUser($store, $user) : null;

        return [
            'enabled' => $settings['enabled'],
            'target'  => $settings['stamps'],
            'auto'    => $settings['auto_after'],
            'status'  => $membership?->status,
            'stamps'  => $membership?->isActive() ? $membership->stamps : 0,
            'rewards' => $membership?->isActive() ? $membership->rewards : 0,
        ];
    }

    private function contactsOf(Store $store, User $user)
    {
        $phone = ContactResolver::normalizePhone($user->phone);
        $email = ContactResolver::normalizeEmail($user->email);
        if (!$phone && !$email) {
            return collect();
        }

        return Contact::where('store_id', $store->id)->where(function ($q) use ($phone, $email) {
            if ($phone) {
                $q->orWhere('phone', $phone);
            }
            if ($email) {
                $q->orWhere('email', $email);
            }
        })->orderByRaw('CASE WHEN phone = ? THEN 0 ELSE 1 END', [$phone ?? ''])->get();
    }
}
