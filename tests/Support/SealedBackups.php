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

    /** Something shaped like a whole tar: 512-byte blocks, then two empty ones. */
    public static function tar(string $content): string
    {
        return str_pad($content, (int) ceil(max(1, strlen($content)) / 512) * 512, "\0").str_repeat("\0", 1024);
    }
}
