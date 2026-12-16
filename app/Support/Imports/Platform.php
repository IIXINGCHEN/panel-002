<?php

namespace App\Support\Imports;

/**
 * The platforms an import reads from, by the key kept on imports.platform.
 * Dokploy is read through its API or a project it exported; Coolify through
 * its API. Once read, both are the same snapshot (DokploySnapshot), so the
 * preview, the move and the data copy work the same for each.
 */
final class Platform
{
    public const DOKPLOY = 'dokploy';

    public const COOLIFY = 'coolify';

    public const ALL = [self::DOKPLOY, self::COOLIFY];

    /** The platform's name, as people know it. */
    public static function name(?string $platform): string
    {
        return match ($platform) {
            self::COOLIFY => 'Coolify',
            default => 'Dokploy',
        };
    }

    /**
     * How a platform can be read: its API, and for Dokploy a project it exported.
     *
     * @return list<string>
     */
    public static function sources(string $platform): array
    {
        return $platform === self::DOKPLOY ? ['api', 'file'] : ['api'];
    }
}
