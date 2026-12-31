<?php

namespace App\Mcp\Tools\Backup;

use App\Http\Controllers\BackupController;
use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\BackupDestination;
use App\Support\Audit\AuditContext;
use App\Support\Backups\BackupRunner;
use Illuminate\Validation\Rule;

final class UpdateBackupSettings extends Tool
{
    public const NONE = 'none';

    public function __construct(private readonly BackupRunner $runner) {}

    public function name(): string
    {
        return 'update_backup_settings';
    }

    public function title(): string
    {
        return 'Change a machine’s backup schedule, destination or how many it keeps';
    }

    public function description(): string
    {
        return 'Sets where a machine’s backups go and how often they run, as the Backups page’s Machines tab does. '
            .'destination: a backup destination’s id or name (list_backup_destinations shows them), or "'.self::NONE.'" to stop sending backups anywhere (which also turns the schedule off). A machine can’t keep its own backups. '
            .'schedule: off, daily or weekly; scheduled backups run once a day or week, at the first hourly check after they’re due. A schedule other than off needs a destination. '
            .'keep: how many backups of each service the machine keeps to restore from ('.BackupRunner::FEWEST_KEPT.' to '.BackupRunner::MOST_KEPT.', '.BackupRunner::KEPT_ON_MACHINE.' unless changed). The snapshot taken before a restore (trigger pre-restore) counts toward it once that restore works; a failed restore’s doesn’t. Lowering it removes the oldest from the machine at its next backup or restore. Only a daemon that supports it can keep a number other than '.BackupRunner::KEPT_ON_MACHINE.' (canChooseKeep says), and it can keep fewer only once each service has backed up since its update (cannotKeepFewer says why not). '
            .'destination_keep: how many backups of each service an S3 destination keeps ('.BackupRunner::FEWEST_KEPT.' to '.BackupRunner::MOST_KEPT.'), or 0 for all of them, which is how it starts. After each backup the machine deletes its own oldest ones there beyond the number, for good; ask the person first, since it can’t be undone. Only backups in its current folder there, sent since its daemon could do this, count or are deleted: never another machine’s, nor its own in an old folder (without its id in the name, or from before a rename). The newest that passed its check always stays. It needs a daemon that supports it (canKeepAtDestination says). '
            .'Give any of them; what you leave out stays as it is, except that picking a destination for a machine that had none turns on daily backups unless you pass a schedule, as the page does. '
            .'Returns the machine’s backup settings afterwards, whether anything changed, and whether it can back up now (a destination still being set up can’t take backups yet). run_backup backs it up straight away.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'machine' => Schema::machine('The machine whose backups to set: its id or name.'),
            'destination' => Schema::string('The backup destination: its id or name, or "'.self::NONE.'" for none.', maxLength: 120),
            'schedule' => Schema::string('How often to back up on their own: off, daily or weekly.', BackupController::SCHEDULES),
            'keep' => Schema::integer('How many backups of each service the machine keeps to restore from.', BackupRunner::FEWEST_KEPT, BackupRunner::MOST_KEPT),
            'destination_keep' => Schema::integer('How many backups of each service an S3 destination keeps, the oldest deleted beyond it; 0 keeps all of them.', 0, BackupRunner::MOST_KEPT),
        ], ['machine']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function idempotent(): bool
    {
        return true;
    }

    public function destructive(): bool
    {
        return true;
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $data = $this->validate($arguments, [
            'machine' => ['required', 'max:120', BackupView::reference()],
            'destination' => ['nullable', 'max:120', BackupView::reference()],
            'schedule' => ['nullable', 'string', Rule::in(BackupController::SCHEDULES)],
            'keep' => ['nullable', 'integer', 'between:'.BackupRunner::FEWEST_KEPT.','.BackupRunner::MOST_KEPT],
            'destination_keep' => ['nullable', 'integer', Rule::in([0, ...range(BackupRunner::FEWEST_KEPT, BackupRunner::MOST_KEPT)])],
        ]);
        if (! isset($data['destination']) && ! isset($data['schedule']) && ! isset($data['keep']) && ! isset($data['destination_keep'])) {
            throw new ToolError('Say what to change: a destination, a schedule, how many to keep, or more than one.');
        }

        $machine = $context->machine($data['machine']);
        $hadDestination = $machine->backup_destination_id !== null;
        $current = $machine->backup_schedule ?? 'off';

        $destination = match (true) {
            ! isset($data['destination']) => $machine->backupDestination,
            mb_strtolower(trim((string) $data['destination'])) === self::NONE => null,
            default => BackupView::findDestination($context, $data['destination']),
        };

        $schedule = $data['schedule'] ?? match (true) {
            $destination === null => 'off',
            ! $hadDestination && $current === 'off' => 'daily',
            default => $current,
        };

        if ($destination?->machine_id === $machine->id) {
            throw new ToolError('A machine can\'t keep its own backups; pick somewhere else.');
        }
        if ($destination === null && $schedule !== 'off') {
            throw new ToolError('Choose where its backups go first.');
        }
        $keep = BackupController::keepAsked($machine, $data['keep'] ?? null);
        if ($keep === false) {
            throw new ToolError(BackupController::cannotChooseKeep($machine));
        }
        if ($keep !== null && $keep < BackupRunner::keeps($machine) && ($why = BackupRunner::cannotKeepFewer($machine)) !== null) {
            throw new ToolError($why);
        }
        $destinationKeep = isset($data['destination_keep']) ? ((int) $data['destination_keep'] ?: null) : BackupRunner::destinationKeepAfter($machine, $destination);
        if (isset($data['destination_keep']) && $destinationKeep !== null && ($why = BackupRunner::cannotKeepAtDestination($machine, $destination)) !== null) {
            throw new ToolError($why);
        }
        $keptBefore = BackupRunner::keeps($machine);

        $machine->forceFill([
            'backup_destination_id' => $destination?->id,
            'backup_schedule' => $schedule,
            'backup_destination_keep' => $destinationKeep,
            'backup_destination_keep_for' => $destinationKeep === null ? null : $destination?->keepKey(),
        ]);
        if ($keep !== null) {
            BackupRunner::keep($machine, $keep);
        }
        $changed = $machine->isDirty(['backup_destination_id', 'backup_schedule', 'backup_keep', 'backup_destination_keep', 'backup_destination_keep_for']);
        if ($changed) {
            $context->record('backups.schedule', $machine->name, $machine, ['schedule' => $schedule, 'destination' => $destination?->name, ...BackupController::keepChange($keptBefore, $keep), ...BackupController::destinationKeepChange($machine)]);
        } else {
            AuditContext::nothingChanged();
        }
        $machine->save();
        $machine->setRelation('backupDestination', $destination);

        return [
            'machine' => BackupView::machine($machine, $this->runner, $context),
            'changed' => $changed,
            'note' => $this->note($destination, $schedule),
        ];
    }

    private function note(?BackupDestination $destination, string $schedule): ?string
    {
        return match (true) {
            $destination !== null && $destination->status !== 'ready' => "{$destination->name} isn't ready yet ({$destination->status}), so backups can’t go there until it is. list_backup_destinations shows its status.",
            $destination !== null && $schedule === 'off' => "Backups go to {$destination->name} when you run one (run_backup); none run on a schedule.",
            default => null,
        };
    }
}
