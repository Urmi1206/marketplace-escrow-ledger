<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Append-only audit trail. No updated_at / SoftDeletes.
     */
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->engine = 'InnoDB';

            $table->id();
            $table->foreignId('user_id')
                ->nullable()
                ->constrained()
                ->nullOnDelete()
                ->comment('Authenticated subject of the request, if any');
            $table->string('request_id', 64)
                ->comment('Per-request correlation id');
            $table->string('trace_id', 64)
                ->comment('Distributed trace / correlation id');
            $table->foreignId('actor_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete()
                ->comment('Acting principal (may differ from user_id for admins/system)');
            $table->string('action', 64)
                ->comment('Domain action performed');
            $table->string('entity', 64)
                ->comment('Affected entity type');
            $table->unsignedBigInteger('entity_id')
                ->comment('Affected entity primary key');
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('trace_id');
            $table->index('request_id');
            $table->index('action');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
