<?php

namespace App\Support\Imports;

use App\Models\Machine;
use App\Models\Workspace;

/**
 * Where a platform ServerOS imports from runs in a workspace, from what the
 * daemon found on each machine: Dokploy's own container (dokploy/dokploy,
 * a Swarm service named dokploy), or Coolify's (coollabsio/coolify, not its
 * helper, realtime or sentinel images).
 */
final class Installs
{
    /** The platform running on the machine, one of Platform::ALL, or null. */
    public static function on(Machine $machine): ?string
    {
        foreach ((array) ($machine->inventory['services'] ?? []) as $service) {
            if (! is_array($service)) {
                continue;
            }
            $image = self::repository((string) ($service['details']['image'] ?? ''));
            $name = strtolower(ltrim((string) ($service['name'] ?? ''), '/'));
            if ($image === 'dokploy/dokploy' || preg_match('/^dokploy(\.\d+(\.[a-z0-9]+)?)?$/', $name) === 1) {
                return Platform::DOKPLOY;
            }
            if ($image === 'coollabsio/coolify') {
                return Platform::COOLIFY;
            }
        }

        return null;
    }

    /**
     * The workspace's machines that run one, by id.
     *
     * @return array<int, string>
     */
    public static function machines(Workspace $workspace): array
    {
        $found = [];
        foreach ($workspace->machines()->whereNotNull('inventory')->get(['id', 'inventory']) as $machine) {
            if (($platform = self::on($machine)) !== null) {
                $found[$machine->id] = $platform;
            }
        }

        return $found;
    }

    /** An image's repository without its registry or tag: docker.io/coollabsio/coolify:4.7.6 is coollabsio/coolify. */
    private static function repository(string $image): string
    {
        $image = strtolower(trim($image));
        $image = explode('@', $image, 2)[0];
        $parts = explode('/', $image);
        if (count($parts) > 1 && preg_match('/[.:]|^localhost$/', $parts[0]) === 1) {
            array_shift($parts);
        }
        $last = array_pop($parts);
        $parts[] = explode(':', (string) $last, 2)[0];

        return implode('/', $parts);
    }
}
