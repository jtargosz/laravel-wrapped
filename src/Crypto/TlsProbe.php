<?php

namespace Jtargosz\Wrapped\Crypto;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * --probe-tls: one TLS handshake with `openssl s_client`, offering the
 * hybrid group X25519MLKEM768 and X25519, to see which one the server
 * picks. Only the address the user gave, port 443 unless it says another,
 * no HTTP and so no redirects.
 */
final class TlsProbe
{
    public const HYBRID = 'hybrid';

    public const CLASSICAL = 'classical';

    public const ERROR = 'error';

    public const UNAVAILABLE = 'unavailable';

    public const TIMEOUT_SECONDS = 10;

    private const GROUPS = 'X25519MLKEM768:X25519';

    /**
     * @param  (callable(list<string>): array{exit: int|null, output: string})|null  $run  runs a command, for tests
     */
    public function __construct(
        private ?string $binary = null,
        private mixed $run = null,
    ) {}

    /**
     * @return array{status: string, host: string|null, port: int|null, group: string|null, protocol: string|null, reason: string|null}
     */
    public function probe(string $address): array
    {
        $target = self::target($address);

        if ($target === null) {
            return self::result(self::ERROR, null, null, reason: 'Not a host name or https:// address.');
        }

        [$host, $port] = $target;
        $binary = $this->binary ?? (new ExecutableFinder)->find('openssl');

        if ($binary === null) {
            return self::result(self::UNAVAILABLE, $host, $port, reason: 'openssl was not found on the PATH.');
        }

        $version = OpenSslVersion::parse($this->execute([$binary, 'version'])['output']);

        if ($version === null || version_compare($version, '3.5.0', '<')) {
            return self::result(self::UNAVAILABLE, $host, $port, reason: sprintf('openssl %s cannot offer ML-KEM; it needs 3.5 or later.', $version ?? 'of an unknown version'));
        }

        $run = $this->execute([$binary, 's_client', '-connect', $host.':'.$port, '-servername', $host, '-groups', self::GROUPS, '-brief']);

        return self::parse($run['output'], $host, $port);
    }

    /**
     * What a `s_client -brief` run says.
     *
     * @return array{status: string, host: string|null, port: int|null, group: string|null, protocol: string|null, reason: string|null}
     */
    public static function parse(string $output, ?string $host = null, ?int $port = null): array
    {
        $protocol = preg_match('/^Protocol version:\s*(\S+)/m', $output, $match) === 1 ? $match[1] : null;

        if (preg_match('/^Negotiated TLS1\.3 group:\s*(\S+)/m', $output, $match) === 1) {
            $group = $match[1];

            return self::result(str_contains(strtoupper($group), 'MLKEM') ? self::HYBRID : self::CLASSICAL, $host, $port, $group, $protocol);
        }

        // Older output names the key exchange as the peer's temporary key.
        if (preg_match('/^(?:Peer|Server) Temp Key:\s*([^,\s]+)/m', $output, $match) === 1) {
            return self::result(str_contains(strtoupper($match[1]), 'MLKEM') ? self::HYBRID : self::CLASSICAL, $host, $port, $match[1], $protocol);
        }

        if (str_contains($output, 'CONNECTION ESTABLISHED')) {
            return self::result(self::CLASSICAL, $host, $port, null, $protocol);
        }

        $reason = match (true) {
            str_contains($output, 'Connection refused') => 'The connection was refused.',
            str_contains($output, 'handshake failure') => 'The TLS handshake failed; the server may not offer TLS 1.3 with X25519.',
            (bool) preg_match('/Name or service not known|nodename nor servname|getaddrinfo/i', $output) => 'The host name was not found.',
            str_contains($output, 'timed out') => 'The connection timed out.',
            default => 'openssl could not complete a handshake.',
        };

        return self::result(self::ERROR, $host, $port, reason: $reason);
    }

    /**
     * [host, port] from "example.com", "example.com:8443" or
     * "https://example.com/path"; null for anything else.
     *
     * @return array{0: string, 1: int}|null
     */
    public static function target(string $address): ?array
    {
        $address = trim($address);
        $parts = parse_url(str_contains($address, '://') ? $address : 'https://'.$address);

        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ! isset($parts['host']) || isset($parts['user'])) {
            return null;
        }

        $host = strtolower((string) $parts['host']);
        $port = (int) ($parts['port'] ?? 443);

        if (preg_match('/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/', $host) !== 1) {
            return null;
        }

        return [$host, $port];
    }

    /**
     * @param  list<string>  $command
     * @return array{exit: int|null, output: string}
     */
    private function execute(array $command): array
    {
        if (is_callable($this->run)) {
            return ($this->run)($command);
        }

        $process = new Process($command, null, ['LC_ALL' => 'C'], '', self::TIMEOUT_SECONDS);

        try {
            $process->run();
        } catch (Throwable) {
            return ['exit' => null, 'output' => 'timed out'];
        }

        return ['exit' => $process->getExitCode(), 'output' => $process->getOutput().$process->getErrorOutput()];
    }

    /**
     * @return array{status: string, host: string|null, port: int|null, group: string|null, protocol: string|null, reason: string|null}
     */
    private static function result(string $status, ?string $host, ?int $port, ?string $group = null, ?string $protocol = null, ?string $reason = null): array
    {
        return ['status' => $status, 'host' => $host, 'port' => $port, 'group' => $group, 'protocol' => $protocol, 'reason' => $reason];
    }
}
