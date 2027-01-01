<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A plain column, not a foreign key: adding one would rebuild the users table on SQLite.
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('last_workspace_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('last_workspace_id');
        });
    }
};
