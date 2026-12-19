<?php

// Writes resources/demo/snapshot.json: the year of "Acme Health", a
// fictional clinic. Run from the package root, then check the tests:
//   php tests/Fixtures/demo/make-snapshot.php

require __DIR__.'/../../../vendor/autoload.php';

use Jtargosz\Wrapped\Sections\ComposerSecuritySection;
use Jtargosz\Wrapped\Security\Advisory;
use Jtargosz\Wrapped\Security\ExposureCalculator;
use Jtargosz\Wrapped\Snapshot\SectionResult;
use Jtargosz\Wrapped\Snapshot\Snapshot;

$sha = static fn (string $seed): string => sha1('acme-health-'.$seed);

// Commits by weekday (Mon..Sun) and hour: office hours, a late Tuesday
// release habit and a few weekend fixes.
$day = [1.0, 1.25, 1.1, 1.0, 0.8, 0.12, 0.08];
$hour = [0.05, 0.02, 0.01, 0, 0, 0, 0.02, 0.1, 0.5, 1.0, 1.1, 1.05, 0.5, 0.8, 1.15, 1.1, 1.0, 0.8, 0.4, 0.2, 0.15, 0.2, 0.25, 0.12];
$heatmap = [];
$weights = 0.0;

foreach ($day as $d => $dw) {
    foreach ($hour as $h => $hw) {
        $weights += $dw * $hw;
    }
}

$commits = 0;

foreach ($day as $d => $dw) {
    foreach ($hour as $h => $hw) {
        $heatmap[$d][$h] = (int) round(812 * $dw * $hw / $weights);
        $commits += $heatmap[$d][$h];
    }
}

$busiest = ['weekday' => 1, 'hour' => 0, 'commits' => -1];
$nights = 0;
$weekends = 0;

foreach ($heatmap as $d => $hours) {
    foreach ($hours as $h => $count) {
        if ($count > $busiest['commits']) {
            $busiest = ['weekday' => $d + 1, 'hour' => $h, 'commits' => $count];
        }

        if (in_array($h, [0, 1, 2, 3, 4], true)) {
            $nights += $count;
        }

        if ($d >= 5) {
            $weekends += $count;
        }
    }
}

$share = [7, 6, 13, 9, 8, 9, 7, 5, 9, 10, 9, 8];
$months = [];
$left = $commits;

foreach ($share as $index => $part) {
    $months[sprintf('2026-%02d', $index + 1)] = $index === 11 ? $left : (int) round($commits * $part / 100);
    $left -= $months[sprintf('2026-%02d', $index + 1)];
}

$activity = [
    'commits' => $commits,
    'allCommits' => $commits + 41,
    'activeDays' => 214,
    'people' => 4,
    'peopleList' => [
        ['name' => 'Maya Chen', 'commits' => 341, 'lines' => 48210],
        ['name' => 'Tom Novak', 'commits' => 228, 'lines' => 37120],
        ['name' => 'Priya Raman', 'commits' => 170, 'lines' => 29800],
        ['name' => 'Leo Garcia', 'commits' => $commits - 739, 'lines' => 13020],
    ],
    'lines' => ['added' => 96412, 'deleted' => 31738],
    'months' => $months,
    'busiestMonth' => ['month' => '2026-03', 'commits' => $months['2026-03']],
    'busiestDay' => ['date' => '2026-03-24', 'commits' => 23],
    'heatmap' => $heatmap,
    'busiestHour' => $busiest,
    'nights' => $nights,
    'weekends' => $weekends,
    'streak' => ['days' => 19, 'from' => '2026-03-09', 'to' => '2026-03-27'],
    'longestBreak' => ['days' => 12, 'from' => '2026-08-03', 'to' => '2026-08-14'],
    'biggestCommit' => ['sha' => $sha('upgrade'), 'subject' => 'Upgrade to Laravel 13', 'date' => '2026-03-24', 'lines' => 5840, 'files' => 212],
    'topFiles' => [
        ['path' => 'app/Http/Controllers/AppointmentController.php', 'commits' => 74],
        ['path' => 'app/Models/Patient.php', 'commits' => 51],
    ],
    'ai' => ['commits' => 301, 'share' => round(301 / $commits, 4), 'agents' => ['Claude Code' => 188, 'Cursor' => 79, 'GitHub Copilot' => 34]],
    'bots' => ['commits' => 96, 'dependencyCommits' => 90, 'byName' => ['Dependabot' => 90, 'GitHub Actions' => 6]],
    'firstCommit' => ['sha' => $sha('first'), 'date' => '2026-01-05'],
    'lastCommit' => ['sha' => $sha('last'), 'date' => '2026-12-17'],
    'birthday' => ['date' => '2021-09-14', 'sha' => $sha('birthday'), 'shallow' => false],
];

