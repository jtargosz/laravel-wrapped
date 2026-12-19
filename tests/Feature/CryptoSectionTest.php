<?php

namespace Jtargosz\Wrapped\Tests\Feature;

use Jtargosz\Wrapped\Cards\CardFormat;
use Jtargosz\Wrapped\Cards\CardRenderer;
use Jtargosz\Wrapped\Code\Checks\CodeCheck;
use Jtargosz\Wrapped\Code\CodeIndex;
use Jtargosz\Wrapped\Code\Issue;
use Jtargosz\Wrapped\Crypto\Checks\AsymmetricCalls;
use Jtargosz\Wrapped\Crypto\Checks\CipherCalls;
use Jtargosz\Wrapped\Crypto\OpenSslVersion;
use Jtargosz\Wrapped\Git\Git;
use Jtargosz\Wrapped\Git\RepositoryInspector;
use Jtargosz\Wrapped\Period\PeriodResolver;
use Jtargosz\Wrapped\Sections\CryptoSection;
use Jtargosz\Wrapped\Snapshot\SectionContext;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Snapshot\Snapshot;
use Jtargosz\Wrapped\Story\Hide;
use Jtargosz\Wrapped\Story\Story;
use Jtargosz\Wrapped\Story\StoryBuilder;
use Jtargosz\Wrapped\Support\FixedClock;
use Jtargosz\Wrapped\Support\Notes;
use Jtargosz\Wrapped\Tests\Support\GitRepoBuilder;
use Jtargosz\Wrapped\Tests\Support\Locks;
use Jtargosz\Wrapped\Tests\TestCase;

final class CryptoSectionTest extends TestCase
{
    private const MODERN = ['openssl' => 'OpenSSL 3.5.1 1 Jul 2025', 'curl' => 'OpenSSL/3.5.1'];

    private const OLD = ['openssl' => 'OpenSSL 3.0.13 30 Jan 2024', 'curl' => 'OpenSSL/3.0.13'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeClock('2026-12-15 10:00:00');
    }

    public function test_weak_cipher_detector(): void
    {
        $code = "<?php\n"
            ."openssl_encrypt(\$data, 'des-ede3-cbc', \$key);\n"
            ."openssl_decrypt(\$data, 'AES-256-ECB', \$key);\n"
            ."openssl_encrypt(\$data, 'rc4', \$key);\n"
            ."openssl_encrypt(\$data, 'bf-cbc', \$key);\n"
            ."mcrypt_encrypt(MCRYPT_RIJNDAEL_128, \$key, \$data, MCRYPT_MODE_CBC);\n"
            ."openssl_encrypt(\$data, 'aes-256-gcm', \$key, 0, \$iv, \$tag);\n"
            ."openssl_encrypt(\$data, \$cipher, \$key);\n"
            ."openssl_encrypt(\$data, 'aes-128-cbc', \$key);\n";

        $this->assertSame([2, 3, 4, 5, 6], $this->lines(new CipherCalls(CipherCalls::WEAK), $code));
        $this->assertSame([9], $this->lines(new CipherCalls(CipherCalls::AES128), $code));
    }

    public function test_asymmetric_detector(): void
    {
        $code = "<?php\n"
            ."openssl_sign(\$data, \$signature, \$key, OPENSSL_ALGO_SHA256);\n"
            ."\$key = openssl_pkey_new(['private_key_bits' => 4096]);\n"
            ."openssl_seal(\$data, \$sealed, \$keys, [\$public]);\n"
            ."sodium_crypto_sign_detached(\$message, \$secret);\n"
            ."sodium_crypto_box_keypair();\n"
            ."sodium_crypto_secretbox(\$message, \$nonce, \$key);\n"
            ."hash_hmac('sha256', \$data, \$key);\n"
            ."\$signer->openssl_sign();\n";

        $this->assertSame([2, 3, 4, 5, 6], $this->lines(new AsymmetricCalls, $code));
    }

