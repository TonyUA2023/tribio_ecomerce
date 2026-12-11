<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Barbershops with a team: each barber has a profile (name, photo), the shop's hours or their own,
 * their own time off, and their own appointments. A shop with no barbers keeps working as before
 * (one agenda with N chairs); every new column is nullable, so nothing changes until a barber is added.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('barbers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('specialty', 80)->nullable();
            $table->string('photo_path')->nullable();
            $table->boolean('own_hours')->default(false); // false = atiende en el horario del local
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['store_id', 'is_active', 'sort_order']);
        });

        foreach (['appointments', 'barber_hours', 'barber_time_blocks'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('barber_id')->nullable()->after('store_id')->constrained('barbers')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['appointments', 'barber_hours', 'barber_time_blocks'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('barber_id');
            });
        }
        Schema::dropIfExists('barbers');
    }
};
