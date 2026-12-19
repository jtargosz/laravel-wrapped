<?php

namespace Jtargosz\Wrapped\Tests\Support;

use Jtargosz\Wrapped\Sections\ComposerSecuritySection;
use Jtargosz\Wrapped\Security\Advisory;
use Jtargosz\Wrapped\Security\ExposureCalculator;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Snapshot\Snapshot;

/**
 * A snapshot with realistic section data, without reading a repository.
 * Private details carry markers ("PRIVATE-...") so tests can check that
 * public outputs never contain them.
 */
final class SnapshotFactory
{
    /**
     * @param  array<string, array<string, mixed>>  $overrides  section id => data merged over the defaults
     * @param  array<string, mixed>  $meta  merged over the default meta, e.g. ['project' => 'Sklep Łódź']
     */
    public static function make(array $overrides = [], array $meta = []): Snapshot
    {
        $heatmap = array_fill(0, 7, array_fill(0, 24, 0));
        $heatmap[0][9] = 30;
        $heatmap[2][22] = 41;
        $heatmap[2][23] = 12;
        $heatmap[4][1] = 9;
        $heatmap[5][11] = 14;
        $heatmap[6][15] = 10;
        $heatmap[1][14] = 104;

        $activity = [
            'commits' => 220,
            'allCommits' => 241,
            'activeDays' => 151,
            'people' => 3,
            'peopleList' => [
                ['name' => 'PRIVATE-Ada', 'commits' => 150, 'lines' => 9000],
                ['name' => 'Bob Builder', 'commits' => 60, 'lines' => 3000],
                ['name' => 'Cy', 'commits' => 10, 'lines' => 100],
            ],
            'lines' => ['added' => 48210, 'deleted' => 12004],
            'months' => array_combine(
                array_map(static fn (int $m): string => sprintf('2026-%02d', $m), range(1, 12)),
                [10, 15, 40, 20, 18, 22, 12, 8, 25, 20, 20, 10]
            ),
            'busiestMonth' => ['month' => '2026-03', 'commits' => 40],
            'busiestDay' => ['date' => '2026-03-20', 'commits' => 9],
            'heatmap' => $heatmap,
            'busiestHour' => ['weekday' => 2, 'hour' => 14, 'commits' => 104],
            'nights' => 9,
            'weekends' => 24,
            'streak' => ['days' => 14, 'from' => '2026-03-02', 'to' => '2026-03-15'],
            'longestBreak' => ['days' => 23, 'from' => '2026-08-01', 'to' => '2026-08-23'],
            'biggestCommit' => ['sha' => str_repeat('a', 40), 'subject' => 'PRIVATE-SUBJECT rewrite for client X', 'date' => '2026-06-07', 'lines' => 3200, 'files' => 41],
            'topFiles' => [
                ['path' => 'app/Http/Controllers/CheckoutController.php', 'commits' => 48],
                ['path' => 'routes/web.php', 'commits' => 30],
            ],
            'ai' => ['commits' => 84, 'share' => 0.3818, 'agents' => ['Claude Code' => 60, 'Cursor' => 24]],
            'bots' => ['commits' => 21, 'dependencyCommits' => 19, 'byName' => ['Dependabot' => 19, 'GitHub Actions' => 2]],
            'firstCommit' => ['sha' => str_repeat('b', 40), 'date' => '2026-01-05'],
            'lastCommit' => ['sha' => str_repeat('c', 40), 'date' => '2026-12-12'],
            'birthday' => ['date' => '2019-04-02', 'sha' => str_repeat('d', 40), 'shallow' => false],
        ];

        $codebase = [
            'built' => ['migrations' => 12, 'models' => 5, 'livewire' => 3, 'filament' => 4, 'tests' => 9],
            'removed' => ['controllers' => 1],
            'files' => ['start' => 340, 'end' => 402, 'added' => 70, 'removed' => 8],
            'tests' => ['start' => 140, 'end' => 212, 'files' => ['start' => 20, 'end' => 31]],
            'todos' => [
                'start' => 30,
                'end' => 18,
                'files' => 12,
                'oldest' => ['date' => '2020-04-02', 'file' => 'app/PRIVATE-FILE.php', 'line' => 12, 'text' => '// TODO PRIVATE-TODO', 'author' => 'PRIVATE-Ada'],
            ],
            'skeleton' => ['start' => 'laravel-10', 'end' => 'laravel-11'],
            'startCommit' => str_repeat('e', 40),
            'endCommit' => str_repeat('f', 40),
        ];

        $dependencies = [
            'laravel' => [
                'start' => '12.40.0',
                'end' => '13.46.0',
                'updates' => 9,
                'majorUpgrades' => [['from' => 12, 'to' => 13, 'fromVersion' => '12.53.0', 'toVersion' => '13.0.0', 'date' => '2026-03-20']],
            ],
            'php' => ['constraint' => '^8.3', 'platform' => null],
            'composer' => [
                'lockFound' => true,
                'updates' => 14,
                'packages' => ['start' => 102, 'end' => 118],
                'direct' => ['start' => 12, 'end' => 14],
                'added' => [['package' => 'laravel/pulse', 'dev' => false, 'date' => '2026-03-20']],
                'removed' => [['package' => 'laravel/ui', 'dev' => false, 'date' => '2026-03-20']],
                'majorUpgrades' => [['package' => 'laravel/framework', 'from' => '12.53.0', 'to' => '13.0.0', 'date' => '2026-03-20']],
            ],
            'npm' => [
                'lockFound' => true,
                'updates' => 22,
                'packages' => ['start' => 300, 'end' => 310],
                'direct' => ['start' => 8, 'end' => 8],
                'added' => [],
                'removed' => [],
                'majorUpgrades' => [['package' => 'tailwindcss', 'from' => '3.4.17', 'to' => '4.0.0', 'date' => '2026-04-02']],
            ],
        ];

        $exposures = [];

        foreach ([2, 3, 3, 5, 6] as $index => $days) {
            $exposures[] = self::exposure('laravel/framework', 'PKSA-laravel-'.$index, 'medium', '2026-0'.($index + 3).'-10', ExposureCalculator::PATCHED, ['daysToPatch' => $days]);
        }

        $exposures[] = self::exposure('symfony/http-foundation', 'PKSA-symfony-1', 'high', '2026-11-02', ExposureCalculator::PATCHED_BEFORE, ['daysAhead' => 30]);
        $exposures[] = self::exposure('acme/PRIVATE-pkg', 'PKSA-PRIVATE-1', 'critical', '2026-12-01', ExposureCalculator::OPEN, [
            'end' => null, 'daysOpen' => 14, 'current' => '1.2.0', 'fixedIn' => '1.2.1',
        ]);

        $security = [
            'lockFound' => true,
            'checked' => true,
            'source' => 'packagist',
            'checkedAt' => '2026-12-15T10:00:00+00:00',
            'fromCache' => false,
            'packages' => 118,
            'unknown' => [],
            'unchecked' => 0,
            'exposures' => $exposures,
            'summary' => ComposerSecuritySection::summary($exposures),
            'signals' => [
                ['type' => 'plugin', 'plugin' => 'acme/PRIVATE-plugin', 'date' => '2026-05-04'],
                ['type' => 'vcs-source', 'package' => 'acme/PRIVATE-vcs', 'source' => 'git', 'version' => 'dev-main'],
            ],
        ];

        $support = [
            'laravel' => [
                'version' => '13.46.0', 'major' => 13, 'status' => 'known', 'securityUntil' => '2028-03-17', 'bugFixesUntil' => null,
                'supported' => true, 'unsupportedDays' => 0, 'unsupported' => [],
            ],
            'php' => [
                'version' => '8.4', 'source' => 'platform', 'status' => 'known', 'securityUntil' => '2028-12-31', 'activeUntil' => '2026-12-31',
                'supported' => true, 'unsupportedDays' => 0, 'unsupported' => [],
            ],
            'next' => ['subject' => 'laravel', 'version' => '13', 'date' => '2028-03-17', 'days' => 458],
            'verifiedAt' => '2026-12-15',
        ];

        $sections = [
            'activity' => array_replace($activity, $overrides['activity'] ?? []),
            'codebase' => array_replace($codebase, $overrides['codebase'] ?? []),
            'dependencies' => array_replace($dependencies, $overrides['dependencies'] ?? []),
            'composer-security' => array_replace($security, $overrides['composer-security'] ?? []),
            'npm-security' => array_replace([
                'lockFound' => true,
                'checked' => true,
                'source' => 'osv',
                'checkedAt' => '2026-12-15T10:00:00+00:00',
                'fromCache' => false,
                'versions' => 1240,
                'unchecked' => 0,
                'exposures' => [],
                'malicious' => [],
                'summary' => ComposerSecuritySection::summary([]) + ['malicious' => 0],
                'signals' => [],
            ], $overrides['npm-security'] ?? []),
            'support' => array_replace($support, $overrides['support'] ?? []),
            'code-security' => array_replace([
                'complete' => true,
                'start' => str_repeat('e', 40),
                'end' => str_repeat('f', 40),
                'files' => ['start' => 300, 'end' => 340],
                'fixed' => [
                    ['check' => 'sql-injection-raw', 'file' => 'app/PRIVATE-FIXED.php', 'line' => 12, 'message' => 'whereRaw() builds SQL from a variable instead of using bindings.', 'fingerprint' => 'aaaaaaaaaaaaaaaa'],
                ],
                'open' => [
                    ['check' => 'blade-unescaped-output', 'file' => 'resources/views/PRIVATE-open.blade.php', 'line' => 4, 'message' => '{!! $request->name !!} prints without escaping.', 'fingerprint' => 'bbbbbbbbbbbbbbbb',
                        'new' => true, 'commit' => str_repeat('c', 40), 'date' => '2026-11-03', 'author' => 'PRIVATE-Ada', 'agents' => ['Cursor']],
                ],
                'suppressed' => 0,
                'summary' => ['fixed' => 1, 'new' => 1, 'open' => 1, 'fixedByCheck' => ['sql-injection-raw' => 1], 'openByCheck' => ['blade-unescaped-output' => 1], 'aiOpen' => 1],
                'commits' => ['count' => 4, 'advisories' => 2, 'list' => [['sha' => str_repeat('d', 40), 'date' => '2026-06-02', 'subject' => 'PRIVATE-SUBJECT fix XSS']]],
                'securityCode' => [
                    'policies' => ['start' => 2, 'end' => 5],
                    'rateLimiters' => ['start' => 1, 'end' => 2],
                    'throttle' => ['start' => 1, 'end' => 1],
                    'signed' => ['start' => 0, 'end' => 0],
                    'gates' => ['start' => 0, 'end' => 0],
                ],
            ], $overrides['code-security'] ?? []),
            'crypto' => array_replace([
                'revision' => str_repeat('f', 40),
                'categories' => [
                    'symmetric' => ['status' => 'ready', 'cipher' => 'AES-256-CBC', 'source' => 'config/app.php', 'aes256' => true, 'places' => []],
                    'passwords' => ['status' => 'ready', 'driver' => 'bcrypt', 'source' => 'default'],
                    'signatures' => [
                        'status' => 'to-migrate',
                        'packages' => [['package' => 'laravel/passport', 'name' => 'Passport', 'uses' => 'RSA', 'short' => 'RSA']],
                        'jwtAlgorithm' => null,
                        'places' => [['file' => 'app/PRIVATE-Signer.php', 'line' => 9, 'message' => 'openssl_sign() signs with RSA or ECDSA.']],
                    ],
                    'transport' => ['status' => 'ready', 'openssl' => '3.5.9', 'curl' => '3.5.10', 'curlLibrary' => 'OpenSSL/3.5.10', 'needed' => '3.5.0'],
                    'legacy' => ['status' => 'ready', 'places' => []],
                ],
                'suppressed' => 0,
                'deprecatedAfter' => 2030,
                'disallowedAfter' => 2035,
                'references' => [],
                'verifiedAt' => '2026-12-15',
            ], $overrides['crypto'] ?? []),
            'sensitive-data' => array_replace([
                'revision' => str_repeat('f', 40),
                'start' => str_repeat('e', 40),
                'fields' => [
                    ['table' => 'patients', 'column' => 'PRIVATE_diagnosis', 'category' => 'health', 'type' => 'text', 'migration' => 'database/migrations/x.php', 'line' => 14,
                        'model' => 'App\Models\Patient', 'modelFile' => 'app/Models/Patient.php', 'cast' => null, 'status' => 'plaintext', 'hidden' => false, 'assignable' => true,
                        'logged' => [['file' => 'app/Http/Controllers/PRIVATE-PatientController.php', 'line' => 42]], 'massAssigned' => [], 'new' => true, 'encryptedThisPeriod' => false],
                ],
                'dropped' => [],
                'tables' => 6,
                'models' => 4,
                'signals' => ['start' => [], 'end' => ['audit-log' => 'composer.lock: owen-it/laravel-auditing']],
                'shipped' => ['audit-log'],
                'summary' => ['fields' => 1, 'protected' => 0, 'encrypted' => 0, 'hashed' => 0, 'plaintext' => 1, 'noModel' => 0, 'logged' => 1, 'encryptedThisPeriod' => 0, 'dropped' => 0, 'categories' => ['health']],
                'categoryNames' => ['health' => 'Health'],
                'showCategories' => false,
                'verifiedAt' => '2026-12-15',
            ], $overrides['sensitive-data'] ?? []),
            'db-encryption' => array_replace([
                'database' => ['read' => true, 'reason' => null, 'driver' => 'sqlite'],
                'coverage' => [
                    ['table' => 'patients', 'column' => 'PRIVATE_diagnosis', 'category' => 'health', 'status' => 'plaintext', 'cast' => null, 'source' => 'migration', 'rows' => 1000, 'encrypted' => 0, 'plaintext' => 1000, 'share' => 0.0],
                ],
                'summary' => ['columns' => 1, 'encryptedColumns' => 0, 'rows' => 0, 'encryptedRows' => 0, 'plaintextRows' => 0, 'share' => null, 'extraColumns' => 0],
                'transport' => ['status' => 'ready', 'where' => 'local', 'tls' => null, 'driver' => 'sqlite'],
                'backups' => ['status' => 'unknown', 'reason' => 'outside-the-app'],
                'integrations' => ['status' => 'ready', 'hosts' => [], 'probed' => null],
                'probe' => null,
                'matrix' => ['health' => ['rest' => ['status' => 'to-migrate', 'reason' => 'plaintext-column'], 'transport' => 'ready', 'backups' => 'unknown', 'integrations' => 'ready', 'signatures' => 'to-migrate']],
                'categoryNames' => ['health' => 'Health'],
                'showCategories' => false,
                'retention' => false,
            ], $overrides['db-encryption'] ?? []),
            'secrets' => array_replace([
                'complete' => true,
                'commits' => 220,
                'files' => 402,
                'ignored' => 0,
                'findings' => [],
                'summary' => ['found' => 0, 'inHead' => 0, 'historyOnly' => 0],
            ], $overrides['secrets'] ?? []),
        ];

        $snapshot = new Snapshot('2026', 'test', array_replace([
            'project' => 'Acme Shop',
            'period' => ['from' => '2026-01-01', 'to' => '2026-12-15', 'year' => 2026, 'key' => '2026', 'label' => '2026 so far'],
            'repository' => ['state' => 'ready', 'root' => '/work/PRIVATE-PATH', 'prefix' => '', 'head' => str_repeat('f', 40), 'branch' => 'main', 'shallow' => false],
            'external' => false,
            'offline' => false,
            'generatedAt' => '2026-12-15T10:00:00+00:00',
            'tool' => ['name' => 'jtargosz/laravel-wrapped', 'version' => 'dev'],
            'laravel' => '13.46.0',
            'php' => '8.6.0',
        ], $meta), [], [['code' => 'shallow-clone', 'level' => 'warning', 'message' => 'PRIVATE-NOTE shallow', 'hint' => null]]);

        foreach ($sections as $id => $data) {
            $snapshot = $snapshot->withSection(SectionResult::ok($id, $data));
        }

        return $snapshot;
    }

    /**
     * An exposure as ExposureCalculator makes it. Private exposures carry
     * PRIVATE- markers in the title.
     *
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public static function exposure(string $package, string $id, string $severity, string $published, string $status, array $extra = []): array
    {
        return array_replace([
            'package' => $package,
            'advisory' => (new Advisory($id, $package, 'PRIVATE-ADVISORY '.$id, $published, $severity, null, null, 'https://example.com/'.$id, '<1.2.1'))->toArray(),
            'versions' => ['1.2.0'],
            'start' => '2026-01-01',
            'startedBefore' => true,
            'end' => '2026-12-01',
            'endSha' => str_repeat('9', 40),
            'endedBy' => 'update',
            'endVersion' => '1.2.1',
            'status' => $status,
            'daysToPatch' => null,
            'daysAhead' => null,
            'daysOpen' => null,
            'current' => '1.2.1',
            'fixedIn' => null,
        ], $extra);
    }
}
