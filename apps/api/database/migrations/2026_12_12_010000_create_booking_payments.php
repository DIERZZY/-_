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
        Schema::table('users', function (Blueprint $table): void {
            $table->text('payout_wallet')->nullable();
        });

        Schema::create('booking_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_id')->constrained();
            $table->uuid('reference')->unique();
            $table->string('shop_id', 64);
            $table->boolean('test');
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedBigInteger('payout_minor');
            $table->text('payout_wallet')->nullable();
            $table->text('return_url');
            $table->string('status', 24);
            $table->string('deal_id', 100)->nullable()->unique();
            $table->timestampTz('deal_expires_at')->nullable();
            $table->string('payment_id', 100)->nullable()->unique();
            $table->timestampTz('payment_started_at')->nullable();
            $table->text('checkout_url')->nullable();
            $table->timestampTz('next_check_at');
            $table->timestampsTz();
            $table->index(['booking_id', 'id']);
            $table->index(['shop_id', 'test', 'status', 'next_check_at']);
        });

        Schema::create('booking_payment_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_payment_id')->constrained();
            $table->uuid('reference')->unique();
            $table->string('kind', 12);
            $table->string('status', 24);
            $table->text('payout_wallet')->nullable();
            $table->string('provider_id', 100)->nullable()->unique();
            $table->timestampsTz();
            $table->index(['booking_payment_id', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('booking_payment_operations');
        Schema::dropIfExists('booking_payments');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('payout_wallet');
        });
    }
};
