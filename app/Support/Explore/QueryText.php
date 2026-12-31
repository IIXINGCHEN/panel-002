<?php

namespace App\Support\Explore;

/**
 * A query written as text, a step to a line:
 *
 *     requests
 *     | where app == "checkout" and status >= 500
 *     | show p95(duration), count() by request
 *     | top 10
 *     | last 24h
 *
 * It says the same as the builder does, so the page can show either.
 */
final class QueryText
{
    /** @var list<array{0: string, 1: string, 2: int}> what each piece is, the piece, and where it starts */
    private array $pieces = [];

    private int $next = 0;

    private function __construct(private readonly string $text) {}

    /** @return array{query: array<string, mixed>, range: string|null} */
    public static function read(string $text): array
    {
        return (new self($text))->parse();
    }

    /** @return array{query: array<string, mixed>, range: string|null} */
    private function parse(): array
    {
        $this->cut();
        $query = ['source' => $this->take('word', 'Start with what to look at: '.implode(', ', Sources::keys()).'.'), 'show' => [], 'where' => [], 'by' => []];
        $range = null;
        while ($this->next < count($this->pieces)) {
            $this->take('|', 'Put a | before each step.');
            $at = $this->at();
            $step = mb_strtolower($this->take('word', 'Say what this step does: where, show, top, bottom or last.'));
            switch ($step) {
                case 'where':
                    do {
                        $query['where'][] = $this->condition();
                    } while ($this->word('and'));
                    if ($this->word('or')) {
                        throw new ExploreError('Filters are joined with and. For either of two values, use app in ("one", "two").', $at);
                    }
                    break;
                case 'show':
                case 'summarize':
                    if (! $this->peek('word', 'by')) {
                        do {
                            $query['show'][] = $this->figure();
                        } while ($this->skip(','));
                    }
                    if ($this->word('by')) {
                        do {
                            $query['by'][] = $this->take('word', 'Say what to split by.');
                        } while ($this->skip(','));
                    }
                    break;
                case 'top':
                case 'bottom':
                    $query['limit'] = (int) $this->take('number', "Say how many: {$step} 10.");
                    $query['order'] = $step === 'top' ? 'desc' : 'asc';
                    break;
                case 'last':
                    $range = $this->take('number', 'Say how long: last 24h.');
                    $range .= $this->peek('word') ? $this->take('word', '') : '';
                    if (Window::seconds($range) === null) {
                        throw new ExploreError("“{$range}” isn’t a length of time. Use minutes, hours or days, from 5m to 90d.", $at);
                    }
                    break;
                default:
                    throw new ExploreError(Query::unknown($step, ['where', 'show', 'top', 'bottom', 'last'], "“{$step}” isn’t a step."), $at);
            }
        }

        return ['query' => $query, 'range' => $range];
    }

