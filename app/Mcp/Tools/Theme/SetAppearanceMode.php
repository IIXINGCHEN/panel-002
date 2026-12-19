<?php

namespace App\Mcp\Tools\Theme;

use App\Enums\WorkspacePermission;
use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\Scopes;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Support\Audit\NotAudited;
use App\Support\Theme\Appearance;
use Illuminate\Validation\Rule;

final class SetAppearanceMode extends Tool
{
    public function name(): string
    {
        return 'set_appearance_mode';
    }

    public function title(): string
    {
        return 'Change appearance';
    }

    public function callTitle(array $arguments): string
    {
        $mode = Appearance::valid($arguments['mode'] ?? null);

        return $mode === null ? $this->title() : 'Change appearance to '.ucfirst($mode);
    }

    public function description(): string
    {
        return 'Switch the person’s own dashboard to light mode, dark mode, or system (it follows their device’s light or dark setting, and changes when the device does). For “Set my theme to system mode”, send mode: system. '
            .'Saves their own choice, as the appearance switch in the dashboard does. It never changes the workspace’s theme or anyone else’s setting. For colours and fonts, use update_dashboard_theme.';
    }

    public function inputSchema(): array
    {
        return Schema::object([
            'mode' => Schema::string('system, light or dark.', Appearance::MODES),
        ], ['mode']);
    }

    public function scope(): string
    {
        return Scopes::WRITE;
    }

    public function permission(): ?WorkspacePermission
    {
        return null;
    }

    public function idempotent(): bool
    {
        return true;
    }

    #[NotAudited('Personal: light, dark or system for your own dashboard')]
    public function handle(McpContext $context, array $arguments): array
    {
        $mode = $this->validate($arguments, [
            'mode' => ['required', 'string', Rule::in(Appearance::MODES)],
        ], [
            'mode.required' => 'Say which mode: system, light or dark.',
            'mode.in' => 'mode must be system, light or dark.',
        ])['mode'];

        // Ask AI runs in the signed-in session, so staff viewing as someone reach this too.
        if (Appearance::viewingAs()) {
            throw new ToolError('You’re viewing as this person, so their appearance setting is off limits. Nothing was saved.');
        }

        $previous = Appearance::saved($context->user);
        Appearance::save($context->user, $mode);
        $forced = Appearance::forcedFor($context->workspace, $context->user);

        return [
            'summary' => ($previous === $mode ? 'Appearance was already ' : 'Appearance set to ').ucfirst($mode)
                .($forced !== null ? ", but the theme keeps it {$forced['mode']}" : ''),
            'previous' => $previous,
            'mode' => $mode,
            'forced' => $forced['mode'] ?? null,
            'forcedBy' => $forced['by'] ?? null,
            'note' => trim(implode(' ', array_filter([
                $mode === 'system' ? 'The dashboard follows their device’s light or dark setting, and changes when it does.' : null,
                $forced !== null ? self::overridden($forced) : null,
            ]))) ?: null,
            'appearanceSettings' => $context->url('/settings/appearance'),
        ];
    }

    /** @param  array{mode: string, by: string}  $forced */
    public static function overridden(array $forced): string
    {
        $theme = $forced['by'] === 'draft' ? 'Their draft theme' : 'The workspace’s theme';

        return "{$theme} is made for {$forced['mode']} mode, so the dashboard shows {$forced['mode']} mode whatever they pick, until the theme changes. Their choice is saved and applies once it does.";
    }
}
