<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticketing_orders', function (Blueprint $table) {
            // Was cascadeOnDelete() - a real DELETE on the user row would
            // have silently taken every one of their orders with it,
            // fiscalized ones included. Users are soft-deleted now (see
            // 2026_12_17_000001_add_soft_deletes_to_users_table), so this
            // foreign key action should never fire during normal use;
            // restrictOnDelete() is the defense-in-depth layer for a raw
            // DELETE or forceDelete() that bypasses that - it fails loudly
            // at the database instead of destroying the record.
            $table->dropForeign(['user_id']);
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ticketing_orders', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }
};