$codebase = [
    'built' => ['migrations' => 31, 'models' => 9, 'filament' => 12, 'livewire' => 6, 'jobs' => 7, 'notifications' => 5],
    'removed' => ['controllers' => 2],
    'files' => ['start' => 612, 'end' => 788, 'added' => 203, 'removed' => 27],
    'tests' => ['start' => 388, 'end' => 571, 'files' => ['start' => 74, 'end' => 119]],
    'todos' => [
        'start' => 46,
        'end' => 21,
        'files' => 14,
        'oldest' => ['date' => '2021-11-03', 'file' => 'app/Services/Billing/InvoiceExporter.php', 'line' => 88, 'text' => '// TODO: handle partial refunds', 'author' => 'Tom Novak'],
    ],
    'skeleton' => ['start' => 'laravel-11', 'end' => 'laravel-11'],
    'startCommit' => $sha('start'),
    'endCommit' => $sha('end'),
];

$dependencies = [
    'laravel' => [
        'start' => '12.44.0',
        'end' => '13.5.2',
        'updates' => 11,
        'majorUpgrades' => [['from' => 12, 'to' => 13, 'fromVersion' => '12.53.0', 'toVersion' => '13.0.0', 'date' => '2026-03-24']],
    ],
    'php' => ['constraint' => '^8.3', 'platform' => null],
    'composer' => [
        'lockFound' => true,
        'updates' => 38,
        'packages' => ['start' => 131, 'end' => 142],
        'direct' => ['start' => 17, 'end' => 20],
        'added' => [
            ['package' => 'spatie/laravel-backup', 'dev' => false, 'date' => '2026-02-11'],
            ['package' => 'owen-it/laravel-auditing', 'dev' => false, 'date' => '2026-05-06'],
            ['package' => 'laravel/pulse', 'dev' => false, 'date' => '2026-07-21'],
        ],
        'removed' => [['package' => 'laravel/ui', 'dev' => false, 'date' => '2026-03-24']],
        'majorUpgrades' => [
            ['package' => 'laravel/framework', 'from' => '12.53.0', 'to' => '13.0.0', 'date' => '2026-03-24'],
            ['package' => 'filament/filament', 'from' => '3.3.14', 'to' => '4.0.0', 'date' => '2026-06-10'],
        ],
    ],
    'npm' => [
        'lockFound' => true,
        'updates' => 26,
        'packages' => ['start' => 412, 'end' => 388],
        'direct' => ['start' => 11, 'end' => 10],
        'added' => [],
        'removed' => [],
        'majorUpgrades' => [['package' => 'tailwindcss', 'from' => '3.4.17', 'to' => '4.1.0', 'date' => '2026-04-08']],
    ],
];

/**
 * An exposure as ExposureCalculator makes it, with a fictional advisory.
 */
