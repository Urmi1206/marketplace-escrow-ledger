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
        Schema::create('ledger_accounts', function (Blueprint $table) {
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->engine = 'InnoDB';

            $table->id();
            $table->foreignId('wallet_id')
                ->nullable()
                ->unique()
                ->constrained()
                ->restrictOnDelete()
                ->comment('Linked wallet for user accounts; null for system accounts');
            $table->string('type', 32)
                ->comment('wallet|escrow|platform_fee|world');
            $table->string('name')
                ->comment('Display name (Wallet|Escrow|Platform Fee|World)');
            $table->string('currency', 3)
                ->comment('ISO 4217 currency code (USD|EUR|GBP|INR)');
            $table->boolean('is_system')
                ->default(false)
                ->comment('True for Escrow, Platform Fee, and World accounts');
            $table->timestamps();

            $table->index('type');
            $table->index('currency');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ledger_accounts');
    }
};
