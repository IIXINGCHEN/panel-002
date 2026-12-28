<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->string('icon_path')->nullable();
            // The domain the icon came from.
            $table->string('icon_host')->nullable();
            $table->unsignedTinyInteger('icon_misses')->default(0);
            $table->timestamp('icon_due_at')->nullable()->index();
        });

        // Projects that already exist get their icon too.
        DB::table('projects')->update(['icon_due_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropIndex(['icon_due_at']);
            $table->dropColumn(['icon_path', 'icon_host', 'icon_misses', 'icon_due_at']);
        });
    }
};
