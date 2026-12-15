<?php

namespace App\Services\Barbershop;

use App\Models\BarberHour;
use App\Models\BarberService;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Opens a barbershop that is bookable from the first visit: the owner's account (found or created
 * by email), the store with the standard design, a starter menu of services and the opening hours.
 * The owner then changes names, prices and hours in the panel (Barbería → Servicios / Horario).
 *
 * Idempotent: asking again for the same owner and slug returns the existing store untouched.
 */
class StarterBarbershop
{
    /** Starter menu: the same services the example page shows. */
    public const SERVICES = [
        ['name' => 'Corte clásico',      'description' => 'Tijera y máquina, lavado y peinado con producto.',       'icon' => 'scissors', 'duration_minutes' => 40, 'price' => 30, 'deposit_value' => 10, 'return_after_days' => 21],
        ['name' => 'Degradado / Fade',   'description' => 'Low, mid o high fade con acabado a navaja.',             'icon' => 'clipper',  'duration_minutes' => 45, 'price' => 35, 'deposit_value' => 10, 'return_after_days' => 21],
        ['name' => 'Corte + Barba',      'description' => 'El combo completo: corte, perfilado y toalla caliente.', 'icon' => 'crown',    'duration_minutes' => 60, 'price' => 45, 'deposit_value' => 15, 'return_after_days' => 21, 'is_popular' => true],
        ['name' => 'Perfilado de barba', 'description' => 'Diseño, rebaje y aceite hidratante.',                    'icon' => 'beard',    'duration_minutes' => 30, 'price' => 25, 'deposit_value' => 10, 'return_after_days' => 14],
        ['name' => 'Afeitado a navaja',  'description' => 'Ritual con toalla caliente, espuma y bálsamo.',          'icon' => 'razor',    'duration_minutes' => 30, 'price' => 25, 'deposit_value' => 10, 'return_after_days' => 14],
        ['name' => 'Corte niño',         'description' => 'Hasta 12 años, con paciencia y buen estilo.',            'icon' => 'scissors', 'duration_minutes' => 30, 'price' => 20, 'deposit_value' => 5,  'return_after_days' => 30],
    ];

    /** Opening hours, 0 = domingo … 6 = sábado. */
    public const HOURS = [
        1 => ['10:00', '21:00'], 2 => ['10:00', '21:00'], 3 => ['10:00', '21:00'],
        4 => ['10:00', '21:00'], 5 => ['10:00', '22:00'], 6 => ['09:00', '22:00'],
        0 => ['10:00', '16:00'],
    ];

    /** Barber red: the standard design's accent until the owner picks a color in Diseño. */
    public const ACCENT = '#b3261e';

    /**
     * @return array{user: User, store: Store, user_created: bool, store_created: bool}
     *
     * @throws RuntimeException when the email belongs to a platform admin or the slug to another owner.
     */
    public function provision(string $email, string $storeName, ?string $slug = null, array $options = []): array
    {
        $email = Str::lower(trim($email));
        $slug = $slug ?: Str::slug($storeName);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException("Invalid email: {$email}");
        }

        $user = User::where('email', $email)->first();
        if ($user?->isSuperAdmin()) {
            throw new RuntimeException("{$email} is a platform admin account; it cannot own a store.");
        }

        $existing = Store::where('slug', $slug)->first();
        if ($existing) {
            if (!$user || (int) $existing->user_id !== $user->id) {
                throw new RuntimeException("The slug '{$slug}' already belongs to another store.");
            }

            return ['user' => $user, 'store' => $existing, 'user_created' => false, 'store_created' => false];
        }

        return DB::transaction(function () use ($user, $email, $storeName, $slug, $options) {
            $userCreated = !$user;
            $user ??= User::create([
                'name'     => $options['owner_name'] ?? $storeName,
                'email'    => $email,
                // Unusable password: the owner signs in with Google, which links the account by email.
                'password' => Hash::make(Str::random(40)),
                'role'     => User::ROLE_STORE_OWNER,
            ]);
            // A customer account (cliente) becomes an owner; the panel and the app only let owners in.
            if (!$user->isStoreOwner()) {
                $user->forceFill(['role' => User::ROLE_STORE_OWNER])->save();
            }

            $store = Store::create(array_filter([
                'city'           => $options['city'] ?? null,
                'whatsapp_phone' => isset($options['whatsapp']) ? preg_replace('/\D/', '', (string) $options['whatsapp']) : null,
            ]) + [
                'user_id'         => $user->id,
                'name'            => $storeName,
                'slug'            => $slug,
                // The category switches the store to the barbershop vertical (Store::booted).
                'category'        => Store::CATEGORY_BARBERSHOP,
                'template_name'   => config('storefront.default_template', 'soft-market'),
                'accent_color'    => self::ACCENT,
                'status'          => 'active',
                'plan'            => $options['plan'] ?? 'professional',
                'plan_expires_at' => now()->addDays((int) ($options['days'] ?? 365)),
            ]);

            foreach (self::SERVICES as $i => $service) {
                BarberService::create($service + ['store_id' => $store->id, 'deposit_type' => 'fixed', 'sort_order' => $i]);
            }
            foreach (self::HOURS as $weekday => [$opens, $closes]) {
                BarberHour::create(['store_id' => $store->id, 'weekday' => $weekday, 'opens_at' => $opens, 'closes_at' => $closes]);
            }

            // Lands on the new barbershop after signing in, unless they are already working in another store.
            if (!$user->current_store_id) {
                $user->forceFill(['current_store_id' => $store->id])->save();
            }

            return ['user' => $user, 'store' => $store, 'user_created' => $userCreated, 'store_created' => true];
        });
    }
}
