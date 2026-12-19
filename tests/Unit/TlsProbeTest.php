<?php

namespace Jtargosz\Wrapped\Tests\Unit;

use Jtargosz\Wrapped\Crypto\TlsProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The fixtures were recorded on 16.12.2026 with OpenSSL 3.5.10 against
 * local `openssl s_server` instances (build/tls-record.sh), never an
 * outside host.
 */
final class TlsProbeTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string|null}>
     */
    public static function recordings(): array
    {
        return [
            'hybrid group' => ['hybrid', TlsProbe::HYBRID, 'X25519MLKEM768'],
            'X25519 only' => ['classical', TlsProbe::CLASSICAL, 'X25519'],
            'TLS 1.2 server' => ['tls12', TlsProbe::ERROR, null],
            'nothing listening' => ['refused', TlsProbe::ERROR, null],
        ];
    }

    #[DataProvider('recordings')]
    public function test_recorded_s_client_output(string $file, string $status, ?string $group): void
    {
        $result = TlsProbe::parse((string) file_get_contents(__DIR__.'/../Fixtures/tls/'.$file.'.txt'), 'example.com', 443);

        $this->assertSame($status, $result['status']);
        $this->assertSame($group, $result['group']);
    }

    public function test_reasons_for_errors(): void
    {
        $this->assertSame('The connection was refused.', TlsProbe::parse((string) file_get_contents(__DIR__.'/../Fixtures/tls/refused.txt'))['reason']);
        $this->assertStringStartsWith('The TLS handshake failed', (string) TlsProbe::parse((string) file_get_contents(__DIR__.'/../Fixtures/tls/tls12.txt'))['reason']);
    }

    public function test_targets(): void
    {
        $this->assertSame(['example.com', 443], TlsProbe::target('https://Example.com/path?q=1'));
        $this->assertSame(['api.example.com', 8443], TlsProbe::target('api.example.com:8443'));
        $this->assertNull(TlsProbe::target('http://example.com'));
        $this->assertNull(TlsProbe::target('https://user:pass@example.com'));
        $this->assertNull(TlsProbe::target('example.com; rm -rf /'));
        $this->assertNull(TlsProbe::target('-connect evil'));
        $this->assertNull(TlsProbe::target('https://example.com:99999'));
    }

    public function test_openssl_missing_or_too_old(): void
    {
        $this->assertSame(TlsProbe::UNAVAILABLE, (new TlsProbe('/nope/openssl', static fn (array $command): array => ['exit' => null, 'output' => 'not found']))->probe('example.com')['status']);

        $old = (new TlsProbe('/usr/bin/openssl', static fn (array $command): array => ['exit' => 0, 'output' => 'OpenSSL 3.0.13 30 Jan 2024']))->probe('example.com');
        $this->assertSame(TlsProbe::UNAVAILABLE, $old['status']);
        $this->assertSame('openssl 3.0.13 cannot offer ML-KEM; it needs 3.5 or later.', $old['reason']);
    }

    public function test_the_command_offers_both_groups_without_a_shell(): void
    {
        $commands = [];
        $probe = new TlsProbe('/usr/bin/openssl', static function (array $command) use (&$commands): array {
            $commands[] = $command;

            return ['exit' => 0, 'output' => $command[1] === 'version' ? 'OpenSSL 3.5.10 1 Dec 2026' : (string) file_get_contents(__DIR__.'/../Fixtures/tls/hybrid.txt')];
        });

        $this->assertSame(TlsProbe::HYBRID, $probe->probe('https://shop.example.com')['status']);
        $this->assertSame(['/usr/bin/openssl', 's_client', '-connect', 'shop.example.com:443', '-servername', 'shop.example.com', '-groups', 'X25519MLKEM768:X25519', '-brief'], $commands[1]);
    }
}
