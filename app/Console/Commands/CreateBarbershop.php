<?php

namespace App\Console\Commands;

use App\Services\Barbershop\StarterBarbershop;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Opens a barbershop ready to take bookings: the owner's account (found or created by email,
 * signs in with Google), the store with the standard design, starter services and hours.
 */
class CreateBarbershop extends Command
{
    protected $signature = 'tribio:create-barbershop
        {email : Owner email (the Gmail they will sign in with)}
        {store_name : Barbershop name, e.g. "Don Lucho Barbería"}
        {--slug= : Store slug (defaults to the slugified name)}
        {--name= : Owner display name when the account does not exist yet}
        {--city= : City shown on the page}
        {--whatsapp= : WhatsApp number with country code, e.g. 51999888777}';

    protected $description = 'Create a bookable barbershop (standard design, starter services and hours) for an owner email';

    public function handle(StarterBarbershop $starter): int
    {
        try {
            $result = $starter->provision($this->argument('email'), trim($this->argument('store_name')), $this->option('slug'), array_filter([
                'owner_name' => $this->option('name'),
                'city'       => $this->option('city'),
                'whatsapp'   => $this->option('whatsapp'),
            ]));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $store = $result['store'];
        if (!$result['store_created']) {
            $this->info("{$store->name} already exists for {$result['user']->email}. Nothing to do.");
            return self::SUCCESS;
        }

        $this->info("Listo: {$store->name} (#{$store->id}) de {$result['user']->email}" . ($result['user_created'] ? ' (cuenta nueva).' : '.'));
        $this->line('Página:  ' . $store->url);
        $this->line('Ingreso: ' . route('login') . ' con «Continuar con Google» usando ese correo.');

        return self::SUCCESS;
    }
}
