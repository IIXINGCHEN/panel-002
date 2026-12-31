<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machines', function (Blueprint $table) {
            // How many backups of each service an S3 destination keeps. Null
            // keeps them all, as before it could be chosen.
            $table->unsignedSmallInteger('backup_destination_keep')->nullable()->after('backup_keep');
            // Fingerprint of the destination the number was chosen for.
            $table->string('backup_destination_keep_for', 64)->nullable()->after('backup_destination_keep');
        });
        Schema::table('backups', function (Blueprint $table) {
            $table->timestamp('removed_from_destination_at')->nullable();
            $table->text('prune_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('machines', function (Blueprint $table) {
            $table->dropColumn(['backup_destination_keep', 'backup_destination_keep_for']);
        });
        Schema::table('backups', function (Blueprint $table) {
            $table->dropColumn(['removed_from_destination_at', 'prune_error']);
        });
    }
};
