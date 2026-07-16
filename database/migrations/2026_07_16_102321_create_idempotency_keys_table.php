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
        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->engine = 'InnoDB';

            $table->id();
            $table->foreignId('user_id')
                ->constrained()
                ->cascadeOnDelete()
                ->comment('Owner of the idempotency key');
            $table->string('key', 255)
                ->comment('Client-supplied Idempotency-Key header value');
            $table->string('request_hash', 64)
                ->comment('SHA-256 hash of the canonical request payload');
            $table->unsignedSmallInteger('status_code')
                ->nullable()
                ->comment('Cached HTTP status from the completed response');
            $table->json('response_body')
                ->nullable()
                ->comment('Cached response payload for replay');
            $table->timestamp('expires_at')
                ->comment('When this idempotency record may be purged');
            $table->timestamps();

            $table->unique(['user_id', 'key']);
            $table->index('expires_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
    }
};
