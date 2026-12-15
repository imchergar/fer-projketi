<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticketing_events', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->timestamp('starts_at');
            $table->decimal('price', 10, 2);
            $table->unsignedInteger('capacity');
            // Denormalised running total, updated atomically via a single
            // conditional UPDATE in TicketPurchaseService. This is what
            // makes "never oversell" possible without row-level locks.
            $table->unsignedInteger('tickets_sold')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticketing_events');
    }
};
