<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticketing_tickets', function (Blueprint $table) {
            // Null = not yet used at the door. Set once, on first scan -
            // see TicketController::scan() for the single-use enforcement.
            $table->timestamp('scanned_at')->nullable()->after('code');
        });
    }

    public function down(): void
    {
        Schema::table('ticketing_tickets', function (Blueprint $table) {
            $table->dropColumn('scanned_at');
        });
    }
};
