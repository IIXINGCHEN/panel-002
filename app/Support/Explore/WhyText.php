<?php

namespace App\Support\Explore;

/**
 * The reasons in sentences, for a message about an alert and for an AI. The
 * page has its own, with links and times in the reader's clock.
 *
 * @phpstan-import-type Reasons from Why
 */
final class WhyText
{
    /**
     * @param  Reasons  $why
     * @return list<string>
     */
    public static function lines(array $why): array
    {
        $unit = $why['figure']['unit'];
        $show = fn (?float $value) => Units::show($value, $unit);
        $focus = implode(', ', array_map(fn (array $one) => $one['name'] ?? self::say('no name'), $why['focus']));
        $of = $why['name'] ?? $why['figure']['of'];
        $what = ($of === null ? $why['figure']['label'] : $of.' '.$why['figure']['label']).($focus === '' ? '' : " ({$focus})");
        $then = match ($why['against']) {
            'day' => self::say('at the same time the day before'), 'week' => self::say('at the same time the week before'), 'before' => self::say('before that'), 'after' => self::say('after that'), default => null
        };
        if ($why['verdict'] === 'empty') {
            return [self::say('There are no readings in this time.')];
        }
        if ($why['verdict'] === 'climbing' && $why['climb'] !== null) {
            return array_values(array_filter([
                self::say($why['climb']['perDay'] > 0 ? ':what has climbed steadily, from :from to :to.' : ':what has come down steadily, from :from to :to.', ['what' => $what, 'from' => $show($why['climb']['from']), 'to' => $show($why['climb']['to'])]),
                $why['climb']['fullAt'] === null ? null : self::say('At this rate it’s full in about :days days.', ['days' => max(1, (int) round(($why['climb']['fullAt'] - $why['to']) / 86400))]),
            ]));
        }
        if ($why['verdict'] === 'steady') {
            return [$then === null || $why['usual'] === null || $why['stretch'] !== null
                ? self::say(':what is :value, and nothing in it stands out.', ['what' => $what, 'value' => $show($why['value'])])
                : self::say(':what is :value. It was :usual :then, so nothing out of the ordinary.', ['what' => $what, 'value' => $show($why['value']), 'then' => $then, 'usual' => $show($why['usual'])])];
        }

        return array_values(array_filter([
            self::say($why['up'] ? ':what went up to :value. It was :usual :then.' : ':what went down to :value. It was :usual :then.', ['what' => $what, 'value' => $show($why['value']), 'usual' => $show($why['usual']), 'then' => (string) $then]),
            self::behind($why),
            self::just($why),
            self::beside($why),
            self::logged($why),
        ]));
    }

    /**
     * Which one is behind it, on one line.
     *
     * @param  Reasons  $why
     */
    public static function behind(array $why): ?string
    {
        if ($why['causes'] === []) {
            return $why['even'] === [] ? null : self::say('No single :fields is behind it: it’s much the same across all of them.', ['fields' => mb_strtolower(implode(' / ', $why['even']))]);
        }
        $names = implode(', ', array_column($why['causes'], 'said'));
        // The app a request is part of has no figures of its own here.
        $first = array_values(array_filter($why['causes'], fn (array $one) => $one['share'] !== null || $one['without'] !== null))[0] ?? $why['causes'][0];
        if ($first['share'] !== null) {
            return $first['share'] >= 95 ? self::say('All of it is :names.', ['names' => $names]) : self::say('Most of it is :names.', ['names' => $names]);
        }

        return $first['without'] === null ? self::say('It’s :names.', ['names' => $names])
            : self::say('It’s :names. Without :first it would be :value.', ['names' => $names, 'first' => $first['said'], 'value' => Units::show($first['without'], $why['figure']['unit'])]);
    }

    /**
     * What happened just before.
     *
     * @param  Reasons  $why
     */
    public static function just(array $why): ?string
    {
        $told = array_slice(array_filter($why['events'], fn (array $one) => $one['same'] || $why['causes'] === []), 0, 2);
        if ($told === [] || $why['stretch'] === null) {
            return null;
        }
        $from = $why['stretch']['from'];

        return implode(' ', array_map(function (array $one) use ($from): string {
            $minutes = (int) round(($from - $one['at']) / 60);

            return $minutes < 2 ? self::say('Around when it started: :what.', ['what' => $one['text']]) : self::say(':minutes minutes before it started: :what.', ['minutes' => $minutes, 'what' => $one['text']]);
        }, $told));
    }

    /**
     * The other readings that moved at the same time.
     *
     * @param  Reasons  $why
     */
    public static function beside(array $why): ?string
    {
        $moved = array_slice(array_filter($why['related'], fn (array $one) => $one['moved']), 0, 3);

        return $moved === [] ? null : self::say('Also different then: :list.', ['list' => implode('; ', array_map(
            fn (array $one) => self::say(':what :now, usually :usual', ['what' => $one['title'], 'now' => Units::show($one['now'], $one['unit']), 'usual' => Units::show($one['usual'], $one['unit'])]), $moved))]);
    }

    /**
     * An error that isn't there on an ordinary day.
     *
     * @param  Reasons  $why
     */
    private static function logged(array $why): ?string
    {
        foreach ($why['messages'] as $one) {
            if ($one['new']) {
                return self::say('New in :app’s logs: “:text”.', ['app' => $one['app'], 'text' => $one['text']]);
            }
        }

        return null;
    }

    /** @param  array<string, string|int>  $values */
    public static function say(string $text, array $values = []): string
    {
        $said = __($text, $values);

        return is_string($said) ? $said : $text;
    }
}
