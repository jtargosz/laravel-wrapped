<?php

namespace Jtargosz\Wrapped\Code;

use PhpParser\Node;
use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeVisitorAbstract;

/**
 * Runs after NameResolver in the same pass, so names are already resolved.
 */
final class IndexingVisitor extends NodeVisitorAbstract
{
    /** @var list<Node> */
    public array $nodes = [];

    /** @var list<array{name: string, implements: list<string>}> */
    public array $classes = [];

    public function enterNode(Node $node)
    {
        if (in_array(get_class($node), SourceFile::INDEXED, true)) {
            $this->nodes[] = $node;
        } elseif ($node instanceof Class_ && $node->name !== null) {
            $this->classes[] = [
                'name' => $node->namespacedName !== null ? $node->namespacedName->toString() : $node->name->toString(),
                'implements' => array_map(static fn (Node\Name $name): string => $name->toString(), $node->implements),
            ];
        }

        return null;
    }
}
