<?php

declare(strict_types=1);

namespace D3R\Standards\StaticAnalysis;

use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\Annotations\AnnotationMethodReflection;
use PHPStan\Reflection\Annotations\AnnotationsMethodParameterReflection;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\MethodsClassReflectionExtension;
use PHPStan\Reflection\PassedByReference;
use PHPStan\Type\Constant\ConstantBooleanType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\ConstantScalarType;
use PHPStan\Type\DynamicStaticMethodReturnTypeExtension;
use PHPStan\Type\DynamicMethodReturnTypeExtension;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\MixedType;
use PHPStan\Type\NullType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StaticType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;

/** Describe reviewed D3R magic finders only for source-known XML field names. */
final class PhpStanModelFinders implements MethodsClassReflectionExtension, DynamicStaticMethodReturnTypeExtension, DynamicMethodReturnTypeExtension
{
    /** @var array Inventoried model fields, retaining source provenance. */
    private array $models;

    /** @var bool Whether the consuming framework source pair passed the reviewed hash guard. */
    private bool $enabled;

    /**
     * Validate current source metadata before supplying any finder contract.
     *
     * @param string $inventoryPath Generated metadata filename.
     * @param string $inventoryHash Expected content hash and result-cache key.
     */
    public function __construct(string $inventoryPath, string $inventoryHash)
    {
        $inventory = MetadataInventory::read($inventoryPath, $inventoryHash);
        $this->models = $inventory['models'];
        $this->enabled = ($inventory['finderCollectionContracts'] ?? '') === 'reviewed-source-pair';
    }

    /** @return string Owner of the source-reviewed magic finder implementation. */
    public function getClass(): string
    {
        return 'D3R_Model';
    }

    /**
     * @param ClassReflection $classReflection Requested receiver model.
     * @param string $methodName Requested magic finder.
     * @return bool Whether source and XML prove this method's supported dispatch.
     */
    public function hasMethod(ClassReflection $classReflection, string $methodName): bool
    {
        return $this->describe($classReflection, $methodName) !== null;
    }

    /**
     * Source annotations may describe magic finders on state-proxied models.
     * Their static dispatcher still consumes positional argument indexes.
     *
     * @param ClassReflection $classReflection Receiver with a source-known XML graph.
     * @param string $methodName Requested static finder API.
     * @return bool Whether the reviewed static dispatch requires positional values.
     */
    public function requiresPositionalArguments(ClassReflection $classReflection, string $methodName): bool
    {
        return $this->describe($classReflection, $methodName, true, false) !== null;
    }

    /**
     * Require one positional value per field and allow the framework's optional limit.
     *
     * @param ClassReflection $classReflection Proven model receiver.
     * @param string $methodName Proven finder name.
     * @return MethodReflection Static finder signature with conservative result types.
     */
    public function getMethod(ClassReflection $classReflection, string $methodName): MethodReflection
    {
        $finder = $this->describe($classReflection, $methodName);
        $parameters = [];
        foreach ($finder['fields'] as $index => $field) {
            $parameters[] = new AnnotationsMethodParameterReflection('value' . ($index + 1), new MixedType(), PassedByReference::createNo(), false, false, null);
        }
        $parameters[] = new AnnotationsMethodParameterReflection('limit', new MixedType(), PassedByReference::createNo(), true, false, new NullType());
        return new AnnotationMethodReflection(
            $methodName,
            $classReflection,
            $this->resultType($classReflection->getName(), $finder['first'] ? true : null),
            $parameters,
            true,
            false,
            null,
            TemplateTypeMap::createEmpty()
        );
    }

    /**
     * @param MethodReflection $methodReflection Existing or synthetic static member.
     * @return bool Whether this adapter owns the supported magic method.
     */
    public function isStaticMethodSupported(MethodReflection $methodReflection): bool
    {
        return ($this->enabled && strtolower($methodReflection->getName()) === 'find'
            && $this->defaultDispatch($methodReflection->getDeclaringClass()))
            || $this->describe($methodReflection->getDeclaringClass(), $methodReflection->getName()) !== null;
    }

