<?php

namespace App\Support\Explore;

use App\Models\Workspace;

/**
 * A question as it's sent in: a query, as text or as the builder has it,
 * and the time it's about. The page, the API and the AI tools all come
 * through here.
 */
final class Ask
{
    public const string USUAL_RANGE = '24h';

    public readonly Explore $explore;

    public function __construct(Workspace $workspace)
    {
        $this->explore = new Explore($workspace);
    }

    /**
     * @param  array<mixed>  $input  query or text; range, or from and to; compare; filters to add when the query has the field
     * @return array{answer: array<string, mixed>, query: array<string, mixed>, text: string, full: string, range: string|null, left: list<string>}
     */
    public function answer(array $input): array
    {
        return $this->told($input, $this->explore->cached(...)) ?? throw new ExploreError('This chart didn’t load.');
    }

    /**
     * What the answer was last time, if it's still kept.
     *
     * @param  array<mixed>  $input
     * @return array{answer: array<string, mixed>, query: array<string, mixed>, text: string, full: string, range: string|null, left: list<string>}|null
     */
    public function last(array $input): ?array
    {
        try {
            return $this->told($input, $this->explore->last(...));
        } catch (ExploreError) {
            return null;
        }
    }

    /**
     * @param  array<mixed>  $input
     * @param  \Closure(Query, Window, bool): (array<string, mixed>|null)  $from
     * @return array{answer: array<string, mixed>, query: array<string, mixed>, text: string, full: string, range: string|null, left: list<string>}|null
     */
    private function told(array $input, \Closure $from): ?array
    {
        [$narrower, $window, $query, $range, $left] = $this->about($input);
        $answer = $from($narrower, $window, (bool) ($input['compare'] ?? false));

        return $answer === null ? null : [
            'answer' => $answer,
            'query' => $query->toArray(),
            'text' => QueryText::write($query),
            // With the dashboard's filters in it, for opening just what's shown.
            'full' => QueryText::write($narrower),
            'range' => $range,
            'left' => $left,
        ];
    }

    /**
     * What's asked and for when, checked.
     *
     * @param  array<mixed>  $input
     * @return array{0: Query, 1: Window, 2: Query, 3: string|null, 4: list<string>} the query with the filters on it, when, the query as it was, its range, and the filters it hasn't got the field for
     */
    public function about(array $input): array
    {
        $range = is_string($input['range'] ?? null) ? $input['range'] : null;
        [$asked, $written] = self::read($input);
        $range = $written ?? $range;
        $query = Query::from($asked, $this->explore->scope);
        $source = Sources::make($query->source, $this->explore->scope);
        [$narrower, $left] = $this->with($query, $source, is_array($input['filters'] ?? null) ? $input['filters'] : []);

        $from = $input['from'] ?? null;
        $to = $input['to'] ?? null;
        $window = is_numeric($from) && is_numeric($to) && $written === null
            ? Window::between((int) $from, (int) $to, $source->every((int) $from))
            : Window::last($range ??= self::USUAL_RANGE, $source::EVERY);

        return [$narrower, $window, $query, $range, $left];
    }

    /**
     * @param  array<mixed>  $input
     * @return array{0: array<mixed>, 1: string|null} the query, and the range when the text had one
     */
    public static function read(array $input): array
    {
        if (is_string($input['text'] ?? null) && trim($input['text']) !== '') {
            $read = QueryText::read($input['text']);

            return [$read['query'], $read['range']];
        }

        return [is_array($input['query'] ?? null) ? $input['query'] : [], null];
    }

    /**
     * A dashboard's own filters go on every chart that has the field.
     *
     * @param  array<mixed>  $filters
     * @return array{0: Query, 1: list<string>} and the fields this one hasn't got
     */
    private function with(Query $query, Source $source, array $filters): array
    {
        $left = [];
        $more = [];
        foreach (array_slice(array_values($filters), 0, Query::CONDITIONS) as $filter) {
            $field = is_array($filter) && is_string($filter['field'] ?? null) ? $filter['field'] : '';
            if ($source->field($field) === null) {
                $left[] = $field;
            } else {
                $more[] = $filter;
            }
        }
        if ($more === []) {
            return [$query, $left];
        }

        return [$query->and(Query::from(['source' => $query->source, 'where' => $more], $this->explore->scope)->where), $left];
    }

    /**
     * What a field can be, for picking from: every name when that's known, and
     * the most common of the last day (or whatever the range is) otherwise.
     *
     * @return list<string>
     */
    public function values(string $source, string $field, string $search = '', string $range = self::USUAL_RANGE): array
    {
        $from = Sources::make($source, $this->explore->scope);
        $about = $from->field($field);
        if ($about === null || $about->filterOnly) {
            return [];
        }
        if ($about->kind === 'flag') {
            return ['true', 'false'];
        }
        if ($about->known !== null) {
            $names = [];
            foreach (($about->known)() as $raw) {
                foreach ($about->names($raw) as $name) {
                    $name !== null && $name !== '' && $names[$name] = true;
                }
            }
            $names = array_map(strval(...), array_keys($names));
            natcasesort($names);
        } else {
            $query = Query::from(['source' => $source, 'show' => [$from->measures()['count()'] ?? null ? 'count()' : $from->first()], 'by' => [$field], 'limit' => Query::MOST,
                'where' => $search !== '' && $about->kind === 'text' ? [['field' => $field, 'op' => 'contains', 'value' => $search]] : []], $this->explore->scope);
            $answer = $this->explore->cached($query, Window::last($range, $from::EVERY));
            $names = array_filter(array_map(fn (array $group) => $group['names'][0], $answer['groups']), fn (?string $name) => $name !== null && $name !== '');
        }

        return array_slice(array_values(array_filter($names, fn (string $name) => $search === '' || str_contains(mb_strtolower($name), mb_strtolower($search)))), 0, Query::MOST);
    }
}
