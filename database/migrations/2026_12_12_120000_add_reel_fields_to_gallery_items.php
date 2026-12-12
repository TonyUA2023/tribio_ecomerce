<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Reels: a cover image so the page never downloads the video just to show it, and its length. */
    public function up(): void
    {
        Schema::table('gallery_items', function (Blueprint $table) {
            $table->string('poster_path')->nullable()->after('image_path');
            $table->unsignedSmallInteger('duration')->nullable()->after('media_type');   // seconds
            $table->unsignedInteger('size_kb')->nullable()->after('duration');
        });
    }

    public function down(): void
    {
        Schema::table('gallery_items', function (Blueprint $table) {
            $table->dropColumn(['poster_path', 'duration', 'size_kb']);
        });
    }
};
