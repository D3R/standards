<?php

declare(strict_types=1);

namespace D3R\Standards\StaticAnalysis;

use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitorAbstract;

/** Apply explicit method-local project contracts to the analysis AST only. */
final class PhpStanProjectPhpDoc extends NodeVisitorAbstract
{
    /** @var array Validated method names mapped to parameter PHPDoc types. */
    private array $types;

    /** @var array Enclosing named classes; anonymous classes use null. */
    private array $classes = [];

    /**
     * @param string $inventoryPath Validated source-only metadata filename.
     * @param string $inventoryHash Expected metadata hash and result-cache input.
     */
    public function __construct(string $inventoryPath, string $inventoryHash)
    {
        $this->types = MetadataInventory::read($inventoryPath, $inventoryHash)['parameterTypes'] ?? [];
    }

    /** @param array $nodes Parsed declarations. @return ?array Preserve the statement list. */
    public function beforeTraverse(array $nodes): ?array
    {
        $this->classes = [];

        return null;
    }

    /**
     * Refine only the declared method parameter, preserving local variable annotations.
     *
     * @param Node $node Parsed declaration or statement.
     * @return ?Node Preserve all native declarations and executable code.
     */
    public function enterNode(Node $node): ?Node
    {
        if ($node instanceof Stmt\ClassLike) {
            $this->classes[] = $node->name !== null ? ($node->namespacedName?->toString() ?? $node->name->toString()) : null;
        }
        if (!$node instanceof Stmt\ClassMethod || ($class = end($this->classes)) === false || $class === null) {
            return null;
        }
        $types = $this->types[strtolower($class . '::' . $node->name->toString())] ?? [];
        $doc = $node->getDocComment();
        if ($types === [] || $doc === null) {
            return null;
        }
        $text = preg_replace_callback('/(@param[ \t]+)([^\s]+)([ \t]+\$(\w+))/', static function (array $match) use ($types): string {
            return isset($types[$match[4]]) ? $match[1] . $types[$match[4]] . $match[3] : $match[0];
        }, $doc->getText());
        $node->setDocComment(new Doc($text, $doc->getStartLine(), $doc->getStartFilePos(), $doc->getStartTokenPos(), $doc->getEndLine(), $doc->getEndFilePos(), $doc->getEndTokenPos()));

        return null;
    }

    /** @param Node $node Parsed declaration. @return ?Node Preserve the original node. */
    public function leaveNode(Node $node): ?Node
    {
        if ($node instanceof Stmt\ClassLike) {
            array_pop($this->classes);
        }

        return null;
    }
}
