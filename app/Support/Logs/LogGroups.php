<?php

namespace App\Support\Logs;

use App\Models\LogEntry;
use Illuminate\Support\Collection;

/**
 * Lines that say the same thing with other numbers, names or ids in them,
 * put together: one row for “Deadlock found on order …”, however many orders.
 */
final class LogGroups
{
    /** How many of the newest lines are looked at. */
    public const int LINES = 3000;

    private const int MOST = 100;

    /** Only the start of a very long line is compared. */
    private const int LENGTH = 400;

    /** How many points the chart of each has. */
    private const int POINTS = 24;

    /**
     * What's different from one line to the next. The first part is what to
     * leave as it is: an HTTP status ("GET / 200 in 12ms"), and a code in brackets like SQLSTATE[40001].
     */
    private const string VARIES = <<<'REGEX'
        ~(?:(?<="\ )[1-5]\d\d\b|(?<=\ )[1-5]\d\d(?=\ (?:in\ \d|-\ |\d[\d.]*\ ?ms\b))|\bstatus["']?[=:\ ]+[1-5]\d\d\b|\bHTTP/\d(?:\.\d)?["']?\ [1-5]\d\d\b|\b[A-Z][A-Z_]+\[\w+\])(*SKIP)(*FAIL)
        |\b\d{4}-\d\d-\d\d[T\ ]\d\d:\d\d(?::\d\d)?(?:[.,]\d+)?(?:Z|[+-]\d\d:?\d\d)?
        |\b\d\d/[A-Z][a-z]{2}/\d{4}:\d\d:\d\d:\d\d(?:\ [+-]\d{4})?
        |\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b
        |\b\d{1,3}(?:\.\d{1,3}){3}(?::\d+)?\b
        |\b(?=[a-f]*\d)[0-9a-f]{8,}\b
        |(?<![\w.])[-+]?\d+(?:[.,:]\d+)*(?=(?:[a-zµ%]{1,3})?\b|%)
        ~x
        REGEX;

    /**
     * @param  Collection<int, LogEntry>  $lines
     * @return list<array{key: string, level: string, service: string, parts: list<string|null>, find: string|null, count: int, machines: int, first: int, last: int, points: list<int>, line: string}>
     */
    public static function of(Collection $lines): array
    {
        if ($lines->isEmpty()) {
            return [];
        }
        $from = (int) $lines->min('logged_at');
        $size = max(1, intdiv((int) $lines->max('logged_at') - $from, self::POINTS) + 1);
        $groups = [];
        foreach ($lines as $line) {
            $parts = self::parts($line->message);
            $key = hash('xxh128', $line->level."\0".$line->service."\0".implode("\0", array_map(fn (?string $part) => $part ?? "\1", $parts)));
            $groups[$key] ??= [
                'key' => $key, 'level' => $line->level, 'service' => $line->service, 'parts' => $parts, 'find' => self::find($parts),
                'count' => 0, 'machines' => [], 'first' => $line->logged_at, 'last' => $line->logged_at,
                'points' => array_fill(0, self::POINTS, 0), 'line' => mb_substr($line->message, 0, self::LENGTH),
            ];
            $groups[$key]['count']++;
            $groups[$key]['machines'][$line->machine_id] = true;
            $groups[$key]['first'] = min($groups[$key]['first'], $line->logged_at);
            $groups[$key]['last'] = max($groups[$key]['last'], $line->logged_at);
            $place = min(self::POINTS - 1, intdiv($line->logged_at - $from, $size));
            $groups[$key]['points'] = array_map(fn (int $n, int $i) => $i === $place ? $n + 1 : $n, $groups[$key]['points'], array_keys($groups[$key]['points']));
        }
        usort($groups, fn (array $a, array $b) => [$b['count'], $b['last']] <=> [$a['count'], $a['last']]);

        return array_map(fn (array $group) => [...$group, 'machines' => count($group['machines'])], array_slice($groups, 0, self::MOST));
    }

    /** @return list<string|null> what every line in the group says, with null for what's different */
    public static function parts(string $message): array
    {
        $text = trim(mb_substr(self::said($message), 0, self::LENGTH));
        $kept = preg_split(self::VARIES, $text);
        if ($kept === false) {
            return [$text];
        }
        $parts = [];
        foreach ($kept as $i => $part) {
            if ($i > 0) {
                $parts[] = null;
            }
            if ($part !== '') {
                $parts[] = $part;
            }
        }

        return $parts ?: [''];
    }

    /** The message in a line of JSON, which is what tells one from another. */
    private static function said(string $message): string
    {
        if (str_starts_with($message, '{')) {
            $data = json_decode($message, true);
            $said = is_array($data) ? ($data['msg'] ?? $data['message'] ?? null) : null;
            if (is_string($said) && trim($said) !== '') {
                return $said;
            }
        }

        return $message;
    }

    /**
     * What to search for to find these lines: the longest piece they share.
     *
     * @param  list<string|null>  $parts
     */
    private static function find(array $parts): ?string
    {
        $longest = '';
        foreach ($parts as $part) {
            $part = trim((string) $part);
            if (mb_strlen($part) > mb_strlen($longest)) {
                $longest = $part;
            }
        }

        return mb_strlen($longest) < 3 ? null : mb_substr($longest, 0, 120);
    }
}
