<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Monitoring › Telemetry: where a workspace sends its traces, metrics and
 * logs (otel_destinations), the collector on each machine that takes in its
 * apps' traces (otel_collectors), and what the Traces page shows: the traces
 * kept (otel_traces) and a count of every request (otel_requests).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('otel_destinations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 80);
            $table->string('endpoint', 500);
            $table->text('headers')->nullable();
            $table->boolean('traces')->default(true);
            $table->boolean('metrics')->default(true);
            $table->boolean('logs')->default(false);
            $table->boolean('panel')->default(false);
            $table->boolean('paused')->default(false);
            $table->json('applies_to')->nullable();
            $table->json('status')->nullable();
            $table->json('cursors')->nullable();
            $table->timestamps();
        });

        Schema::create('otel_collectors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('machine_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('tracer')->default(false);
            $table->string('token_hash', 64)->unique();
            $table->text('token');
            $table->string('deployed_hash', 64)->nullable();
            $table->uuid('job_id')->nullable();
            $table->string('error', 500)->nullable();
            $table->json('delivery')->nullable();
            $table->timestamp('seen_at')->nullable();
            $table->timestamp('trace_at')->nullable();
            $table->timestamps();
        });

        Schema::create('otel_traces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('machine_id')->constrained()->cascadeOnDelete();
            $table->char('trace_id', 32);
            $table->string('service', 120);
            $table->string('name', 160);
            $table->unsignedBigInteger('started_at');
            $table->unsignedBigInteger('duration_us');
            $table->boolean('error')->default(false);
            $table->string('failure', 160)->nullable();
            $table->boolean('entry')->default(true);
            $table->unsignedSmallInteger('span_count');
            $table->longText('spans');
            $table->unique(['workspace_id', 'trace_id', 'machine_id']);
            $table->index(['workspace_id', 'started_at']);
            $table->index(['machine_id', 'service', 'started_at']);
            $table->index('started_at');
        });

        Schema::create('otel_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('machine_id')->constrained()->cascadeOnDelete();
            $table->string('service', 120);
            $table->string('route', 160);
            $table->unsignedSmallInteger('status')->default(0);
            $table->unsignedInteger('at');
            $table->unsignedInteger('requests')->default(0);
            $table->unsignedInteger('errors')->default(0);
            $table->double('total_ms')->default(0);
            foreach (range(1, 12) as $bucket) {
                $table->unsignedInteger('b'.$bucket)->default(0);
            }
            $table->unique(['machine_id', 'service', 'route', 'status', 'at']);
            $table->index(['workspace_id', 'at']);
            $table->index('at');
        });

        // The panel's own traces and logs on a self-hosted install, until the next send.
        Schema::create('otel_panel_events', function (Blueprint $table) {
            $table->id();
            $table->string('signal', 10);
            $table->longText('payload');
            $table->unsignedBigInteger('at');
        });

        // When each step of a job started, so a deploy can be sent as a trace.
        Schema::table('daemon_jobs', fn (Blueprint $table) => $table->json('phases')->nullable());
    }

    public function down(): void
    {
        Schema::table('daemon_jobs', fn (Blueprint $table) => $table->dropColumn('phases'));
        Schema::dropIfExists('otel_panel_events');
        Schema::dropIfExists('otel_requests');
        Schema::dropIfExists('otel_traces');
        Schema::dropIfExists('otel_collectors');
        Schema::dropIfExists('otel_destinations');
    }
};
