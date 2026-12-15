<?php

use App\Services\Barbershop\StarterBarbershop;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Data, not schema: opens the barbershop of jstackinfo@gmail.com (its own, apart from Majestic)
     * with the standard design, starter services and hours, so it takes bookings after the deploy.
     * The account is created if missing and signs in with Google; an existing one keeps its data.
     * Idempotent, and skipped in the test suite. By hand: php artisan tribio:create-barbershop.
     */
    public function up(): void
    {
        if (app()->environment('testing') || !Schema::hasTable('barber_services') || !Schema::hasTable('barber_hours')) {
            return;
        }

        try {
            app(StarterBarbershop::class)->provision('jstackinfo@gmail.com', 'JStack Barbería', 'jstack-barberia', [
                'owner_name' => 'JStack',
            ]);
        } catch (\RuntimeException $e) {
            // An admin account or a taken slug: the deploy goes on, and the barbershop is created by hand.
            Log::warning('JStack barbershop not created: ' . $e->getMessage());
            echo '  ! JStack Barbería no se creó: ' . $e->getMessage() . PHP_EOL;
        }
    }

    /** The store keeps its bookings and customers: rolling back does not delete it. */
    public function down(): void
    {
    }
};
