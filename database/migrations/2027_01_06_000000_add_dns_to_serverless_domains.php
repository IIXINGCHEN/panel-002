<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('serverless_domains', function (Blueprint $table) {
            // The records ServerOS put in a connected Cloudflare zone for the domain, and how each went.
            $table->json('dns')->nullable()->after('records');
        });
    }

    public function down(): void
    {
        Schema::table('serverless_domains', function (Blueprint $table) {
            $table->dropColumn('dns');
        });
    }
};
