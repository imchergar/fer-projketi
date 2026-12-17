<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // DELETE /api/users/{user} used to be a real SQL DELETE, which
            // cascaded into every module's own records through their own
            // user_id foreign keys (see the two migrations changing those
            // to restrictOnDelete() instead) - fine for a plain CRM
            // contact, not fine for a user who has orders carrying
            // fiscalized tax records with a statutory retention period.
            // Soft-deleting instead keeps the row (and everything that
            // references it) physically in place; UserController::destroy()
            // still blocks the request up front via UserDeletionGuardRegistry
            // when a module objects, this is the second, structural layer
            // of the same protection.
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
