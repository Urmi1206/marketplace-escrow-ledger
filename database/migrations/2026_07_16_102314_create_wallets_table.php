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
        Schema::create('wallets', function (Blueprint $table) {
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->engine = 'InnoDB';

            $table->id();
            $table->foreignId('user_id')
                ->unique()
                ->constrained()
                ->restrictOnDelete()
                ->comment('Owning user; one wallet per user');
            $table->string('currency', 3)
                ->comment('ISO 4217 currency code (USD|EUR|GBP|INR)');
            $table->bigInteger('cached_balance')
                ->default(0)
                ->comment('Cached available balance in minor units (cents)');
            $table->string('status', 32)
                ->comment('active|suspended');
            $table->timestamps();

            $table->index('status');
            $table->index('currency');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('wallets');
    }
};
