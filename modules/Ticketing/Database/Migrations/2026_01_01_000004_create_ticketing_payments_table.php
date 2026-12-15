<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticketing_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained('ticketing_orders')->cascadeOnDelete();

            $table->string('transaction_id')->unique();
            $table->string('method');
            $table->string('card_last4', 4);
            $table->decimal('amount', 10, 2);
            $table->string('currency', 3);

            // The exact data the simulated gateway "returned", and the HMAC
            // signature over it - stored verbatim so the verification step
            // can be independently re-checked later (e.g. during a dispute
            // or audit), exactly like a real gateway's signed webhook
            // payload would be retained.
            $table->json('payload');
            $table->string('signature');
            $table->boolean('verified');

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticketing_payments');
    }
};
