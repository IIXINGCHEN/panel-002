<?php

namespace App\Mcp\Tools\Explore;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Models\ChartDashboard;
use App\Support\Explore\Readout;
use App\Support\Explore\Tiles;
use Illuminate\Support\Facades\DB;

/** @phpstan-import-type Tile from ChartDashboard */
final class UpdateDashboard extends Tool
{
    public function name(): string
    {
        return 'update_dashboard';
    }

    public function title(): string
    {
        return 'Change a dashboard';
    }

    public function description(): string
    {
        return 'Changes a dashboard in Monitoring: adds charts, changes or removes ones on it, puts them in another order, renames it or changes how far back it looks. Everything you leave out stays as it is. get_dashboard has the charts’ ids; charts are written as in create_dashboard.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'dashboard' => Schema::string('The dashboard: its id or its name.', null, 80),
            'name' => Schema::string('A new name.', null, 80),
            'description' => Schema::string('A new line about it.', null, 200),
            'looks_back' => Schema::string('How far back its charts go, like 6h, 24h or 7d.', null, 6),
            'add' => Schema::array(Asking::chart(), 'Charts to put at the end.', Tiles::MOST),
            'change' => Schema::array(Asking::chart(['id' => Schema::string('The chart’s id.', null, 40)], ['id']), 'Charts to change, with only what’s different.', Tiles::MOST),
            'remove' => Schema::array(['type' => 'string'], 'Ids of charts to take off it.', Tiles::MOST),
            'order' => Schema::array(['type' => 'string'], 'Ids of charts to put first, in this order. The rest follow as they were.', Tiles::MOST),
        ], ['dashboard']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function callTitle(array $arguments): string
    {
        $what = array_filter([
            ($add = count((array) ($arguments['add'] ?? []))) > 0 ? 'add '.$add.($add === 1 ? ' chart' : ' charts') : null,
            ($change = count((array) ($arguments['change'] ?? []))) > 0 ? 'change '.$change : null,
            ($remove = count((array) ($arguments['remove'] ?? []))) > 0 ? 'take off '.$remove : null,
        ]);

        return $this->title().($what === [] ? '' : ': '.implode(', ', $what));
    }

    public function preview(McpContext $context, array $arguments): array
    {
        $found = Asking::dashboard($context, $arguments['dashboard'] ?? null);
        [$changes, $marks, $gone] = $this->changes($context, $found, $arguments);
        $new = array_values(array_filter($changes['tiles'], fn (array $tile) => isset($marks[$tile['id']])));

        return Shown::dashboard($changes['name'], $changes['tiles'], Readout::of($context->workspace, $new, $changes['looks_back'], $found->filters ?? []), $marks, $gone);
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $reference = Asking::dashboard($context, $arguments['dashboard'] ?? null);
        [$found, $marks] = DB::transaction(function () use ($context, $reference, $arguments): array {
            $found = $context->workspace->chartDashboards()->lockForUpdate()->findOrFail($reference->id);
            [$changes, $marks] = $this->changes($context, $found, $arguments);
            $found->fill([...$changes, 'version' => $found->version + 1])->save();

            return [$found, $marks];
        });
        $context->record('chart_dashboard.update', $found->name);
        $new = array_values(array_filter($found->tiles, fn (array $tile) => isset($marks[$tile['id']])));

        return [
            'id' => $found->id, 'name' => $found->name, 'url' => $context->workspace->url('/monitors/dashboards/'.$found->id),
            'charts' => count($found->tiles), 'changed' => Readout::of($context->workspace, $new, $found->looks_back, $found->filters ?? []),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{0: array{name: string, description: string|null, looks_back: string, tiles: list<Tile>}, 1: array<string, 'new'|'changed'>, 2: list<string>} what it would be, which charts are new or different, and the titles of the ones that go
     */
    private function changes(McpContext $context, ChartDashboard $found, array $arguments): array
    {
        $data = $this->validate(Asking::named($arguments, 'add', 'change'), [
            'dashboard' => ['required', 'max:80'],
            'name' => ['nullable', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:200'],
            'looks_back' => ['nullable', 'string', 'max:6'],
            ...Asking::rules('add', true),
            ...Asking::rules('change', false),
            'change.*.id' => ['required', 'string', 'max:40'],
            'remove' => ['nullable', 'array', 'max:'.Tiles::MOST],
            'remove.*' => ['string', 'max:40'],
            'order' => ['nullable', 'array', 'max:'.Tiles::MOST],
            'order.*' => ['string', 'max:40'],
        ]);
        $tiles = array_column($found->tiles, null, 'id');
        $changes = array_column($data['change'] ?? [], null, 'id');
        $remove = $data['remove'] ?? [];
        $order = $data['order'] ?? [];
        $unknown = array_diff([...array_map(strval(...), array_keys($changes)), ...$remove, ...$order], array_map(strval(...), array_keys($tiles)));
        if ($unknown !== []) {
            throw new ToolError('There’s no chart '.implode(', ', $unknown).' on this dashboard. get_dashboard has their ids.');
        }
        if (blank($data['name'] ?? null) && ! isset($data['description']) && blank($data['looks_back'] ?? null) && $changes === [] && $remove === [] && $order === [] && ($data['add'] ?? []) === []) {
            throw new ToolError('Say what to change: add, change, remove, order, name, description or looks_back.');
        }

        $marks = $gone = [];
        foreach ($remove as $id) {
            $gone[] = $tiles[$id]['title'];
            unset($tiles[$id]);
        }
        foreach ($changes as $id => $change) {
            if (isset($tiles[$id])) {
                $tiles[$id] = self::changed($tiles[$id], $change);
                $marks[$id] = 'changed';
            }
        }
        $first = [];
        foreach ($order as $id) {
            isset($tiles[$id]) && $first[$id] = $tiles[$id];
        }
        $kept = array_values($first + $tiles);
        $add = Asking::tiles(array_values($data['add'] ?? []), $context->workspace);
        $all = Asking::told(fn () => Tiles::check([...$kept, ...$add], $context->workspace, $found->tiles));
        foreach (array_slice($all, count($kept)) as $tile) {
            $marks[$tile['id']] = 'new';
        }

        return [[
            'name' => filled($data['name'] ?? null) ? trim($data['name']) : $found->name,
            'description' => $data['description'] ?? $found->description,
            'looks_back' => Asking::looksBack($data['looks_back'] ?? null) ?? $found->looks_back,
            'tiles' => $all,
        ], $marks, $gone];
    }

    /**
     * @param  array<string, mixed>  $tile
     * @param  array<string, mixed>  $change
     * @return array<string, mixed>
     */
    private static function changed(array $tile, array $change): array
    {
        return [
            ...$tile,
            ...array_filter(['title' => $change['title'] ?? null, 'w' => $change['width'] ?? null, 'h' => $change['height'] ?? null, 'about' => $change['about'] ?? null], fn (mixed $value) => $value !== null),
            ...($tile['kind'] === 'note'
                ? (isset($change['note']) ? ['text' => $change['note']] : [])
                : array_filter(['ask' => $change['query'] ?? null, 'chart' => $change['chart'] ?? null, 'range' => $change['range'] ?? null], fn (mixed $value) => $value !== null && $value !== '')),
        ];
    }
}
