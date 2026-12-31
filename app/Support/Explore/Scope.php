<?php

namespace App\Support\Explore;

use App\Models\Machine;
use App\Models\OtelSeries;
use App\Models\Workspace;
use App\Support\Deploys\AppReleases;
use Illuminate\Database\Eloquent\Collection;

/** The workspace a query is about, and what its machines, monitors and metrics are called. */
final class Scope
{
    /** @var array<int, array{name: string, tags: list<string>, environment: string, provider: string|null, region: string|null, memory: int|null}>|null */
    private ?array $machines = null;

    /** @var array<int, string>|null */
    private ?array $monitors = null;

    /** @var array<string, string>|null */
    private ?array $services = null;

    /** @var Collection<int, OtelSeries>|null */
    private ?Collection $series = null;

    public function __construct(public readonly Workspace $workspace) {}

    /** @return array<int, array{name: string, tags: list<string>, environment: string, provider: string|null, region: string|null, memory: int|null}> */
    private function machines(): array
    {
        return $this->machines ??= $this->workspace->machines()->with('tags')->get(['machines.id', 'name', 'environment', 'provider', 'region', 'facts'])
            ->mapWithKeys(fn (Machine $machine) => [$machine->id => [
                'name' => $machine->name,
                'tags' => array_values($machine->tags->pluck('name')->map(strval(...))->all()),
                'environment' => $machine->environment->value,
                'provider' => $machine->provider,
                'region' => $machine->region,
                'memory' => is_numeric($machine->facts['memory_bytes'] ?? null) ? (int) $machine->facts['memory_bytes'] : null,
            ]])->all();
    }

    /** @return list<int> */
    public function machineIds(): array
    {
        return array_keys($this->machines());
    }

    /** @return array{name: string, tags: list<string>, environment: string, provider: string|null, region: string|null, memory: int|null}|null */
    public function machine(int $id): ?array
    {
        return $this->machines()[$id] ?? null;
    }

    /** @return array<int, string> */
    public function monitors(): array
    {
        return $this->monitors ??= $this->workspace->monitors()->pluck('name', 'id')->all();
    }

    /** What a service is called, from the key its readings are kept under. */
    public function service(string $key): string
    {
        if ($this->services === null) {
            $this->services = [];
            foreach ($this->workspace->machines()->get(['machines.id', 'inventory']) as $machine) {
                foreach ((array) ($machine->inventory['services'] ?? []) as $service) {
                    if (is_string($service['key'] ?? null)) {
                        $this->services[$service['key']] = self::app(is_string($service['name'] ?? null) ? $service['name'] : $service['key']);
                    }
                }
            }
        }

        return $this->services[$key] ?? (str_starts_with($key, 'docker:') ? 'removed containers' : self::app((string) preg_replace('/^[a-z]+:/', '', $key)));
    }

    /** An app's name from its container's, and a unit's without .service. */
    public static function app(string $name): string
    {
        $name = ltrim($name, '/');

        return AppReleases::parse($name)['app'] ?? (string) preg_replace(['/^serveros-/', '/\.service$/'], '', $name);
    }

    /** @return Collection<int, OtelSeries> the metrics its apps send, by id */
    public function series(): Collection
    {
        return $this->series ??= OtelSeries::query()->where('workspace_id', $this->workspace->id)->orderBy('id')->get()->keyBy('id');
    }
}
