<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('install_identity', function (Blueprint $table) {
            // No foreign key: it outlives the account, so nobody else becomes the installer when that's deleted.
            $table->unsignedBigInteger('installer_id')->nullable();
        });
        DB::table('install_identity')->where('id', 1)->update(['installer_id' => DB::table('users')->min('id')]);
    }

    public function down(): void
    {
        Schema::table('install_identity', function (Blueprint $table) {
            $table->dropColumn('installer_id');
        });
    }
};
