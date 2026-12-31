<?php

namespace App\Support\Explore;

use App\Support\Explore\Sources\ActivitySource;
use App\Support\Explore\Sources\AppsSource;
use App\Support\Explore\Sources\CallsSource;
use App\Support\Explore\Sources\ChecksSource;
use App\Support\Explore\Sources\JobsSource;
use App\Support\Explore\Sources\LogsSource;
use App\Support\Explore\Sources\MachinesSource;
use App\Support\Explore\Sources\MetricsSource;
use App\Support\Explore\Sources\RequestsSource;
use App\Support\Explore\Sources\SitesSource;
use App\Support\Explore\Sources\TracesSource;

/** Everything Explore can ask about. */
final class Sources
{
    /** @var list<class-string<Source>> */
    public const array ALL = [
        RequestsSource::class, CallsSource::class, TracesSource::class, MetricsSource::class,
        MachinesSource::class, AppsSource::class, LogsSource::class, SitesSource::class,
        ChecksSource::class, JobsSource::class, ActivitySource::class,
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_map(fn (string $class) => $class::KEY, self::ALL);
    }

    public static function make(string $key, Scope $scope): Source
    {
        foreach (self::ALL as $class) {
            if ($class::KEY === $key) {
                return new $class($scope);
            }
        }

        throw new ExploreError($key === '' ? 'Say what to look at first: '.implode(', ', self::keys()).'.' : Query::unknown($key, self::keys(), "There’s nothing called “{$key}” to look at."));
    }

    /**
     * What the page needs to build a query: every source, its figures and its fields.
     *
     * @return list<array<string, mixed>>
     */
    public static function catalogue(Scope $scope): array
    {
        return array_map(function (string $class) use ($scope): array {
            $source = new $class($scope);

            return [
                'key' => $class::KEY,
                'label' => $class::label(),
                'about' => $class::about(),
                'days' => $source->days(),
                'figures' => array_map(fn (Measure $measure) => $measure->toArray(), array_values($source->measures())),
                'fields' => array_map(fn (Field $field) => ['key' => $field->key, 'label' => $field->label, 'kind' => $field->kind, 'filterOnly' => $field->filterOnly], array_values($source->fields())),
            ];
        }, self::ALL);
    }
}
