<?php

namespace App\Support\Explore;

/** Figures as people read them, for alerts. The page has the same in charts.ts. */
final class Units
{
    public static function show(?float $value, string $unit): string
    {
        if ($value === null) {
            return 'nothing';
        }

        return match ($unit) {
            'ms' => match (true) {
                abs($value) >= 60000 => self::number($value / 60000).' min',
                abs($value) >= 1000 => self::number($value / 1000).' s',
                default => self::number($value).' ms',
            },
            'percent' => self::number($value).'%',
            'bytes' => self::bytes($value),
            'bytes_per_second' => self::bytes($value).'/s',
            'per_minute' => self::number($value).' a minute',
            default => self::number($value),
        };
    }

    private static function number(float $value): string
    {
        $places = abs($value) >= 100 || $value === floor($value) ? 0 : (abs($value) >= 10 ? 1 : 2);
        $text = number_format($value, $places);

        return $places === 0 ? $text : rtrim(rtrim($text, '0'), '.');
    }

    private static function bytes(float $value): string
    {
        foreach (['B', 'KB', 'MB', 'GB', 'TB'] as $i => $name) {
            if (abs($value) < 1024 ** ($i + 1) || $name === 'TB') {
                return self::number($value / 1024 ** $i).' '.$name;
            }
        }

        return self::number($value);
    }
}
