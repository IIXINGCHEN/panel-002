<?php

namespace App\Support\Updates;

/**
 * Follows a tar as it streams past, to tell a whole one from one cut short.
 * It reads each header and skips the file's data by the size it gives, so
 * empty blocks inside a file never count as the two that end the tar. GNU
 * long names and pax headers are skipped the same way. It only ever holds
 * part of one header block.
 */
final class WholeTar
{
    private string $header = '';

    /** Bytes of the current file still to come, padding included. */
    private int $skip = 0;

    /** Empty blocks in a row where a header goes: two end the tar. */
    private int $empty = 0;

    private int $files = 0;

    private bool $broken = false;

    public function add(string $bytes): void
    {
        for ($at = 0, $length = strlen($bytes); $at < $length && ! $this->broken;) {
            if ($this->empty >= 2) {
                // After the end, only the zeros that fill the last record.
                $this->broken = strspn($bytes, "\0", $at) !== $length - $at;

                return;
            }
            $step = $this->skip > 0 ? min($this->skip, $length - $at) : min(512 - strlen($this->header), $length - $at);
            if ($this->skip > 0) {
                $this->skip -= $step;
            } elseif (strlen($this->header .= substr($bytes, $at, $step)) === 512) {
                $this->header($this->header);
                $this->header = '';
            }
            $at += $step;
        }
    }

    /** At least one file, each arrived whole, and then the two empty blocks that end a tar. */
    public function whole(): bool
    {
        return ! $this->broken && $this->files > 0 && $this->empty >= 2;
    }

    private function header(string $block): void
    {
        if (strspn($block, "\0") === 512) {
            $this->empty++;

            return;
        }
        $sum = trim(substr($block, 148, 8), " \0");
        $counted = array_sum(array_map('ord', str_split(substr_replace($block, str_repeat(' ', 8), 148, 8))));
        $size = $this->empty === 0 && preg_match('/^[0-7]{1,7}$/', $sum) === 1 && octdec($sum) === $counted ? self::size(substr($block, 124, 12)) : null;
        $this->broken = $size === null;
        $this->files++;
        $this->skip = intdiv((int) $size + 511, 512) * 512;
    }

    private static function size(string $field): ?int
    {
        if ((ord($field[0]) & 0x80) === 0) {
            $digits = trim($field, " \0");

            return $digits === '' ? 0 : (preg_match('/^[0-7]{1,11}$/', $digits) === 1 ? (int) octdec($digits) : null);
        }
        // Base-256, as GNU tar writes sizes of 8 GiB and more.
        $size = ord($field[0]) & 0x7F;
        for ($i = 1; $i < 12; $i++) {
            if ($size > (PHP_INT_MAX >> 8)) {
                return null;
            }
            $size = ($size << 8) | ord($field[$i]);
        }

        return $size;
    }
}
