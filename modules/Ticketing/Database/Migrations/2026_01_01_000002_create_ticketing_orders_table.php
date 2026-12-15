<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticketing_orders', function (Blueprint $table) {
            $table->id();

            // FK into the core's users table: a module is allowed to depend
            // on core entities, the dependency never runs the other way.
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->constrained('ticketing_events')->cascadeOnDelete();

            $table->unsignedInteger('quantity');
            $table->decimal('total_price', 10, 2);
            $table->string('status')->default('paid');

            $table->string('fiscalization_status')->default('pending');
            $table->unsignedInteger('fiscalization_attempts')->default(0);
            $table->string('fiscalization_confirmation_number')->nullable();
            $table->timestamp('fiscalized_at')->nullable();

            $table->timestamps();

            $table->index('fiscalization_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticketing_orders');
    }
};
