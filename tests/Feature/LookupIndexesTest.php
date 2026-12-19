<?php

use Illuminate\Support\Facades\Schema;

test('the columns other tables look rows up by are indexed, so finding a workspace’s machines doesn’t read every machine', function (string $table, string $column) {
    expect(Schema::hasIndex($table, [$column]))->toBeTrue();
})->with([
    ['machines', 'workspace_id'],
    ['machines', 'machine_policy_id'],
    ['machines', 'backup_destination_id'],
    ['user_workspace', 'user_id'],
    ['machine_vulnerabilities', 'vulnerability_id'],
    ['image_vulnerabilities', 'vulnerability_id'],
    ['daemon_jobs', 'workflow_run_id'],
    ['daemon_jobs', 'agent_fix_id'],
    ['service_samples', 'ts'],
]);
