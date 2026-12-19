<?php

namespace Jtargosz\Wrapped\Code;

use PhpParser\Node;

/**
 * One scanned file. Contents always use \n line endings, so line numbers
 * and snippets are the same on Windows and Linux.
 *
 * The full syntax tree is not kept: while parsing, the index collects the
 * nodes code checks look at (calls of functions and methods) and a short
 * summary of each class. That keeps memory flat on big apps.
 */
final class SourceFile
{
    /** Node types kept for the code checks, in source order. */
    public const INDEXED = [
        Node\Expr\FuncCall::class,
        Node\Expr\MethodCall::class,
        Node\Expr\NullsafeMethodCall::class,
        Node\Expr\StaticCall::class,
        Node\Expr\ShellExec::class,
    ];

    /** @var list<string>|null */
    private ?array $lines = null;

    /**
     * @param  string  $path  relative to the scanned root, with forward slashes
     * @param  bool  $parsed  false for Blade templates and files the parser could not read
     * @param  list<Node>  $nodes  indexed nodes in source order
     * @param  list<array{name: string, implements: list<string>}>  $classes
     */
    public function __construct(
        public readonly string $path,
        public readonly string $absolutePath,
        public readonly string $contents,
        public readonly bool $parsed = false,
        private array $nodes = [],
        public readonly array $classes = [],
    ) {}

    public function isBlade(): bool
    {
        return str_ends_with($this->path, '.blade.php');
    }

    /**
     * Indexed nodes of the given types, in source order.
     *
     * @template T of Node
     *
     * @param  class-string<T>  ...$types
     * @return list<T>
     */
    public function nodes(string ...$types): array
    {
        $found = [];

        foreach ($this->nodes as $node) {
            if (in_array(get_class($node), $types, true)) {
                $found[] = $node;
            }
        }

        /** @var list<T> $found */
        return $found;
    }

    /**
     * The trimmed text of a line, used as the issue snippet.
     */
    public function line(int $number): string
    {
        $this->lines ??= explode("\n", $this->contents);

        return trim($this->lines[$number - 1] ?? '');
    }

    public static function normalize(string $contents): string
    {
        return str_replace(["\r\n", "\r"], "\n", $contents);
    }
}
