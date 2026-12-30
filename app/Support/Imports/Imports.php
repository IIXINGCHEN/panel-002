<?php

namespace App\Support\Imports;

use App\Jobs\MoveImport;
use App\Jobs\ReadImport;
use App\Models\Activity;
use App\Models\DaemonJob;
use App\Models\Import;
use App\Models\ImportItem;
use App\Models\Machine;
use App\Models\User;
use App\Models\Workspace;
use App\Support\DaemonJobQueue;
use App\Support\Imports\Dokploy\DokployData;
use App\Support\Imports\Dokploy\DokployPreview;
use App\Support\Projects\Placement;
use App\Support\Projects\ProjectNetwork;
use RuntimeException;

/**
 * Starting an import and showing one, for the import page and the MCP tools
 * alike.
 */
final class Imports
{
    /** How long an import is kept: what it read includes every app's secrets, and it's a step on the way to moving, not a record. */
    public const KEEP_DAYS = 7;

    /** How long a moved import keeps what it read (every app's env and passwords) for the steps after moving. */
    public const KEEP_MOVED_DAYS = 30;

    /** How long a read may say it's reading before it counts as stopped. */
    public const READ_MINUTES = 10;

    /**
     * What a deploy an import's move sends is marked with (daemon_jobs.trigger,
     * 16 characters), so it's told apart from anyone's own deploy of a
     * service with the same name.
     */
    public static function trigger(Import|int $import): string
    {
        return 'import:'.($import instanceof Import ? $import->id : $import);
    }

    /** Whether the workspace has a read underway: one at a time, since each can be large. */
    public static function reading(Workspace $workspace): bool
    {
        return Import::query()->where('workspace_id', $workspace->id)->where('status', Import::READING)
            ->where('updated_at', '>=', now()->subMinutes(self::READ_MINUTES))->exists();
    }

    /**
     * Keeps what the import was given and reads it in the background. The
     * caller records it, as the page or the MCP tool it came from.
     *
     * @param  array{url: string, key: string}|array{bundle: string, passphrase: string}  $credentials
     * @param  string  $platform  One of Platform::ALL.
     */
    public static function start(Workspace $workspace, ?User $user, ?Machine $machine, string $source, string $label, array $credentials, string $platform = Platform::DOKPLOY): Import
    {
        $import = Import::query()->forceCreate([
            'workspace_id' => $workspace->id,
            'user_id' => $user?->id,
            'machine_id' => $machine?->id,
            'platform' => $platform,
            'source' => $source,
            'label' => mb_substr($label, 0, 255),
            'status' => Import::READING,
            'credentials' => $credentials,
        ]);
        ReadImport::dispatch($import->id);

        return $import->refresh();
    }

    /**
     * Whether it's moving, or copying data, from what it read: that isn't
     * replaced, and its machine isn't changed, until it's done.
     */
    public static function inUse(Import $import): bool
    {
        return MoveImport::underway($import) || $import->items()->whereIn('data_state', DokployData::BUSY)->exists();
    }

    /**
     * Reads an import again with what it's given anew (the key or the
     * passphrase isn't kept once it's read), keeping what it read until the
     * new read is in. Changes made on the platform since show in what would move.
     *
     * @param  array{url: string, key: string}|array{bundle: string, passphrase: string}  $credentials
     */
    public static function readAgain(Import $import, array $credentials): Import
    {
        $import->forceFill(['status' => Import::READING, 'credentials' => $credentials, 'error' => null, 'error_field' => null])->save();
        ReadImport::dispatch($import->id);

        return $import->refresh();
    }

    /**
     * What the import dialog offers: the machines to move to (those running
     * Dokploy or Coolify first in mind), and the imports to go back to.
     *
     * @return array{machines: list<array{id: int, name: string, platform: string|null}>, imports: list<array<string, mixed>>}
     */
    public static function setup(Workspace $workspace): array
    {
        $installs = Installs::machines($workspace);

        return [
            'machines' => array_values($workspace->machines()->orderBy('name')->get(['id', 'name'])
                ->map(fn (Machine $machine) => ['id' => $machine->id, 'name' => $machine->name, 'platform' => $installs[$machine->id] ?? null])
                ->all()),
            'imports' => self::recent($workspace),
        ];
    }

