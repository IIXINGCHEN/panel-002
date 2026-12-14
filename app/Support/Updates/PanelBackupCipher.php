<?php

namespace App\Support\Updates;

use RuntimeException;
use SodiumException;

/**
 * Encrypts the install's backups before they leave the server. Each backup
 * gets its own random key, sealed to the install's public key: the panel
 * keeps only that half, so it can lock backups but never open them. The
 * secret half is the recovery key, shown once to the admin who made it and
 * stored nowhere by the panel.
 *
 * The file: "SOSB" and version 1 (5 bytes), the key's id (the first 8
 * bytes of the public key's SHA-256), the backup's key sealed to the public
 * key (crypto_box_seal, 80 bytes), the secretstream header (24 bytes), then
 * the backup in chunks of 64 KiB with crypto_secretstream_xchacha20poly1305,
 * the last tagged final, each with the magic, version and key id as
 * additional data. Every chunk is checked before it's written out, and a
 * file cut short or with anything after its last chunk is refused.
 *
 * A sealed box doesn't say who sealed it: anyone with the public half can
 * make a file the recovery key opens. It proves the file wasn't changed, not
 * that this install made it.
 */
final class PanelBackupCipher
{
    public const int CHUNK = 65536;

    private const string MAGIC = "SOSB\x01";

    private const string KEY_PREFIX = 'serveros-backup-key-1-';

    private const int ID_BYTES = 8;

    /** crypto_box's public key size, here so the settings page doesn't need libsodium. */
    private const int PUBLIC_BYTES = 32;

