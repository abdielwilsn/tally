<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The simulated notification provider's own storage: what a real
     * provider would keep on its side. One row per notification ID it has
     * accepted, plus how many times that ID arrived, which is how duplicate
     * delivery is detected and demonstrated.
     */
    public function up(): void
    {
        Schema::create('simulated_provider_receipts', function (Blueprint $table) {
            $table->uuid('notification_id')->primary();
            $table->jsonb('payload');
            $table->unsignedInteger('delivery_count')->default(1);
            $table->timestampTz('first_received_at');
            $table->timestampTz('last_received_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('simulated_provider_receipts');
    }
};
