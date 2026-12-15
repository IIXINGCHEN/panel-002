<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SQLite does not enforce varchar lengths. Rebuilding this table would cascade-delete its attachments.
        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            return;
        }

        Schema::table('tags', function (Blueprint $table) {
            $table->string('name', 141)->change();
            $table->string('key', 141)->change();
        });
    }

    public function down(): void
    {
        // Keep enough room for full legacy values when rolling back this schema change.
    }
};
