<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An access review: someone went through who and what can reach the workspace (members, API and
 * MCP keys, SSH access on machines) and said keep or remove for each. The list is kept as it was
 * that day, so the evidence pack can show it later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reviewer_name', 120);
            $table->json('items');
            $table->unsignedInteger('kept')->default(0);
            $table->unsignedInteger('removed')->default(0);
            $table->text('note')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('access_reviews');
    }
};
