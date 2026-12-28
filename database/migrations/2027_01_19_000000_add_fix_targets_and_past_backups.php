<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * For evidence packs: how many days a workspace's own policy gives a security fix, and the backups
 * of machines that have left the workspace, which otherwise go with the machine.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', fn (Blueprint $table) => $table->json('fix_targets')->nullable());

        Schema::create('past_backups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            // Which machine it was; there's no key, because the machine is gone.
            $table->unsignedBigInteger('machine_id');
            $table->string('machine_name');
            $table->string('service_name');
            $table->string('trigger', 16);
            $table->string('state', 16);
            $table->unsignedBigInteger('bytes')->nullable();
            $table->string('error', 1000)->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('created_at')->nullable()->index();
            $table->index(['workspace_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('past_backups');
        Schema::table('workspaces', fn (Blueprint $table) => $table->dropColumn('fix_targets'));
    }
};
