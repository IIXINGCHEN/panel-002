<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An app or automation someone shared from their workspace for the marketplace. It waits for a
 * review before anyone else sees it; an automation keeps a copy of its workflow as it was shared.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketplace_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // app or automation
            $table->string('kind', 20);
            $table->string('name', 80);
            $table->string('description', 500);
            $table->string('category', 40)->nullable();
            // An app's repository or image
            $table->string('source', 300)->nullable();
            $table->foreignId('workflow_id')->nullable()->constrained()->nullOnDelete();
            $table->json('graph')->nullable();
            // in_review, published or declined
            $table->string('state', 20)->default('in_review')->index();
            $table->string('review_note', 500)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_submissions');
    }
};
