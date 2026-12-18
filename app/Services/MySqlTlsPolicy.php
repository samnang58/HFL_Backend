<?php

namespace App\Services;

use Pdo\Mysql;
use PDO;
use RuntimeException;

final class MySqlTlsPolicy
{
    public const MAX_CA_BYTES = 1048576;

    /**
     * Production cannot opt out of the TLS requirement.
     * Explicit opt-in is also supported in other environments.
     */
    public static function required(
        string $environment,
        mixed $configured
    ): bool {
        if (!is_bool($configured)) {
            throw new RuntimeException(
                'Invalid MySQL TLS requirement configuration.'
            );
        }

        return $environment === 'production' || $configured;
    }

    /**
     * Construct PDO options for a connection that requires
     * trusted TLS. Call at connection creation time.
     *
     * The actual server identity and encrypted session
     * must additionally be verified through integration tests.
     */
    public static function options(mixed $ca): array
    {
        if (
            !extension_loaded('pdo_mysql') ||
            !extension_loaded('openssl') ||
            !defined(Mysql::class . '::ATTR_SSL_CA') ||
            !defined(
                Mysql::class . '::ATTR_SSL_VERIFY_SERVER_CERT'
            )
        ) {
            throw new RuntimeException(
                'Required MySQL TLS runtime support is unavailable.'
            );
        }

        return [
            Mysql::ATTR_SSL_CA => self::validateCa($ca),
            Mysql::ATTR_SSL_VERIFY_SERVER_CERT => true,
            PDO::ATTR_PERSISTENT => false,
        ];
    }

    /**
     * Validate local PEM CA material without exposing its
     * filesystem path or contents in application exceptions.
     */
    public static function validateCa(mixed $ca): string
    {
        if (!extension_loaded('openssl')) {
            throw new RuntimeException(
                'Required OpenSSL support is unavailable.'
            );
        }

        if (
            !is_string($ca) ||
            $ca === '' ||
            strlen($ca) > 4096 ||
            trim($ca) !== $ca ||
            !str_starts_with($ca, '/') ||
            preg_match('/[\x00-\x1f\x7f]/', $ca) ||
            !is_file($ca) ||
            !is_readable($ca)
        ) {
            throw self::invalidCa();
        }

        $pem = @file_get_contents(
            $ca,
            false,
            null,
            0,
            self::MAX_CA_BYTES + 1
        );

        if (
            $pem === false ||
            $pem === '' ||
            strlen($pem) > self::MAX_CA_BYTES
        ) {
            throw self::invalidCa();
        }

        // Accept one or more PEM CA certificates.
        // Reject private keys and unrelated file contents.
        $pattern = '~-----BEGIN CERTIFICATE-----\r?\n'
            . '[A-Za-z0-9+/=\r\n]+'
            . '-----END CERTIFICATE-----~';

        $count = preg_match_all(
            $pattern,
            $pem,
            $matches
        );

        if ($count === false || $count < 1) {
            throw self::invalidCa();
        }

        $remaining = preg_replace($pattern, '', $pem);

        if (
            $remaining === null ||
            preg_match('/[^ \t\r\n]/', $remaining)
        ) {
            throw self::invalidCa();
        }

        foreach ($matches[0] as $certificate) {
            $parsedCertificate = @openssl_x509_read(
                $certificate
            );

            if ($parsedCertificate === false) {
                throw self::invalidCa();
            }

            $details = @openssl_x509_parse(
                $parsedCertificate
            );

            if (!is_array($details)) {
                throw self::invalidCa();
            }

            $constraints =
                $details['extensions']['basicConstraints']
                ?? null;

            if (
                !is_string($constraints) ||
                !preg_match(
                    '/(?:^|,\s*)CA:TRUE(?:,|$)/i',
                    $constraints
                )
            ) {
                throw self::invalidCa();
            }
        }

        // Preserve the configured absolute path so that an
        // approved certificate rotation can replace the file.
        return $ca;
    }

    private static function invalidCa(): RuntimeException
    {
        return new RuntimeException(
            'MySQL TLS requires a valid readable CA certificate bundle.'
        );
    }
}
