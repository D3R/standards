<?php

declare(strict_types=1);

namespace D3R\Standards\StaticAnalysis;

use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\DynamicMethodReturnTypeExtension;
use PHPStan\Type\MixedType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use RuntimeException;

/** Source-only XML contracts for PHPStan; no provider or model is instantiated. */
final class PhpStanMetadata implements DynamicMethodReturnTypeExtension
{
    /** @var array Concrete model names mapped to discovered fields and source provenance. */
    private array $models;

    /**
     * Validate metadata before PHPStan uses it; the content hash also invalidates its result cache.
     *
     * @param string $inventoryPath Generated metadata filename.
     * @param string $inventoryHash Expected content hash included in PHPStan configuration.
     */
    public function __construct(string $inventoryPath, string $inventoryHash)
    {
        if (hash_file('sha256', $inventoryPath) !== $inventoryHash) {
            throw new RuntimeException('D3R metadata changed; regenerate before analysis.');
        }
        $inventory = json_decode(file_get_contents($inventoryPath), true, 512, JSON_THROW_ON_ERROR);
        foreach ($inventory['inputs'] as $file => $hash) {
            if ($hash === null ? is_file($file) : (!is_file($file) || hash_file('sha256', $file) !== $hash)) {
                throw new RuntimeException('D3R metadata is stale; regenerate before analysis: ' . $file);
            }
        }
        $this->models = $inventory['models'];
    }

    /** @return string Base class shared by discovered D3R models. */
    public function getClass(): string
    {
        return 'D3R_Model';
    }

    /**
     * Leave native methods and unknown magic names to PHPStan.
     *
     * @param MethodReflection $methodReflection Resolved native or generated method.
     * @return bool Whether this is an inventoried XML magic method.
     */
    public function isMethodSupported(MethodReflection $methodReflection): bool
    {
        $class = $methodReflection->getDeclaringClass();
        $field = $this->models[$class->getName()]['supported'][$methodReflection->getName()] ?? null;
        return $field !== null && $field['magicMethod'] && !$class->hasNativeMethod($methodReflection->getName());
    }

    /**
     * A no-argument call returns a field object; calls with arguments use the reviewed expose contract.
     *
     * @param MethodReflection $methodReflection Resolved XML method.
     * @param MethodCall $methodCall Source call; never executed.
     * @param Scope $scope Receiver's static type.
     * @return ?Type Proven concrete field type, mixed for factories, or native fallback.
     */
    public function getTypeFromMethodCall(MethodReflection $methodReflection, MethodCall $methodCall, Scope $scope): ?Type
    {
        $classes = $scope->getType($methodCall->var)->getObjectClassNames();
        if (count($classes) !== 1) {
            return null;
        }
        $field = $this->models[$classes[0]]['supported'][$methodReflection->getName()] ?? null;
        if ($field === null || !$field['magicMethod']) {
            return null;
        }
        if (!$field['fieldClassReliable'] || ($methodCall->getArgs() && !$field['returnsFieldObject'])) {
            return new MixedType();
        }
        return new ObjectType($field['fieldClass']);
    }

    /**
     * Emit property presence and variadic magic methods without changing native PHP declarations.
     *
     * @param array $inventory Source-derived models and supported fields.
     * @return string Analysis-only stub source; never autoloaded.
     */
    public static function stubs(array $inventory): string
    {
        $source = "<?php\n\n// Generated XML presence contracts. Never autoload.\n";
        foreach ($inventory['models'] as $class => $model) {
            $parts = explode('\\', $class);
            $name = array_pop($parts);
            $source .= 'namespace ' . implode('\\', $parts) . " {\n/**\n";
            foreach ($model['supported'] as $field => $contract) {
                $source .= ' * @property mixed $' . $field . "\n";
                if ($contract['magicMethod']) {
                    $source .= ' * @method mixed ' . $field . "(mixed ...\$args)\n";
                }
            }
            $source .= ' */' . "\nclass " . $name . " {}\n}\n";
        }
        return $source;
    }
}
