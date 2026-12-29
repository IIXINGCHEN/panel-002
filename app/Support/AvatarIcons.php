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
