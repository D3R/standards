<?php

declare(strict_types=1);

namespace D3R\Standards\StaticAnalysis;

use PhpParser\Node\Expr\StaticCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\DynamicStaticMethodReturnTypeExtension;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;

/** Resolve reviewed facade types without replacing the helper's source PHPDoc. */
final class PhpStanFacades implements DynamicStaticMethodReturnTypeExtension
{
    /** @var array Existing static facade methods mapped to source-validated classes. */
    private array $facades;

    /**
     * Validate source metadata before exposing project facade return types.
     *
     * @param string $inventoryPath Generated metadata filename.
     * @param string $inventoryHash Expected content hash and result-cache key.
     */
    public function __construct(string $inventoryPath, string $inventoryHash)
    {
        $inventory = MetadataInventory::read($inventoryPath, $inventoryHash);
        $this->facades = $inventory['facades'] ?? [];
    }

    /** @return string Framework facade owner. */
    public function getClass(): string
    {
        return 'D3R';
    }

    /**
     * @param MethodReflection $methodReflection Existing static facade member.
     * @return bool Whether this member has an explicit project contract.
     */
    public function isStaticMethodSupported(MethodReflection $methodReflection): bool
    {
        return isset($this->facades[$methodReflection->getName()]);
    }

    /**
     * Override only the return type; native arguments and source class docs remain intact.
     *
     * @param MethodReflection $methodReflection Reviewed facade member.
     * @param StaticCall $methodCall Source invocation, never executed.
     * @param Scope $scope Static call context.
     * @return ?Type Reviewed concrete helper type, or the native fallback.
     */
    public function getTypeFromStaticMethodCall(MethodReflection $methodReflection, StaticCall $methodCall, Scope $scope): ?Type
    {
        $class = $this->facades[$methodReflection->getName()] ?? null;
        return $class === null ? null : new ObjectType($class);
    }
}
