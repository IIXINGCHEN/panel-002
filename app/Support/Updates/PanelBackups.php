<?php

namespace App\Support\Updates;

use App\Models\BackupDestination;
use App\Models\User;
use App\Support\Edition;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * When the server backs the install up, and how many backups it keeps. The
 * panel only keeps the choice: serveros-panel on the server reads it with
 * panel:backup-schedule and writes its cron from it.
 *
 * Each backup can also be encrypted to a recovery key before it leaves the
 * server. Only the public half of that key is kept here.
 */
final class PanelBackups
{
    public const TIME = '03:17';

    public const KEEP = 14;

    public const OFFSITE_KEEP = 14;

    /** @return array{frequency: 'daily'|'weekly', time: string, weekday: int, keep: int} */
    public static function settings(): array
    {
        $row = DB::table('install_identity')->where('id', 1)->first(['backup_time', 'backup_weekday', 'backup_keep']);
        $time = is_string($row->backup_time ?? null) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $row->backup_time) === 1 ? $row->backup_time : self::TIME;
        $weekday = is_numeric($row->backup_weekday ?? null) ? (int) $row->backup_weekday : null;
        $keep = is_numeric($row->backup_keep ?? null) ? (int) $row->backup_keep : self::KEEP;

        return [
            'frequency' => $weekday === null ? 'daily' : 'weekly',
            'time' => $time,
            'weekday' => $weekday ?? 0,
            'keep' => max(1, min(365, $keep)),
        ];
    }

    /** @param array{frequency: string, time: string, weekday?: int|null, keep: int} $settings */
    public static function save(array $settings): void
    {
        self::row();
        DB::table('install_identity')->where('id', 1)->update([
            'backup_time' => $settings['time'],
            'backup_weekday' => $settings['frequency'] === 'weekly' ? (int) ($settings['weekday'] ?? 0) : null,
            'backup_keep' => $settings['keep'],
        ]);
    }

    /** What serveros-panel reads: "minute hour weekday keep", the weekday a cron field. */
    public static function forServer(): string
    {
        $settings = self::settings();
        [$hour, $minute] = array_map('intval', explode(':', $settings['time']));

        return sprintf('%d %d %s %d', $minute, $hour, $settings['frequency'] === 'weekly' ? (string) $settings['weekday'] : '*', $settings['keep']);
    }

    /**
     * Where backups also go, and how they're locked. The destination is null
     * when none is chosen, or when the chosen one was removed, isn't S3 any
     * more or isn't in a workspace the install's admin owns ($missing says
     * which).
     *
     * @return array{destination: BackupDestination|null, chosen: int|null, missing: bool, keep: int, public_key: string|null, pending_key: string|null, since: CarbonImmutable|null, sent_at: CarbonImmutable|null, failed_at: CarbonImmutable|null, error: string|null}
     */
    public static function offsite(): array
    {
        $row = DB::table('install_identity')->where('id', 1)->first([
            'backup_destination_id', 'backup_offsite_keep', 'backup_public_key', 'backup_public_key_pending',
            'backup_offsite_since', 'backup_offsite_at', 'backup_offsite_failed_at', 'backup_offsite_error',
        ]);
        $chosen = is_numeric($row->backup_destination_id ?? null) ? (int) $row->backup_destination_id : null;
        $destination = $chosen === null ? null : BackupDestination::query()->whereKey($chosen)->where('type', 's3')
            ->whereHas('workspace', fn (Builder $workspace) => $workspace->whereIn('owner_id', self::admins()))->first();
        $keep = is_numeric($row->backup_offsite_keep ?? null) ? (int) $row->backup_offsite_keep : self::OFFSITE_KEEP;
        $text = fn (string $column): ?string => is_string($row->{$column} ?? null) && $row->{$column} !== '' ? $row->{$column} : null;
        $time = fn (string $column): ?CarbonImmutable => ($value = $text($column)) === null ? null : CarbonImmutable::parse($value);

        return [
            'destination' => $destination,
            'chosen' => $chosen,
            'missing' => $chosen !== null && $destination === null,
            'keep' => max(1, min(365, $keep)),
            'public_key' => $text('backup_public_key'),
            'pending_key' => $text('backup_public_key_pending'),
            'since' => $time('backup_offsite_since'),
            'sent_at' => $time('backup_offsite_at'),
            'failed_at' => $time('backup_offsite_failed_at'),
            'error' => $text('backup_offsite_error'),
        ];
    }

    /**
     * A new key's public half, kept aside: backups keep using the current
     * key until someone proves they saved the new one (confirmKey).
     */
    public static function savePendingKey(string $public): void
    {
        self::row();
        DB::table('install_identity')->where('id', 1)->update(['backup_public_key_pending' => $public]);
    }

    /**
     * Makes the pending key the one backups use, if it's still $public: a
     * key made meanwhile is never switched to unchecked. Backups sent before
     * still need the old key.
     */
    public static function confirmKey(string $public): bool
    {
        return DB::table('install_identity')->where('id', 1)->where('backup_public_key_pending', $public)->update([
            'backup_public_key' => $public,
            'backup_public_key_pending' => null,
        ]) === 1;
    }

    /** @return array{frequency: 'daily'|'weekly', time: string, weekday: int, keep: int, updater: bool, offsite: array{key: string|null, pendingKey: string|null}} */
    public static function props(): array
    {
        $offsite = self::offsite();

        return self::settings() + [
            'updater' => PanelUpdates::updaterSeen(),
            'offsite' => [
                'key' => self::fingerprint($offsite['public_key']),
                'pendingKey' => self::fingerprint($offsite['pending_key']),
            ],
        ];
    }

    /** A damaged key shows as no key, so the settings still open and a new one can be made. */
    private static function fingerprint(?string $public): ?string
    {
        try {
            return $public === null ? null : PanelBackupCipher::fingerprint($public);
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * The users who can be the install's admin, as in Edition::installAdmin:
     * an admin, or whoever installed it.
     *
     * @return Builder<User>
     */
    private static function admins(): Builder
    {
        return User::query()->select('id')->where(fn (Builder $user) => $user->where('is_admin', true)->orWhere('id', Edition::installer()));
    }

    private static function row(): void
    {
        DB::table('install_identity')->insertOrIgnore(['id' => 1, 'install_id' => (string) Str::uuid(), 'created_at' => now()]);
    }
}
