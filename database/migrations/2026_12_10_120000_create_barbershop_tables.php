<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vertical Barberías: tipo de negocio, servicios, horario de atención, bloqueos/horas extra, citas,
 * promociones y club de fidelidad; además enlaza reseñas a citas y permite videos en la galería.
 * Una cita guarda una copia del servicio (nombre, duración, precio, anticipo) para que cambiar el catálogo
 * nunca altere lo que el cliente reservó.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            $table->string('business_type', 20)->nullable();   // null = tienda | barbershop
            $table->json('booking_settings')->nullable();      // capacidad, intervalo, anticipación, apartado…
        });

        Schema::create('barber_services', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('description', 255)->nullable();
            $table->string('image_path')->nullable();
            $table->string('icon', 20)->default('scissors');
            $table->unsignedSmallInteger('duration_minutes');
            $table->decimal('price', 10, 2);
            $table->string('deposit_type', 10)->default('fixed');   // fixed | percent
            $table->decimal('deposit_value', 10, 2)->default(0);
            $table->unsignedSmallInteger('return_after_days')->nullable(); // "te toca volver"
            $table->boolean('is_popular')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['store_id', 'is_active', 'sort_order']);
        });

        // Horario base semanal. Varias filas por día = turnos partidos (ej. 9–13 y 15–21).
        Schema::create('barber_hours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('staff_user_id')->nullable()->constrained('users')->nullOnDelete(); // null = todo el negocio
            $table->unsignedTinyInteger('weekday'); // 0 = domingo … 6 = sábado
            $table->time('opens_at');
            $table->time('closes_at');
            $table->timestamps();
            $table->index(['store_id', 'weekday']);
        });

        // Horas libres/bloqueadas (closed) u horas extra (open), puntuales o repetidas cada semana.
        Schema::create('barber_time_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('staff_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 10)->default('closed'); // closed | open
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->boolean('weekly')->default(false);
            $table->date('repeat_until')->nullable();
            $table->string('reason', 120)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['store_id', 'starts_at']);
        });

        // Promoción del banner bajo la portada: precio especial de un servicio por tiempo limitado.
        Schema::create('barber_promotions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('barber_service_id')->constrained()->cascadeOnDelete();
            $table->string('kicker', 40)->nullable();       // "Promo de lanzamiento"
            $table->string('title', 80);
            $table->string('description', 255)->nullable();
            $table->decimal('promo_price', 10, 2);
            $table->string('image_path')->nullable();
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at');
            $table->boolean('members_only')->default(false);  // solo para el club
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['store_id', 'is_active', 'ends_at']);
        });

        Schema::create('appointments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('barber_service_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('staff_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();      // Tribio Pass del cliente
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();   // ficha del CRM
            $table->string('customer_name', 80);
            $table->string('customer_phone', 20)->nullable();
            $table->string('service_name', 80);
            $table->unsignedSmallInteger('duration_minutes');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('status', 20);   // pending_payment | confirmed | in_service | completed | no_show | cancelled
            $table->string('source', 10);   // web | local | phone
            $table->decimal('price', 10, 2);
            $table->decimal('deposit_amount', 10, 2)->default(0);
            $table->timestamp('deposit_paid_at')->nullable();
            $table->string('deposit_method', 30)->nullable();
            // Mercado Pago payment id, or the Yape/Plin/transfer operation number the customer reported.
            $table->string('deposit_reference', 80)->nullable();
            $table->timestamp('deposit_reported_at')->nullable();
            $table->timestamp('balance_paid_at')->nullable();
            $table->string('balance_method', 30)->nullable();
            $table->timestamp('hold_expires_at')->nullable();
            $table->boolean('promo_applied')->default(false);
            $table->foreignId('barber_promotion_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('reward_redeemed')->default(false);  // corte gratis del club
            $table->timestamp('stamped_at')->nullable();         // ya sumó su sello al club
            // Avisos por WhatsApp: solo con el consentimiento del cliente (Tribio Pass o lo que dijo en el local).
            $table->boolean('notify_whatsapp')->default(false);
            $table->timestamp('confirmation_sent_at')->nullable();
            $table->timestamp('reminder_sent_at')->nullable();
            $table->timestamp('return_reminded_at')->nullable();  // "te toca volver" ya evaluado
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();
            $table->index(['store_id', 'starts_at']);
            $table->index(['store_id', 'status']);
            $table->index('user_id');
        });

        // Club de fidelidad: solo para algunos clientes (lo solicitan, por frecuencia o los agrega el barbero).
        Schema::create('barber_memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 12);   // requested | active | declined | cancelled
            $table->string('source', 10);   // request | auto | manual
            $table->unsignedSmallInteger('stamps')->default(0);
            $table->unsignedSmallInteger('rewards')->default(0);      // cortes gratis disponibles
            $table->unsignedSmallInteger('rewards_used')->default(0);
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('joined_at')->nullable();
            $table->timestamps();
            $table->unique(['store_id', 'contact_id']);
            $table->index(['store_id', 'status']);
        });

        // WhatsApp del barbero vinculado como dispositivo (Evolution API) para dos avisos: confirmación y
        // recordatorio 30 min antes. Tribio solo envía: no lee ni guarda los chats del barbero.
        Schema::create('barber_whatsapp_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('instance', 64)->unique();
            $table->string('status', 12)->default('pending');   // pending | open | close
            $table->string('phone', 20)->nullable();
            $table->foreignId('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('accepted_at')->nullable();        // aceptó el riesgo y el uso de su número
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->string('last_error')->nullable();
            $table->timestamps();
        });

        // Reseñas: se reutiliza la tabla de reseñas de la tienda; la de una barbería nace de una cita atendida.
        Schema::table('product_reviews', function (Blueprint $table) {
            $table->foreignId('appointment_id')->nullable()->unique()->constrained()->nullOnDelete();
        });

        // Galería: además de fotos, videos cortos del trabajo.
        Schema::table('gallery_items', function (Blueprint $table) {
            $table->string('media_type', 10)->default('image');   // image | video
        });
    }

    public function down(): void
    {
        Schema::table('gallery_items', function (Blueprint $table) {
            $table->dropColumn('media_type');
        });
        Schema::table('product_reviews', function (Blueprint $table) {
            $table->dropConstrainedForeignId('appointment_id');
        });
        Schema::dropIfExists('barber_whatsapp_links');
        Schema::dropIfExists('barber_memberships');
        Schema::dropIfExists('appointments');
        Schema::dropIfExists('barber_promotions');
        Schema::dropIfExists('barber_time_blocks');
        Schema::dropIfExists('barber_hours');
        Schema::dropIfExists('barber_services');
        Schema::table('stores', function (Blueprint $table) {
            $table->dropColumn(['business_type', 'booking_settings']);
        });
    }
};
