<?php

namespace App\Support\Machines;

/** Docker's images, volumes and build cache on a machine, as its page lists them. */
final class DockerListing
{
    /**
     * @param  array<string, mixed>  $result  what `docker_resources` answered, or a disk scan's `store`
     * @return array{images: list<array<string, mixed>>, volumes: list<array<string, mixed>>, buildCache: array{size: int, reclaimable: int}}
     */
    public static function from(array $result): array
    {
        $list = fn (string $key) => array_values(array_filter(is_array($result[$key] ?? null) ? $result[$key] : [], 'is_array'));
        $strings = fn (mixed $value) => array_values(array_filter(is_array($value) ? $value : [], 'is_string'));

        return [
            'images' => array_map(fn (array $image) => [
                'id' => (string) ($image['id'] ?? ''),
                'tags' => $strings($image['tags'] ?? null),
                'size' => (int) ($image['size'] ?? 0),
                'created' => is_int($image['created'] ?? null) && $image['created'] > 0 ? date(DATE_ATOM, $image['created']) : null,
                'containers' => $strings($image['containers'] ?? null),
            ], $list('images')),
            'volumes' => array_map(fn (array $volume) => [
                'name' => (string) ($volume['name'] ?? ''),
                'size' => is_int($volume['size'] ?? null) ? $volume['size'] : null,
                'created' => is_string($volume['created'] ?? null) ? $volume['created'] : null,
                'project' => is_string($volume['project'] ?? null) ? $volume['project'] : null,
                'anonymous' => (bool) ($volume['anonymous'] ?? false),
                'containers' => $strings($volume['containers'] ?? null),
            ], $list('volumes')),
            'buildCache' => [
                'size' => (int) ($result['build_cache']['size'] ?? 0),
                'reclaimable' => (int) ($result['build_cache']['reclaimable'] ?? 0),
            ],
        ];
    }
}
