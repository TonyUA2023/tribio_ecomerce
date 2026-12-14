<?php

namespace App\Console\Commands;

use App\Models\Store;
use App\Models\StoreMember;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Hands a business over to its real owner: the store (with its catalogue, agenda, clients and
 * settings) moves to the account of the given email, and the previous owner loses access to it.
 *
 * The new owner needs no password: on "Continuar con Google" the platform finds the account by
 * its email and links the Google login to it (CustomerIdentityService::findOrCreateFromGoogle).
 * The previous owner's account is kept with its other stores; only this one is taken away.
 */
class TransferStoreOwner extends Command
{
    protected $signature = 'tribio:transfer-store
        {store : Slug or id of the store, e.g. majestic-barber}
        {email : Email of the new owner (the Gmail they will sign in with)}
        {--name= : Display name for the new owner when the account does not exist yet}
        {--force : Do not ask for confirmation}';

    protected $description = 'Move a store to another owner account (created if needed) and remove the previous owner';

    public function handle(): int
    {
        $key = trim((string) $this->argument('store'));
        $store = Store::where('slug', $key)->first() ?? (ctype_digit($key) ? Store::find((int) $key) : null);
        if (!$store) {
            $this->error("No store with slug or id '{$key}'.");
            return self::FAILURE;
        }

        $email = Str::lower(trim((string) $this->argument('email')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error("Invalid email: {$email}");
            return self::FAILURE;
        }

        $previous = $store->user_id ? User::find($store->user_id) : null;
        $target = User::where('email', $email)->first();

        if ($target && $target->isSuperAdmin()) {
            $this->error("{$email} is a platform admin account; it cannot own a store.");
            return self::FAILURE;
        }
        if ($previous && $target && $previous->id === $target->id) {
            $this->info("{$store->name} already belongs to {$email}. Nothing to do.");
            return self::SUCCESS;
        }

        $this->line("Negocio:       {$store->name} (#{$store->id}, {$store->slug})");
        $this->line('Dueño actual:  ' . ($previous ? "{$previous->name} <{$previous->email}>" : '(ninguno)'));
        $this->line("Nuevo dueño:   {$email}" . ($target ? " (cuenta existente #{$target->id})" : ' (se crea la cuenta)'));
        if ($previous) {
            $others = $previous->stores()->whereKeyNot($store->id)->count();
            $this->line("El dueño actual pierde el acceso a este negocio; conserva su cuenta" . ($others ? " y sus otros {$others} negocio(s)." : '.'));
        }

        if (!$this->option('force') && !$this->confirm('¿Transferir el negocio?', false)) {
            $this->warn('Cancelado: no se cambió nada.');
            return self::FAILURE;
        }

        $owner = DB::transaction(function () use ($store, $email, $target, $previous) {
            $owner = $target ?? User::create([
                'name'     => $this->option('name') ?: $store->name,
                'email'    => $email,
                // Unusable password: this owner signs in with Google, which links by email.
                'password' => Hash::make(Str::random(40)),
                'role'     => User::ROLE_STORE_OWNER,
            ]);

            // Customers (cliente) become owners; the mobile app only lets store owners in.
            if (!$owner->isStoreOwner()) {
                $owner->forceFill(['role' => User::ROLE_STORE_OWNER])->save();
            }

            Store::whereKey($store->id)->update(['user_id' => $owner->id]);
            $owner->forceFill(['current_store_id' => $store->id])->save();

            if ($previous && (int) $previous->current_store_id === $store->id) {
                $previous->forceFill(['current_store_id' => null])->save();
            }

            // The owner is the global admin; a team seat for the same person would be a duplicate.
            if (Schema::hasTable('store_members')) {
                StoreMember::where('store_id', $store->id)
                    ->where(fn ($q) => $q->where('user_id', $owner->id)->orWhere('email', $email))
                    ->delete();
            }

            return $owner;
        });

        // The previous owner may still be signed in to the mobile app: drop those sessions so it
        // stops showing this business. Their other stores only need a new sign-in.
        if ($previous && method_exists($previous, 'tokens')) {
            $previous->tokens()->delete();
        }

        $this->info("Listo: {$store->name} ahora es de {$owner->email}.");
        $this->line('Que entre en ' . route('login') . ' con «Continuar con Google» usando ese mismo correo.');

        return self::SUCCESS;
    }
}
