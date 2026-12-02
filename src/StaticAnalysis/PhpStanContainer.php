<?php

declare(strict_types=1);

namespace D3R\Standards\StaticAnalysis;

use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\DynamicMethodReturnTypeExtension;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;

/** Resolve explicitly reviewed project service aliases without constructing a container. */
final class PhpStanContainer implements DynamicMethodReturnTypeExtension
{
    /** @var array Project service aliases mapped to source-validated concrete classes. */
    private array $services;

    /**
     * Validate source metadata and load explicit project contracts.
     *
     * @param string $inventoryPath Generated metadata filename.
     * @param string $inventoryHash Expected content hash and result-cache key.
     */
    public function __construct(string $inventoryPath, string $inventoryHash)
    {
        $inventory = MetadataInventory::read($inventoryPath, $inventoryHash);
        $this->services = $inventory['services'] ?? [];
    }

    /** @return string D3R container's common interoperability interface. */
    public function getClass(): string
    {
        return 'Interop\\Container\\ContainerInterface';
    }

    /**
     * @param MethodReflection $methodReflection Resolved container member.
     * @return bool Whether this is the service-resolution method.
     */
    public function isMethodSupported(MethodReflection $methodReflection): bool
    {
        return $methodReflection->getName() === 'get';
    }

    /**
     * Preserve the native fallback for unknown aliases or nonliteral identifiers.
     *
     * @param MethodReflection $methodReflection Resolved service-resolution method.
     * @param MethodCall $methodCall Source invocation, never executed.
     * @param Scope $scope Static argument type information.
     * @return ?Type Configured concrete service type, or the native fallback.
     */
    public function getTypeFromMethodCall(MethodReflection $methodReflection, MethodCall $methodCall, Scope $scope): ?Type
    {
        if (!$methodCall->getArgs()) {
            return null;
        }
        $alias = $scope->getType($methodCall->getArgs()[0]->value);
        if (!$alias instanceof ConstantStringType || !isset($this->services[$alias->getValue()])) {
            return null;
        }
        return new ObjectType($this->services[$alias->getValue()]);
    }
}
