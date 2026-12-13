<?php

namespace App\Support\Evidence;

/**
 * Which controls each file in an evidence pack speaks to, for the framework it's for: the SOC 2
 * Trust Services Criteria (2017), or ISO/IEC 27001:2022 Annex A. Evidence for an auditor to read
 * against the workspace's own policies, not a judgement that a control is met.
 */
final class EvidenceControls
{
    /** @return list<array{id: string, name: string, shows: string, files: list<string>}> */
    public static function for(string $framework): array
    {
        $access = 'Every member with their role, two-factor and single sign-on, every API and MCP key with its scopes, and SSH access on each machine.';
        $reviews = 'Access reviews, each person and key marked keep or remove by a named reviewer, and every role change with the role before it.';
        $patches = 'Each known vulnerability on each machine: when ServerOS found it, when it was fixed and how many days that took, against the targets below. What is still open, and what is past its target.';
        $changes = 'Every deploy with who started it and how it ended, and every change to machines, services and settings with who made it, when and from where.';
        $backups = 'Every backup run and how it ended, and every restore.';
        $signIns = 'Each sign-in to the workspace: who, how (password, passkey or single sign-on), whether two-factor was used, and from where.';

        return match ($framework) {
            'iso27001' => [
                ['id' => 'A.5.15', 'name' => 'Access control', 'shows' => $access, 'files' => ['access.csv']],
                ['id' => 'A.5.18', 'name' => 'Access rights', 'shows' => $reviews, 'files' => ['access-reviews.csv', 'changes.csv']],
                ['id' => 'A.8.2', 'name' => 'Privileged access rights', 'shows' => 'Who holds the Owner and Admin roles, and any custom role with their permissions.', 'files' => ['access.csv']],
                ['id' => 'A.8.5', 'name' => 'Secure authentication', 'shows' => $signIns, 'files' => ['sign-ins.csv', 'access.csv']],
                ['id' => 'A.8.8', 'name' => 'Management of technical vulnerabilities', 'shows' => $patches, 'files' => ['patches.csv', 'open-vulnerabilities.csv']],
                ['id' => 'A.8.13', 'name' => 'Information backup', 'shows' => $backups, 'files' => ['backups.csv']],
                ['id' => 'A.8.15', 'name' => 'Logging', 'shows' => 'The workspace’s record, which can’t be edited or deleted, kept for a year.', 'files' => ['changes.csv']],
                ['id' => 'A.8.32', 'name' => 'Change management', 'shows' => $changes, 'files' => ['deploys.csv', 'changes.csv']],
            ],
            default => [
                ['id' => 'CC6.1', 'name' => 'Logical access security', 'shows' => $access, 'files' => ['access.csv', 'sign-ins.csv']],
                ['id' => 'CC6.2', 'name' => 'Registering and authorizing users', 'shows' => 'Members invited, added and removed, and join requests approved or turned down.', 'files' => ['changes.csv', 'access.csv']],
                ['id' => 'CC6.3', 'name' => 'Role-based access and removing it', 'shows' => $reviews, 'files' => ['access-reviews.csv', 'access.csv', 'changes.csv']],
                ['id' => 'CC7.1', 'name' => 'Finding vulnerabilities', 'shows' => $patches, 'files' => ['patches.csv', 'open-vulnerabilities.csv']],
                ['id' => 'CC8.1', 'name' => 'Change management', 'shows' => $changes, 'files' => ['deploys.csv', 'changes.csv']],
                ['id' => 'A1.2', 'name' => 'Backups', 'shows' => $backups, 'files' => ['backups.csv']],
                ['id' => 'A1.3', 'name' => 'Recovery testing', 'shows' => 'Restores run in the period, and how each one ended.', 'files' => ['backups.csv']],
            ],
        };
    }
}