$exposure = static function (string $package, string $id, string $title, string $severity, string $published, string $status, array $extra = []) use ($sha): array {
    return array_replace([
        'package' => $package,
        'advisory' => (new Advisory($id, $package, $title, $published, $severity, null, null, 'https://example.com/advisories/'.$id, '<'.($extra['fixedIn'] ?? $extra['endVersion'] ?? '1.0.0')))->toArray(),
        'versions' => [$extra['current'] ?? '1.0.0'],
        'start' => $published,
        'startedBefore' => false,
        'end' => null,
        'endSha' => null,
        'endedBy' => null,
        'endVersion' => null,
        'status' => $status,
        'daysToPatch' => null,
        'daysAhead' => null,
        'daysOpen' => null,
        'current' => '1.0.0',
        'fixedIn' => null,
    ], $extra);
};

$patched = static fn (string $package, string $id, string $title, string $severity, string $published, int $days, string $to) => $exposure($package, $id, $title, $severity, $published, ExposureCalculator::PATCHED, [
    'end' => date('Y-m-d', strtotime($published.' +'.$days.' days')),
    'endSha' => $sha($id),
    'endedBy' => 'update',
    'endVersion' => $to,
    'daysToPatch' => $days,
    'current' => $to,
]);

$composerExposures = [
    $patched('laravel/framework', 'DEMO-2026-0101', 'Demo advisory: signed URL check skipped for some routes', 'medium', '2026-02-03', 2, '12.49.1'),
    $patched('laravel/framework', 'DEMO-2026-0102', 'Demo advisory: validation bypass in nested arrays', 'high', '2026-04-15', 1, '13.2.1'),
    $patched('livewire/livewire', 'DEMO-2026-0103', 'Demo advisory: property update without authorization', 'high', '2026-05-27', 3, '3.6.4'),
    $patched('guzzlehttp/guzzle', 'DEMO-2026-0104', 'Demo advisory: cookie sent to the wrong host', 'medium', '2026-07-09', 4, '7.10.1'),
    $patched('league/flysystem', 'DEMO-2026-0105', 'Demo advisory: path traversal on Windows', 'medium', '2026-09-22', 2, '3.30.1'),
    $exposure('symfony/http-foundation', 'DEMO-2026-0106', 'Demo advisory: trusted proxy header spoofing', 'high', '2026-10-30', ExposureCalculator::PATCHED_BEFORE, [
        'start' => '2026-01-01', 'startedBefore' => true, 'end' => '2026-09-30', 'endSha' => $sha('symfony'), 'endedBy' => 'update', 'endVersion' => '7.3.5', 'daysAhead' => 30, 'current' => '7.3.5',
    ]),
    $exposure('laravel/framework', 'DEMO-2026-0107', 'Demo advisory: mass assignment through JSON column paths', 'high', '2026-12-09', ExposureCalculator::OPEN, [
        'daysOpen' => 9, 'current' => '13.5.2', 'fixedIn' => '13.5.3',
    ]),
    $exposure('league/commonmark', 'DEMO-2026-0108', 'Demo advisory: slow parsing of nested emphasis', 'medium', '2026-12-02', ExposureCalculator::OPEN, [
        'daysOpen' => 16, 'current' => '2.7.0', 'fixedIn' => '2.7.1',
    ]),
];

$npmExposures = [
    $patched('axios', 'DEMO-2026-0201', 'Demo advisory: request smuggling through proxy settings', 'medium', '2026-03-11', 5, '1.9.2'),
    $patched('vite', 'DEMO-2026-0202', 'Demo advisory: dev server file read', 'medium', '2026-06-18', 2, '6.3.6'),
];

