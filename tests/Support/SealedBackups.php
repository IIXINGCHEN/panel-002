<?php

namespace Tests\Support;

use App\Support\Updates\PanelBackupCipher;

/** Locking and opening backups in memory, for tests. */
final class SealedBackups
{
    /** @return resource */
    public static function stream(string $data)
    {
        $stream = fopen('php://memory', 'w+b');
        assert($stream !== false);
        fwrite($stream, $data);
        rewind($stream);

        return $stream;
    }

    public static function lock(string $data, string $public): string
    {
        $locked = '';
        PanelBackupCipher::encrypt(self::stream($data), function (string $piece) use (&$locked) {
            $locked .= $piece;
        }, $public);

        return $locked;
    }

    public static function open(string $locked, string $key): string
    {
        $out = '';
        PanelBackupCipher::decrypt(self::stream($locked), function (string $piece) use (&$out) {
            $out .= $piece;
        }, $key);

        return $out;
    }

    /** A real tar, as PharData writes it, holding $dump as database.dump. */
    public static function tar(string $dump): string
    {
        $path = sys_get_temp_dir().'/sealed-backups-'.bin2hex(random_bytes(8)).'.tar';
        (new \PharData($path))->addFromString('database.dump', $dump);
        $tar = (string) file_get_contents($path);
        unlink($path);

        return $tar;
    }
}
