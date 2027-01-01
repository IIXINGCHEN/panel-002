<?php

namespace App\Mcp\Tools\Tag;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\ToolError;
use App\Mcp\Tools\Project\Projects;
use App\Models\Machine;
use App\Models\Project;
use App\Models\Tag;
use App\Support\Tags\Tags;

final class TagRefs
{
    /** @return array<string, mixed> */
    public static function schema(string $description = 'The tag: its id or name (as list_tags shows).'): array
    {
        return Schema::string($description, maxLength: Tags::MAX_NAME);
    }

    public static function find(McpContext $context, mixed $reference): Tag
    {
        $reference = trim((string) $reference);
        if ($reference === '') {
            throw new ToolError('Say which tag: its id or name. list_tags shows them.');
        }

        return Tags::find($context->workspace, $reference)
            ?? throw new ToolError("No tag “{$reference}” in {$context->workspace->name}. list_tags shows them.");
    }

    /**
     * @param  'machine'|'project'  $type
     * @param  list<mixed>  $references
     * @return list<int>
     */
    public static function resources(McpContext $context, string $type, array $references): array
    {
        $ids = [];
        foreach ($references as $reference) {
            $ids[] = $type === 'machine' ? $context->machine($reference)->id : Projects::find($context, $reference)->id;
        }

        return array_values(array_unique($ids));
    }

    /** @return array<string, mixed> */
    public static function present(Tag $tag, McpContext $context, bool $members = false): array
    {
        $out = [
            'id' => $tag->id,
            'name' => $tag->name,
            'scope' => $tag->scope(),
            'color' => $tag->color,
            'description' => $tag->description,
            'machineCount' => $tag->getAttribute('machines_count') ?? $tag->machines()->count(),
            'projectCount' => $tag->getAttribute('projects_count') ?? $tag->projects()->count(),
        ];
        if ($members) {
            $tag->loadMissing([
                'machines' => fn ($query) => $query->orderBy('name'),
                'projects' => fn ($query) => $query->orderBy('name'),
            ]);
            $out['machines'] = $tag->machines->map(fn (Machine $m) => ['id' => $m->id, 'name' => $m->name])->all();
            $out['projects'] = $tag->projects->map(fn (Project $p) => ['id' => $p->uid, 'name' => $p->name])->all();
        }

        return $out;
    }
}