    private function cut(): void
    {
        // A query pasted from a page can have spaces in it that aren't the ordinary one.
        $patterns = ['space' => '(?:\s|\xC2\xA0|\xE2\x80[\x80-\x8B\xAF]|\xE2\x81[\x9F\xA0]|\xEF\xBB\xBF)+', 'note' => '//[^\n]*', 'string' => '"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'', 'number' => '-?\d+(?:\.\d+)?', 'op' => '==|!=|>=|<=|>|<|=|!contains\b|!in\b', '|' => '\|', '(' => '\(', ')' => '\)', ',' => ',', 'word' => '[A-Za-z_][\w.\-\/]*'];
        $at = 0;
        while ($at < strlen($this->text)) {
            foreach ($patterns as $kind => $pattern) {
                if (preg_match('~\G(?:'.str_replace('~', '\~', $pattern).')~', $this->text, $m, 0, $at) === 1) {
                    if ($kind !== 'space' && $kind !== 'note') {
                        $this->pieces[] = [$kind, $m[0], $at];
                    }
                    $at += strlen($m[0]);

                    continue 2;
                }
            }
            throw new ExploreError('“'.mb_substr(mb_strcut($this->text, $at, 12), 0, 1).'” doesn’t belong here.', $at);
        }
    }

    /** @return array{field: string, op: string, value: mixed} */
    private function condition(): array
    {
        $field = $this->take('word', 'Say which field to filter by.');
        $at = $this->at();
        if ($this->peek('word', 'contains') || $this->peek('word', 'in')) {
            $op = mb_strtolower($this->take('word', ''));
        } else {
            $op = $this->take('op', "Say how to compare {$field}: ==, !=, >, <, contains or in.");
        }
        $op = $op === '=' ? '==' : $op;
        if ($op === 'in' || $op === '!in') {
            $this->take('(', 'Put the values in brackets: ("one", "two").');
            $values = [];
            do {
                $values[] = $this->value($field);
            } while ($this->skip(','));
            $this->take(')', 'Close the bracket after the values.');

            return ['field' => $field, 'op' => $op === 'in' ? '==' : '!=', 'value' => $values];
        }
        if (! in_array($op, ['==', '!=', '>', '>=', '<', '<=', 'contains', '!contains'], true)) {
            throw new ExploreError("Say how to compare {$field}: ==, !=, >, <, contains or in.", $at);
        }

        return ['field' => $field, 'op' => $op, 'value' => $this->value($field)];
    }

    private function value(string $field): string
    {
        [$kind, $piece] = $this->pieces[$this->next] ?? ['', ''];
        if ($kind === 'string') {
            $this->next++;

            return stripslashes(substr($piece, 1, -1));
        }
        if ($kind === 'number' || $kind === 'word') {
            $this->next++;

            return $piece;
        }
        throw new ExploreError("Give a value for {$field}, in quotes.", $this->at());
    }

    private function figure(): string
    {
        $name = $this->take('word', 'Say what to show, like count() or p95(duration).');
        $of = '';
        if ($this->skip('(')) {
            $of = $this->peek('word') ? $this->take('word', '') : '';
            $this->take(')', "Close the bracket after {$name}(.");
        }

        return mb_strtolower($name).'('.$of.')';
    }

    private function at(): int
    {
        return mb_strlen(substr($this->text, 0, $this->pieces[$this->next][2] ?? strlen($this->text)));
    }

    private function peek(string $kind, ?string $piece = null): bool
    {
        $one = $this->pieces[$this->next] ?? null;

        return $one !== null && $one[0] === $kind && ($piece === null || mb_strtolower($one[1]) === $piece);
    }

    private function skip(string $kind): bool
    {
        return $this->peek($kind) && ++$this->next > 0;
    }

    private function word(string $word): bool
    {
        return $this->peek('word', $word) && ++$this->next > 0;
    }

    private function take(string $kind, string $otherwise): string
    {
        if (! $this->peek($kind)) {
            throw new ExploreError($otherwise, $this->at());
        }

        return $this->pieces[$this->next++][1];
    }

    public static function write(Query $query, ?string $range = null): string
    {
        $quote = fn (mixed $value) => is_string($value) ? '"'.addcslashes($value, '"\\').'"' : (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value);
        $lines = [$query->source];
        if ($query->where !== []) {
            $lines[] = '| where '.implode(' and ', array_map(function (array $one) use ($quote): string {
                if (is_array($one['value'])) {
                    return $one['field'].($one['op'] === '==' ? ' in (' : ' !in (').implode(', ', array_map($quote, $one['value'])).')';
                }

                return $one['field'].' '.$one['op'].' '.$quote($one['value']);
            }, $query->where));
        }
        $lines[] = '| show '.implode(', ', $query->show).($query->by === [] ? '' : ' by '.implode(', ', $query->by));
        if ($query->by !== [] && ($query->limit !== Query::USUAL || $query->order === 'asc')) {
            $lines[] = '| '.($query->order === 'asc' ? 'bottom' : 'top').' '.$query->limit;
        }
        if ($range !== null) {
            $lines[] = '| last '.$range;
        }

        return implode("\n", $lines);
    }
}
