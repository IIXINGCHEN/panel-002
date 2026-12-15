<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daemon_jobs', function (Blueprint $table) {
            $table->index(['machine_id', 'kind', 'created_at']);
        });

        Schema::table('machine_vulnerabilities', function (Blueprint $table) {
            $table->index(['machine_id', 'resolved_at']);
        });

        Schema::table('machine_package_updates', function (Blueprint $table) {
            $table->index(['machine_id', 'security']);
        });
    }

    public function down(): void
    {
        Schema::table('daemon_jobs', function (Blueprint $table) {
            $table->dropIndex(['machine_id', 'kind', 'created_at']);
        });

        Schema::table('machine_vulnerabilities', function (Blueprint $table) {
            $table->dropIndex(['machine_id', 'resolved_at']);
        });

        Schema::table('machine_package_updates', function (Blueprint $table) {
            $table->dropIndex(['machine_id', 'security']);
        });
    }
};