    /**
     * The workspace's recent imports, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function recent(Workspace $workspace): array
    {
        return array_values(Import::query()->where('workspace_id', $workspace->id)->latest('id')->limit(5)->get()
            ->map(fn (Import $import) => self::present($import))->all());
    }

    /** @return array{id: int, platform: string, source: string, label: string, status: string, error: string|null, errorField: string|null, version: string|null, machine: int|null, cleared: bool, moving: bool, readAt: string|null, createdAt: string|null} */
    public static function present(Import $import): array
    {
        return [
            'id' => $import->id,
            'platform' => $import->platform,
            'source' => $import->source,
            'label' => $import->label,
            'status' => $import->status,
            'error' => $import->error,
            'errorField' => $import->error_field,
            'version' => $import->version,
            'machine' => $import->machine_id,
            'cleared' => self::cleared($import),
            // A move queued or running, before any of its services is deploying: the page keeps looking until it's over.
            'moving' => MoveImport::underway($import),
            'readAt' => $import->read_at?->toIso8601String(),
            'createdAt' => $import->created_at?->toIso8601String(),
        ];
    }

    /**
     * Whether what a read import read has been cleared (a month after it
     * moved: it holds every app's secrets), so it has to be read again
     * before anything more moves. Asked of the stored column, so the
     * snapshot isn't decrypted to find out.
     */
    public static function cleared(Import $import): bool
    {
        return $import->status === Import::READY && $import->getRawOriginal('snapshot') === null;
    }

    public static function clearedMessage(): string
    {
        $line = __('What it read was cleared after :days days, since it holds every app’s secrets. Read it again, then move the rest.', ['days' => (string) self::KEEP_MOVED_DAYS]);

        return is_string($line) ? $line : 'What it read was cleared after '.self::KEEP_MOVED_DAYS.' days. Read it again, then move the rest.';
    }

    /**
     * What would move, once the import is read.
     *
     * @return array{rows: list<array<string, mixed>>, counts: array{ready: int, input: int, skip: int}, projects: int, domains: int, databases: int, warnings: list<string>}|null
     */
    public static function preview(Import $import): ?array
    {
        if ($import->status !== Import::READY || $import->snapshot === null) {
            return null;
        }

        return (new DokployPreview($import->snapshot, $import->workspace, $import->machine, self::own($import), self::pinned($import), Platform::name($import->platform)))->build();
    }

    /**
     * The name each service this import is moving, or has moved, has on the
     * machine, by its preview key: it keeps that name on every run, and
     * nothing else in the import gets it. One that failed keeps its name too,
     * so trying it again replaces what it left rather than making a "-2"
     * beside it, unless the name isn't its own any more.
     *
     * @return array<string, string>
     */
    public static function pinned(Import $import): array
    {
        $machine = $import->machine;
        $pinned = [];
        $items = $import->items()->whereNotNull('service')->whereIn('state', [ImportItem::DEPLOYING, ImportItem::DONE, ImportItem::FAILED])
            ->where('key', 'not like', 'project:%')->where('key', 'not like', 'environment:%')->get(['key', 'service', 'state', 'daemon_job_id']);
        foreach ($items as $item) {
            if (is_string($item->service) && ($item->state !== ImportItem::FAILED || ($machine !== null && self::stillItsName($machine, $item)))) {
                $pinned[$item->key] = $item->service;
            }
        }

        return $pinned;
    }

    /**
     * Whether a service that failed to move can be tried again under its
     * name: its own deploy was the last to that name (or none went out and
     * nothing else has it), and what it left isn't still being taken off,
     * which would take a new copy's data with it.
     */
    private static function stillItsName(Machine $machine, ImportItem $item): bool
    {
        $name = (string) $item->service;
        $latest = DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'deploy')->where('service', $name)->latest()->first(['id']);
        if ($latest !== null ? $latest->id !== $item->daemon_job_id : in_array($name, Placement::taken($machine)['services'], true)) {
            return false;
        }
        $left = array_column(Placement::containers($machine, $name), 'key');

