<?php

use App\Support\Updates\WholeTar;

/** A tar header for $name, with $size as its raw 12-byte size field. */
function tarHeader(string $name, string $type, string $size): string
{
    $header = str_pad($name, 100, "\0").str_pad('0000644', 8, "\0").str_repeat(str_pad('0000000', 8, "\0"), 2)
        .$size.str_pad('00000000000', 12, "\0").str_repeat(' ', 8).$type.str_repeat("\0", 100)."ustar\x0000".str_repeat("\0", 247);

    return substr_replace($header, sprintf("%06o\0 ", array_sum(array_map('ord', str_split($header)))), 148, 8);
}

function tarEntry(string $name, string $type, string $data, ?string $size = null): string
{
    return tarHeader($name, $type, $size ?? sprintf("%011o\0", strlen($data))).str_pad($data, (int) ceil(strlen($data) / 512) * 512, "\0");
}

function paxHeader(string $records, string $type = 'x'): string
{
    return tarEntry('PaxHeader/database.dump', $type, $records);
}

function paxRecord(string $key, string $value): string
{
    $rest = " {$key}={$value}\n";
    for ($length = strlen($rest) + 1; strlen($length.$rest) !== $length; $length++);

    return $length.$rest;
}

/** 2048 bytes that start with two empty blocks: read with the wrong size, they end the tar there. */
function tarData(): string
{
    return str_repeat("\0", 1024).random_bytes(1024);
}

function tarEnd(): string
{
    return str_repeat("\0", 1024);
}

function isWholeTar(string $bytes): bool
{
    $tar = new WholeTar;
    array_map($tar->add(...), str_split($bytes, 700));

    return $tar->whole();
}

test('a pax header gives the size of the file after it, as for one of 8 GiB or more', function () {
    $data = tarData();
    $pax = fn (string $size) => paxHeader(paxRecord('path', 'database.dump').paxRecord('size', $size));
    // A size too big for the header leaves 0 there; the pax header has the real one.
    $file = tarHeader('database.dump', '0', sprintf("%011o\0", 0));

    expect(isWholeTar($pax('2048').$file.$data.tarEnd()))->toBeTrue()
        ->and(isWholeTar($file.$data.tarEnd()))->toBeFalse()
        ->and(isWholeTar($pax('2048').$file.substr($data, 0, 1536).tarEnd()))->toBeFalse()
        ->and(isWholeTar($pax((string) (8 * 1024 ** 3)).$file.$data.tarEnd()))->toBeFalse()
        // Only for the next file: an empty one after it stays empty.
        ->and(isWholeTar($pax('2048').$file.$data.tarHeader('empty', '0', sprintf("%011o\0", 0)).tarEnd()))->toBeTrue()
        // An empty size takes back the one before it, so the header's own counts.
        ->and(isWholeTar(paxHeader(paxRecord('size', '4096').paxRecord('size', '')).tarEntry('database.dump', '0', $data).tarEnd()))->toBeTrue()
        ->and(isWholeTar(paxHeader('').tarEntry('database.dump', '0', $data).tarEnd()))->toBeTrue();
});

test('a pax header that can’t be read turns the tar down, even when the file’s own size is right', function () {
    $file = tarEntry('database.dump', '0', tarData());
    $comment = function (int $length): string {
        for ($n = $length - 20; strlen($record = paxRecord('comment', str_repeat('a', $n))) < $length; $n++);

        return $record;
    };

    expect(isWholeTar(paxHeader(paxRecord('size', '2048')).$file.tarEnd()))->toBeTrue()
        ->and(strlen($comment(1024 * 1024)))->toBe(1024 * 1024)
        ->and(isWholeTar(paxHeader($comment(1024 * 1024)).$file.tarEnd()))->toBeTrue()
        // Bigger than any backup's pax header is.
        ->and(isWholeTar(paxHeader($comment(1024 * 1024 + 1)).$file.tarEnd()))->toBeFalse();
    $bad = [paxRecord('size', 'abc'), paxRecord('size', '-1'), paxRecord('size', '2048abc'), paxRecord('size', '+2048'), "5 a=b\n", '13 size=2048X', paxRecord('path', 'a').'12 path=a'];
    foreach ($bad as $records) {
        expect(isWholeTar(paxHeader($records).$file.tarEnd()))->toBeFalse();
    }
});

test('a base-256 size, as GNU tar writes for 8 GiB or more, is read', function () {
    $data = tarData();
    $base256 = fn (int $size) => tarHeader('database.dump', '0', "\x80\0\0\0".pack('J', $size));

    expect(isWholeTar($base256(2048).$data.tarEnd()))->toBeTrue()
        ->and(isWholeTar($base256(2048).substr($data, 0, 1536).tarEnd()))->toBeFalse()
        ->and(isWholeTar($base256(8 * 1024 ** 3).$data.tarEnd()))->toBeFalse();
});

test('a size too big to add the padding to is turned down, not overflowed', function () {
    // 2^64 + 2048: cut to 64 bits, it would read as 2048.
    expect(isWholeTar(tarHeader('database.dump', '0', "\x80\0\0\x01".pack('J', 2048)).tarData().tarEnd()))->toBeFalse();

    $base256 = fn (int $size) => tarHeader('database.dump', '0', "\x80\0\0\0".pack('J', $size));
    $pax = fn (string $size) => paxHeader(paxRecord('size', $size)).tarHeader('database.dump', '0', sprintf("%011o\0", 0));

    foreach ([
        $base256(PHP_INT_MAX), $base256(PHP_INT_MAX - 510), $base256(PHP_INT_MAX - 511), tarHeader('database.dump', '0', "\x80".str_repeat("\xff", 11)),
        $pax((string) PHP_INT_MAX), $pax('99999999999999999999'), $pax((string) (PHP_INT_MAX - 511)),
    ] as $header) {
        expect(isWholeTar($header.random_bytes(512).tarEnd()))->toBeFalse();
    }
});

test('GNU long names and pax headers aren’t counted as files', function () {
    $longName = tarEntry('././@LongLink', 'L', str_repeat('a/', 80)."database.dump\0");
    $pax = paxHeader(paxRecord('path', 'database.dump'));
    // A size in a global header is ignored.
    $global = paxHeader(paxRecord('comment', 'made by a test').paxRecord('size', '4096'), 'g');
    $file = tarEntry('database.dump', '0', tarData());

    expect(isWholeTar($longName.tarEnd()))->toBeFalse()
        ->and(isWholeTar($pax.tarEnd()))->toBeFalse()
        ->and(isWholeTar($global.tarEnd()))->toBeFalse()
        ->and(isWholeTar($longName.$file.tarEnd()))->toBeTrue()
        ->and(isWholeTar($global.$pax.$file.tarEnd()))->toBeTrue()
        ->and(isWholeTar($file.$global.tarEnd()))->toBeTrue()
        // A long name with its file cut off after a whole file is still cut short.
        ->and(isWholeTar($file.$longName.tarEnd()))->toBeFalse();
});
