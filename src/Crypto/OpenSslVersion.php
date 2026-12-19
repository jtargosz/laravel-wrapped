<?php

namespace Jtargosz\Wrapped\Crypto;

/**
 * The TLS library of this machine: OPENSSL_VERSION_TEXT for PHP's openssl
 * extension and curl_version() for HTTP calls (Guzzle, Http::), which can
 * be linked against a different library.
 */
final class OpenSslVersion
{
    /**
     * "3.5.1" from "OpenSSL 3.5.1 1 Jul 2025" or "OpenSSL/3.5.1"; null for
     * LibreSSL, BoringSSL and other libraries, which are judged as unknown.
     */
    public static function parse(?string $text): ?string
    {
        if ($text === null || preg_match('/\bOpenSSL[ \/](\d+\.\d+\.\d+)/i', $text, $match) !== 1) {
            return null;
        }

        return $match[1];
    }

    /**
     * @param  array{openssl: string|null, curl: string|null}|null  $fixed  versions to report instead of this machine's, for tests
     */
    public function __construct(private ?array $fixed = null) {}

    /**
     * @return array{openssl: string|null, curl: string|null}
     */
    public function runtime(): array
    {
        if ($this->fixed !== null) {
            return $this->fixed;
        }

        $curl = function_exists('curl_version') ? curl_version() : false;

        return [
            'openssl' => defined('OPENSSL_VERSION_TEXT') ? OPENSSL_VERSION_TEXT : null,
            'curl' => is_array($curl) && is_string($curl['ssl_version'] ?? null) ? $curl['ssl_version'] : null,
        ];
    }
}
