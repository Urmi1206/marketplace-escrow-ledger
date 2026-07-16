<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->engine = 'InnoDB';

            $table->id();
            $table->uuid('reference')
                ->unique()
                ->comment('External immutable payment reference');
            $table->foreignId('buyer_wallet_id')
                ->constrained('wallets')
                ->restrictOnDelete();
            $table->foreignId('seller_wallet_id')
                ->constrained('wallets')
                ->restrictOnDelete();
            $table->foreignId('hold_id')
                ->nullable()
                ->constrained('holds')
                ->restrictOnDelete()
                ->comment('Active authorization hold for this payment');
            $table->bigInteger('amount')
                ->comment('Gross payment amount in minor units');
            $table->bigInteger('fee')
                ->default(0)
                ->comment('Platform fee in minor units');
            $table->bigInteger('net_amount')
                ->comment('Seller net amount in minor units (amount - fee)');
            $table->string('currency', 3)
                ->comment('ISO 4217 currency code (USD|EUR|GBP|INR)');
            $table->string('status', 32)
                ->comment('authorized|captured|released|voided|refunded|partially_refunded|failed|reversed|expired');
            $table->timestamp('captured_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index(['status', 'created_at']);
        });

        Schema::table('holds', function (Blueprint $table) {
            $table->foreign('payment_id')
                ->references('id')
                ->on('payments')
                ->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('holds', function (Blueprint $table) {
            $table->dropForeign(['payment_id']);
        });

        Schema::dropIfExists('payments');
    }
};
