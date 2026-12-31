<?php

namespace App\Support\Explore\Sources;

use App\Support\Explore\Field;
use App\Support\Explore\Measure;
use App\Support\Explore\Source;
use App\Support\Explore\Window;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Who did what in the workspace, as on the Activity page. */
final class ActivitySource extends Source
{
    public const string KEY = 'activity';

    public static function label(): string
    {
        return 'Activity';
    }

    public static function about(): string
    {
        return 'What people, workflows and AI apps did in this workspace.';
    }

    public function days(): int
    {
        return min(intdiv(Window::LONGEST, 86400), max(1, $this->scope->workspace->activityRetentionDays()));
    }

    protected function list(): array
    {
        return [
            new Field('action', 'Action', 'action'),
            new Field('person', 'Person', 'actor_name'),
            new Field('subject', 'What it was done to', 'subject'),
            new Field('through', 'Through', 'source'),
            ...$this->machineFields(),
        ];
    }

    protected function figures(): array
    {
        return [Measure::sum('count()', 'Actions', '1'), Measure::perMinute('rate()', 'Actions a minute', '1')];
    }

    public function rows(Window $window): Builder
    {
        return DB::table('activities')->where('workspace_id', $this->scope->workspace->id)
            ->where('created_at', '>=', now()->setTimestamp($window->from))->where('created_at', '<', now()->setTimestamp($window->to));
    }

    protected function at(): string
    {
        return self::epoch('created_at');
    }
}
