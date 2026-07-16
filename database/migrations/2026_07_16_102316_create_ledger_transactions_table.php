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
        Schema::create('ledger_transactions', function (Blueprint $table) {
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->engine = 'InnoDB';

            $table->id();
            $table->uuid('reference')
                ->unique()
                ->comment('External immutable transaction reference');
            $table->string('transaction_type', 32)
                ->comment('deposit|withdraw|transfer|escrow|release|refund|reversal');
            $table->string('description')->nullable();
            $table->string('status', 32)
                ->comment('pending|posted|reversed|failed');
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete()
                ->comment('User who initiated the transaction');
            $table->foreignId('reversed_transaction_id')
                ->nullable()
                ->constrained('ledger_transactions')
                ->restrictOnDelete()
                ->comment('Original transaction when this row is a reversal');
            $table->timestamps();

            $table->index('transaction_type');
            $table->index('status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ledger_transactions');
    }
};
