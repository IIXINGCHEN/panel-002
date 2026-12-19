<?php

namespace App\Support\Health;

use phpseclib4\File\X509;

// Reads the certificate a host serves, with a plain TLS handshake. It
// doesn't verify the chain: an expired or self-signed certificate is what
// we want to see, not a reason to stop.
class TlsCertificates
{
    /** @return array{expiresAt: int, issuer: string|null, matchesHost: bool}|null */
    public function fetch(string $host, int $port, ?string $connectHost = null): ?array
    {
        $context = stream_context_create(['ssl' => [
            'capture_peer_cert' => true,
            'verify_peer' => false,
            'verify_peer_name' => false,
            'SNI_enabled' => true,
            'peer_name' => $host,
        ]]);
        $socket = @stream_socket_client(self::address($connectHost ?? $host, $port), $errno, $error, 5, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            return null;
        }
        $cert = stream_context_get_params($socket)['options']['ssl']['peer_certificate'] ?? null;
        fclose($socket);
        $parsed = $cert === null ? false : openssl_x509_parse($cert);
        if ($parsed === false || ! is_int($parsed['validTo_time_t'] ?? null)) {
            return null;
        }
        $issuer = $parsed['issuer']['O'] ?? $parsed['issuer']['CN'] ?? null;

        return [
            'expiresAt' => $parsed['validTo_time_t'],
            'issuer' => is_string($issuer) ? $issuer : null,
            'matchesHost' => openssl_x509_export($cert, $pem) && self::matchesHost($pem, $host),
        ];
    }

    /** Where to connect: an IPv6 address goes in brackets, or its colons read as the port. */
    public static function address(string $host, int $port): string
    {
        $host = trim($host, '[]');

        return 'ssl://'.(filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? "[{$host}]" : $host).':'.$port;
    }

    public static function matchesHost(string $pem, string $host): bool
    {
        // Read individual SAN entries, since OpenSSL's display string can
        // contain commas inside a name.
        try {
            $leaf = X509::load($pem);
            $names = $leaf->getExtension('id-ce-subjectAltName');
            $ip = filter_var($host, FILTER_VALIDATE_IP) !== false;
            if ($names === null && ! $ip) {
                $cn = $leaf->getSubjectDNProps('id-at-commonName');

                return count($cn) === 1 && self::matchesDnsName((string) $cn[0], $host);
            }
            foreach ($names['extnValue'] ?? [] as $name) {
                if ($ip && $name->index === 'iPAddress' && (string) $name->value === $host) {
                    return true;
                }
                if (! $ip && $name->index === 'dNSName' && self::matchesDnsName((string) $name->value, $host)) {
                    return true;
                }
            }
        } catch (\Exception) {
            // An unreadable name cannot establish the gateway's identity.
        }

        return false;
    }

    private static function matchesDnsName(string $name, string $host): bool
    {
        if (str_starts_with($name, '*.')) {
            $host = '*'.strstr($host, '.');
        }

        return strcasecmp($name, $host) === 0;
    }
}
