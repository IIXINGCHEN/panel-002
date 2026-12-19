<?php

use App\Enums\Plan;
use App\Models\Workspace;
use App\Support\Logs\LogQuota;

test('today’s kept and dropped lines for many workspaces come from one cache read and match asking each', function () {
    $full = Workspace::factory()->onPlan(Plan::Pro)->create();
    $quiet = Workspace::factory()->onPlan(Plan::Pro)->create();
    LogQuota::take($full, $full->logLinesPerDay() + 7);

    expect(LogQuota::todayFor([$full->id, $quiet->id]))->toBe([
        $full->id => ['kept' => LogQuota::keptToday($full), 'dropped' => LogQuota::droppedToday($full)],
        $quiet->id => ['kept' => 0, 'dropped' => 0],
    ])->and(LogQuota::todayFor([$full->id])[$full->id]['dropped'])->toBe(7)
        ->and(LogQuota::todayFor([]))->toBe([]);
});
