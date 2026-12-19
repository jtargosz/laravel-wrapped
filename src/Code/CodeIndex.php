<?php

namespace Jtargosz\Wrapped\Code;

use Closure;
use FilesystemIterator;
use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;
use UnexpectedValueException;

/**
 * The code of one revision: every PHP file is parsed once and shared by
 * all code checks. Names are resolved, so class names in the AST are
 * fully qualified.
 *
 * Copied from laravel-scorecard. Scorecard reads the working tree; Wrapped
 * gets the contents from Git (a revision at the period start and HEAD),
 * so the index is built from path => contents.
 */
final class CodeIndex
{
    /** Generated or minified files are not worth parsing. */
    public const MAX_FILE_SIZE = 1024 * 1024;

    /** @var list<SourceFile>|null */
    private ?array $php = null;

    /** @var list<SourceFile>|null */
    private ?array $blade = null;

    /**
     * @param  array<string, string>  $files  path relative to the app => contents
     * @param  list<string>  $installed  Composer packages of this revision, for checks that accept a package's sanitizer
     * @param  list<string>  $safeExpressions  Blade patterns the team marked as safe
     * @param  (Closure(string): void)|null  $note
     */
    public function __construct(
        private array $files,
        private array $installed = [],
        private array $safeExpressions = [],
        private ?Closure $note = null,
    ) {
        ksort($this->files, SORT_STRING);
    }

    /**
     * The .php files under $paths of a folder, for tests and fixtures.
     *
     * @param  list<string>  $paths
     * @param  list<string>  $installed
     */
    public static function fromDirectory(string $root, array $paths, array $installed = []): self
    {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $files = [];

        foreach ($paths as $path) {
            $directory = $root.'/'.trim(str_replace('\\', '/', $path), '/');

            if (! is_dir($directory)) {
                continue;
            }

            try {
                $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

                foreach ($iterator as $file) {
                    if ($file instanceof SplFileInfo && $file->isFile() && str_ends_with($file->getFilename(), '.php')) {
                        $absolute = str_replace('\\', '/', $file->getPathname());
                        $files[substr($absolute, strlen($root) + 1)] = (string) file_get_contents($file->getPathname());
                    }
                }
            } catch (UnexpectedValueException) {
                // An unreadable directory has nothing to scan.
            }
        }

        return new self($files, $installed);
    }

    /**
     * Parsed PHP files, Blade templates excluded.
     *
     * @return list<SourceFile>
     */
    public function phpFiles(): array
    {
        if ($this->php === null) {
            $this->load();
        }

        return $this->php ?? [];
    }

    /**
     * @return list<SourceFile>
     */
    public function bladeFiles(): array
    {
        if ($this->blade === null) {
            $this->load();
        }

        return $this->blade ?? [];
    }

    public function contents(string $path): ?string
    {
        return $this->files[$path] ?? null;
    }

    /**
     * Whether a file matches the regex; null matches everything.
     */
    public function matches(?string $pattern): bool
    {
        if ($pattern === null) {
            return true;
        }

        foreach ($this->files as $contents) {
            if (preg_match($pattern, $contents) === 1) {
                return true;
            }
        }

        return false;
    }

    public function isInstalled(string $package): bool
    {
        return in_array(strtolower($package), $this->installed, true);
    }

    /**
     * @return list<string>
     */
    public function safeExpressions(): array
    {
        return $this->safeExpressions;
    }

    private function load(): void
    {
        $this->php = [];
        $this->blade = [];
        $parser = PhpParserFactory::create();

        foreach ($this->files as $relative => $raw) {
            $relative = (string) $relative;

            if (strlen($raw) > self::MAX_FILE_SIZE) {
                $this->note(sprintf('%s is larger than 1 MB and was not scanned.', $relative));

                continue;
            }

            $contents = SourceFile::normalize($raw);

            if (str_ends_with($relative, '.blade.php')) {
                $this->blade[] = new SourceFile($relative, $relative, $contents);

                continue;
            }

            $ast = $this->parse($parser, $relative, $contents);

            if ($ast === null) {
                $this->php[] = new SourceFile($relative, $relative, $contents);

                continue;
            }

            // One pass resolves names and keeps only what the checks use;
            // the rest of the tree is freed when $ast goes out of scope.
            $index = new IndexingVisitor;
            $traverser = new NodeTraverser;
            $traverser->addVisitor(new NameResolver);
            $traverser->addVisitor($index);
            $traverser->traverse($ast);

            $this->php[] = new SourceFile($relative, $relative, $contents, true, $index->nodes, $index->classes);
        }
    }

    /**
     * @return list<Node>|null
     */
    private function parse(Parser $parser, string $relative, string $contents): ?array
    {
        $errors = new Collecting;

        try {
            $ast = $parser->parse($contents, $errors);
        } catch (Throwable $e) {
            $this->note(sprintf('%s could not be parsed (%s), code checks skipped it.', $relative, $e->getMessage()));

            return null;
        }

        if ($errors->hasErrors()) {
            $error = $errors->getErrors()[0];
            $this->note(sprintf(
                '%s:%d could not be parsed (%s). Code checks may miss problems in this file.',
                $relative,
                max(1, $error->getStartLine()),
                $error->getRawMessage()
            ));
        }

        return $ast === null ? null : array_values($ast);
    }

    private function note(string $message): void
    {
        if ($this->note !== null) {
            ($this->note)($message);
        }
    }
}