    public function test_openssl_versions(): void
    {
        $this->assertSame('3.0.13', OpenSslVersion::parse('OpenSSL 3.0.13 30 Jan 2024'));
        $this->assertSame('3.5.1', OpenSslVersion::parse('OpenSSL/3.5.1'));
        $this->assertNull(OpenSslVersion::parse('LibreSSL 3.3.6'));
        $this->assertNull(OpenSslVersion::parse(null));

        $repository = $this->app();

        $this->assertSame('ready', $this->section($repository, self::MODERN)->data['categories']['transport']['status']);
        $this->assertSame('to-migrate', $this->section($repository, self::OLD)->data['categories']['transport']['status']);
        // curl can be linked against another library; then ML-KEM is not known for HTTP calls.
        $this->assertSame('unknown', $this->section($repository, ['openssl' => 'OpenSSL 3.5.1 1 Jul 2025', 'curl' => 'LibreSSL/3.3.6'])->data['categories']['transport']['status']);
    }

    public function test_passport_and_aes_128_demo(): void
    {
        $repository = $this->app("    'cipher' => 'AES-128-CBC',\n", ['laravel/passport' => 'v13.2.0', 'laravel/framework' => 'v13.46.0']);
        $repository->write('app/Support/Legacy.php', "<?php\nreturn openssl_encrypt(\$value, 'des-ede3-cbc', \$key);\n");
        $repository->commit('Legacy export', '2026-05-02T10:00:00+02:00');

        $result = $this->section($repository, self::MODERN);
        $categories = $result->data['categories'];

        $this->assertSame(['status' => 'ready', 'cipher' => 'AES-128-CBC', 'source' => 'config/app.php', 'aes256' => false], array_diff_key($categories['symmetric'], ['places' => 1]));
        $this->assertSame('to-migrate', $categories['signatures']['status']);
        $this->assertSame('Passport', $categories['signatures']['packages'][0]['name']);
        $this->assertSame('to-migrate', $categories['legacy']['status']);

        $public = $this->story($result, true);
        $card = $public->slide('crypto-status');
        $this->assertNotNull($card);
        $this->assertTrue($card->isPublic());
        $this->assertSame([
            'Symmetric: AES-256 recommended',
            'Passwords: bcrypt ready',
            'Signatures: Passport RSA to migrate',
            'TLS on this machine: hybrid ML-KEM ready',
            'Inventory based on names and code, not a GDPR, EHDS or HIPAA audit.',
        ], $card->lines);
        $this->assertNull($public->slide('crypto-details'));

        $svg = $this->app->make(CardRenderer::class)->render($public, $card, CardFormat::Story);
        // Long lines wrap on the card.
        $this->assertStringContainsString('Signatures: Passport RSA to', $svg);
        $this->assertStringNotContainsString('Legacy.php', $svg);
        $this->assertStringNotContainsString('des-ede3', $svg);

        $story = $this->story($result);
        $details = $story->slide('crypto-details');
        $this->assertNotNull($details);
        $this->assertFalse($details->isPublic());
        $this->assertContains('app/Support/Legacy.php:2 · openssl_encrypt() uses des-ede3-cbc.', $details->lines);
        $this->assertContains('laravel/passport uses RSA.', $details->lines);

        $resolutions = implode("\n", $story->slide('resolutions')->lines ?? []);
        $this->assertStringContainsString('Replace 1 weak cipher: encrypt with Crypt::encryptString()', $resolutions);
        $this->assertStringContainsString('Plan the move of app.cipher to AES-256-CBC', $resolutions);
        $this->assertStringContainsString('Changing the cipher alone makes those values unreadable.', $resolutions);
        $this->assertStringContainsString('Passport (RSA)', $resolutions);
        $this->assertStringContainsString('ML-DSA (FIPS 204)', $resolutions);
    }

