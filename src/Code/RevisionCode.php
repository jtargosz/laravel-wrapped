<?php

namespace Jtargosz\Wrapped\Code;

use Jtargosz\Wrapped\Dependencies\ComposerLock;
use Jtargosz\Wrapped\Git\BlobReader;
use Jtargosz\Wrapped\Git\Git;
use Jtargosz\Wrapped\Git\RepositoryInfo;
use RuntimeException;

/**
 * The code risks of one revision, read from Git: the file list with
 * `git ls-tree`, the contents with one `git cat-file --batch`. What is not
 * committed is not part of it.
 *
 * Every check looks at one file at a time, so a file's findings depend
 * only on its contents (and on whether an HTML sanitizer is installed).
 * They are kept by blob id: scanning twelve month ends costs about as
 * much as the files that changed.
 */
final class RevisionCode
{
    /** Folders whose PHP and Blade files the checks read. Tests hold fixtures on purpose. */
    public const FOLDERS = ['app/', 'routes/', 'database/', 'resources/views/', 'config/', 'src/'];

    /** Packages whose sanitizer the Blade check accepts. */
    private const SANITIZERS = ['mews/purifier', 'stevebauman/purify'];

    /** Security code counted per file: regexes over the contents. */
    public const SECURITY_CODE = [
        'rateLimiters' => '/RateLimiter::for\s*\(/',
        'throttle' => '/[\'"]throttle(?::|[\'"])/',
        'signed' => '/[\'"]signed(?::[a-z]+)?[\'"]|->signedRoute\(|::signedRoute\(|temporarySignedRoute\(/',
        'gates' => '/Gate::define\s*\(/',
    ];

    /** @var array<string, array{issues: list<array{check: string, issue: Issue}>, suppressed: int, code: array<string, int>, notes: list<string>}> */
    private array $cache = [];

    public function __construct(
        private Git $git,
        private BlobReader $blobs,
        private CodeScanner $scanner,
    ) {}

    /**
     * @param  list<string>  $safeExpressions
     * @param  list<Checks\CodeCheck>|null  $checks  null: the Scorecard checks
     * @return array{issues: list<array{check: string, issue: Issue}>, suppressed: int, files: int, code: array<string, int>, notes: list<string>}
     */
    public function scan(RepositoryInfo $repository, string $revision, array $safeExpressions = [], ?array $checks = null): array
    {
        $result = $this->git->run($repository->directory, ['ls-tree', '-r', '-z', '-l', $revision]);

        if (! $result->successful()) {
            throw new RuntimeException('git ls-tree failed: '.$result->firstErrorLine());
        }

        $files = [];
        $lockBlob = null;

        foreach (explode("\0", $result->output) as $entry) {
            if (preg_match('/^\d+ blob ([0-9a-f]+) +(\d+)\t(.+)$/s', $entry, $match) !== 1) {
                continue;
            }

            if ($match[3] === 'composer.lock') {
                $lockBlob = $match[1];
            }

            if (str_ends_with($match[3], '.php') && (int) $match[2] <= CodeIndex::MAX_FILE_SIZE && self::scanned($match[3])) {
                $files[$match[3]] = $match[1];
            }
        }

        ksort($files, SORT_STRING);
        $installed = $this->sanitizers($repository, $lockBlob);
        $salt = hash('sha256', implode(',', $installed)."\0".implode("\0", $safeExpressions)."\0".implode(',', array_map(static fn (Checks\CodeCheck $check): string => $check->id().':'.md5(serialize($check)), $checks ?? [])));
        $missing = array_filter($files, fn (string $blob, string $path): bool => ! isset($this->cache[$this->key($blob, $path, $salt)]), ARRAY_FILTER_USE_BOTH);

        if ($missing !== []) {
            $contents = [];

            // Identical files share a blob, which is read once.
            $this->blobs->each($repository, array_values(array_unique($missing)), static function (string $blob, ?string $content) use (&$contents): void {
                if ($content !== null) {
                    $contents[$blob] = $content;
                }
            });

            foreach ($missing as $path => $blob) {
                if (isset($contents[$blob])) {
                    $this->cache[$this->key($blob, (string) $path, $salt)] = $this->scanFile((string) $path, $contents[$blob], $installed, $safeExpressions, $checks);
                }
            }
        }

        $issues = [];
        $suppressed = 0;
        $notes = [];
        $code = ['policies' => 0] + array_fill_keys(array_keys(self::SECURITY_CODE), 0);

        foreach ($files as $path => $blob) {
            $found = $this->cache[$this->key($blob, $path, $salt)] ?? null;

            if ($found === null) {
                continue;
            }

            array_push($issues, ...$found['issues']);
            array_push($notes, ...$found['notes']);
            $suppressed += $found['suppressed'];

            foreach ($found['code'] as $key => $count) {
                $code[$key] += $count;
            }

            if (preg_match('#^app/Policies/.+Policy\.php$#', $path) === 1) {
                $code['policies']++;
            }
        }

        return ['issues' => $issues, 'suppressed' => $suppressed, 'files' => count($files), 'code' => $code, 'notes' => array_values(array_unique($notes))];
    }

    public static function scanned(string $path): bool
    {
        foreach (self::FOLDERS as $folder) {
            if (str_starts_with($path, $folder)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $installed
     * @param  list<string>  $safeExpressions
     * @param  list<Checks\CodeCheck>|null  $checks
     * @return array{issues: list<array{check: string, issue: Issue}>, suppressed: int, code: array<string, int>, notes: list<string>}
     */
    private function scanFile(string $path, string $content, array $installed, array $safeExpressions, ?array $checks): array
    {
        $result = $this->scanner->scan(new CodeIndex([$path => $content], $installed, $safeExpressions), $checks);
        $code = [];

        if (! str_ends_with($path, '.blade.php')) {
            foreach (self::SECURITY_CODE as $key => $pattern) {
                $code[$key] = (int) preg_match_all($pattern, $content);
            }
        }

        return [
            'issues' => $result['issues'],
            'suppressed' => count($result['suppressed']),
            'code' => $code,
            'notes' => [...$result['notes'], ...$result['errors']],
        ];
    }

    /**
     * The installed sanitizers, from composer.lock of the revision.
     *
     * @return list<string>
     */
    private function sanitizers(RepositoryInfo $repository, ?string $lockBlob): array
    {
        if ($lockBlob === null) {
            return [];
        }

        $lock = $this->blobs->read($repository, $lockBlob);
        $packages = $lock === null ? [] : array_keys(ComposerLock::parse($lock) ?? []);

        return array_values(array_intersect(self::SANITIZERS, $packages));
    }

    private function key(string $blob, string $path, string $salt): string
    {
        return $blob."\0".$path."\0".$salt;
    }
}
