<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Tests\Acceptance\Runtime;

use Camunda\Orchestration\Auth\NoneAuthProvider;
use Camunda\Orchestration\Config\CamundaConfiguration;
use Camunda\Orchestration\Http\HttpClientFactory;
use Camunda\Orchestration\Http\TlsKeyStrengthCheck;
use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * Issue #229: CNSA 1.0 readiness with no default behaviour change. Weak user-supplied
 * mTLS material (EC P-256, RSA < 3072) gives a warning, never a rejection, and the default
 * configuration still connects to a server whose chain uses a P-256 CA.
 */
#[RequiresPhpExtension('openssl')]
final class TlsKeyStrengthTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        TlsKeyStrengthCheck::reset();
        $this->dir = sys_get_temp_dir() . '/camunda-tls-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        TlsKeyStrengthCheck::reset();
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    /**
     * @return iterable<string, array{string, int, ?string}>
     */
    public static function keys(): iterable
    {
        yield 'EC P-256' => ['prime256v1', 0, 'an EC P-256 key'];
        yield 'EC P-384' => ['secp384r1', 0, null];
        yield 'RSA-2048' => ['', 2048, 'an RSA-2048 key'];
        yield 'RSA-3072' => ['', 3072, null];
    }

    #[DataProvider('keys')]
    public function testClassifiesClientMaterial(string $curve, int $bits, ?string $expected): void
    {
        $pair = $this->issue('client', $curve, $bits);
        $config = new CamundaConfiguration(restAddress: 'https://localhost', authStrategy: 'NONE', mtlsCertPath: $pair['cert'], mtlsKeyPath: $pair['key'], mtlsCaPath: $pair['cert']);

        $findings = TlsKeyStrengthCheck::findings($config);

        $expectedFindings = $expected === null ? [] : [$pair['cert'] => $expected, $pair['key'] => $expected];
        self::assertSame($expectedFindings, $findings);
    }

    public function testWarnsOncePerFileAndNeverRejects(): void
    {
        $pair = $this->issue('client', 'prime256v1', 0);
        $config = new CamundaConfiguration(restAddress: 'https://localhost', authStrategy: 'NONE', mtlsCertPath: $pair['cert'], mtlsKeyPath: $pair['key']);

        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = [$level, $message];
            return true;
        });
        try {
            HttpClientFactory::create($config, new NoneAuthProvider());
            HttpClientFactory::createTokenClient($config);
        } finally {
            restore_error_handler();
        }

        self::assertCount(2, $warnings);
        foreach ($warnings as [$level, $message]) {
            self::assertSame(\E_USER_WARNING, $level);
            self::assertStringContainsString('EC P-256', $message);
        }
    }

    public function testPathAliasesOfOneFileWarnOnce(): void
    {
        $pair = $this->issue('client', 'prime256v1', 0);
        $dotted = \dirname($pair['cert']) . '/./' . basename($pair['cert']);
        $link = $this->dir . '/link.crt';
        $aliases = [$pair['cert'], $dotted];
        if (@symlink($pair['cert'], $link)) {
            $aliases[] = $link;
        }

        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        });
        try {
            foreach ($aliases as $alias) {
                TlsKeyStrengthCheck::warnIfWeak(new CamundaConfiguration(restAddress: 'https://localhost', authStrategy: 'NONE', mtlsCertPath: $alias));
            }
        } finally {
            restore_error_handler();
        }

        self::assertCount(1, $warnings);
    }

    public function testNumericFilenameStillWarns(): void
    {
        $pair = $this->issue('client', 'prime256v1', 0);
        $cwd = (string) getcwd();
        copy($pair['cert'], $this->dir . '/123');
        chdir($this->dir);
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        });
        try {
            TlsKeyStrengthCheck::warnIfWeak(new CamundaConfiguration(restAddress: 'https://localhost', authStrategy: 'NONE', mtlsCertPath: '123'));
        } finally {
            restore_error_handler();
            chdir($cwd);
        }

        self::assertCount(1, $warnings);
        self::assertStringContainsString('mTLS material 123 ', $warnings[0]);
    }

    public function testTrustedCertificateBlockIsScanned(): void
    {
        $pair = $this->issue('ca', 'prime256v1', 0);
        $trusted = $this->dir . '/trusted.pem';
        $cmd = sprintf(
            '%s x509 -in %s -trustout -addtrust serverAuth -out %s 2>&1',
            escapeshellarg(self::opensslBinary()),
            escapeshellarg($pair['cert']),
            escapeshellarg($trusted),
        );
        exec($cmd, $out, $code);
        self::assertSame(0, $code, implode("\n", $out));
        self::assertStringContainsString('BEGIN TRUSTED CERTIFICATE', (string) file_get_contents($trusted));

        $findings = TlsKeyStrengthCheck::findings(new CamundaConfiguration(restAddress: 'https://localhost', authStrategy: 'NONE', mtlsCaPath: $trusted));

        self::assertSame([$trusted => 'an EC P-256 key'], $findings);
    }

    public function testThrowingWarningHandlerDoesNotAbortConstruction(): void
    {
        $pair = $this->issue('client', 'prime256v1', 0);
        $config = new CamundaConfiguration(restAddress: 'https://localhost', authStrategy: 'NONE', mtlsCertPath: $pair['cert'], mtlsKeyPath: $pair['key']);

        $calls = 0;
        set_error_handler(static function (int $level, string $message, string $file, int $line) use (&$calls): bool {
            ++$calls;
            throw new \ErrorException($message, 0, $level, $file, $line);
        });
        try {
            HttpClientFactory::create($config, new NoneAuthProvider());
            TlsKeyStrengthCheck::reset();
            HttpClientFactory::createTokenClient($config);
        } finally {
            restore_error_handler();
        }

        self::assertSame(4, $calls);
    }

    public function testLogLevelErrorSilencesTheWarning(): void
    {
        $pair = $this->issue('client', 'prime256v1', 0);
        $config = new CamundaConfiguration(restAddress: 'https://localhost', authStrategy: 'NONE', mtlsCertPath: $pair['cert'], logLevel: 'error');

        $warnings = 0;
        set_error_handler(static function () use (&$warnings): bool {
            $warnings++;
            return true;
        });
        try {
            HttpClientFactory::create($config, new NoneAuthProvider());
        } finally {
            restore_error_handler();
        }

        self::assertSame(0, $warnings);
    }

    public function testNoMtlsMaterialNoFindings(): void
    {
        self::assertSame([], TlsKeyStrengthCheck::findings(new CamundaConfiguration(restAddress: 'https://localhost', authStrategy: 'NONE')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function caCurves(): iterable
    {
        yield 'P-256 CA (compatibility)' => ['prime256v1'];
        yield 'P-384 CA (CNSA 1.0)' => ['secp384r1'];
    }

    /**
     * mTLS round trip against a real TLS server: the server chain uses a CA of the given
     * curve and requires a P-384 client certificate. The SDK's default TLS options connect
     * either way.
     */
    #[DataProvider('caCurves')]
    public function testMtlsRoundTrip(string $caCurve): void
    {
        $openssl = self::opensslBinary();
        $ca = $this->issue('ca', $caCurve, 0);
        $server = $this->issue('server', 'secp384r1', 0, $ca);
        $client = $this->issue('client', 'secp384r1', 0, $ca);

        $port = self::freePort();
        $process = proc_open(
            [$openssl, 's_server', '-quiet', '-www', '-accept', (string) $port,
                '-cert', $server['cert'], '-key', $server['key'],
                '-CAfile', $ca['cert'], '-Verify', '1'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        try {
            self::waitForPort($port);
            $config = new CamundaConfiguration(
                restAddress: 'https://localhost',
                authStrategy: 'NONE',
                mtlsCertPath: $client['cert'],
                mtlsKeyPath: $client['key'],
                mtlsCaPath: $ca['cert'],
            );
            set_error_handler(static fn (): bool => true); // the P-256 CA case warns
            try {
                $http = HttpClientFactory::create($config, new NoneAuthProvider());
            } finally {
                restore_error_handler();
            }
            $response = $http->send(new Request('GET', 'https://localhost:' . $port . '/'));
            self::assertSame(200, $response->getStatusCode());
        } finally {
            proc_terminate($process);
            proc_close($process);
        }
    }

    /**
     * @param array{cert: string, key: string}|null $issuer
     * @return array{cert: string, key: string}
     */
    private function issue(string $name, string $curve, int $bits, ?array $issuer = null): array
    {
        $key = openssl_pkey_new($curve !== ''
            ? ['private_key_type' => \OPENSSL_KEYTYPE_EC, 'curve_name' => $curve]
            : ['private_key_type' => \OPENSSL_KEYTYPE_RSA, 'private_key_bits' => $bits]);
        if ($key === false) {
            self::fail('key generation failed');
        }
        $isCa = $issuer === null && $name === 'ca';
        $ext = $this->dir . '/' . $name . '.cnf';
        file_put_contents($ext, "[req]\ndistinguished_name=dn\n[dn]\n[v3]\n"
            . ($isCa ? "basicConstraints=critical,CA:TRUE\nkeyUsage=keyCertSign,cRLSign\n"
                : "basicConstraints=CA:FALSE\nsubjectAltName=DNS:localhost\n"));
        $options = ['config' => $ext, 'x509_extensions' => 'v3', 'digest_alg' => 'sha384'];
        $csrKey = $key; // openssl_csr_new takes the key by reference
        $csr = openssl_csr_new(['commonName' => $name === 'server' ? 'localhost' : $name], $csrKey, $options);
        if (!$csr instanceof \OpenSSLCertificateSigningRequest) {
            self::fail('CSR generation failed');
        }
        $signKey = $key;
        $signCert = null;
        if ($issuer !== null) {
            $signCert = (string) file_get_contents($issuer['cert']);
            $signKey = (string) file_get_contents($issuer['key']);
        }
        $cert = openssl_csr_sign($csr, $signCert, $signKey, 2, $options, random_int(1, \PHP_INT_MAX));
        self::assertNotFalse($cert);
        $paths = ['cert' => $this->dir . '/' . $name . '.crt', 'key' => $this->dir . '/' . $name . '.key'];
        self::assertTrue(openssl_x509_export_to_file($cert, $paths['cert']));
        self::assertTrue(openssl_pkey_export_to_file($key, $paths['key'], null, ['config' => $ext]));

        return $paths;
    }

    private static function opensslBinary(): string
    {
        foreach (['/opt/homebrew/bin/openssl', '/usr/local/bin/openssl', '/usr/bin/openssl'] as $candidate) {
            if (is_executable($candidate)) {
                return $candidate;
            }
        }
        self::markTestSkipped('openssl binary not available for the TLS test server');
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    private static function waitForPort(int $port): void
    {
        for ($i = 0; $i < 100; $i++) {
            $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 0.1);
            if ($socket !== false) {
                fclose($socket);
                return;
            }
            usleep(50_000);
        }
        self::fail('TLS test server did not start');
    }
}
