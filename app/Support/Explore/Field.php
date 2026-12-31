<?php

namespace App\Support\Explore;

use Closure;

/**
 * Something a source's rows can be narrowed down or split by.
 *
 * Most are a column. Some are worked out from one: a machine's tag from its
 * id, an app from its container's name. Those have a `read`, from what the
 * column holds to the name shown (or names: a machine has several tags),
 * and a `known` when every value the column can hold is known beforehand.
 */
final class Field
{
    /**
     * @param  'text'|'number'|'flag'  $kind
     * @param  (Closure(mixed): (string|list<string>|null))|null  $read
     * @param  (Closure(): list<int|string>)|null  $known
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $column,
        public readonly string $kind = 'text',
        public readonly ?Closure $read = null,
        public readonly ?Closure $known = null,
        public readonly bool $filterOnly = false,
    ) {}

    /** @return list<string|null> what a row with this in the column counts under */
    public function names(mixed $raw): array
    {
        if ($this->read !== null) {
            $names = ($this->read)($raw);

            return is_array($names) ? ($names === [] ? [null] : $names) : [$names];
        }
        if ($raw === null || $raw === '') {
            return [null];
        }

        return [match ($this->kind) {
            'flag' => $raw ? 'true' : 'false',
            default => (string) $raw,
        }];
    }

    /** @return list<string> */
    public function ops(): array
    {
        return Query::OPS[$this->kind];
    }
}
