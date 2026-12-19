<?php

namespace App\Support\Updates;

use Illuminate\Support\Str;

/**
 * A GitHub release body is Markdown from outside the panel. What's new shows
 * only a short plain-text excerpt of it: tags, links, images and formatting
 * are dropped, never rendered, so nothing in a release can inject markup.
 */
final class ReleaseNotes
{
    public static function excerpt(string $markdown, int $limit = 240): string
    {
        $text = Str::substr($markdown, 0, 4000);
        $text = preg_replace('#<(script|style)\b.*?(?:</\1\s*>|$)#is', '', $text) ?? '';
        $text = strip_tags($text);
        $link = '\((?:[^()]|\([^)]*\))*\)';
        $text = preg_replace(['/```.*?(?:```|$)/s', '/!\[[^\]]*\]'.$link.'/', '/\[([^\]]*)\]'.$link.'/', '#https?://\S+#'], ['', '', '$1', ''], $text) ?? '';

        $lines = [];
        $length = 0;
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = preg_replace(['/^\s*(?:[-*+]\s+|\d+\.\s+|>\s*)/', '/,?\s+by\s+@[\w-]+(?:\s*(?:,|and)\s*@[\w-]+)*(?:\s+in)?\s*$/', '/[*`<>]+/'], '', $line) ?? '';
            $line = rtrim(trim($line), '.;:, ');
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
