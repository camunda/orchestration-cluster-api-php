<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Tests\Acceptance\Runtime;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Post-quantum TLS guard. The SDK leaves TLS negotiation to libcurl, so a PQ-capable
 * TLS library (OpenSSL 3.5+, GnuTLS 3.8.9+) negotiates the hybrid X25519MLKEM768 key
 * exchange by default. Pinning key-exchange groups, curves, cipher suites or TLS
 * versions in SDK code would silently disable it, so this test fails if `src/`,
 * `generated/` or `hooks/` does so.
 */
final class PostQuantumTlsGuardTest extends TestCase
{
    /**
     * Patterns that pin TLS groups, curves, ciphers or protocol versions through Guzzle,
     * curl or PHP stream contexts.
     *
     * @var list<string>
     */
    private const FORBIDDEN = [
        '/CURLOPT_SSL_EC_CURVES/',
        '/CURLOPT_SSL_CIPHER_LIST/',
        '/CURLOPT_TLS13_CIPHERS/',
        '/CURLOPT_PROXY_SSL_CIPHER_LIST/',
        '/CURLOPT_PROXY_TLS13_CIPHERS/',
        '/CURLOPT_SSLVERSION/',
        '/CURL_SSLVERSION_/',
        '/[\'"]crypto_method[\'"]/',
        '/STREAM_CRYPTO_METHOD_/',
        self::GENERIC_KEY,
    ];

    private const GENERIC_KEY = '/[\'"](ciphers|ecdh_curve|curves|groups)[\'"]\s*(=>|\]\s*=(?!=))/';

    public function testSourceDoesNotPinTlsGroupsCiphersOrVersions(): void
    {
        $violations = [];
        foreach (self::sourceFiles() as $path) {
            $code = (string) file_get_contents($path);
            $isModel = str_contains(str_replace('\\', '/', $path), '/generated/src/Model/');
            foreach (self::FORBIDDEN as $pattern) {
                // Generated models legitimately carry API fields such as `'groups' =>`.
                if ($isModel && $pattern === self::GENERIC_KEY) {
                    continue;
                }
                if (preg_match($pattern, $code) === 1) {
                    $violations[] = sprintf('%s matches %s', $path, $pattern);
                }
            }
        }

        self::assertSame([], $violations, "SDK code must not pin TLS key-exchange groups, curves, ciphers or versions (it would disable post-quantum TLS):\n" . implode("\n", $violations));
    }

    /**
     * Red check: the guard recognises each forbidden construct.
     */
    #[DataProvider('pinningSnippets')]
    public function testGuardDetectsPinning(string $snippet): void
    {
        $matched = false;
        foreach (self::FORBIDDEN as $pattern) {
            $matched = $matched || preg_match($pattern, $snippet) === 1;
        }
        self::assertTrue($matched, $snippet);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pinningSnippets(): iterable
    {
        yield 'curl curves' => ["['curl' => [CURLOPT_SSL_EC_CURVES => 'X25519']]"];
        yield 'curl ciphers' => ["['curl' => [CURLOPT_SSL_CIPHER_LIST => 'ECDHE']]"];
        yield 'tls13 ciphers' => ['[CURLOPT_TLS13_CIPHERS => "TLS_AES_128_GCM_SHA256"]'];
        yield 'tls version' => ['[CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2]'];
        yield 'guzzle crypto_method' => ["['crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT]"];
        yield 'stream ciphers' => ["['ssl' => ['ciphers' => 'ECDHE']]"];
        yield 'stream curve' => ["['ecdh_curve' => 'prime256v1']"];
        yield 'indexed curve' => ['$options[\'stream_context\'][\'ssl\'][\'ecdh_curve\'] = \'prime256v1\';'];
        yield 'indexed ciphers' => ['$ssl[\'ciphers\'] = \'ECDHE\';'];
        yield 'indexed groups' => ['$ssl["groups"]= \'x25519\';'];
    }

    /**
     * @return list<string>
     */
    private static function sourceFiles(): array
    {
        $files = [];
        foreach (['src', 'generated', 'hooks'] as $root) {
            $dir = dirname(__DIR__, 3) . '/' . $root;
            self::assertDirectoryExists($dir);
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }
        self::assertNotSame([], $files);

        return $files;
    }
}
