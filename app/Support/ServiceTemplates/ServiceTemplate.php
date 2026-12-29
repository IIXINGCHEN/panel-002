<?php

namespace App\Support\ServiceTemplates;

use App\Models\Machine;
use App\Support\DaemonFacts;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\HostControl;
use InvalidArgumentException;

final readonly class ServiceTemplate
{
    public const KIND_COMPOSE = 'compose';

    public const KIND_APP = 'app';

    // A prebuilt image: nothing fetched or built, one release at a time like an app.
    public const KIND_IMAGE = 'image';

    // An app template with no Dockerfile of its own: Railpack works out the build.
    public const BUILD_RAILPACK = 'railpack';

    public const CATEGORIES = ['Apps', 'Databases', 'Infrastructure', 'Self-hosted', 'Game servers'];

    /**
     * @param  list<array{key: string, label: string, default?: string, secret?: bool, hint?: string, required?: bool, accept?: bool}>  $env
     * @param  array<string, string>  $files
     * @param  list<string>  $setupWarnings
     */
    public function __construct(
        public string $slug,
        public string $name,
        public string $category,
        public string $description,
        public string $icon,
        public string $kind,
        public int $port,
        public bool $web,
        public bool $portEditable,
        public ?string $health,
        public array $env,
        public array $files,
        public ?string $dockerfile,
        public ?string $notes,
        public ?int $healthRetries = null,
        public ?string $compose = null,
        public ?string $build = null,
        public ?string $cloudflareUrl = null,
        public ?string $cloudflareNotes = null,
        public array $setupWarnings = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(string $slug, array $data): self
    {
        foreach (['name', 'category', 'description', 'icon', 'kind', 'port'] as $key) {
            if (! isset($data[$key])) {
                throw new InvalidArgumentException("Service template {$slug} is missing {$key}.");
            }
        }

        $kind = (string) $data['kind'];
        if (! in_array($kind, [self::KIND_COMPOSE, self::KIND_APP, self::KIND_IMAGE], true)) {
            throw new InvalidArgumentException("Service template {$slug} has unknown kind {$kind}.");
        }
        if (! in_array($data['category'], self::CATEGORIES, true)) {
            throw new InvalidArgumentException("Service template {$slug} has unknown category {$data['category']}.");
        }

        $files = $data['files'] ?? [];
        if ($kind === self::KIND_COMPOSE && ! isset($files['compose.yaml'])) {
            throw new InvalidArgumentException("Service template {$slug} needs a compose.yaml.");
        }

        return new self(
            slug: $slug,
            name: (string) $data['name'],
            category: (string) $data['category'],
            description: (string) $data['description'],
            icon: (string) $data['icon'],
            kind: $kind,
            port: (int) $data['port'],
            web: (bool) ($data['web'] ?? false),
            portEditable: (bool) ($data['port_editable'] ?? true),
            health: isset($data['health']) ? (string) $data['health'] : null,
            env: array_values($data['env'] ?? []),
            files: $files,
            dockerfile: isset($data['dockerfile']) ? (string) $data['dockerfile'] : null,
            notes: isset($data['notes']) ? (string) $data['notes'] : null,
            healthRetries: isset($data['health_retries']) ? (int) $data['health_retries'] : null,
            compose: $kind === self::KIND_APP && isset($data['compose']) ? (string) $data['compose'] : null,
            build: $kind === self::KIND_APP && ($data['build'] ?? null) === self::BUILD_RAILPACK ? self::BUILD_RAILPACK : null,
            cloudflareUrl: isset($data['cloudflare_url']) ? (string) $data['cloudflare_url'] : null,
            cloudflareNotes: isset($data['cloudflare_notes']) ? (string) $data['cloudflare_notes'] : null,
            setupWarnings: array_values($data['setup_warnings'] ?? []),
        );
    }

    public function notesFor(?Machine $machine): ?string
    {
        if ($this->notes === null) {
            return null;
        }

        return str_replace('{bridge}', $machine !== null ? DaemonFacts::dockerBridge($machine->facts ?? []) : 'Docker’s bridge address', $this->notes);
    }

    public function isApp(): bool
    {
        return $this->kind === self::KIND_APP;
    }

    /** A prebuilt image, run as an app: no repository. */
    public function isImage(): bool
    {
        return $this->kind === self::KIND_IMAGE;
    }

    /** Built by Railpack from the repository's files, with no Dockerfile. */
    public function railpack(): bool
    {
        return $this->build === self::BUILD_RAILPACK;
    }

    /** Needs the build settings that only newer daemons read. */
    public function needsDeployBuild(): bool
    {
        return $this->isImage() || $this->railpack();
    }

    /** An app that runs the Compose file in its own repository, not a Dockerfile. */
    public function composeFromRepo(): bool
    {
        return $this->compose !== null;
    }

    public function controlsHost(): bool
    {
        // A repository's own Compose file can ask for anything (privileged, the Docker socket, the host's disk).
        if ($this->composeFromRepo()) {
            return true;
        }

        return HostControl::inFiles([...$this->files, (string) $this->dockerfile]);
    }

    /** @return array<string, mixed> */
    public function toPageProps(?Machine $machine = null): array
    {
        return [
            'slug' => $this->slug,
            'name' => $this->name,
            'category' => $this->category,
            'description' => $this->description,
            'icon' => $this->icon,
            'kind' => $this->kind,
            'cloudflareUrl' => $this->cloudflareUrl,
            'cloudflareNotes' => $this->cloudflareNotes,
            'setupWarnings' => $this->setupWarnings,
            'port' => $this->port,
            'web' => $this->web,
            'portEditable' => $this->portEditable,
            'health' => $this->health,
            'compose' => $this->compose,
            'build' => $this->isImage() ? 'image' : ($this->railpack() ? 'railpack' : ($this->composeFromRepo() ? 'compose' : ($this->isApp() ? ($this->dockerfile === 'Dockerfile' ? 'dockerfile' : 'template') : null))),
            'needsUpdate' => $machine !== null && $this->needsDeployBuild() && ! DaemonJobQueue::canDeployBuild($machine),
            'notes' => $this->notesFor($machine),
            'runtimes' => $this->railpack() ? Runtimes::railpackProps() : ($this->isApp() ? Runtimes::props(Runtimes::in($this->files)) : []),
            'env' => array_map(fn (array $field) => [
                'key' => $field['key'],
                'label' => $field['label'],
                'hint' => $field['hint'] ?? null,
                'secret' => (bool) ($field['secret'] ?? false),
                'required' => (bool) ($field['required'] ?? false),
                'accept' => (bool) ($field['accept'] ?? false),
                'generated' => str_starts_with($field['default'] ?? '', '{'),
                'default' => str_starts_with($field['default'] ?? '', '{') ? '' : ($field['default'] ?? ''),
            ], $this->env),
        ];
    }
}
