<?php

namespace App\Support\Theme;

use App\Models\User;
use App\Models\Workspace;
use App\Support\Admin\Impersonation;
use Illuminate\Http\Request;

/** Light, dark or system: the mode each person picks for their own dashboard. */
final class Appearance
{
    public const MODES = ['system', 'light', 'dark'];

    public static function valid(mixed $mode): ?string
    {
        return is_string($mode) && in_array($mode, self::MODES, true) ? $mode : null;
    }

    /** The mode saved on the person's account, or null when they haven't picked one there. */
    public static function saved(User $user): ?string
    {
        return self::valid($user->appearance);
    }

    /**
     * Staff viewing as the person: their saved mode stays theirs. It is neither
     * changed by the staff member's switch nor copied into the staff member's
     * browser. API keys and MCP connections carry no session, so they are
     * never a View as.
     */
    public static function viewingAs(?Request $request = null): bool
    {
        $request ??= app()->bound('request') ? app('request') : null;

        return $request instanceof Request && Impersonation::active($request);
    }

    public static function save(User $user, string $mode): void
    {
        // One atomic update, so two saves never share a version.
        $user->increment('appearance_version', 1, ['appearance' => $mode]);
    }

    /** The mode a theme is made for (--theme-appearance), which the dashboard uses whatever the person picked. */
    public static function forcedBy(?string $css): ?string
    {
        return preg_match('/--theme-appearance\s*:\s*(dark|light)\b/i', (string) $css, $match) === 1 ? strtolower($match[1]) : null;
    }

    /**
     * The mode the theme the person sees is made for: their own draft, or else the published one.
     * None when ?theme=off has turned the theme off in this session: the dashboard then has no
     * theme CSS. API keys and MCP connections carry no session, so the theme is never off for them.
     *
     * @return array{mode: string, by: 'draft'|'published'}|null
     */
    public static function forcedFor(Workspace $workspace, User $user, ?Request $request = null): ?array
    {
        $request ??= app()->bound('request') ? app('request') : null;

        if ($request instanceof Request && DashboardTheme::off($request)) {
            return null;
        }

        $draft = app(DashboardTheme::class)->draftOf($workspace, $user);
        $mode = self::forcedBy($draft ?? $workspace->theme_css);

        return $mode === null ? null : ['mode' => $mode, 'by' => $draft !== null ? 'draft' : 'published'];
    }
}
