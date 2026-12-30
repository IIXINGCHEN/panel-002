<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A phone someone turned alerts on for, in the ServerOS app.
        Schema::create('push_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->text('token');
            $table->string('app', 100);
            // A build run from Xcode gets its alerts from Apple's sandbox.
            $table->boolean('sandbox')->default(false);
            $table->string('name', 100)->nullable();
            $table->string('locale', 10)->nullable();
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamps();
        });

        // all, problems or none, as alert_emails has it. Null is all.
        Schema::table('user_workspace', function (Blueprint $table) {
            $table->string('alert_phone', 10)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('user_workspace', function (Blueprint $table) {
            $table->dropColumn('alert_phone');
        });
        Schema::dropIfExists('push_devices');
    }
};
