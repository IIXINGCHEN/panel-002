<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Monitoring › Explore and Dashboards: a count of every query and call the
 * apps make (otel_calls), the metrics they send themselves (otel_series and
 * otel_points), the dashboards people build, and alerts on a chart.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('otel_calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('machine_id')->constrained()->cascadeOnDelete();
            $table->string('service', 120);
            $table->string('kind', 10);
            $table->string('target', 120);
            $table->string('name', 160);
            // The five above as one, since together they're longer than MySQL lets an index be.
            $table->char('hash', 32);
            $table->unsignedInteger('at');
            $table->unsignedInteger('calls')->default(0);
            $table->unsignedInteger('errors')->default(0);
            $table->double('total_ms')->default(0);
            foreach (range(1, 12) as $bucket) {
                $table->unsignedInteger('b'.$bucket)->default(0);
            }
            $table->unique(['machine_id', 'hash', 'at']);
            $table->index(['workspace_id', 'at']);
            $table->index('at');
        });

        Schema::create('otel_series', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('machine_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('service', 120);
            $table->string('name', 160);
            $table->string('kind', 10);
            $table->string('unit', 40)->default('');
            $table->string('description', 300)->nullable();
            $table->json('labels')->nullable();
            $table->char('hash', 32);
            $table->timestamp('seen_at')->nullable()->index();
            $table->unique(['workspace_id', 'hash']);
        });

        Schema::create('otel_points', function (Blueprint $table) {
            $table->foreignId('series_id')->constrained('otel_series')->cascadeOnDelete();
            $table->unsignedInteger('at');
            $table->unsignedInteger('n')->default(0);
            $table->double('total')->default(0);
            $table->double('lowest')->nullable();
            $table->double('highest')->nullable();
            $table->primary(['series_id', 'at']);
            $table->index('at');
        });

        Schema::create('chart_dashboards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 80);
            $table->string('description', 200)->nullable();
            $table->string('looks_back', 6)->default('24h');
            $table->unsignedSmallInteger('refresh')->default(60);
            $table->json('filters')->nullable();
            $table->longText('tiles');
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->index(['workspace_id', 'name']);
        });

        Schema::create('chart_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 80);
            $table->json('query');
            $table->string('looks_back', 6);
            $table->string('limit_side', 5);
            $table->double('limit_value');
            $table->unsignedSmallInteger('every')->default(60);
            $table->boolean('paused')->default(false);
            $table->string('state', 10)->default('new');
            $table->unsignedSmallInteger('misses')->default(0);
            $table->double('value')->nullable();
            $table->string('detail', 300)->nullable();
            $table->string('error', 300)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('next_at')->nullable()->index();
            $table->timestamp('changed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('chart_alert_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chart_alert_id')->constrained()->cascadeOnDelete();
            $table->double('value')->nullable();
            $table->string('detail', 300)->nullable();
            $table->string('why', 600)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->index(['chart_alert_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chart_alert_events');
        Schema::dropIfExists('chart_alerts');
        Schema::dropIfExists('chart_dashboards');
        Schema::dropIfExists('otel_points');
        Schema::dropIfExists('otel_series');
        Schema::dropIfExists('otel_calls');
    }
};