    /**
     * A new key pair: the recovery key to show once, and the public half to keep.
     *
     * @return array{key: string, public: string}
     */
    public static function makeKey(): array
    {
        $pair = sodium_crypto_box_keypair();
        $secret = sodium_crypto_box_secretkey($pair);
        $key = self::KEY_PREFIX.sodium_bin2base64($secret, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $public = base64_encode(sodium_crypto_box_publickey($pair));
        sodium_memzero($pair);
        sodium_memzero($secret);

        return ['key' => $key, 'public' => $public];
    }

    /** How a key shows in the panel and in errors, so the right one can be found: "ab12 cd34 ef56 7890". */
    public static function fingerprint(string $public): string
    {
        return implode(' ', str_split(bin2hex(self::id(self::publicBytes($public))), 4));
    }

    /** The public half of a recovery key, as it's kept: to check a key someone has saved. */
    public static function publicKeyOf(#[\SensitiveParameter] string $recoveryKey): string
    {
        $secret = self::secretBytes($recoveryKey);
        $public = base64_encode(sodium_crypto_box_publickey_from_secretkey($secret));
        sodium_memzero($secret);

        return $public;
    }

    /**
     * $check sees each chunk before it's sealed, and whether it's the last.
     * Throwing there stops before the final tag, so what was written can't
     * be opened as a whole backup.
     *
     * @param  resource  $in
     * @param  callable(string): void  $out
     * @param  (callable(string, bool): void)|null  $check
     */
    public static function encrypt($in, callable $out, string $public, ?callable $check = null): void
    {
        $publicBytes = self::publicBytes($public);
        $head = self::MAGIC.self::id($publicBytes);
        $fileKey = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($fileKey);
        $out($head.sodium_crypto_box_seal($fileKey, $publicBytes).$header);
        sodium_memzero($fileKey);

        // One chunk ahead, so the last one is known and tagged final.
        $chunk = self::read($in, self::CHUNK);
        while (true) {
            $next = $chunk === '' ? '' : self::read($in, self::CHUNK);
            $last = $next === '';
            if ($check !== null) {
                $check($chunk, $last);
            }
            $out(sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk, $head, $last
                ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL
                : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE));
            if ($last) {
                return;
            }
            $chunk = $next;
        }
    }

    /**
     * Writes out each chunk as it's checked: when this throws, throw away what was written.
     *
     * @param  resource  $in
     * @param  callable(string): void  $out
     *
     * @throws RuntimeException
     */
    public static function decrypt($in, callable $out, #[\SensitiveParameter] string $recoveryKey): void
    {
        $secret = self::secretBytes($recoveryKey);
        $publicBytes = sodium_crypto_box_publickey_from_secretkey($secret);
        $pair = sodium_crypto_box_keypair_from_secretkey_and_publickey($secret, $publicBytes);
        sodium_memzero($secret);

        $sealedLength = SODIUM_CRYPTO_BOX_SEALBYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES;
        $head = self::read($in, strlen(self::MAGIC) + self::ID_BYTES + $sealedLength + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
        if (! str_starts_with($head, self::MAGIC) || strlen($head) < strlen(self::MAGIC) + self::ID_BYTES + $sealedLength + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
            sodium_memzero($pair);
            throw new RuntimeException('This isn’t an encrypted ServerOS backup.');
        }
        $id = substr($head, strlen(self::MAGIC), self::ID_BYTES);
        $sealed = substr($head, strlen(self::MAGIC) + self::ID_BYTES, $sealedLength);
        $streamHeader = substr($head, strlen(self::MAGIC) + self::ID_BYTES + $sealedLength);
        if (! hash_equals(self::id($publicBytes), $id)) {
            sodium_memzero($pair);
            throw new RuntimeException('This backup was locked with another recovery key ('.implode(' ', str_split(bin2hex($id), 4)).'). Use the key that was made for it.');
        }
        $fileKey = sodium_crypto_box_seal_open($sealed, $pair);
        sodium_memzero($pair);
        if ($fileKey === false) {
            throw new RuntimeException('The recovery key doesn’t open this backup.');
        }
        $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($streamHeader, $fileKey);
        $ad = substr($head, 0, strlen(self::MAGIC) + self::ID_BYTES);
        sodium_memzero($fileKey);

        while (true) {
            $chunk = self::read($in, self::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES);
            if ($chunk === '') {
                throw new RuntimeException('The backup ends early: it’s incomplete.');
            }
            try {
                $opened = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $chunk, $ad);
            } catch (SodiumException) {
                $opened = false;
            }
            if ($opened === false) {
                throw new RuntimeException('The backup is damaged, or was changed after it was made.');
            }
            [$plain, $tag] = $opened;
            $out($plain);
            if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                if (self::read($in, 1) !== '') {
                    throw new RuntimeException('The backup has more after its end, so it was changed after it was made.');
                }

                return;
            }
        }
    }

    private static function id(string $publicBytes): string
    {
        return substr(hash('sha256', $publicBytes, true), 0, self::ID_BYTES);
    }

    private static function publicBytes(string $public): string
    {
        $bytes = base64_decode($public, true);
        if ($bytes === false || strlen($bytes) !== self::PUBLIC_BYTES) {
            throw new RuntimeException('The backups’ public key is damaged. Make a new recovery key.');
        }

        return $bytes;
    }

    private static function secretBytes(#[\SensitiveParameter] string $recoveryKey): string
    {
        $recoveryKey = trim($recoveryKey);
        $encoded = str_starts_with($recoveryKey, self::KEY_PREFIX) ? substr($recoveryKey, strlen(self::KEY_PREFIX)) : '';
        try {
            $bytes = $encoded === '' ? '' : sodium_base642bin($encoded, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        } catch (SodiumException) {
            $bytes = '';
        }
        if (strlen($bytes) !== SODIUM_CRYPTO_BOX_SECRETKEYBYTES) {
            throw new RuntimeException('That isn’t a recovery key. It starts with '.self::KEY_PREFIX);
        }

        return $bytes;
    }

    /**
     * Up to $length bytes, fewer only at the end: a pipe hands them over in pieces.
     *
     * @param  resource  $in
     */
    private static function read($in, int $length): string
    {
        $data = '';
        while (strlen($data) < $length && ! feof($in)) {
            $piece = fread($in, max(1, $length - strlen($data)));
            if ($piece === false) {
                break;
            }
            $data .= $piece;
        }

        return $data;
    }
}
