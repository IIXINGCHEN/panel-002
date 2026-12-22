<?php

namespace App\Support\Theme;

/** Maps the --ds-* theme variables used by themes and templates onto the new dashboard's --dash-* tokens. */
final class ThemeBridge
{
    /** @var array<string, string> --dash-* token name (without the prefix) => CSS value using a --ds-* variable */
    public const MAP = [
        'fg-primary' => 'var(--ds-text)',
        'fg-secondary' => 'var(--ds-text-secondary)',
        'fg-tertiary' => 'var(--ds-text-muted)',
        'fg-muted' => 'var(--ds-text-muted)',
        'fg-faint' => 'var(--ds-text-faint)',
        'bg-sidebar' => 'var(--ds-sidebar)',
        'bg-ground' => 'var(--ds-sidebar)',
        'bg-main' => 'var(--ds-frame)',
        'bg-canvas' => 'var(--ds-panel)',
        'bg-card' => 'var(--ds-card)',
        'bg-card-footer' => 'var(--ds-subtle)',
        'bg-raised' => 'var(--ds-button-bg, var(--ds-hover))',
        'bg-hover' => 'var(--ds-hover)',
        'bg-well' => 'var(--ds-subtle)',
        'bg-field' => 'var(--ds-field)',
        'bg-field-readonly' => 'var(--ds-subtle)',
        'bg-control' => 'var(--ds-button-bg, var(--ds-card))',
        'bg-tile' => 'var(--ds-subtle)',
        'bg-badge' => 'var(--ds-active)',
        'bg-checkbox' => 'var(--ds-card)',
        'bg-avatar' => 'var(--ds-avatar)',
        'bg-pill' => 'var(--ds-card)',
        'bg-tray' => 'var(--ds-subtle)',
        'bg-tray-panel' => 'var(--ds-card)',
        'edge' => 'var(--ds-border)',
        'edge-cell' => 'var(--ds-divider)',
        'edge-tabs' => 'var(--ds-divider)',
        'edge-card' => 'var(--ds-border)',
        'edge-row' => 'var(--ds-divider)',
        'edge-control' => 'var(--ds-border-strong)',
        'edge-field' => 'var(--ds-border-strong)',
        'edge-strong' => 'var(--ds-border-stronger)',
        'edge-tray' => 'var(--ds-border)',
        'edge-tray-panel' => 'var(--ds-border)',
        'edge-panel' => 'var(--ds-border)',
        'edge-tile' => 'var(--ds-border-strong)',
        'edge-checkbox' => 'var(--ds-border-stronger)',
        'edge-checkbox-hover' => 'var(--ds-border-hover)',
        'tree' => 'var(--ds-border-stronger)',
        'underline' => 'var(--ds-text)',
        'blue' => 'var(--ds-accent)',
        'blue-text' => 'var(--ds-primary-text)',
        'blue-from' => 'var(--ds-primary-bg)',
        'blue-to' => 'var(--ds-primary-bg)',
        'blue-hover-from' => 'var(--ds-primary-bg-hover)',
        'blue-hover-to' => 'var(--ds-primary-bg-hover)',
        'button-from' => 'var(--ds-button-bg, var(--ds-card))',
        'button-to' => 'var(--ds-button-bg, var(--ds-card))',
        'button-text' => 'var(--ds-button-text, var(--ds-text))',
        'button-hover-from' => 'var(--ds-hover)',
        'button-hover-to' => 'var(--ds-hover)',
        'live' => 'var(--ds-green)',
        'deploying' => 'var(--ds-blue)',
        'pending' => 'var(--ds-amber)',
        'down' => 'var(--ds-red)',
        'stopped' => 'var(--ds-text-faint)',
    ];

    /**
     * The bridge rule for a theme, with only the tokens that use a --ds-* variable the theme sets.
     * Empty when the theme sets none of them.
     */
    public static function css(?string $themeCss): string
    {
        if ($themeCss === null || trim($themeCss) === '') {
            return '';
        }

        $lines = [];
        foreach (self::MAP as $token => $value) {
            preg_match_all('/--ds-[a-z-]+/', $value, $matches);
            if (preg_match('/(?<![a-z0-9-])(?:'.implode('|', $matches[0]).')\s*:/i', $themeCss) !== 1) {
                continue;
            }
            $lines[] = "    --dash-{$token}: {$value};";
        }

        return $lines === [] ? '' : ":root {\n".implode("\n", $lines)."\n}";
    }
}
