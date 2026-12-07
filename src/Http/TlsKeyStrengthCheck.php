<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Http;

use Camunda\Orchestration\Config\CamundaConfiguration;

/**
 * Advisory check of user-supplied mTLS material against CNSA 1.0 key sizes (issue #229).
 *
 * Chrome stops trusting chains with an ECDSA P-256 CA key from 2027-03-15, and CNSA 1.0
 * recommends ECDSA P-384 or RSA-3072 and up. When the client certificate, client key or CA
 * bundle holds an EC P-256 key or an RSA key under 3072 bits, one E_USER_WARNING names the
 * key type. It never rejects the material and never changes how TLS is negotiated: the SDK
 * keeps connecting to every Camunda 8 cluster as before. Silenced by `CAMUNDA_SDK_LOG_LEVEL=error`.
 *
 * @internal
 */
final class TlsKeyStrengthCheck
{
    /** @var array<string, true> Files already reported in this process. */
    private static array $warned = [];

    /**
     * Emits at most one warning per weak file per process.
     *
     * Never throws: an application error handler that turns warnings into exceptions
     * (e.g. ErrorException) must not abort client construction, so anything raised
     * while inspecting or reporting is contained.
     */
    public static function warnIfWeak(CamundaConfiguration $config): void
    {
        if (strtolower($config->logLevel) === 'error') {
            return;
        }
        try {
            $findings = self::findings($config);
        } catch (\Throwable) {
            return;
        }
        foreach ($findings as $path => $finding) {
            // PHP turns numeric-string keys (a file named `123`) into ints; restore the string.
            $path = (string) $path;
            // Key on the canonical path so aliases (`./`, `..`, symlinks) of one file warn once.
            $real = realpath($path);
            $id = $real === false ? $path : $real;
            if (isset(self::$warned[$id])) {
                continue;
            }
            self::$warned[$id] = true;
            try {
                trigger_error(sprintf(
                    'Camunda SDK: mTLS material %s contains %s. CNSA 1.0 recommends ECDSA P-384 or RSA-3072+ '
                . '(Chrome distrusts P-256 CA keys from 2027-03-15). The connection is not affected.',
                    $path,
                    $finding,
                ), \E_USER_WARNING);
            } catch (\Throwable) {
                // Advisory only: a throwing warning handler must not break the client.
            }
        }
    }

    /**
     * The weak keys found, keyed by file path; the value names the key type.
     *
     * @return array<string, string>
     */
    public static function findings(CamundaConfiguration $config): array
    {
        if (!\function_exists('openssl_pkey_get_details')) {
            return [];
        }
        $found = [];
        foreach ([$config->mtlsCertPath, $config->mtlsCaPath] as $path) {
            if ($path === null || !is_file($path) || !is_readable($path)) {
                continue;
            }
            foreach (self::certificates((string) file_get_contents($path)) as $pem) {
                $key = @openssl_pkey_get_public($pem);
                $weak = $key === false ? null : self::weakness($key);
                if ($weak !== null) {
                    $found[$path] = $weak;
                    break;
                }
            }
        }
        $keyPath = $config->mtlsKeyPath;
        if ($keyPath !== null && is_file($keyPath) && is_readable($keyPath)) {
            $key = @openssl_pkey_get_private((string) file_get_contents($keyPath), $config->mtlsKeyPassphrase);
            $weak = $key === false ? null : self::weakness($key);
            if ($weak !== null) {
                $found[$keyPath] = $weak;
            }
        }

        return $found;
    }

    /**
     * Resets the once-per-process memory. For tests.
     */
    public static function reset(): void
    {
        self::$warned = [];
    }

    /**
     * @return list<string>
     */
    private static function certificates(string $contents): array
    {
        // OpenSSL "TRUSTED CERTIFICATE" blocks (trust anchors with auxiliary trust
        // settings) start with the plain X.509 DER, so relabelling them lets
        // openssl_x509_read() parse the certificate and its key.
        preg_match_all('/-----BEGIN (TRUSTED |)CERTIFICATE-----.+?-----END \\1CERTIFICATE-----/s', $contents, $m);

        return array_map(
            static fn (string $pem): string => str_replace(' TRUSTED CERTIFICATE-----', ' CERTIFICATE-----', $pem),
            $m[0],
        );
    }

    private static function weakness(\OpenSSLAsymmetricKey $key): ?string
    {
        $details = openssl_pkey_get_details($key);
        if ($details === false) {
            return null;
        }
        $type = $details['type'] ?? null;
        $bits = $details['bits'] ?? 0;
        if ($type === \OPENSSL_KEYTYPE_RSA && \is_int($bits) && $bits < 3072) {
            return sprintf('an RSA-%d key', $bits);
        }
        if ($type === \OPENSSL_KEYTYPE_EC) {
            $ec = $details['ec'] ?? null;
            $curve = \is_array($ec) ? ($ec['curve_name'] ?? null) : null;
            if (\in_array($curve, ['prime256v1', 'secp256r1'], true)) {
                return 'an EC P-256 key';
            }
        }

        return null;
    }
}
