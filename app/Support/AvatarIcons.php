<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** The ready-made pictures for people and workspaces, in public/images/avatars. */
class AvatarIcons
{
    public const NAMES = [
        'antennae', 'beacon', 'headphones', 'shades', 'beanie',
        'horns', 'propeller', 'helmet', 'earmuffs', 'cap',
        'terminal', 'browser', 'chip', 'server', 'floppy',
    ];

    /** The robots, one of which is everyone's picture until they have their own. */
    public const ROBOTS = [
        'antennae', 'beacon', 'headphones', 'shades', 'beanie',
        'horns', 'propeller', 'helmet', 'earmuffs', 'cap',
    ];

    /**
     * The robot a person without a picture gets. It looks random but is always the same one for each person, and
     * people who joined one after another get different ones.
     */
    public static function robotFor(int $id): string
    {
        return self::ROBOTS[($id * 7 + 3) % count(self::ROBOTS)];
    }

    /** Copies the icon in as a person's or workspace's own picture, so replacing and removing it work like an upload. */
    public static function store(string $name, string $folder = 'avatars'): string
    {
        $path = "{$folder}/icon-{$name}-".Str::random(24).'.png';
        Storage::disk('public')->put($path, (string) file_get_contents(public_path("images/avatars/{$name}.png")));

        return $path;
    }

    /** The icon a stored picture came from, or null for an upload. */
    public static function picked(?string $path): ?string
    {
        return preg_match('#^(?:avatars|workspace-logos)/icon-([a-z]+)-#', (string) $path, $match) === 1 ? $match[1] : null;
    }
}
