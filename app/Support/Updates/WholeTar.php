<?php

namespace App\Support\Updates;

/**
 * Follows a tar as it streams past, to tell a whole one from one cut short.
 * It reads each header and skips the file's data by the size it gives, so
 * empty blocks inside a file never count as the two that end the tar. A
 * size too big for the header comes in base-256 (GNU tar) or in a pax
 * header before the file (pax, as bsdtar and GNU tar --format=posix write
 * it), so both are read. GNU long names and pax headers aren't files. It
 * only ever holds part of one header block, and a pax header's records.
 */
final class WholeTar
{
    /** The most a size can be, so adding the padding can't overflow. */
    private const int MAX_SIZE = PHP_INT_MAX - 511;

    /** Pax records are a few lines; more than this isn't a backup's tar. */
    private const int MAX_RECORDS = 1024 * 1024;

    private string $header = '';

    /** Bytes of the current file still to come, padding included. */
    private int $skip = 0;

    /** Empty blocks in a row where a header goes: two end the tar. */
    private int $empty = 0;

    private int $files = 0;

    private bool $broken = false;

    /** A pax header's records as they arrive, and their length without the padding. */
    private ?string $records = null;

    private int $recordsLength = 0;

    /** The next file's size from a pax header, in place of its own header's. */
    private ?int $nextSize = null;

    /** A long name or pax header came, and the file it's for hasn't yet. */
    private bool $waiting = false;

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
                if ($this->records !== null) {
                    // Only the records, never the padding or a file after them.
                    $this->records .= substr($bytes, $at, min($step, $this->recordsLength - strlen($this->records)));
                    if (strlen($this->records) === $this->recordsLength) {
                        $this->pax();
                    }
                }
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
            // The end came before the file a long name or pax header was for.
            $this->broken = $this->waiting;

            return;
        }
        $sum = trim(substr($block, 148, 8), " \0");
        $counted = array_sum(array_map('ord', str_split(substr_replace($block, str_repeat(' ', 8), 148, 8))));
        $size = $this->empty === 0 && preg_match('/^[0-7]{1,7}$/', $sum) === 1 && octdec($sum) === $counted ? self::size(substr($block, 124, 12)) : null;
        if ($size === null) {
            $this->broken = true;

            return;
        }
        $type = $block[156];
        if (in_array($type, ['L', 'K', 'x'], true)) {
            // GNU long name or link, or a pax header: about the file after it.
            $this->waiting = true;
            if ($type === 'x') {
                if ($size > self::MAX_RECORDS) {
                    $this->broken = true;

                    return;
                }
                $this->records = '';
                $this->recordsLength = $size;
            }
        } elseif ($type !== 'g') {
            // A pax global header isn't a file either. A size in one is ignored on
            // purpose: no tar writes one, and at worst the tar then isn't whole.
            $size = $this->nextSize ?? $size;
            $this->nextSize = null;
            $this->waiting = false;
            $this->files++;
        }
        $this->skip = intdiv($size + 511, 512) * 512;
    }

    /** Reads the size from a pax header's records: "<length> <key>=<value>\n" each. */
    private function pax(): void
    {
        $records = (string) $this->records;
        $this->records = null;
        for ($at = 0, $length = strlen($records); $at < $length;) {
            // Each record ends on the newline its length points to.
            if (preg_match('/\G([1-9]\d{0,6}) ([^=\n]+)=/', $records, $m, 0, $at) !== 1 || ($records[$at + (int) $m[1] - 1] ?? '') !== "\n") {
                $this->broken = true;

                return;
            }
            if ($m[2] === 'size') {
                $value = substr($records, $at + strlen($m[0]), (int) $m[1] - strlen($m[0]) - 1);
                // An empty value takes back a size given before.
                $this->nextSize = $value === '' ? null : self::decimal($value);
                if ($value !== '' && $this->nextSize === null) {
                    $this->broken = true;

                    return;
                }
            }
            $at += (int) $m[1];
        }
    }

    private static function decimal(string $digits): ?int
    {
        // Longer than 19 digits can't be an int; (int) of 19 digits stops at PHP_INT_MAX.
        return preg_match('/^\d{1,19}$/', $digits) === 1 && (int) $digits <= self::MAX_SIZE ? (int) $digits : null;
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

        return $size > self::MAX_SIZE ? null : $size;
    }
}
