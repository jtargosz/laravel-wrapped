<?php

namespace Jtargosz\Wrapped\Tests\Unit;

use Jtargosz\Wrapped\Secrets\SecretRules;
use Jtargosz\Wrapped\Tests\Support\FakeSecrets;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SecretRulesTest extends TestCase
{
    public function test_every_rule_finds_its_sample(): void
    {
        $rules = SecretRules::fromFiles();
        $samples = FakeSecrets::all();

        foreach ($samples as $rule => $value) {
            $found = $rules->line('config/services.php', "    'key' => '".$value."',");

            $this->assertContains($rule, array_column($found, 0), $rule);
            $this->assertSame(SecretRules::fingerprint($rule, $value), $this->fingerprintOf($found, $rule), $rule);
        }

        $this->assertCount(20, $samples);
    }

    public function test_app_key_only_in_env_files(): void
    {
        $rules = SecretRules::fromFiles();
        $line = 'APP_KEY='.FakeSecrets::appKey();

        $this->assertSame('laravel-app-key', $rules->line('.env', $line)[0][0] ?? null);
        $this->assertSame('laravel-app-key', $rules->line('deploy/.env.production', $line)[0][0] ?? null);
        $this->assertSame([], $rules->line('README.md', $line));
        $this->assertSame([], $rules->line('.env', 'APP_KEY='));
        // The key of the test suite (Pixelfed's .env.testing) protects nothing.
        $this->assertSame([], $rules->line('.env.testing', $line));
        $this->assertSame([], $rules->line('.env.ci', $line));
        $this->assertSame([], $rules->line('.env.dusk.local', $line));
        $this->assertSame([], $rules->line('.env.example', $line));
    }

    public function test_private_keys_of_tests_and_pem_headers_in_code_are_not_keys(): void
    {
        $rules = SecretRules::fromFiles();
        $lines = explode("\n", FakeSecrets::privateKey());

        // BookStack's OIDC tests and Pixelfed's HTTP signature tests make their own keys.
        $this->assertSame([], $rules->line('tests/Helpers/OidcJwtHelper.php', "return '".$lines[0]));
        $this->assertSame([], $rules->line('tests/Unit/ActivityPub/HttpMessageSignaturesTest.php', $lines[0]));
        $this->assertSame([['private-key', null]], $rules->line('app/Keys.php', "return '".$lines[0]));

        // Pixelfed's KeyGenerator checks the output of openssl for the header.
        foreach (['        return trim($output)."\n";', "            throw new SignatureException('no key');", '    }', '-----END PRIVATE KEY-----'] as $next) {
            $this->assertNull($rules->multiline('private-key', $next), $next);
        }

        // The body inside a string literal is still a key.
        $this->assertSame(SecretRules::fingerprint('private-key', $lines[1]), $rules->multiline('private-key', "'".$lines[1]));
        $this->assertSame(SecretRules::fingerprint('private-key', $lines[1]), $rules->multiline('private-key', '"'.$lines[1].'\n".'));
    }

    public function test_private_key_fingerprint_comes_from_its_first_line(): void
    {
        $rules = SecretRules::fromFiles();
        $lines = explode("\n", FakeSecrets::privateKey());

        $this->assertSame([['private-key', null]], $rules->line('id.pem', $lines[0]));
        $this->assertSame(SecretRules::fingerprint('private-key', $lines[1]), $rules->multiline('private-key', $lines[1]));
        $this->assertNull($rules->multiline('private-key', 'Proc-Type: 4,ENCRYPTED'));
        $this->assertNull($rules->multiline('private-key', ''));
    }

    #[DataProvider('negatives')]
    public function test_lookalikes_are_not_secrets(string $path, string $line): void
    {
        $this->assertSame([], SecretRules::fromFiles()->line($path, $line));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function negatives(): array
    {
        $samples = FakeSecrets::all();

        return [
            'aws documentation key' => ['README.md', 'AK'.'IAIOSFODNN7EXAMPLE'],
            'stripe test key' => ['.env', 'STRIPE_SECRET=sk'.'_test_'.FakeSecrets::alnum(24, 't')],
            'github pat too short' => ['a.php', 'gh'.'p_'.FakeSecrets::alnum(20, 's')],
            'placeholder token' => ['a.php', 'gh'.'p_'.str_repeat('x', 36)],
            'low entropy aws' => ['a.php', 'AK'.'IA'.str_repeat('AB', 8)],
            'allowed with gitleaks:allow' => ['a.php', $samples['github-pat'].' // gitleaks:allow'],
            'allowed with wrapped-ignore' => ['a.php', $samples['stripe-live-key'].' # wrapped-ignore secret: test fixture'],
            'env reference' => ['config/services.php', "'secret' => env('STRIPE_SECRET'),"],
            'too long line' => ['a.js', str_repeat('a', 4000).$samples['github-pat']],
            'twilio-like word' => ['a.php', '$task = "SKIPPED";'],
        ];
    }

    public function test_sensitive_files(): void
    {
        $rules = SecretRules::fromFiles();

        $this->assertSame('env-file', $rules->file('.env', null));
        $this->assertSame('env-file', $rules->file('apps/api/.env.production', null));
        $this->assertNull($rules->file('.env.example', null));
        $this->assertNull($rules->file('.env.dist', null));
        $this->assertSame('env-file', $rules->file('.env.local', null));
        $this->assertSame('env-file', $rules->file('.env.production.local', null));
        $this->assertSame('env-file', $rules->file('.env.backup', null));
        // Templates and test settings of real projects: BookStack, Firefly III, Pixelfed.
        foreach (['.env.example.complete', '.env.testing', '.ci/.env.ci', '.env.captcha', '.env.full', '.env.docker'] as $template) {
            $this->assertNull($rules->file($template, null), $template);
        }
        $this->assertSame('composer-auth', $rules->file('auth.json', null));
        $this->assertSame('passport-key', $rules->file('storage/oauth-private.key', null));
        $this->assertSame('ssh-key', $rules->file('deploy/id_ed25519', null));
        $this->assertNull($rules->file('deploy/id_ed25519.pub', null));
        $this->assertSame('keystore', $rules->file('certs/client.p12', null));
        $this->assertSame('database-dump', $rules->file('backup/prod.sql', "CREATE TABLE users (id int);\nINSERT INTO users VALUES (1);\n"));
        $this->assertSame('database-dump', $rules->file('backup/pg.sql', "COPY public.users (id, email) FROM stdin;\n"));
        // BookStack's dev/docker/init.db/01.sql only creates the test database.
        $this->assertNull($rules->file('dev/docker/init.db/01.sql', "CREATE DATABASE IF NOT EXISTS `bookstack-test`;\nGRANT ALL PRIVILEGES ON `bookstack-test`.* TO 'bookstack-test'@'%';\n"));
        $this->assertTrue($rules->needsContent('backup/prod.sql'));
        $this->assertSame('database-file', $rules->file('backup/prod.sql.gz', null));
        $this->assertSame('database-file', $rules->file('storage/app.sqlite', null));
        $this->assertNull($rules->file('database/schema/mysql-schema.sql', null));
        $this->assertSame('pem-private-key', $rules->file('certs/server.pem', FakeSecrets::privateKey()));
        $this->assertNull($rules->file('certs/ca.pem', "-----BEGIN CERTIFICATE-----\nMII...\n"));
        $this->assertSame('npmrc-token', $rules->file('.npmrc', '//registry.npmjs.org/:_authToken='.FakeSecrets::alnum(36, 'n')));
        $this->assertNull($rules->file('.npmrc', '//registry.npmjs.org/:_authToken=${NPM_TOKEN}'));
        $this->assertTrue($rules->needsContent('.npmrc'));
        $this->assertFalse($rules->needsContent('.env'));
        $this->assertTrue($rules->skips('vendor/aws/aws-sdk-php/tests/fixtures.php'));
        $this->assertTrue($rules->skips('tests/fixtures/keys.php', ['tests/fixtures/**']));
    }

    public function test_entropy(): void
    {
        $this->assertSame(0.0, SecretRules::entropy('aaaa'));
        $this->assertEqualsWithDelta(2.0, SecretRules::entropy('abcd'), 0.0001);
        $this->assertGreaterThan(4.5, SecretRules::entropy(FakeSecrets::alnum(36, 'e')));
    }

    /**
     * @param  list<array{0: string, 1: string|null}>  $found
     */
    private function fingerprintOf(array $found, string $rule): ?string
    {
        foreach ($found as [$id, $fingerprint]) {
            if ($id === $rule) {
                return $fingerprint;
            }
        }

        return null;
    }
}
