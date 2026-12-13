<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A service account: a member of one workspace that isn't a person. It never signs in (no email,
 * no password anyone knows), only acts through its API keys, so it has nothing to verify.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A plain column, not a foreign key: adding one would rebuild the users table on SQLite.
        // The workspace removes its service accounts when it's deleted (Workspace::booted).
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('service_for_workspace_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['service_for_workspace_id']);
            $table->dropColumn('service_for_workspace_id');
        });
    }
};