        return $left === [] || ! DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'service_remove')
            ->whereIn('state', ['queued', 'running'])->whereIn('service', $left)->exists();
    }

    /**
     * The apps an import has put on its machine, or is putting there.
     *
     * @return list<string>
     */
    public static function own(Import $import): array
    {
        return array_values(array_filter($import->items()->whereNotNull('service')->where('state', '!=', ImportItem::FAILED)->pluck('service')->all(), 'is_string'));
    }

    /**
     * Where each service of an import stands in moving, by its preview key.
     *
     * @return array<string, array{state: string, service: string|null, error: string|null, project: string|null, data: array{state: string, note: string|null, at: string|null}|null}>
     */
    public static function moves(Import $import): array
    {
        $moves = [];
        foreach ($import->items()->whereNotNull('service')->with('project:id,uid')->get() as $item) {
            $moves[$item->key] = [
                'state' => $item->state,
                'service' => $item->service,
                'error' => $item->error,
                'project' => $item->project?->uid,
                'data' => $item->data_state === null ? null : [
                    'state' => $item->data_state,
                    'note' => $item->data_note,
                    'at' => $item->data_at?->toIso8601String(),
                ],
            ];
        }

        return $moves;
    }

    /**
     * Whether a deploy was cancelled too recently to be sure it stopped: the
     * panel may have stopped waiting while the machine kept going, so it's
     * not taken off until its time is up.
     */
    public static function justCancelled(DaemonJob $job): bool
    {
        return $job->state === 'cancelled' && $job->updated_at?->gt(now()->subSeconds(DaemonJobQueue::DEPLOY_TIMEOUT_SECS + 60)) === true;
    }

    /**
     * A deploy an import started has finished: the service has moved, or it
     * failed and is taken back off its project and the machine, so Dokploy's
     * copy stays the only one and running the import again retries it.
     *
     * A deploy of the service sent since (a retry from the job page, once
     * this one was cancelled) carries the move on, and says how it went: one
     * that worked has moved it, and nothing is taken off; one still going, or
     * cancelled too recently to be sure it stopped, is waited for.
     */
    public static function jobFinished(DaemonJob $job): void
    {
        $item = ImportItem::query()->where('daemon_job_id', $job->id)->with('import.workspace', 'node.machine', 'project')->first();
        if ($item === null || $item->state !== ImportItem::DEPLOYING) {
            return;
        }
        if ($job->state !== 'succeeded') {
            $later = DaemonJob::query()->where('machine_id', $job->machine_id)->where('kind', 'deploy')->where('service', $job->service)
                ->whereKeyNot($job->id)->where('created_at', '>=', $job->created_at)->latest()->get();
            $next = $later->firstWhere('state', 'succeeded') ?? $later->first(fn (DaemonJob $next) => $next->isActive()) ?? $later->first();
            if ($next !== null && ($next->isActive() || self::justCancelled($next))) {
                // Its word settles it, or, cancelled moments ago and maybe still running, a later tidy does.
                $item->forceFill(['daemon_job_id' => $next->id])->save();

                return;
            }
            $job = $next ?? $job;
        }
        if ($job->state === 'succeeded') {
            // Its error was cleared when it went out: one given since (its database moved port) stays.
            $item->forceFill(['state' => ImportItem::DONE, 'daemon_job_id' => $job->id])->save();

            return;
        }

        $message = is_string($job->error['message'] ?? null) ? $job->error['message'] : __('The deploy didn’t finish.');
        // Followed from the last deploy that went out, so trying it again keeps its name.
        $item->forceFill(['state' => ImportItem::FAILED, 'daemon_job_id' => $job->id, 'error' => is_string($message) ? mb_substr($message, 0, 1000) : null])->save();
        $user = $job->user ?? $item->import->user ?? $item->import->workspace->owner;
        $node = $item->node;
        if ($node !== null && $user !== null) {
            foreach (Placement::containers($node->machine, $node->name) as $container) {
                $key = (string) $container['key'];
                try {
                    app(DaemonJobQueue::class)->queue($node->machine, $user, 'service_remove', ['type' => 'service_remove', 'service' => $key, 'delete_data' => true, 'delete_adopted_volumes' => false], $key);
                } catch (RuntimeException) {
                    // The machine went away; the failed release has nothing serving anyway.
                }
            }
            $node->delete();
            if ($item->project !== null) {
                app(ProjectNetwork::class)->sync($item->project, $user);
            }
        }
        Activity::system($item->import->workspace_id, 'import.failed', $item->service, $node?->machine, ['error' => $item->error, 'platform' => $item->import->platform]);
    }
}
