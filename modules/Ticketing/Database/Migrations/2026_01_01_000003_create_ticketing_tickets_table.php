<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticketing_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('ticketing_orders')->cascadeOnDelete();
            $table->foreignId('event_id')->constrained('ticketing_events')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('code')->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticketing_tickets');
    }
};
