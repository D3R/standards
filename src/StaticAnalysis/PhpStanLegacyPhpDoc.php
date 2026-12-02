<?php

declare(strict_types=1);

namespace D3R\Standards\StaticAnalysis;

use PHPStan\Analyser\NameScope;
use PHPStan\PhpDoc\TypeNodeResolver;
use PHPStan\PhpDoc\TypeNodeResolverAwareExtension;
use PHPStan\PhpDoc\TypeNodeResolverExtension;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Reflection\ReflectionProvider\ReflectionProviderProvider;
use PHPStan\Type\Type;

/** Support existing full namespace PHPDocs that omit the initial backslash. */
final class PhpStanLegacyPhpDoc implements TypeNodeResolverExtension, TypeNodeResolverAwareExtension
{
    private TypeNodeResolver $resolver;

    /** @param ReflectionProviderProvider $reflection Source-only symbol existence checks. */
    public function __construct(private ReflectionProviderProvider $reflection)
    {
    }

    /** @param TypeNodeResolver $typeNodeResolver Standard generic and argument handling. */
    public function setTypeNodeResolver(TypeNodeResolver $typeNodeResolver): void
    {
        $this->resolver = $typeNodeResolver;
    }

    /**
     * Prefer normal aliases/local classes; fall back only to an existing global symbol.
     *
     * @param TypeNode $typeNode PHPDoc type expression.
     * @param NameScope $nameScope Original namespace, imports and template context.
     * @return ?Type Standard resolved type, or null to retain ordinary resolution.
     */
    public function resolve(TypeNode $typeNode, NameScope $nameScope): ?Type
    {
        $identifier = $typeNode instanceof GenericTypeNode ? $typeNode->type : $typeNode;
        if (!$identifier instanceof IdentifierTypeNode || str_starts_with($identifier->name, '\\')) {
            return null;
        }
        $name = $identifier->name;
        if (!str_contains($name, '\\') && !preg_match('/^(D3R_|Core_|Store_|Offers_|Zend_|Sync_)/', $name)) {
            return null;
        }
        $first = explode('\\', $name)[0];
        if ($nameScope->hasUseAlias($first) || $nameScope->hasTypeAlias($name) || $nameScope->resolveTemplateTypeName($name) !== null) {
            return null;
        }
        $resolved = $nameScope->resolveStringName($name);
        $reflection = $this->reflection->getReflectionProvider();
        if ($resolved === $name || $reflection->hasClass($resolved) || !$reflection->hasClass($name)) {
            return null;
        }
        $qualified = new IdentifierTypeNode('\\' . $name);
        if ($typeNode instanceof GenericTypeNode) {
            $copy = clone $typeNode;
            $copy->type = $qualified;
            return $this->resolver->resolve($copy, $nameScope);
        }
        return $this->resolver->resolve($qualified, $nameScope);
    }
}