    /**
     * Preserve the legacy findBy limit == 1 model result, including loose scalar equality.
     *
     * @param MethodReflection $methodReflection Proven synthetic finder.
     * @param StaticCall $methodCall Source invocation, never executed.
     * @param Scope $scope Static argument information.
     * @return Type Model/collection result with the failure branch preserved.
     */
    public function getTypeFromStaticMethodCall(MethodReflection $methodReflection, StaticCall $methodCall, Scope $scope): Type
    {
        if (strtolower($methodReflection->getName()) === 'find') {
            return $this->nativeFindType($methodCall, $scope);
        }
        $class = $methodReflection->getDeclaringClass();
        $finder = $this->describe($class, $methodReflection->getName());
        if ($finder['first']) {
            return $this->resultType($class->getName(), true);
        }
        $arguments = $methodCall->getArgs();
        foreach ($arguments as $argument) {
            if ($argument->unpack || $argument->name !== null) {
                return $this->resultType($class->getName(), null);
            }
        }
        $limitIndex = count($finder['fields']);
        if (!isset($arguments[$limitIndex])) {
            return $this->resultType($class->getName(), false);
        }
        $limit = $scope->getType($arguments[$limitIndex]->value);
        if ($limit instanceof ConstantScalarType) {
            return $this->resultType($class->getName(), $limit->getValue() == 1);
        }
        if ($limit instanceof NullType || ($limit->isInteger()->yes() && $limit->isSuperTypeOf(new ConstantIntegerType(1))->no())) {
            return $this->resultType($class->getName(), false);
        }
        return $this->resultType($class->getName(), null);
    }

    /**
     * @param MethodReflection $methodReflection Native or magic instance invocation.
     * @return bool Whether the inherited instance dispatcher forwards this finder.
     */
    public function isMethodSupported(MethodReflection $methodReflection): bool
    {
        $class = $methodReflection->getDeclaringClass();
        if ($this->enabled && strtolower($methodReflection->getName()) === 'find' && $this->defaultDispatch($class)) {
            return true;
        }
        return $this->describe($class, $methodReflection->getName()) !== null
            && $class->hasNativeMethod('__call')
            && $class->getNativeMethod('__call')->getDeclaringClass()->getName() === 'D3R_Model';
    }

    /**
     * Instance magic finders forward the same positional arguments to __callStatic.
     *
     * @param MethodReflection $methodReflection Proven finder signature.
     * @param MethodCall $methodCall Source invocation.
     * @param Scope $scope Static arguments and receiver information.
     * @return Type Model/collection shape with lookup failures retained.
     */
    public function getTypeFromMethodCall(MethodReflection $methodReflection, MethodCall $methodCall, Scope $scope): Type
    {
        if (strtolower($methodReflection->getName()) === 'find') {
            return $this->nativeFindType($methodCall, $scope);
        }
        $finder = $this->describe($methodReflection->getDeclaringClass(), $methodReflection->getName());
        $receiver = TypeCombinator::remove($scope->getType($methodCall->var), new ConstantBooleanType(false));
        $receiver = TypeCombinator::removeNull($receiver);
        if ($finder['first']) {
            return $this->resultType($receiver, true);
        }
        $arguments = $methodCall->getArgs();
        foreach ($arguments as $argument) {
            if ($argument->unpack || $argument->name !== null) {
                return $this->resultType($receiver, null);
            }
        }
        $index = count($finder['fields']);
        if (!isset($arguments[$index])) {
            return $this->resultType($receiver, false);
        }
        $limit = $scope->getType($arguments[$index]->value);
        if ($limit instanceof ConstantScalarType) {
            return $this->resultType($receiver, $limit->getValue() == 1);
        }
        return $this->resultType($receiver, $limit instanceof NullType ? false : null);
    }

    /**
     * Match the reviewed prefix removal and case-sensitive And separator exactly.
     *
     * Native overrides and source PHPDoc remain authoritative. Unsupported callbacks,
     * unknown fields and unreviewed framework versions receive no invented method.
     *
     * @param ClassReflection $class Receiver declaration graph.
     * @param string $method Requested member name.
     * @param bool $includeDocumented Include source annotations when checking runtime argument rules.
     * @param bool $requireInstanceDispatch Require the default instance dispatcher for synthetic signatures.
     * @return array|null Finder kind/fields, or no supported declaration.
     */
    private function describe(ClassReflection $class, string $method, bool $includeDocumented = false, bool $requireInstanceDispatch = true): ?array
    {
        if (
            !$this->enabled || !isset($this->models[$class->getName()]) || $class->hasNativeMethod($method)
            || (!$includeDocumented && PhpStanXmlReflection::hasDocumentation($class, 'method', $method))
        ) {
            return null;
        }
        if (!$this->defaultDispatch($class)) {
            return null;
        }
        if ($requireInstanceDispatch && (!$class->hasNativeMethod('__call') || $class->getNativeMethod('__call')->getDeclaringClass()->getName() !== 'D3R_Model')) {
            return null;
        }
        $first = stripos($method, 'findFirstBy') === 0;
        if (!$first && stripos($method, 'findBy') !== 0) {
            return null;
        }
        $suffix = str_ireplace(['findFirstBy', 'findBy', 'findPageBy'], '', $method);
        $fields = array_map('strtolower', explode('And', $suffix));
        if (count(array_unique($fields)) !== count($fields)) {
            return null;
        }
        foreach ($fields as $field) {
            if ($field !== 'id' && !isset($this->models[$class->getName()]['supported'][$field])) {
                return null;
            }
        }
        return ['first' => $first, 'fields' => $fields];
    }

