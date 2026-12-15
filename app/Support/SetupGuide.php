<?php

namespace App\Support;

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;

final class SetupGuide
{
    /**
     * @return array{percent: int, groups: list<array{key: string, title: string, locked: string|null, steps: list<array{key: string, title: string, body: string, href: string, done: bool}>}>}|null
     */
    public static function for(Workspace $workspace, User $user): ?array
    {
        if (self::hidden($workspace, $user)) {
            return null;
        }

        $guide = self::build($workspace, $user);

        return self::complete($guide) ? null : $guide;
    }

    /**
     * @return array{guide: array{percent: int, groups: list<array{key: string, title: string, locked: string|null, steps: list<array{key: string, title: string, body: string, href: string, done: bool}>}>}|null, left: int}
     */
    public static function sidebar(Workspace $workspace, User $user): array
    {
        $summary = self::summary($workspace, $user);
        $guide = self::buildFromSummary($workspace, $user, $summary);
        $left = count(array_filter(
            array_merge(...array_column($guide['groups'], 'steps')),
            fn (array $step) => ! $step['done'],
        ));

        return [
            'guide' => $left === 0 || $summary['hidden'] ? null : $guide,
            'left' => $left,
        ];
    }

    public static function hidden(Workspace $workspace, User $user): bool
    {
        return DB::table('user_workspace')
            ->where('workspace_id', $workspace->id)
            ->where('user_id', $user->id)
            ->whereNotNull('onboarding_dismissed_at')
            ->exists();
    }

    /**
     * @param  array{percent: int}  $guide
     */
    public static function complete(array $guide): bool
    {
        return $guide['percent'] === 100;
    }

    /**
     * @return array{percent: int, groups: list<array{key: string, title: string, locked: string|null, steps: list<array{key: string, title: string, body: string, href: string, done: bool}>}>}
     */
    public static function build(Workspace $workspace, User $user): array
    {
        return self::buildFromSummary($workspace, $user, self::summary($workspace, $user));
    }

    /**
     * @return array{machines: int, backed_up: int, has_monitor: bool, members: int, has_invitation: bool, hidden: bool}
     */
    private static function summary(Workspace $workspace, User $user): array
    {
        $row = DB::selectOne(
            'select
                (select count(*) from machines where workspace_id = ?) as machines,
                (select count(last_backup_at) from machines where workspace_id = ?) as backed_up,
                exists(select 1 from monitors where workspace_id = ?) as has_monitor,
                (select count(*) from user_workspace where workspace_id = ?) as members,
                exists(select 1 from workspace_invitations where workspace_id = ?) as has_invitation,
                exists(select 1 from user_workspace where workspace_id = ? and user_id = ? and onboarding_dismissed_at is not null) as hidden',
            [$workspace->id, $workspace->id, $workspace->id, $workspace->id, $workspace->id, $workspace->id, $user->id],
        );

        $data = is_object($row) ? get_object_vars($row) : [];

        return [
            'machines' => (int) ($data['machines'] ?? 0),
            'backed_up' => (int) ($data['backed_up'] ?? 0),
            'has_monitor' => (bool) ($data['has_monitor'] ?? false),
            'members' => (int) ($data['members'] ?? 0),
            'has_invitation' => (bool) ($data['has_invitation'] ?? false),
            'hidden' => (bool) ($data['hidden'] ?? false),
        ];
    }

    /**
     * @param  array{machines: int, backed_up: int, has_monitor: bool, members: int, has_invitation: bool, hidden: bool}  $summary
     * @return array{percent: int, groups: list<array{key: string, title: string, locked: string|null, steps: list<array{key: string, title: string, body: string, href: string, done: bool}>}>}
     */
    private static function buildFromSummary(Workspace $workspace, User $user, array $summary): array
    {
        $hasMachine = $summary['machines'] > 0;

        $groups = [
            [
                'key' => 'connect',
                'title' => self::t('Connect your servers'),
                'locked' => null,
                'steps' => [
                    self::step('machine', 'Connect a machine', 'Bring a VPS from any provider. What’s already running stays put.', $workspace->url('machines'), $hasMachine),
                    self::step('service', 'Adopt or deploy a service', 'Pick up the apps already on it, or ship a new one.', $workspace->url('services'), $hasMachine && self::managesAService($workspace)),
                ],
            ],
            [
                'key' => 'safe',
                'title' => self::t('Keep it running'),
                'locked' => null,
                'steps' => [
                    self::step('monitor', 'Add a monitor', 'Hear about it when a site or port stops answering.', $workspace->url('monitors'), $summary['has_monitor']),
                    self::step('backups', 'Back up a machine', 'So a bad deploy is one click to undo.', $workspace->url('backups'), $summary['backed_up'] > 0),
                ],
            ],
            [
                'key' => 'team',
                'title' => self::t('Bring your team'),
                'locked' => null,
                'steps' => [
                    self::step('members', 'Invite a teammate', 'Share the workspace, with a role each.', $workspace->url('settings/members'), $summary['members'] > 1 || $summary['has_invitation']),
                    self::step('security', 'Turn on two-factor', 'Or add a passkey and sign in with it.', $workspace->url('settings/security'), $user->hasEnabledTwoFactorAuthentication() || $user->passkeys()->exists()),
                ],
            ],
        ];

        $steps = array_merge(...array_column($groups, 'steps'));
        $done = count(array_filter($steps, fn (array $step) => $step['done']));

        return [
            'percent' => (int) floor($done / count($steps) * 100),
            'groups' => $groups,
        ];
    }

    public static function managesAService(Workspace $workspace): bool
    {
        $query = $workspace->machines()->whereNotNull('inventory');
        $query->whereRaw(
            DB::getDriverName() === 'pgsql' ? 'inventory::text like ?' : 'inventory like ?',
            ['%"managed"%'],
        );

        foreach ($query->select(['inventory'])->cursor() as $machine) {
            $services = is_array($machine->inventory) ? ($machine->inventory['services'] ?? []) : [];
            foreach (is_array($services) ? $services : [] as $service) {
                if (is_array($service) && ($service['details']['managed'] ?? null) === 'true') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array{key: string, title: string, body: string, href: string, done: bool}
     */
    private static function step(string $key, string $title, string $body, string $href, bool $done): array
    {
        return ['key' => $key, 'title' => self::t($title), 'body' => self::t($body), 'href' => $href, 'done' => $done];
    }

    private static function t(string $text): string
    {
        return is_string($line = __($text)) ? $line : $text;
    }
}