$sections = [
    'activity' => $activity,
    'codebase' => $codebase,
    'dependencies' => $dependencies,
    'composer-security' => [
        'lockFound' => true,
        'checked' => true,
        'source' => 'packagist',
        'checkedAt' => '2026-12-18T09:00:00+00:00',
        'fromCache' => false,
        'packages' => 142,
        'unknown' => [],
        'unchecked' => 0,
        'exposures' => $composerExposures,
        'summary' => ComposerSecuritySection::summary($composerExposures),
        'signals' => [],
    ],
    'npm-security' => [
        'lockFound' => true,
        'checked' => true,
        'source' => 'osv',
        'checkedAt' => '2026-12-18T09:00:00+00:00',
        'fromCache' => false,
        'versions' => 1188,
        'unchecked' => 0,
        'exposures' => $npmExposures,
        'malicious' => [],
        'summary' => ComposerSecuritySection::summary($npmExposures) + ['malicious' => 0],
        'signals' => [],
    ],
    'support' => [
        'laravel' => [
            'version' => '13.5.2', 'major' => 13, 'status' => 'known', 'securityUntil' => '2028-03-17', 'bugFixesUntil' => '2027-09-17',
            'supported' => true, 'unsupportedDays' => 0, 'unsupported' => [],
        ],
        'php' => [
            'version' => '8.4', 'source' => 'platform', 'status' => 'known', 'securityUntil' => '2028-12-31', 'activeUntil' => '2026-12-31',
            'supported' => true, 'unsupportedDays' => 0, 'unsupported' => [],
        ],
        'next' => ['subject' => 'laravel', 'version' => '13', 'date' => '2028-03-17', 'days' => 455],
        'verifiedAt' => '2026-12-15',
    ],
    'secrets' => [
        'complete' => true,
        'commits' => $commits,
        'files' => 788,
        'ignored' => 0,
        'findings' => [],
        'summary' => ['found' => 0, 'inHead' => 0, 'historyOnly' => 0],
    ],
    'code-security' => [
        'complete' => true,
        'start' => $sha('start'),
        'end' => $sha('end'),
        'files' => ['start' => 540, 'end' => 702],
        'fixed' => [
            ['check' => 'sql-injection-raw', 'file' => 'app/Http/Controllers/ReportController.php', 'line' => 57, 'message' => 'orderByRaw() builds SQL from a variable instead of using bindings.', 'fingerprint' => substr(hash('sha256', 'demo-sqli'), 0, 16)],
            ['check' => 'mass-assignment-request-all', 'file' => 'app/Http/Controllers/AppointmentController.php', 'line' => 112, 'message' => 'Appointment::create($request->all()) fills every field from the request.', 'fingerprint' => substr(hash('sha256', 'demo-mass'), 0, 16)],
        ],
        'open' => [
            ['check' => 'blade-unescaped-output', 'file' => 'resources/views/patients/show.blade.php', 'line' => 18, 'message' => '{!! $patient->clinical_notes !!} prints without escaping.', 'fingerprint' => substr(hash('sha256', 'demo-xss'), 0, 16),
                'new' => true, 'commit' => $sha('xss'), 'date' => '2026-10-14', 'author' => 'Leo Garcia', 'agents' => ['Cursor']],
        ],
        'suppressed' => 1,
        'summary' => [
            'fixed' => 2, 'new' => 1, 'open' => 1,
            'fixedByCheck' => ['sql-injection-raw' => 1, 'mass-assignment-request-all' => 1],
            'openByCheck' => ['blade-unescaped-output' => 1],
            'aiOpen' => 1,
        ],
        'commits' => ['count' => 9, 'advisories' => 3, 'list' => [['sha' => $sha('sec'), 'date' => '2026-04-16', 'subject' => 'Update laravel/framework for the validation advisory']]],
        'securityCode' => [
            'policies' => ['start' => 3, 'end' => 8],
            'rateLimiters' => ['start' => 1, 'end' => 3],
            'throttle' => ['start' => 2, 'end' => 5],
            'signed' => ['start' => 0, 'end' => 2],
            'gates' => ['start' => 1, 'end' => 1],
        ],
    ],
    'crypto' => [
        'revision' => $sha('end'),
        'categories' => [
            'symmetric' => ['status' => 'ready', 'cipher' => 'AES-256-CBC', 'source' => 'config/app.php', 'aes256' => true, 'places' => []],
            'passwords' => ['status' => 'ready', 'driver' => 'argon2id', 'source' => 'config/hashing.php'],
            'signatures' => [
                'status' => 'to-migrate',
                'packages' => [['package' => 'laravel/passport', 'name' => 'Passport', 'uses' => 'RSA', 'short' => 'RSA']],
                'jwtAlgorithm' => null,
                'places' => [],
            ],
            'transport' => ['status' => 'ready', 'openssl' => '3.5.4', 'curl' => '3.5.4', 'curlLibrary' => 'OpenSSL/3.5.4', 'needed' => '3.5.0'],
            'legacy' => ['status' => 'ready', 'places' => []],
        ],
        'suppressed' => 0,
        'deprecatedAfter' => 2030,
        'disallowedAfter' => 2035,
        'references' => [],
        'verifiedAt' => '2026-12-15',
    ],
    'sensitive-data' => [
        'revision' => $sha('end'),
        'start' => $sha('start'),
        'fields' => [
            ['table' => 'patients', 'column' => 'diagnosis', 'category' => 'health', 'type' => 'text', 'migration' => 'database/migrations/2022_03_01_000000_create_patients_table.php', 'line' => 18,
                'model' => 'App\Models\Patient', 'modelFile' => 'app/Models/Patient.php', 'cast' => 'encrypted', 'status' => 'encrypted', 'hidden' => true, 'assignable' => true,
                'logged' => [], 'massAssigned' => [], 'new' => false, 'encryptedThisPeriod' => true],
            ['table' => 'patients', 'column' => 'insurance_number', 'category' => 'identifier', 'type' => 'text', 'migration' => 'database/migrations/2022_03_01_000000_create_patients_table.php', 'line' => 16,
                'model' => 'App\Models\Patient', 'modelFile' => 'app/Models/Patient.php', 'cast' => 'encrypted', 'status' => 'encrypted', 'hidden' => true, 'assignable' => true,
                'logged' => [], 'massAssigned' => [], 'new' => false, 'encryptedThisPeriod' => false],
            ['table' => 'patients', 'column' => 'clinical_notes', 'category' => 'health', 'type' => 'text', 'migration' => 'database/migrations/2026_10_02_000000_add_clinical_notes_to_patients.php', 'line' => 14,
                'model' => 'App\Models\Patient', 'modelFile' => 'app/Models/Patient.php', 'cast' => null, 'status' => 'plaintext', 'hidden' => false, 'assignable' => true,
                'logged' => [['file' => 'app/Http/Controllers/PatientController.php', 'line' => 42]], 'massAssigned' => [], 'new' => true, 'encryptedThisPeriod' => false],
            ['table' => 'lab_results', 'column' => 'result', 'category' => 'health', 'type' => 'text', 'migration' => 'database/migrations/2026_02_09_000000_create_lab_results_table.php', 'line' => 15,
                'model' => 'App\Models\LabResult', 'modelFile' => 'app/Models/LabResult.php', 'cast' => 'encrypted', 'status' => 'encrypted', 'hidden' => true, 'assignable' => false,
                'logged' => [], 'massAssigned' => [], 'new' => true, 'encryptedThisPeriod' => true],
        ],
        'dropped' => [],
        'tables' => 23,
        'models' => 9,
        'signals' => [
            'start' => [],
            'end' => [
                'backup-encryption' => 'config/backup.php: BACKUP_ARCHIVE_PASSWORD',
                'audit-log' => 'composer.lock: owen-it/laravel-auditing',
                'data-export' => 'app/Actions/ExportPatientData.php',
            ],
        ],
        'shipped' => ['backup-encryption', 'audit-log', 'data-export'],
        'summary' => ['fields' => 4, 'protected' => 3, 'encrypted' => 3, 'hashed' => 0, 'plaintext' => 1, 'noModel' => 0, 'logged' => 1, 'encryptedThisPeriod' => 2, 'dropped' => 0, 'categories' => ['health', 'identifier']],
        'categoryNames' => ['health' => 'Health', 'identifier' => 'National identifiers'],
        'showCategories' => false,
        'verifiedAt' => '2026-12-15',
    ],
    'db-encryption' => [
        'database' => ['read' => true, 'reason' => null, 'driver' => 'pgsql'],
        'coverage' => [
            ['table' => 'patients', 'column' => 'diagnosis', 'category' => 'health', 'status' => 'encrypted', 'cast' => 'encrypted', 'source' => 'migration', 'rows' => 4812, 'encrypted' => 4800, 'plaintext' => 12, 'share' => 0.9975],
            ['table' => 'patients', 'column' => 'insurance_number', 'category' => 'identifier', 'status' => 'encrypted', 'cast' => 'encrypted', 'source' => 'migration', 'rows' => 4812, 'encrypted' => 4812, 'plaintext' => 0, 'share' => 1.0],
            ['table' => 'patients', 'column' => 'clinical_notes', 'category' => 'health', 'status' => 'plaintext', 'cast' => null, 'source' => 'migration', 'rows' => 3977, 'encrypted' => 0, 'plaintext' => 3977, 'share' => 0.0],
            ['table' => 'lab_results', 'column' => 'result', 'category' => 'health', 'status' => 'encrypted', 'cast' => 'encrypted', 'source' => 'migration', 'rows' => 19340, 'encrypted' => 19340, 'plaintext' => 0, 'share' => 1.0],
        ],
        'summary' => ['columns' => 4, 'encryptedColumns' => 3, 'rows' => 28964, 'encryptedRows' => 28952, 'plaintextRows' => 12, 'share' => round(28952 / 28964, 4), 'extraColumns' => 0],
        'transport' => ['status' => 'ready', 'where' => 'local', 'tls' => null, 'driver' => 'pgsql'],
        'backups' => ['status' => 'ready', 'reason' => 'encrypted'],
        'integrations' => ['status' => 'ready', 'hosts' => [], 'probed' => null],
        'probe' => null,
        'matrix' => [
            'health' => ['rest' => ['status' => 'to-migrate', 'reason' => 'plaintext-column'], 'transport' => 'ready', 'backups' => 'ready', 'integrations' => 'ready', 'signatures' => 'to-migrate'],
            'identifier' => ['rest' => ['status' => 'ready', 'reason' => 'aes-256'], 'transport' => 'ready', 'backups' => 'ready', 'integrations' => 'ready', 'signatures' => 'to-migrate'],
        ],
        'categoryNames' => ['health' => 'Health', 'identifier' => 'National identifiers'],
        'showCategories' => false,
        'retention' => false,
    ],
];

$snapshot = new Snapshot('demo-2026', 'demo', [
    'project' => 'Acme Health',
    'period' => ['from' => '2026-01-01', 'to' => '2026-12-31', 'year' => 2026, 'key' => '2026', 'label' => '2026'],
    'repository' => ['state' => 'ready', 'root' => '/demo/acme-health', 'prefix' => '', 'head' => $sha('end'), 'branch' => 'main', 'shallow' => false],
    'external' => false,
    'offline' => true,
    'demo' => true,
    'generatedAt' => '2026-12-18T09:00:00+00:00',
    'tool' => ['name' => 'jtargosz/laravel-wrapped', 'version' => 'demo'],
    'laravel' => '13.5.2',
    'php' => '8.4.14',
]);

foreach ($sections as $id => $data) {
    $snapshot = $snapshot->withSection(SectionResult::ok($id, $data));
}

$target = __DIR__.'/../../../resources/demo/snapshot.json';
@mkdir(dirname($target), 0775, true);
file_put_contents($target, json_encode($snapshot->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n");

echo 'Wrote '.$target.' ('.$commits." commits)\n";
