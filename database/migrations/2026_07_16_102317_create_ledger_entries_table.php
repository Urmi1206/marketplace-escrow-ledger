<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Append-only double-entry journal lines. No updated_at / SoftDeletes.
     */
    public function up(): void
    {
        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->engine = 'InnoDB';

            $table->id();
            $table->foreignId('ledger_transaction_id')
                ->constrained()
                ->restrictOnDelete()
                ->comment('Parent balanced ledger transaction');
            $table->foreignId('ledger_account_id')
                ->constrained()
                ->restrictOnDelete()
                ->comment('Debited or credited ledger account');
            $table->string('entry_type', 16)
                ->comment('debit|credit');
            $table->bigInteger('amount')
                ->comment('Absolute amount in minor units (always positive)');
            $table->string('currency', 3)
                ->comment('ISO 4217 currency code (USD|EUR|GBP|INR)');
            $table->timestamp('created_at')->useCurrent();

            $table->index('entry_type');
            $table->index('currency');
            $table->index(['ledger_account_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
    }
};