    public function test_statuses_and_badges(): void
    {
        // A fresh app: Laravel's defaults, no keys, an OpenSSL with ML-KEM.
        $fresh = $this->section($this->app(), self::MODERN);
        $badges = array_column($this->story($fresh, true)->badges, 'id');

        $this->assertSame(['ready'], array_values(array_unique(array_column($fresh->data['categories'], 'status'))));
        $this->assertContains('quantum-ready', $badges);
        $this->assertContains('quantum-aware', $badges);

        // HS256 signs with a shared secret: jwt-auth needs no migration.
        $hmac = $this->app('', ['tymon/jwt-auth' => '2.2.0']);
        $hmac->write('config/jwt.php', "<?php\nreturn ['algo' => env('JWT_ALGO', Tymon\\JWTAuth\\Providers\\JWT\\Provider::ALGO_HS256)];\n");
        $hmac->commit('JWT', '2026-05-02T10:00:00+02:00');
        $this->assertSame('ready', $this->section($hmac, self::MODERN)->data['categories']['signatures']['status']);
        $this->assertSame('HS256', $this->section($hmac, self::MODERN)->data['categories']['signatures']['jwtAlgorithm']);

        $rsa = $this->app('', ['tymon/jwt-auth' => '2.2.0']);
        $rsa->write('config/jwt.php', "<?php\nreturn ['algo' => env('JWT_ALGO', 'RS256')];\n");
        $rsa->commit('JWT', '2026-05-02T10:00:00+02:00');
        $result = $this->section($rsa, self::OLD);
        $badges = array_column($this->story($result, true)->badges, 'id');

        $this->assertSame('to-migrate', $result->data['categories']['signatures']['status']);
        $this->assertNotContains('quantum-ready', $badges);
        $this->assertContains('quantum-aware', $badges);

        $unknown = $this->app("    'cipher' => env('APP_CIPHER'),\n    'other' => 'x',\n");
        $this->assertSame('AES-256-CBC', $this->section($unknown, self::MODERN)->data['categories']['symmetric']['cipher']);
        $odd = $this->app("    'cipher' => 'chacha20',\n");
        $this->assertSame('unknown', $this->section($odd, self::MODERN)->data['categories']['symmetric']['status']);
        $this->assertNotContains('quantum-aware', array_column($this->story($this->section($odd, self::MODERN), true)->badges, 'id'));
    }

    public function test_weak_cipher_is_never_on_the_public_card(): void
    {
        $repository = $this->app();
        $repository->write('app/Legacy.php', "<?php\nopenssl_encrypt(\$v, 'rc4', \$k);\n");
        $repository->commit('rc4', '2026-05-02T10:00:00+02:00');

        $card = $this->story($this->section($repository, self::MODERN), true)->slide('crypto-status');

        $this->assertNotNull($card);
        $this->assertStringNotContainsString('Legacy', implode("\n", $card->lines));
        $this->assertNull($card->values['legacy']);
    }

    /**
     * @return list<int|null>
     */
    private function lines(CodeCheck $check, string $code): array
    {
        return array_map(static fn (Issue $issue): ?int => $issue->line, $check->scan(new CodeIndex(['app/Crypto.php' => $code])));
    }

    /**
     * A repository with config/app.php and composer.lock, committed in 2025.
     *
     * @param  array<string, string>  $packages
     */
    private function app(string $config = '', array $packages = ['laravel/framework' => 'v13.46.0']): GitRepoBuilder
    {
        $repository = $this->repository();
        $repository->write('config/app.php', "<?php\n\nreturn [\n    'name' => env('APP_NAME', 'Laravel'),\n".$config."];\n");
        $repository->write('composer.lock', Locks::composer($packages));
        $repository->commit('App', '2025-11-02T10:00:00+01:00');

        return $repository;
    }

    /**
     * @param  array{openssl: string|null, curl: string|null}  $tls
     */
    private function section(GitRepoBuilder $repository, array $tls): SectionResult
    {
        $git = $this->isolatedGit(dirname($repository->root()));
        $this->app->instance(Git::class, $git);
        $this->app->instance(OpenSslVersion::class, new OpenSslVersion($tls));
        $clock = FixedClock::at('2026-12-15 10:00:00');
        $period = (new PeriodResolver($clock))->resolve(null);
        $info = (new RepositoryInspector($git))->inspect($repository->root(), new Notes);

        return $this->app->make(CryptoSection::class)->run(new SectionContext($period, $info, $clock, new Snapshot('test', 'test', [])));
    }

    private function story(SectionResult $crypto, bool $public = false): Story
    {
        $snapshot = (new Snapshot('test', 'test', ['project' => 'Shop', 'period' => ['from' => '2026-01-01', 'to' => '2026-12-15', 'key' => '2026', 'label' => '2026 so far']]))
            ->withSection(SectionResult::ok('activity', ['commits' => 4]))
            ->withSection($crypto);

        return $this->app->make(StoryBuilder::class)->build($snapshot, $public, new Hide, '2026-12-15');
    }
}
