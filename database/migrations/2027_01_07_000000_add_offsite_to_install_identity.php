<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('install_identity', function (Blueprint $table) {
            // Where the install's own backups also go, encrypted; null keeps them on the server only.
            // No foreign key: a destination removed from under it should show, not quietly turn sending off.
            $table->unsignedBigInteger('backup_destination_id')->nullable();
            $table->unsignedSmallInteger('backup_offsite_keep')->default(14);
            // Only public halves of recovery keys: the panel can lock backups, not open them.
            $table->string('backup_public_key', 64)->nullable();
            // A new key, until someone proves they saved it.
            $table->string('backup_public_key_pending', 64)->nullable();
            $table->timestamp('backup_offsite_since')->nullable();
            $table->timestamp('backup_offsite_at')->nullable();
            $table->timestamp('backup_offsite_failed_at')->nullable();
            $table->string('backup_offsite_error', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('install_identity', function (Blueprint $table) {
            $table->dropColumn([
                'backup_destination_id', 'backup_offsite_keep', 'backup_public_key', 'backup_public_key_pending',
                'backup_offsite_since', 'backup_offsite_at', 'backup_offsite_failed_at', 'backup_offsite_error',
            ]);
        });
    }
};
