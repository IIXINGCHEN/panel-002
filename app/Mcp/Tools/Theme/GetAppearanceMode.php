<?php

namespace App\Mcp\Tools\Theme;

use App\Mcp\McpContext;
use App\Mcp\Tool;
use App\Support\Theme\Appearance;

final class GetAppearanceMode extends Tool
{
    public function name(): string
    {
        return 'get_appearance_mode';
    }

    public function title(): string
    {
        return 'Read the appearance mode';
    }

    public function description(): string
    {
        return 'Whether the person’s own dashboard is in light mode, dark mode or system (it follows their device’s light or dark setting). Also says when the workspace’s theme is made for one mode (--theme-appearance): the dashboard then uses that mode whatever they picked. Change it with set_appearance_mode.';
    }

    public function handle(McpContext $context, array $arguments): array
    {
        $saved = Appearance::saved($context->user);
        $mode = $saved ?? 'system';
        $forced = Appearance::forcedFor($context->workspace, $context->user);

        return [
            'summary' => ucfirst($mode).' mode'.($forced !== null ? ", the theme keeps it {$forced['mode']}" : ''),
            'mode' => $mode,
            'saved' => $saved !== null,
            'forced' => $forced['mode'] ?? null,
            'forcedBy' => $forced['by'] ?? null,
            'note' => trim(implode(' ', array_filter([
                $saved === null ? 'They haven’t picked a mode on their account yet, so each browser uses the one it last picked there, or system.' : null,
                $forced !== null ? SetAppearanceMode::overridden($forced) : null,
            ]))) ?: null,
            'appearanceSettings' => $context->url('/settings/appearance'),
        ];
    }
}
