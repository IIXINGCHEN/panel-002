<?php

namespace App\Support\Updates;

use Illuminate\Support\Str;

/**
 * A GitHub release body is Markdown from outside the panel. The panel shows
 * only plain text from it: tags, links, images and formatting are dropped,
 * never rendered, so nothing in a release can inject markup.
 *
 * @phpstan-type Changes array{intro: string|null, changes: list<string>, security: bool}
 */
final class ReleaseNotes
{
    private const MAX_CHANGES = 60;

    /**
     * What a release says it changed, one line each. Text above the first
     * heading or list is the intro: why to update, when someone wrote one.
     *
     * @return Changes
     */
    public static function changes(string $markdown): array
    {
        $markdown = Str::substr($markdown, 0, 20000);
        $changes = [];
        $intro = [];
        $started = false;
        foreach (preg_split('/\R/u', self::plain($markdown)) ?: [] as $raw) {
            if (preg_match('/^\s*#+\s*(?:upgrading|new contributors|dependencies)\b/i', $raw)) {
                break;
            }
            if (preg_match('/^\s*#/', $raw)) {
                $started = true;

                continue;
            }
            // Library bumps say nothing to the person updating.
            if (str_contains($raw, '@dependabot')) {
                continue;
            }
            $line = preg_replace('/\s*\(#\d+\)$/', '', self::line($raw)) ?? '';
            if ($line === '' || preg_match('/^(?:full changelog|everything in this release)\b/i', $line)) {
                continue;
            }
            if (preg_match('/^\s*(?:[-*+]|\d+\.)\s+/', $raw)) {
                $started = true;
                if (count($changes) < self::MAX_CHANGES) {
                    $changes[] = Str::limit($line, 240, '…');
                }
            } elseif (! $started) {
                $intro[] = $line;
            }
        }

        return [
            'intro' => $intro === [] ? null : Str::limit(implode('. ', $intro).'.', 600, '…'),
            'changes' => $changes,
            'security' => preg_match('/\bGHSA(?:-[0-9a-z]{4}){3}\b|^#+\s*security\b/im', $markdown) === 1,
        ];
    }

    /** @return Changes */
    public static function valid(mixed $notes): array
    {
        $notes = is_array($notes) ? $notes : [];

        return [
            'intro' => is_string($notes['intro'] ?? null) ? $notes['intro'] : null,
            'changes' => is_array($notes['changes'] ?? null) ? array_values(array_filter($notes['changes'], is_string(...))) : [],
            'security' => ($notes['security'] ?? false) === true,
        ];
    }

    private static function plain(string $text): string
    {
        $text = preg_replace('#<(script|style)\b.*?(?:</\1\s*>|$)#is', '', $text) ?? '';
        $text = strip_tags($text);
        $link = '\((?:[^()]|\([^)]*\))*\)';

        return preg_replace(['/```.*?(?:```|$)/s', '/!\[[^\]]*\]'.$link.'/', '/\[([^\]]*)\]'.$link.'/', '#https?://\S+#'], ['', '', '$1', ''], $text) ?? '';
    }

    private static function line(string $line): string
    {
        $line = preg_replace(['/^\s*(?:[-*+]\s+|\d+\.\s+|>\s*)/', '/,?\s+by\s+@[\w-]+(?:\s*(?:,|and)\s*@[\w-]+)*(?:\s+in)?\s*$/', '/[*`<>]+/'], '', $line) ?? '';

        return rtrim(trim($line), '.;:, ');
    }

    public static function excerpt(string $markdown, int $limit = 240): string
    {
        $text = self::plain(Str::substr($markdown, 0, 4000));

        $lines = [];
        $length = 0;
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = self::line($line);
            // Everything after these headings is boilerplate.
            if (preg_match('/^#+\s*(?:upgrading|new contributors)\b/i', $line)) {
                break;
            }
            if ($line === '' || preg_match('/^(?:#|full changelog\b)/i', $line)) {
                continue;
            }
            $lines[] = $line;
            $length += Str::length($line) + 2;
            if ($length >= $limit) {
                break;
            }
        }

        return $lines === [] ? '' : Str::limit(implode('. ', $lines).'.', $limit - 1, '…');
    }
}
