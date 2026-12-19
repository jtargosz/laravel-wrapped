<?php

namespace Jtargosz\Wrapped\Sections;

use Jtargosz\Wrapped\Code\RevisionCode;
use Jtargosz\Wrapped\Crypto\Checks\AsymmetricCalls;
use Jtargosz\Wrapped\Crypto\Checks\CipherCalls;
use Jtargosz\Wrapped\Crypto\OpenSslVersion;
use Jtargosz\Wrapped\Dependencies\ComposerLock;
use Jtargosz\Wrapped\Git\BlobReader;
use Jtargosz\Wrapped\Git\PeriodRevisions;
use Jtargosz\Wrapped\Git\RepositoryInfo;
use Jtargosz\Wrapped\Snapshot\Section;
use Jtargosz\Wrapped\Snapshot\SectionContext;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Support\Note;
use Jtargosz\Wrapped\Support\Notes;

/**
 * Which cryptography the app uses at the end of the period and what
 * quantum computers mean for it, in five categories:
 *
 * - symmetric: app.cipher and openssl_encrypt() ciphers (AES-256 ready,
 *   AES-128 safe but below CNSA 2.0),
 * - passwords: hashing.driver (bcrypt and Argon2 ready),
 * - signatures: RSA and elliptic curves in packages, config and code (to
 *   migrate: NIST IR 8547 deprecates them after 2030),
 * - transport: the OpenSSL of this machine (3.5+ offers hybrid ML-KEM),
 * - legacy: ECB, DES, 3DES, RC4, Blowfish, mcrypt.
 *
 * An inventory from names and code, not an audit.
 */
final class CryptoSection implements Section
{
    public const ID = 'crypto';

    public const READY = 'ready';

    public const MIGRATE = 'to-migrate';

    public const UNKNOWN = 'unknown';

    /** Laravel's defaults when the config file or the key is not there. */
    private const DEFAULT_CIPHER = 'AES-256-CBC';

    private const DEFAULT_HASHING = 'bcrypt';

    /** @var array<string, mixed> */
    private array $data;

    public function __construct(
        private PeriodRevisions $revisions,
        private BlobReader $blobs,
        private RevisionCode $code,
        private OpenSslVersion $tls,
        ?array $data = null,
    ) {
        $this->data = $data ?? (array) require __DIR__.'/../../resources/data/crypto.php';
    }

    public function id(): string
    {
        return self::ID;
    }

    public function run(SectionContext $context): SectionResult
    {
        $repository = $context->repository;

        if (! $repository->hasHistory() || $repository->head === null) {
            return SectionResult::skipped(self::ID, Note::info('no-history', 'There is no Git history to read.'));
        }

        $end = $this->revisions->end($repository, $context->period, $context->clock->now()->format('Y-m-d')) ?? $repository->head;
        $files = $this->files($repository, $end, ['config/app.php', 'config/hashing.php', 'config/jwt.php', 'composer.lock']);
        $scan = $this->code->scan($repository, $end, [], [new CipherCalls(CipherCalls::WEAK), new CipherCalls(CipherCalls::AES128), new AsymmetricCalls]);
        $places = [];

        foreach ($scan['issues'] as $found) {
            $places[$found['check']][] = ['file' => $found['issue']->file, 'line' => $found['issue']->line, 'message' => $found['issue']->message];
        }

        $packages = array_keys(ComposerLock::parse($files['composer.lock'] ?? '') ?? []);
        $notes = new Notes;

        $categories = [
            'symmetric' => $this->symmetric($files['config/app.php'] ?? null, $places[CipherCalls::AES128] ?? []),
            'passwords' => $this->passwords($files['config/hashing.php'] ?? null),
            'signatures' => $this->signatures($packages, $files['config/jwt.php'] ?? null, $places['crypto-asymmetric'] ?? []),
            'transport' => $this->transport(),
            'legacy' => [
                'status' => ($places[CipherCalls::WEAK] ?? []) === [] ? self::READY : self::MIGRATE,
                'places' => $places[CipherCalls::WEAK] ?? [],
            ],
        ];

        foreach ($scan['notes'] as $message) {
            $notes->add(Note::info('crypto-scan', $message));
        }

        return SectionResult::ok(self::ID, [
            'revision' => $end,
            'categories' => $categories,
            'suppressed' => $scan['suppressed'],
            'deprecatedAfter' => (int) ($this->data['deprecated_after'] ?? 2030),
            'disallowedAfter' => (int) ($this->data['disallowed_after'] ?? 2035),
            'references' => (array) ($this->data['references'] ?? []),
            'verifiedAt' => (string) ($this->data['verified_at'] ?? ''),
        ], $notes);
    }

