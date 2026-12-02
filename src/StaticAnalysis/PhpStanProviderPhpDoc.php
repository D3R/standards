<?php

declare(strict_types=1);

namespace D3R\Standards\StaticAnalysis;

use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitorAbstract;

/** Apply the reviewed provider parameter contract to the analysis AST only. */
final class PhpStanProviderPhpDoc extends NodeVisitorAbstract
{
    /** @var array Registered container-provider classes, keyed case-insensitively. */
    private array $providers;

    /** @var array Enclosing class names; anonymous classes use null. */
    private array $classes = [];

    /** @var array Current namespace imports, keyed by their lowercase aliases. */
    private array $uses = [];

    private string $namespace = '';

    /**
     * @param string $inventoryPath Source-only metadata filename.
     * @param string $inventoryHash Expected content hash and result-cache key.
     */
    public function __construct(string $inventoryPath, string $inventoryHash)
    {
        $inventory = MetadataInventory::read($inventoryPath, $inventoryHash);
        $this->providers = array_fill_keys(array_map('strtolower', $inventory['containerProviders'] ?? []), true);
    }

    /**
     * @param array $nodes Parsed file declarations.
     * @return ?array Null to preserve the original statement list.
     */
    public function beforeTraverse(array $nodes): ?array
    {
        $this->classes = [];
        $this->uses = [];
        $this->namespace = '';

        return null;
    }

    /**
     * Refine only the provider method's parameter, leaving local PHPDocs alone.
     *
     * @param Node $node Parsed declaration or statement.
     * @return ?Node Null to preserve native code and declaration structure.
     */
    public function enterNode(Node $node): ?Node
    {
        if ($node instanceof Stmt\Namespace_) {
            $this->namespace = $node->name?->toString() ?? '';
            $this->uses = [];
        }
        if ($node instanceof Stmt\Use_ && $node->type === Stmt\Use_::TYPE_NORMAL) {
            foreach ($node->uses as $use) {
                $this->uses[strtolower($use->getAlias()->toString())] = $use->name->toString();
            }
        }
        if ($node instanceof Stmt\GroupUse) {
            foreach ($node->uses as $use) {
                $type = $use->type === Stmt\Use_::TYPE_UNKNOWN ? $node->type : $use->type;
                if ($type === Stmt\Use_::TYPE_NORMAL) {
                    $this->uses[strtolower($use->getAlias()->toString())] = $node->prefix->toString() . '\\' . $use->name->toString();
                }
            }
        }
        if ($node instanceof Stmt\ClassLike) {
            $this->classes[] = $node->name !== null ? ($node->namespacedName?->toString() ?? $node->name->toString()) : null;
        }
        if (
            !$node instanceof Stmt\ClassMethod || strtolower($node->name->toString()) !== 'registerservices'
            || count($node->params) !== 1
        ) {
            return null;
        }
        $class = end($this->classes);
        $parameter = $node->params[0];
        $doc = $node->getDocComment();
        if (
            $class === false || $class === null || !isset($this->providers[strtolower($class)])
            || $parameter->variadic || !$parameter->var instanceof Node\Expr\Variable
            || !is_string($parameter->var->name) || $doc === null
        ) {
            return null;
        }
        $pattern = '/(@param[ \t]+)([^ \t\r\n]+)([ \t]+\$' . preg_quote($parameter->var->name, '/') . '\b)/';
        $text = preg_replace_callback($pattern, function (array $match): string {
            if (strcasecmp($this->resolveDocName($match[2]), 'Interop\\Container\\ContainerInterface') !== 0) {
                return $match[0];
            }

            return $match[1] . '\\D3R\\Container\\Container' . $match[3];
        }, $doc->getText());
        if ($text !== $doc->getText()) {
            $node->setDocComment(new Doc($text, $doc->getStartLine(), $doc->getStartFilePos(), $doc->getStartTokenPos(), $doc->getEndLine(), $doc->getEndFilePos(), $doc->getEndTokenPos()));
        }

        return null;
    }

    /**
     * @param Node $node Parsed declaration or statement.
     * @return ?Node Null to preserve the original node.
     */
    public function leaveNode(Node $node): ?Node
    {
        if ($node instanceof Stmt\ClassLike) {
            array_pop($this->classes);
        }

        return null;
    }

    /**
     * Resolve actual imports without overriding similarly named local types.
     *
     * @param string $name Original parameter PHPDoc identifier.
     * @return string Class name following normal namespace/import resolution.
     */
    private function resolveDocName(string $name): string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }
        $first = explode('\\', $name)[0];
        $alias = strtolower($first);
        if (isset($this->uses[$alias])) {
            return $this->uses[$alias] . substr($name, strlen($first));
        }

        return ($this->namespace !== '' ? $this->namespace . '\\' : '') . $name;
    }
}
