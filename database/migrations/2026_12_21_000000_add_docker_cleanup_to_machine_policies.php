<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('machine_policies', function (Blueprint $table) {
            $table->boolean('docker_cleanup')->default(true)->after('status_page_new');
        });
    }

    public function down(): void
    {
        Schema::table('machine_policies', function (Blueprint $table) {
            $table->dropColumn('docker_cleanup');
        });
    }
};
