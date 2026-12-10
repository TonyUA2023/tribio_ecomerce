<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Consentimientos del Tribio Pass (Ley 29733): se aceptan UNA vez, al crear/completar la cuenta,
 * y no en cada reserva o compra. Cada uno guarda cuándo se dio; null = no dado (o retirado).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('terms_accepted_at')->nullable();
            $table->timestamp('whatsapp_opt_in_at')->nullable();
            $table->timestamp('marketing_opt_in_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['terms_accepted_at', 'whatsapp_opt_in_at', 'marketing_opt_in_at']);
        });
    }
};
