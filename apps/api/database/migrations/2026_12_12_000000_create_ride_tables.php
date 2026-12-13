<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('is_moderator')->default(false);
            $table->timestampTz('suspended_at')->nullable();
            $table->timestampTz('deletion_requested_at')->nullable();
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
        });

        Schema::create('places', function (Blueprint $table): void {
            $table->id();
            $table->string('source_key', 40)->unique();
            $table->string('name', 160);
            $table->string('region', 160);
            $table->string('search_name', 180)->index();
            $table->string('aliases', 500)->default('');
            $table->string('timezone', 64);
            $table->decimal('lat', 9, 6);
            $table->decimal('lng', 10, 6);
            $table->unsignedBigInteger('population')->default(0);
            $table->unsignedInteger('radius_m')->default(12000);
        });

        Schema::create('vehicles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->string('make', 60);
            $table->string('model', 60);
            $table->string('color', 40);
            $table->unsignedSmallInteger('seats');
            $table->string('fuel_type', 12);
            $table->unsignedInteger('consumption_ml');
            $table->timestampTz('archived_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('fuel_rates', function (Blueprint $table): void {
            $table->id();
            $table->string('fuel_type', 12);
            $table->unsignedInteger('price_minor');
            $table->string('source', 500);
            $table->timestampTz('effective_at');
            $table->index(['fuel_type', 'effective_at']);
        });

        Schema::create('trips', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('driver_id')->constrained('users');
            $table->foreignId('vehicle_id')->constrained();
            $table->foreignId('fuel_rate_id')->nullable()->constrained('fuel_rates');
            $table->string('status', 20)->default('draft');
            $table->unsignedSmallInteger('offered_seats');
            $table->unsignedSmallInteger('stop_count');
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at')->nullable();
            $table->unsignedInteger('distance_m')->nullable();
            $table->unsignedInteger('duration_s')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->uuid('route_version')->nullable();
            $table->timestampTz('quoted_at')->nullable();
            $table->json('geometry')->nullable();
            $table->json('vehicle_snapshot')->nullable();
            $table->text('notes')->default('');
            $table->timestampTz('hidden_at')->nullable();
            $table->timestampsTz();
            $table->index(['status', 'starts_at']);
            $table->index(['driver_id', 'status']);
        });

        Schema::create('trip_stops', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('trip_id')->constrained()->cascadeOnDelete();
            $table->foreignId('place_id')->constrained();
            $table->unsignedSmallInteger('position');
            $table->string('meeting_point', 180);
            $table->decimal('lat', 9, 6);
            $table->decimal('lng', 10, 6);
            $table->timestampTz('planned_at')->nullable();
            $table->unique(['trip_id', 'position']);
            $table->unique(['trip_id', 'place_id']);
            $table->unique(['trip_id', 'id']);
            $table->index(['place_id', 'planned_at', 'trip_id']);
        });

        Schema::create('trip_legs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('trip_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->unsignedInteger('distance_m');
            $table->unsignedInteger('duration_s');
            $table->unsignedInteger('price_minor');
            $table->unique(['trip_id', 'position']);
        });

        Schema::create('bookings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('trip_id')->constrained()->cascadeOnDelete();
            $table->foreignId('passenger_id')->constrained('users');
            $table->unsignedBigInteger('from_stop_id');
            $table->unsignedBigInteger('to_stop_id');
            $table->unsignedSmallInteger('from_position');
            $table->unsignedSmallInteger('to_position');
            $table->unsignedSmallInteger('seats');
            $table->unsignedInteger('price_minor');
            $table->unsignedInteger('amount_minor');
            $table->char('currency', 3)->default('RUB');
            $table->uuid('route_version');
            $table->string('status', 20)->default('requested');
            $table->timestampsTz();
            $table->foreign(['trip_id', 'from_stop_id'])->references(['trip_id', 'id'])->on('trip_stops');
            $table->foreign(['trip_id', 'to_stop_id'])->references(['trip_id', 'id'])->on('trip_stops');
            $table->index(['trip_id', 'status', 'from_position', 'to_position']);
            $table->index(['passenger_id', 'created_at']);
        });

        DB::statement("CREATE UNIQUE INDEX bookings_one_active_passenger ON bookings(trip_id, passenger_id) WHERE status IN ('requested', 'confirmed', 'boarded')");
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE bookings ADD CONSTRAINT bookings_valid_segment CHECK (from_position < to_position AND seats BETWEEN 1 AND 8 AND amount_minor = price_minor * seats AND currency = \'RUB\')');
            DB::statement('ALTER TABLE trips ADD CONSTRAINT trips_valid_capacity CHECK (offered_seats BETWEEN 1 AND 8 AND stop_count BETWEEN 2 AND 7)');
            DB::statement('ALTER TABLE trip_legs ADD CONSTRAINT trip_legs_valid_values CHECK (distance_m > 0 AND duration_s > 0 AND price_minor >= 0)');
        }

        Schema::create('ride_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('trip_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users');
            $table->string('status', 20);
            $table->string('reason', 250)->nullable();
            $table->timestampTz('created_at');
        });

        Schema::create('request_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('booking_id')->constrained()->cascadeOnDelete();
            $table->string('operation', 60);
            $table->string('key', 80);
            $table->string('fingerprint', 64);
            $table->timestampTz('created_at')->index();
            $table->unique(['user_id', 'operation', 'key']);
        });

        Schema::create('ride_notices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained();
            $table->foreignId('booking_id')->nullable()->constrained()->nullOnDelete();
            $table->string('body', 350);
            $table->timestampTz('created_at');
            $table->timestampTz('read_at')->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->index(['user_id', 'id']);
        });

        Schema::create('booking_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('booking_id')->constrained()->cascadeOnDelete();
            $table->foreignId('author_id')->constrained('users');
            $table->text('body');
            $table->timestampTz('created_at');
            $table->index(['booking_id', 'id']);
        });

        Schema::create('ride_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('booking_id')->constrained()->cascadeOnDelete();
            $table->foreignId('author_id')->constrained('users');
            $table->foreignId('recipient_id')->constrained('users');
            $table->unsignedSmallInteger('rating');
            $table->text('body');
            $table->timestampTz('created_at');
            $table->timestampTz('hidden_at')->nullable();
            $table->unique(['booking_id', 'author_id']);
            $table->index(['recipient_id', 'hidden_at']);
        });

        Schema::create('ride_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('reporter_id')->nullable()->constrained('users');
            $table->string('target_type', 20);
            $table->unsignedBigInteger('target_id');
            $table->string('status', 20)->default('open');
            $table->text('body');
            $table->timestampTz('created_at');
            $table->index(['status', 'created_at']);
        });

        Schema::create('moderation_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('moderator_id')->constrained('users');
            $table->foreignId('report_id')->nullable()->constrained('ride_reports');
            $table->string('action', 30);
            $table->text('reason');
            $table->timestampTz('created_at');
        });
    }

    public function down(): void
    {
        foreach (['moderation_events', 'ride_reports', 'ride_reviews', 'booking_messages', 'ride_notices', 'request_keys', 'ride_history', 'bookings', 'trip_legs', 'trip_stops', 'trips', 'fuel_rates', 'vehicles', 'places'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['is_moderator', 'suspended_at', 'deletion_requested_at', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at']));
    }
};
