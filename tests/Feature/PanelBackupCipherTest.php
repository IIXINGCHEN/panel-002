<?php

use App\Console\Commands\PanelBackupDecrypt;
use App\Support\Updates\PanelBackupCipher;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\SealedBackups;

afterEach(function () {
    PanelBackupDecrypt::$source = 'php://stdin';
    PanelBackupDecrypt::$target = 'php://stdout';
});

test('a backup opens with its key, whatever its size', function () {
    $made = PanelBackupCipher::makeKey();
    foreach ([0, 1, PanelBackupCipher::CHUNK - 1, PanelBackupCipher::CHUNK, PanelBackupCipher::CHUNK + 1, 3 * PanelBackupCipher::CHUNK] as $size) {
        $data = $size === 0 ? '' : random_bytes($size);
        $locked = SealedBackups::lock($data, $made['public']);

        expect(SealedBackups::open($locked, $made['key']))->toBe($data)
            ->and($locked)->not->toContain($size > 16 ? substr($data, 0, 16) : "\0never");
    }

    expect($made['key'])->toStartWith('serveros-backup-key-1-')
        ->and(PanelBackupCipher::publicKeyOf($made['key']."\n"))->toBe($made['public'])
        ->and(PanelBackupCipher::fingerprint($made['public']))->toMatch('/^[0-9a-f]{4}( [0-9a-f]{4}){3}$/');
});

test('a backup opens only whole and unchanged, and only with its own key', function () {
    $made = PanelBackupCipher::makeKey();
    $locked = SealedBackups::lock(random_bytes(2 * PanelBackupCipher::CHUNK + 10), $made['public']);
    $changed = $locked;
    $changed[200] = $changed[200] ^ "\x01";
    $headerOnly = substr($locked, 0, 117);
    $firstChunk = substr($locked, 0, 117 + PanelBackupCipher::CHUNK + 17);
    $otherVersion = $locked;
    $otherVersion[4] = "\x02";

    expect(fn () => SealedBackups::open($changed, $made['key']))->toThrow(RuntimeException::class, 'The backup is damaged, or was changed after it was made.')
        ->and(fn () => SealedBackups::open(substr($locked, 0, -1), $made['key']))->toThrow(RuntimeException::class, 'The backup is damaged, or was changed after it was made.')
        ->and(fn () => SealedBackups::open($headerOnly, $made['key']))->toThrow(RuntimeException::class, 'The backup ends early: it’s incomplete.')
        ->and(fn () => SealedBackups::open($firstChunk, $made['key']))->toThrow(RuntimeException::class, 'The backup ends early: it’s incomplete.')
        ->and(fn () => SealedBackups::open($locked.'x', $made['key']))->toThrow(RuntimeException::class, 'The backup is damaged, or was changed after it was made.')
        ->and(fn () => SealedBackups::open($otherVersion, $made['key']))->toThrow(RuntimeException::class, 'This isn’t an encrypted ServerOS backup.')
        ->and(fn () => SealedBackups::open('a plain tar', $made['key']))->toThrow(RuntimeException::class, 'This isn’t an encrypted ServerOS backup.')
        ->and(fn () => SealedBackups::open($locked, 'not-a-key'))->toThrow(RuntimeException::class, 'That isn’t a recovery key.')
        ->and(fn () => SealedBackups::open($locked, PanelBackupCipher::makeKey()['key']))->toThrow(RuntimeException::class, 'This backup was locked with another recovery key ('.PanelBackupCipher::fingerprint($made['public']).'). Use the key that was made for it.');

    // A last piece that's full: anything after it is still refused.
    $full = SealedBackups::lock(random_bytes(2 * PanelBackupCipher::CHUNK), $made['public']);
    expect(fn () => SealedBackups::open($full.'x', $made['key']))->toThrow(RuntimeException::class, 'The backup has more after its end, so it was changed after it was made.');
});

test('a check that stops encrypting leaves nothing that opens as a whole backup', function () {
    $made = PanelBackupCipher::makeKey();
    $locked = '';
    $seen = [];

    $stopped = null;
    try {
        PanelBackupCipher::encrypt(SealedBackups::stream(random_bytes(PanelBackupCipher::CHUNK + 5)), function (string $piece) use (&$locked) {
            $locked .= $piece;
        }, $made['public'], function (string $chunk, bool $last) use (&$seen) {
            $seen[] = [strlen($chunk), $last];
            if ($last) {
                throw new RuntimeException('not a whole tar');
            }
        });
    } catch (RuntimeException $e) {
        $stopped = $e->getMessage();
    }

    expect($stopped)->toBe('not a whole tar');
    expect($seen)->toBe([[PanelBackupCipher::CHUNK, false], [5, true]])
        ->and(fn () => SealedBackups::open($locked, $made['key']))->toThrow(RuntimeException::class, 'The backup ends early: it’s incomplete.');
});

test('panel:backup-decrypt opens a backup with the key on the first line, and writes nothing else', function () {
    $made = PanelBackupCipher::makeKey();
    $data = "database.dump\0\0\0storage and env";
    $in = tempnam(sys_get_temp_dir(), 'locked');
    $out = tempnam(sys_get_temp_dir(), 'opened');
    PanelBackupDecrypt::$source = $in;
    PanelBackupDecrypt::$target = $out;

    file_put_contents($in, $made['key']."\n".SealedBackups::lock($data, $made['public']));
    expect(Artisan::call('panel:backup-decrypt'))->toBe(0)
        ->and(file_get_contents($out))->toBe($data);

    file_put_contents($in, PanelBackupCipher::makeKey()['key']."\n".SealedBackups::lock($data, $made['public']));
    expect(Artisan::call('panel:backup-decrypt'))->toBe(1)
        ->and(Artisan::output())->toContain('This backup was locked with another recovery key');

    unlink($in);
    unlink($out);
});
