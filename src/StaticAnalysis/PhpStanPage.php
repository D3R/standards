<?php

declare(strict_types=1);

namespace D3R\Standards\StaticAnalysis;

use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\MethodsClassReflectionExtension;
use PHPStan\Reflection\ReflectionProvider;

/** Describe the existing page facade without adding runtime page APIs. */
final class PhpStanPage implements MethodsClassReflectionExtension
{
    private bool $enabled;

    /**
     * @param string $inventoryPath Source inventory filename.
     * @param string $inventoryHash Expected inventory content hash.
     * @param ReflectionProvider $reflectionProvider Native source reflection.
     */
    public function __construct(string $inventoryPath, string $inventoryHash, private ReflectionProvider $reflectionProvider)
    {
        $inventory = MetadataInventory::read($inventoryPath, $inventoryHash);
        $this->enabled = $inventory['legacyPageFactory'] ?? false;
    }

    /**
     * Admit only real public methods of the reviewed factory's two page classes.
     *
     * @param ClassReflection $classReflection Receiver class.
     * @param string $methodName Requested method.
     * @return bool Whether native source proves the legacy facade member exists.
     */
    public function hasMethod(ClassReflection $classReflection, string $methodName): bool
    {
        return $this->enabled && $classReflection->getName() === 'D3R_Page'
            && !$classReflection->hasNativeMethod($methodName) && $this->nativeMethod($methodName) !== null;
    }

    /**
     * Preserve native parameter, visibility and return checks for facade calls.
     *
     * @param ClassReflection $classReflection Legacy facade receiver.
     * @param string $methodName Source-defined page method.
     * @return MethodReflection Actual method reflection from the concrete page.
     */
    public function getMethod(ClassReflection $classReflection, string $methodName): MethodReflection
    {
        return $this->nativeMethod($methodName);
    }

    /**
     * @param string $methodName Requested method.
     * @return ?MethodReflection Unambiguous public concrete member, if available.
     */
    private function nativeMethod(string $methodName): ?MethodReflection
    {
        $matches = [];
        foreach (['D3R_Page_Html', 'D3R_Page_Rest'] as $class) {
            if (!$this->reflectionProvider->hasClass($class)) {
                continue;
            }
            $reflection = $this->reflectionProvider->getClass($class);
            if ($reflection->hasNativeMethod($methodName)) {
                $method = $reflection->getNativeMethod($methodName);
                if ($method->isPublic() && !$method->isStatic()) {
                    $matches[] = $method;
                }
            }
        }
        return count($matches) === 1 ? $matches[0] : null;
    }
}
