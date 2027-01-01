<?php

namespace App\Mcp\Tools\Tag;

use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Tool;
use App\Models\Tag;

final class ListTags extends Tool
{
    public function name(): string
    {
        return 'list_tags';
    }

    public function title(): string
    {
        return 'List tags';
    }

    public function description(): string
    {
        return 'Lists the workspace’s tags: words people put on machines and projects to sort and filter them, like client-acme or edge. A name with a colon, like team:infra, is scoped: a machine or project has one tag per scope at most. Each tag has its id, name, scope, color, description and how many machines and projects carry it; give with_members for which ones. Machine policies and the fleet status page can follow tags.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'with_members' => Schema::boolean('Also list the machines and projects each tag is on.'),
        ]);
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $members = (bool) ($arguments['with_members'] ?? false);
        $query = $context->workspace->tags()->withCount(['machines', 'projects']);

        if ($members) {
            $query->with([
                'machines' => fn ($query) => $query->orderBy('name'),
                'projects' => fn ($query) => $query->orderBy('name'),
            ]);
        }

        return [
            'tags' => $query->get()->map(fn (Tag $tag) => TagRefs::present($tag, $context, $members))->all(),
            'url' => $context->url('/settings/tags'),
        ];
    }
}