    /**
     * Only default source-reviewed result construction can receive this contract.
     *
     * @param ClassReflection $class Requested receiver declaration.
     * @return bool Whether inherited implementations preserve the reviewed behavior.
     */
    private function defaultDispatch(ClassReflection $class): bool
    {
        foreach (['__callStatic', 'find', 'findById', 'findFirst', 'findBySql', 'findFirstBySql', 'GetStaticInstance', 'getCollection', 'createFromArray'] as $dispatch) {
            if (!$class->hasNativeMethod($dispatch) || $class->getNativeMethod($dispatch)->getDeclaringClass()->getName() !== 'D3R_Model') {
                return false;
            }
        }
        return true;
    }

    /**
     * Distinguish numeric identifiers from query conditions without evaluating source.
     *
     * @param StaticCall|MethodCall $call Native find invocation.
     * @param Scope $scope Inferred receiver and argument types.
     * @return Type Accurate known result shape, otherwise the conservative union.
     */
    private function nativeFindType(StaticCall|MethodCall $call, Scope $scope): Type
    {
        if ($call instanceof MethodCall) {
            $receiver = TypeCombinator::removeNull(TypeCombinator::remove($scope->getType($call->var), new ConstantBooleanType(false)));
        } else {
            if ($call->class instanceof Name) {
                $receiver = $scope->resolveTypeByName($call->class);
            } else {
                $receiver = $scope->getType($call->class);
                if (!$receiver->isObject()->yes()) {
                    $receiver = $receiver->getClassStringObjectType();
                }
            }
            if ($call->class instanceof Name && in_array(strtolower($call->class->toString()), ['self', 'static', 'parent'], true) && $scope->getClassReflection() !== null) {
                $receiver = new StaticType($scope->getClassReflection());
            }
        }
        $classes = $receiver->getObjectClassReflections();
        if (count($classes) !== 1 || !$this->defaultDispatch($classes[0])) {
            return $this->resultType($receiver, null);
        }
        $where = null;
        $limit = null;
        foreach ($call->getArgs() as $index => $argument) {
            if ($argument->unpack) {
                return $this->resultType($receiver, null);
            }
            $name = $argument->name === null ? ['whereOrId', 'params', 'limit'][$index] ?? '' : $argument->name->toString();
            if ($name === 'whereOrId') {
                $where = $scope->getType($argument->value);
            } elseif ($name === 'limit') {
                $limit = $scope->getType($argument->value);
            }
        }
        $one = $limit === null ? false : null;
        if ($limit instanceof ConstantScalarType) {
            $one = $limit->getValue() == 1;
        } elseif ($limit instanceof NullType) {
            $one = false;
        }
        if ($where === null) {
            return $this->resultType($receiver, $one);
        }
        if ($where->isInteger()->yes() || $where->isFloat()->yes() || $where->isNumericString()->yes()) {
            return $this->resultType($receiver, true);
        }
        if ($where instanceof ConstantScalarType) {
            $value = $where->getValue();
            if (is_numeric($value)) {
                return $this->resultType($receiver, true);
            }
            // The runtime normalizes values loosely equal to "all" before checking strings.
            if ($value == 'all' || (is_string($value) && !empty($value))) {
                return $this->resultType($receiver, $one);
            }
            return new ConstantBooleanType(false);
        }
        if ($where instanceof NullType || $where->isArray()->yes()) {
            return new ConstantBooleanType(false);
        }
        return $this->resultType($receiver, $one === true ? true : null);
    }

    /**
     * @param string|Type $class Concrete model receiver, preserving generic arguments.
     * @param bool|null $model True for one model, false for a collection, null when uncertain.
     * @return Type Lookup failures and collection hydration failures remain visible.
     */
    private function resultType(string|Type $class, ?bool $model): Type
    {
        $object = is_string($class) ? new ObjectType($class) : $class;
        $collection = new GenericObjectType('D3R_Model_Collection', [$object]);
        $failure = new ConstantBooleanType(false);
        if ($model === true) {
            return TypeCombinator::union($object, $failure);
        }
        if ($model === false) {
            return TypeCombinator::union($collection, $failure);
        }
        return TypeCombinator::union($object, $collection, $failure);
    }
}
