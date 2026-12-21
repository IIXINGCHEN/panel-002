<?php

namespace App\Support\Integrations\Servers;

/**
 * What a new server can be: where, how big, which system, which SSH keys.
 */
final readonly class ServerPlans
{
    /**
     * @param  list<ServerLocation>  $locations
     * @param  list<ServerType>  $types
     * @param  list<ServerImage>  $images
     * @param  list<SshKey>  $keys
     */
    public function __construct(
        public array $locations,
        public array $types,
        public array $images,
        public array $keys,
        public string $currency,
    ) {}

    public function type(string $name): ?ServerType
    {
        foreach ($this->types as $type) {
            if ($type->name === $name) {
                return $type;
            }
        }

        return null;
    }

    public function image(string $id, ?string $architecture = null): ?ServerImage
    {
        foreach ($this->images as $image) {
            if ($image->id === $id && ($architecture === null || $image->architecture === $architecture)) {
                return $image;
            }
        }

        return null;
    }

    public function location(string $name): ?ServerLocation
    {
        foreach ($this->locations as $location) {
            if ($location->name === $name) {
                return $location;
            }
        }

        return null;
    }

    /**
     * Why a server can't be made like this, by the choice to change.
     *
     * @param  list<string>  $keys
     * @return array{location?: string, type?: string, image?: string, keys?: string}
     */
    public function refusals(string $location, string $type, string $image, array $keys = []): array
    {
        $picked = $this->type($type);
        $system = $this->image($image, $picked?->architecture);

        return array_filter([
            'location' => $this->location($location) === null ? self::t('Pick a location from the list.') : null,
            'type' => $picked === null || ! in_array($location, $picked->locations, true) ? self::t('That server type can’t be made in this location. Pick another.') : null,
            'image' => $system === null || ($picked !== null && $system->architecture !== $picked->architecture) ? self::t('That system doesn’t run on this server type. Pick another.') : null,
            'keys' => array_diff($keys, array_map(fn (SshKey $key) => $key->id, $this->keys)) !== [] ? self::t('One of the SSH keys isn’t in this project any more.') : null,
        ]);
    }

    private static function t(string $text): string
    {
        return is_string($line = __($text)) ? $line : $text;
    }

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        $list = fn (string $key): array => array_values(array_filter((array) ($data[$key] ?? []), 'is_array'));

        return new self(
            array_map(fn (array $l) => new ServerLocation((string) ($l['name'] ?? ''), (string) ($l['city'] ?? ''), (string) ($l['country'] ?? ''), isset($l['zone']) ? (string) $l['zone'] : null), $list('locations')),
            array_map(fn (array $t) => new ServerType(
                (string) ($t['name'] ?? ''),
                (string) ($t['label'] ?? ''),
                (int) ($t['cores'] ?? 0),
                (float) ($t['memoryGb'] ?? 0),
                (int) ($t['diskGb'] ?? 0),
                (string) ($t['cpu'] ?? 'shared'),
                (string) ($t['architecture'] ?? 'x86'),
                (string) ($t['storage'] ?? 'local'),
                array_values(array_map('strval', (array) ($t['locations'] ?? []))),
                array_map(fn ($p) => ['monthly' => (float) ($p['monthly'] ?? 0), 'hourly' => (float) ($p['hourly'] ?? 0)], (array) ($t['prices'] ?? [])),
            ), $list('types')),
            array_map(fn (array $i) => ServerImage::fromArray($i), $list('images')),
            array_map(fn (array $k) => new SshKey((string) ($k['id'] ?? ''), (string) ($k['name'] ?? ''), isset($k['fingerprint']) ? (string) $k['fingerprint'] : null), $list('keys')),
            (string) ($data['currency'] ?? 'EUR'),
        );
    }

    /** @return array{locations: list<array<string, mixed>>, types: list<array<string, mixed>>, images: list<array<string, mixed>>, keys: list<array<string, mixed>>, currency: string} */
    public function toArray(): array
    {
        return [
            'locations' => array_map(fn (ServerLocation $l) => $l->toArray(), $this->locations),
            'types' => array_map(fn (ServerType $t) => $t->toArray(), $this->types),
            'images' => array_map(fn (ServerImage $i) => $i->toArray(), $this->images),
            'keys' => array_map(fn (SshKey $k) => $k->toArray(), $this->keys),
            'currency' => $this->currency,
        ];
    }
}
