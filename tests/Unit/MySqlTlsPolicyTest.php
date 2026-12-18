<?php

namespace Tests\Unit;

use App\Services\MySqlTlsPolicy;
use Pdo\Mysql;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MySqlTlsPolicyTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir()
            . '/hfl-tls-' . bin2hex(random_bytes(12));

        $this->assertTrue(
            mkdir($this->directory, 0700)
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->directory)) {
            foreach (glob($this->directory . '/*') ?: [] as $file) {
                if (is_file($file) || is_link($file)) {
                    unlink($file);
                }
            }

            rmdir($this->directory);
        }

        parent::tearDown();
    }

    private function write(
        string $name,
        string $contents
    ): string {
        $file = $this->directory . '/' . $name;

        $this->assertNotFalse(
            file_put_contents($file, $contents)
        );

        chmod($file, 0600);

        return $file;
    }

    private function certificate(bool $isCa): string
    {
        $config = $this->write(
            'openssl.cnf',
            <<<'CONF'
[req]
distinguished_name = dn
default_md = sha256
[dn]
CN = HFL Synthetic Certificate
[ca]
basicConstraints = critical,CA:TRUE
keyUsage = critical,keyCertSign,cRLSign
[leaf]
basicConstraints = critical,CA:FALSE
keyUsage = digitalSignature
CONF
        );

        $options = [
            'config' => $config,
            'digest_alg' => 'sha256',
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];

        // Synthetic private key remains in test-process memory.
        $key = openssl_pkey_new($options);

        $this->assertNotFalse($key);

        $csr = openssl_csr_new(
            ['commonName' => 'HFL Synthetic TLS Test'],
            $key,
            $options
        );

        $this->assertNotFalse($csr);

        $certificate = openssl_csr_sign(
            $csr,
            null,
            $key,
            2,
            array_merge($options, [
                'x509_extensions' => $isCa ? 'ca' : 'leaf',
            ])
        );

        $this->assertNotFalse($certificate);

        $pem = '';

        $this->assertTrue(
            openssl_x509_export($certificate, $pem)
        );

        return $pem;
    }

    private function assertRejectedCa(mixed $value): void
    {
        try {
            MySqlTlsPolicy::options($value);

            $this->fail(
                'Invalid CA configuration was accepted.'
            );
        } catch (RuntimeException $e) {
            $this->assertSame(
                'MySQL TLS requires a valid readable CA certificate bundle.',
                $e->getMessage()
            );
        }
    }

    public function test_production_cannot_disable_tls(): void
    {
        $this->assertTrue(
            MySqlTlsPolicy::required('production', false)
        );

        $this->assertTrue(
            MySqlTlsPolicy::required('production', true)
        );

        $this->assertFalse(
            MySqlTlsPolicy::required('local', false)
        );

        $this->assertFalse(
            MySqlTlsPolicy::required('testing', false)
        );

        $this->assertTrue(
            MySqlTlsPolicy::required('staging', true)
        );

        $this->assertTrue(
            MySqlTlsPolicy::required('local', true)
        );
    }

    public function test_invalid_tls_flags_are_rejected(): void
    {
        foreach (['false', 'true', 0, 1, null, []] as $value) {
            foreach (['production', 'testing'] as $environment) {
                try {
                    MySqlTlsPolicy::required(
                        $environment,
                        $value
                    );

                    $this->fail(
                        'Invalid TLS configuration was accepted.'
                    );
                } catch (RuntimeException $e) {
                    $this->assertSame(
                        'Invalid MySQL TLS requirement configuration.',
                        $e->getMessage()
                    );
                }
            }
        }
    }

    public function test_valid_ca_creates_strict_pdo_options(): void
    {
        $file = $this->write(
            'ca.pem',
            $this->certificate(true)
        );

        $this->assertSame(
            $file,
            MySqlTlsPolicy::validateCa($file)
        );

        $this->assertSame([
            Mysql::ATTR_SSL_CA => $file,
            Mysql::ATTR_SSL_VERIFY_SERVER_CERT => true,
            PDO::ATTR_PERSISTENT => false,
        ], MySqlTlsPolicy::options($file));
    }

    public function test_multiple_ca_certificates_are_supported(): void
    {
        $bundle = $this->certificate(true)
            . "\n"
            . $this->certificate(true);

        $file = $this->write(
            'bundle.pem',
            $bundle
        );

        $this->assertSame(
            $file,
            MySqlTlsPolicy::options($file)[Mysql::ATTR_SSL_CA]
        );
    }

    public function test_missing_or_unsafe_ca_paths_are_rejected(): void
    {
        foreach ([
            null,
            false,
            '',
            [],
            'relative-ca.pem',
            'https://example.invalid/ca.pem',
            'file:///tmp/ca.pem',
            $this->directory,
            $this->directory . '/missing.pem',
            $this->directory . '/ca.pem ',
            "/tmp/ca\0.pem",
        ] as $value) {
            $this->assertRejectedCa($value);
        }
    }

    public function test_invalid_or_non_ca_material_is_rejected(): void
    {
        $valid = $this->certificate(true);

        $leaf = $this->certificate(false);

        $cases = [
            '',
            'not a certificate',
            "-----BEGIN CERTIFICATE-----\nINVALID\n"
                . '-----END CERTIFICATE-----',
            $leaf,
            $valid . "\n" . $leaf,
            $valid . "\n-----BEGIN PRIVATE KEY-----\n"
                . "SYNTHETIC\n-----END PRIVATE KEY-----",
            $valid . "\nUnexpected data",
            str_repeat('A', MySqlTlsPolicy::MAX_CA_BYTES + 1),
        ];

        foreach ($cases as $index => $contents) {
            $file = $this->write(
                'invalid-' . $index . '.pem',
                $contents
            );

            $this->assertRejectedCa($file);
        }
    }
}
