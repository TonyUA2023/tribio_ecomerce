<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Optional screenshot of the Yape / Plin / transfer the customer sends with the operation number.
     * Stored on the private disk: only the barbershop sees it, through a short-lived signed link.
     */
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->string('deposit_proof_path')->nullable()->after('deposit_reference');
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropColumn('deposit_proof_path');
        });
    }
};
