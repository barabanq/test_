<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscribers', function (Blueprint $table) {
            $table->id();
            $table->string('subscriber_id', 128)->unique();
            $table->string('status', 32)->index(); // ACTIVE, INACTIVE, SUSPENDED
            $table->unsignedTinyInteger('grace_attempts')->default(0);
            $table->timestamp('opted_in_at')->nullable();
            $table->timestamp('opted_out_at')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->timestamps();
        });

        Schema::create('charge_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscriber_id')->constrained('subscribers')->cascadeOnDelete();
            $table->date('billing_date');
            $table->string('external_trx_id', 64)->unique();
            $table->decimal('amount', 10, 2);
            $table->string('currency', 3);
            $table->string('status', 32); // PENDING, SUCCESS, RETRYABLE_FAILED, PERMANENT_FAILED, DUPLICATE
            $table->string('platform_status_code', 16)->nullable();
            $table->string('reference_id', 64)->nullable();
            $table->string('internal_trx_id', 64)->nullable();
            $table->unsignedTinyInteger('attempt_count')->default(1);
            $table->timestamps();

            $table->unique(['subscriber_id', 'billing_date'], 'uniq_subscriber_billing_date');
        });

        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_key', 64)->unique();
            $table->json('payload');
            $table->timestamp('processed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
        Schema::dropIfExists('charge_attempts');
        Schema::dropIfExists('subscribers');
    }
};
