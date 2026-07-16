<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * payment_id FK is applied in the payments migration to resolve the
     * circular dependency between holds and payments.
     */
    public function up(): void
    {
        Schema::create('holds', function (Blueprint $table) {
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->engine = 'InnoDB';

            $table->id();
            $table->foreignId('wallet_id')
                ->constrained()
                ->restrictOnDelete()
                ->comment('Wallet whose funds are reserved');
            $table->unsignedBigInteger('payment_id')
                ->comment('Related payment; FK added after payments table exists');
            $table->bigInteger('amount')
                ->comment('Held amount in minor units');
            $table->string('status', 32)
                ->comment('active|captured|voided|expired');
            $table->timestamp('expires_at');
            $table->timestamp('captured_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->timestamps();

            $table->index('payment_id');
            $table->index('status');
            $table->index(['status', 'expires_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('holds');
    }
};
