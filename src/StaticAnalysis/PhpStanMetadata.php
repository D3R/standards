<?php

declare(strict_types=1);

namespace D3R\Standards\StaticAnalysis;

use PhpParser\Node\Expr\MethodCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Type\DynamicMethodReturnTypeExtension;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\MixedType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;

/** Source-only XML contracts for PHPStan; no provider or model is instantiated. */
final class PhpStanMetadata implements DynamicMethodReturnTypeExtension
{
    /** @var array Concrete model names mapped to discovered fields and source provenance. */
    private array $models;

    /** @var array Explicit source-validated service aliases; factories are not inferred. */
    private array $services;

    /** @var bool Whether the native field() implementation passed the reviewed source guard. */
    private bool $nativeFieldContracts;

    /**
     * Validate metadata before PHPStan uses it; the content hash also invalidates its result cache.
     *
     * @param string $inventoryPath Generated metadata filename.
     * @param string $inventoryHash Expected content hash included in PHPStan configuration.
     */
    public function __construct(string $inventoryPath, string $inventoryHash)
    {
        $inventory = MetadataInventory::read($inventoryPath, $inventoryHash);
        $this->models = $inventory['models'];
        $this->services = $inventory['services'] ?? [];
        $this->nativeFieldContracts = ($inventory['finderCollectionContracts'] ?? '') === 'reviewed-source-pair';
    }

    /** @return string Base class shared by discovered D3R models. */
    public function getClass(): string
    {
        return 'D3R_Model';
    }

    /**
     * Leave native overrides and unknown magic names to PHPStan; refine reviewed literal field() lookups.
     *
     * @param MethodReflection $methodReflection Resolved native or generated method.
     * @return bool Whether this is an inventoried XML magic method.
     */
    public function isMethodSupported(MethodReflection $methodReflection): bool
    {
        $class = $methodReflection->getDeclaringClass();
        if ($this->nativeFieldContracts && strtolower($methodReflection->getName()) === 'field' && $class->getName() === 'D3R_Model') {
            return true;
        }
        $field = $this->models[$class->getName()]['supported'][$methodReflection->getName()] ?? null;
        return $field !== null && $field['magicMethod'] && !$class->hasNativeMethod($methodReflection->getName())
            && !PhpStanXmlReflection::hasDocumentation($class, 'method', $methodReflection->getName());
    }

    /**
     * XML magic accessors and source-known literal field() lookups return their configured field class.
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
        $nativeField = strtolower($methodReflection->getName()) === 'field'
            && $methodReflection->getDeclaringClass()->getName() === 'D3R_Model';
        if ($nativeField) {
            $arguments = $methodCall->getArgs();
            if (count($arguments) !== 1 || $arguments[0]->unpack) {
                return null;
            }
            $names = $scope->getType($arguments[0]->value)->getConstantStrings();
            if (count($names) !== 1) {
                return null;
            }
            $field = $this->models[$classes[0]]['supported'][$names[0]->getValue()] ?? null;
        } else {
            $field = $this->models[$classes[0]]['supported'][$methodReflection->getName()] ?? null;
        }
        if ($field === null || (!$nativeField && !$field['magicMethod'])) {
            return null;
        }
        if (!$field['fieldClassReliable'] || (!$nativeField && $methodCall->getArgs() && !$field['returnsFieldObject'])) {
            return new MixedType();
        }
        $class = $field['fieldClass'];
        $linked = $this->linkedModelType($field['linkedModel'] ?? '', $field['linkedMethod'] ?? '');
        if (
            in_array($class, ['D3R_Model_Field_LinkSimple', 'D3R_Model_Field_LinkToMany',
            'D3R_Model_Field_SelectModel', 'D3R_Model_Field_SelectModelMultiple'], true) && $linked !== null
        ) {
            return new GenericObjectType($class, [$linked]);
        }
        if ($class === 'D3R_Model_Field_ManyToMany') {
            $foreign = $this->linkedModelType($field['foreignModel'] ?? '', $field['foreignMethod'] ?? '');
            if ($linked !== null || $foreign !== null) {
                return new GenericObjectType($class, [$linked ?? new ObjectType('D3R_Model'), $foreign ?? new ObjectType('D3R_Model')]);
            }
        }
        return new ObjectType($class);
    }

    /**
     * Resolve a model prototype only for an explicit service contract without a callback.
     *
     * @param string $alias Literal XML model alias.
     * @param string $method Optional factory method; unresolved methods retain native types.
     * @return ObjectType|null Source-supported configured model, or no refinement.
     */
    private function linkedModelType(string $alias, string $method): ?ObjectType
    {
        if ($method !== '' || str_contains($alias, '::')) {
            return null;
        }
        $class = $this->services[$alias] ?? null;
        return $class !== null && isset($this->models[$class]) ? new ObjectType($class) : null;
    }
}
