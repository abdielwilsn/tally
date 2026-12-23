<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A wallet carries no balance of its own: its balance lives on its
     * ledger account, which is created in the same database transaction.
     */
    public function up(): void
    {
        Schema::create('wallets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('customer_id')->index()->constrained()->restrictOnDelete();
            $table->char('currency', 3)->default('NGN');
            $table->timestampsTz();
        });

        DB::statement("ALTER TABLE wallets ADD CONSTRAINT wallets_currency_check CHECK (currency = 'NGN')");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('wallets');
    }
};