    /**
     * @param  list<array{file: string|null, line: int|null, message: string}>  $aes128
     * @return array<string, mixed>
     */
    private function symmetric(?string $config, array $aes128): array
    {
        $cipher = $this->configValue($config, 'cipher', 'APP_CIPHER') ?? self::DEFAULT_CIPHER;
        $source = $config === null ? 'default' : 'config/app.php';
        $bits = preg_match('/^aes-(128|256)/i', $cipher, $match) === 1 ? (int) $match[1] : null;

        return [
            'status' => $bits === null ? self::UNKNOWN : self::READY,
            'cipher' => strtoupper($cipher),
            'source' => $source,
            // AES-128 holds against Grover's algorithm per NIST; CNSA 2.0 asks for AES-256.
            'aes256' => $bits === 256 && $aes128 === [],
            'places' => $aes128,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function passwords(?string $config): array
    {
        $driver = strtolower($this->configValue($config, 'driver', 'HASH_DRIVER') ?? self::DEFAULT_HASHING);

        return [
            'status' => in_array($driver, ['bcrypt', 'argon', 'argon2id'], true) ? self::READY : self::UNKNOWN,
            'driver' => $driver,
            'source' => $config === null ? 'default' : 'config/hashing.php',
        ];
    }

    /**
     * @param  list<string>  $packages
     * @param  list<array{file: string|null, line: int|null, message: string}>  $calls
     * @return array<string, mixed>
     */
    private function signatures(array $packages, ?string $jwtConfig, array $calls): array
    {
        $known = (array) ($this->data['packages'] ?? []);
        $found = [];

        foreach ($known as $package => $info) {
            if (in_array($package, $packages, true)) {
                $found[] = ['package' => $package, 'name' => (string) $info['name'], 'uses' => (string) $info['uses'], 'short' => (string) ($info['short'] ?? $info['uses'])];
            }
        }

        $algorithm = $jwtConfig === null ? null : $this->jwtAlgorithm($jwtConfig);

        // jwt-auth with HS256 signs with a shared secret: nothing to migrate there.
        if ($algorithm !== null && in_array($algorithm, (array) ($this->data['jwt_symmetric'] ?? []), true)) {
            $found = array_values(array_filter($found, static fn (array $item): bool => ! in_array($item['package'], ['tymon/jwt-auth', 'php-open-source-saver/jwt-auth'], true)));
        }

        return [
            'status' => $found === [] && $calls === [] ? self::READY : self::MIGRATE,
            'packages' => $found,
            'jwtAlgorithm' => $algorithm,
            'places' => $calls,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function transport(): array
    {
        $runtime = $this->tls->runtime();
        $openssl = OpenSslVersion::parse($runtime['openssl']);
        $curl = OpenSslVersion::parse($runtime['curl']);
        $needed = (string) ($this->data['openssl_hybrid_tls'] ?? '3.5.0');
        $versions = array_values(array_filter([$openssl, $curl]));

        if ($versions === [] || ($runtime['curl'] !== null && $curl === null)) {
            $status = self::UNKNOWN;
        } else {
            // HTTP calls go through curl; both have to offer ML-KEM.
            $status = min(array_map(static fn (string $version): int => (int) version_compare($version, $needed, '>='), $versions)) === 1 ? self::READY : self::MIGRATE;
        }

        return [
            'status' => $status,
            'openssl' => $openssl,
            'curl' => $curl,
            'curlLibrary' => $runtime['curl'],
            'needed' => $needed,
        ];
    }

    /**
     * 'key' => 'value' or 'key' => env('NAME', 'value'): the value written
     * in the file. A value only in .env is not known from Git.
     */
    private function configValue(?string $config, string $key, string $env): ?string
    {
        if ($config === null) {
            return null;
        }

        $pattern = sprintf("/['\"]%s['\"]\s*=>\s*(?:env\(\s*['\"]%s['\"]\s*,\s*)?['\"]([^'\"]+)['\"]/", preg_quote($key, '/'), preg_quote($env, '/'));

        return preg_match($pattern, $config, $match) === 1 ? $match[1] : null;
    }

    /**
     * "HS256" from 'algo' => env('JWT_ALGO', 'HS256') or Provider::ALGO_HS256.
     */
    private function jwtAlgorithm(string $config): ?string
    {
        if (preg_match("/['\"]algo['\"]\s*=>\s*(?:env\(\s*['\"]JWT_ALGO['\"]\s*,\s*)?(?:['\"]([A-Z]{2}\d{3})['\"]|[\\\\\w]+::ALGO_([A-Z]{2}\d{3}))/", $config, $match) !== 1) {
            return null;
        }

        return $match[1] !== '' ? $match[1] : $match[2];
    }

    /**
     * @param  list<string>  $paths
     * @return array<string, string>
     */
    private function files(RepositoryInfo $repository, string $revision, array $paths): array
    {
        $files = [];
        $names = [];

        foreach ($paths as $path) {
            $names[$revision.':'.$repository->prefix.$path] = $path;
        }

        $this->blobs->each($repository, array_keys($names), static function (string $name, ?string $content) use (&$files, $names): void {
            if ($content !== null) {
                $files[$names[$name]] = $content;
            }
        });

        return $files;
    }
}
