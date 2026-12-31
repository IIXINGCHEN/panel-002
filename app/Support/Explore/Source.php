<?php

namespace App\Support\Explore;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** One kind of thing the panel has readings of, and what can be asked about it. */
abstract class Source
{
    public const string KEY = '';

    /** The shortest time between two of its readings, in seconds. */
    public const int EVERY = 60;

    /** How many of the time column's units are in a second. */
    protected const int SCALE = 1;

    /** @var array<string, Field>|null */
    private ?array $fields = null;

    /** @var array<string, Measure>|null */
    private ?array $measures = null;

    final public function __construct(protected readonly Scope $scope) {}

    abstract public static function label(): string;

    abstract public static function about(): string;

    /** How far back it goes, in days. */
    abstract public function days(): int;

    /** The same for readings from then: old ones are joined into longer steps. */
    public function every(int $from): int
    {
        return static::EVERY;
    }

    /** @return list<Field> */
    abstract protected function list(): array;

    /** @return list<Measure> */
    abstract protected function figures(): array;

    /** Its rows for this workspace in this time, with nothing picked yet. */
    abstract public function rows(Window $window): Builder;

    /** When a row is from, as SQL: a number, in the units of SCALE. */
    abstract protected function at(): string;

    /** The point on the chart a row belongs to, as SQL. */
    final public function point(Window $window): string
    {
        $step = $window->step * static::SCALE;
        $from = $window->from * static::SCALE;

        return "{$this->at()} - ({$this->at()} - {$from}) % {$step}";
    }

    final public function second(mixed $point): int
    {
        return intdiv((int) $point, static::SCALE);
    }

    /** @return array<string, Field> */
    final public function fields(): array
    {
        return $this->fields ??= array_column(array_map(fn (Field $field) => [$field->key, $field], $this->list()), 1, 0);
    }

    /** A field by name, or one that is only known once it's asked for. */
    public function field(string $key): ?Field
    {
        return $this->fields()[$key] ?? null;
    }

    /** @return array<string, Measure> */
    final public function measures(): array
    {
        return $this->measures ??= array_column(array_map(fn (Measure $measure) => [$measure->key, $measure], $this->figures()), 1, 0);
    }

    public function measure(string $key, Query $query): ?Measure
    {
        return $this->measures()[$key] ?? null;
    }

    /** What to show for a new query: the first figure, split by nothing. */
    public function first(): string
    {
        return (string) array_key_first($this->measures());
    }

    /** Why this can't be asked, when it can't. */
    public function refuse(Query $query, Window $window): ?string
    {
        return null;
    }

    public function connection(): Connection
    {
        return DB::connection();
    }

    /**
     * What the machine a row is from is like.
     *
     * @return list<Field>
     */
    protected function machineFields(string $column = 'machine_id'): array
    {
        $scope = $this->scope;
        $one = fn (string $key, string $label, Closure $read) => new Field($key, $label, $column,
            read: fn (mixed $id) => ($machine = $scope->machine((int) $id)) === null ? null : $read($machine), known: fn () => $scope->machineIds());

        return [
            $one('machine', 'Machine', fn (array $machine) => $machine['name']),
            $one('tag', 'Machine tag', fn (array $machine) => $machine['tags']),
            $one('environment', 'Environment', fn (array $machine) => $machine['environment']),
            $one('provider', 'Provider', fn (array $machine) => $machine['provider']),
            $one('region', 'Region', fn (array $machine) => $machine['region']),
        ];
    }

    /** A date column as unix seconds. */
    protected static function epoch(string $column): string
    {
        return match (DB::connection()->getDriverName()) {
            'pgsql' => "cast(floor(extract(epoch from {$column})) as bigint)",
            'sqlite' => "cast(strftime('%s', {$column}) as integer)",
            default => "timestampdiff(second, '1970-01-01 00:00:00', {$column})",
        };
    }
}
