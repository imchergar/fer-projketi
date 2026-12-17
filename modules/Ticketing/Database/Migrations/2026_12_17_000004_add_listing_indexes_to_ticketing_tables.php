<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticketing_orders', function (Blueprint $table) {
            // Every order list is "newest first, one page at a time", with
            // or without a filter. Pairing the filter column with
            // created_at lets the database read just that page from the
            // index instead of sorting every matching order.
            $table->index('created_at');
            $table->index(['user_id', 'created_at']);
            $table->index(['event_id', 'created_at']);
            $table->index(['fiscalization_status', 'created_at']);

            // Redundant now: it is a prefix of the composite index above.
            $table->dropIndex(['fiscalization_status']);
        });

        // MySQL drops its own implicit foreign key indexes once a composite
        // covers them, but not the explicit ones down() has to recreate.
        foreach (['ticketing_orders_user_id_foreign', 'ticketing_orders_event_id_foreign'] as $index) {
            if (Schema::hasIndex('ticketing_orders', $index)) {
                Schema::table('ticketing_orders', fn (Blueprint $table) => $table->dropIndex($index));
            }
        }

        Schema::table('ticketing_events', function (Blueprint $table) {
            // The public event list is ordered by start date.
            $table->index('starts_at');
        });
    }

    public function down(): void
    {
        Schema::table('ticketing_events', function (Blueprint $table) {
            $table->dropIndex(['starts_at']);
        });

        Schema::table('ticketing_orders', function (Blueprint $table) {
            // MySQL requires an index behind each foreign key, so the
            // single-column ones have to exist before the composites go.
            $table->index('user_id', 'ticketing_orders_user_id_foreign');
            $table->index('event_id', 'ticketing_orders_event_id_foreign');
            $table->index('fiscalization_status');

            $table->dropIndex(['created_at']);
            $table->dropIndex(['user_id', 'created_at']);
            $table->dropIndex(['event_id', 'created_at']);
            $table->dropIndex(['fiscalization_status', 'created_at']);
        });
    }
};
