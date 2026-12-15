<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Barbershop work as a feed: each photo or reel can point to the service it shows ("Reservar este
     * corte"), and customers signed in with their Tribio Pass can like it and comment on it.
     * The counters live on the item so the page shows them without counting rows.
     */
    public function up(): void
    {
        Schema::table('gallery_items', function (Blueprint $table) {
            $table->foreignId('barber_service_id')->nullable()->after('store_id')->constrained('barber_services')->nullOnDelete();
            $table->unsignedInteger('likes_count')->default(0)->after('size_kb');
            $table->unsignedInteger('comments_count')->default(0)->after('likes_count');
        });

        Schema::create('gallery_likes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gallery_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['gallery_item_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('gallery_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gallery_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('body', 300);
            $table->timestamp('hidden_at')->nullable();   // hidden by the business: kept, never shown
            $table->timestamps();

            $table->index(['gallery_item_id', 'created_at']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gallery_comments');
        Schema::dropIfExists('gallery_likes');
        Schema::table('gallery_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('barber_service_id');
            $table->dropColumn(['likes_count', 'comments_count']);
        });
    }
};
