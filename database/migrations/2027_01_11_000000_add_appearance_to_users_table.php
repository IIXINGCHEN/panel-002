<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('appearance', 16)->nullable();
            // Goes up by one on every save, so the dashboard can tell the newest mode from an older cached page.
            $table->unsignedInteger('appearance_version')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['appearance', 'appearance_version']));
    }
};
