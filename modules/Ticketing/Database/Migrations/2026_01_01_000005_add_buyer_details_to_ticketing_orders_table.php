<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticketing_orders', function (Blueprint $table) {
            // Null for every order placed by a logged-in CRM user (we
            // already know who they are); populated only for guest
            // checkout, where the buyer typed these in by hand and no
            // password/account was created.
            $table->string('buyer_type')->nullable()->after('user_id'); // individual | business
            $table->string('first_name')->nullable()->after('buyer_type');
            $table->string('last_name')->nullable()->after('first_name');
            $table->string('email')->nullable()->after('last_name');
            $table->string('phone')->nullable()->after('email');
            $table->string('address')->nullable()->after('phone');

            // Only set when buyer_type = business - Croatian B2B invoicing
            // needs the company's OIB (tax id) and name on the receipt.
            $table->string('company_name')->nullable()->after('address');
            $table->string('oib', 11)->nullable()->after('company_name');

            // The guest's only way back to their own order confirmation -
            // a random secret appended to the success-page URL, since they
            // have no session to prove ownership with. Null for orders
            // placed by a logged-in user.
            $table->string('guest_token')->nullable()->unique()->after('oib');
        });
    }

    public function down(): void
    {
        Schema::table('ticketing_orders', function (Blueprint $table) {
            $table->dropColumn([
                'buyer_type', 'first_name', 'last_name', 'email', 'phone',
                'address', 'company_name', 'oib', 'guest_token',
            ]);
        });
    }
};
