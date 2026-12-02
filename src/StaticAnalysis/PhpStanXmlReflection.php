<?php

declare(strict_types=1);

namespace D3R\Standards\StaticAnalysis;

use PHPStan\Reflection\Annotations\AnnotationMethodReflection;
use PHPStan\Reflection\Annotations\AnnotationsMethodParameterReflection;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\MethodsClassReflectionExtension;
use PHPStan\Reflection\PassedByReference;
use PHPStan\Reflection\Php\UniversalObjectCrateProperty;
use PHPStan\Reflection\PropertiesClassReflectionExtension;
use PHPStan\Reflection\PropertyReflection;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\MixedType;

/** Add inventoried XML members while retaining native class documentation and generics. */
final class PhpStanXmlReflection implements MethodsClassReflectionExtension, PropertiesClassReflectionExtension
{
    /** @var array Source-derived fields indexed by concrete model class. */
    private array $models;

    /**
     * Validate metadata before registering any magic members.
     *
     * @param string $inventoryPath Generated metadata filename.
     * @param string $inventoryHash Expected content hash and result-cache key.
     */
    public function __construct(string $inventoryPath, string $inventoryHash)
    {
        $inventory = MetadataInventory::read($inventoryPath, $inventoryHash);
        $this->models = $inventory['models'];
    }

    /**
     * Describe only known XML fields, leaving native methods and source annotations intact.
     *
     * @param ClassReflection $classReflection Source receiver class.
     * @param string $methodName Method being resolved.
     * @return bool Whether inventory proves this magic member exists.
     */
    public function hasMethod(ClassReflection $classReflection, string $methodName): bool
    {
        $field = $this->models[$classReflection->getName()]['supported'][$methodName] ?? null;
        return $field !== null && $field['magicMethod'] && !$classReflection->hasNativeMethod($methodName)
            && !self::hasDocumentation($classReflection, 'method', $methodName);
    }

    /**
     * XML accessors accept their runtime variadic arguments; the return extension resolves safe field objects.
     *
     * @param ClassReflection $classReflection Source receiver class.
     * @param string $methodName Inventoried XML member.
     * @return MethodReflection Public instance method with an unconstrained fallback result.
     */
    public function getMethod(ClassReflection $classReflection, string $methodName): MethodReflection
    {
        // These adapters are covered by the pinned PHPStan integration fixture.
        return new AnnotationMethodReflection(
            $methodName,
            $classReflection,
            new MixedType(),
            [new AnnotationsMethodParameterReflection('args', new MixedType(), PassedByReference::createNo(), true, true, null)],
            false,
            true,
            null,
            TemplateTypeMap::createEmpty()
        );
    }

    /**
     * Declare only inventoried data properties, without admitting arbitrary property names.
     *
     * @param ClassReflection $classReflection Source receiver class.
     * @param string $propertyName Data member being resolved.
     * @return bool Whether this property is present in the model's XML graph.
     */
    public function hasProperty(ClassReflection $classReflection, string $propertyName): bool
    {
        return isset($this->models[$classReflection->getName()]['supported'][$propertyName])
            && !$classReflection->hasNativeProperty($propertyName)
            && !self::hasDocumentation($classReflection, 'property', $propertyName);
    }

    /**
     * XML proves presence; runtime values remain mixed unless source supplies a more precise contract.
     *
     * @param ClassReflection $classReflection Source receiver class.
     * @param string $propertyName Inventoried data member.
     * @return PropertyReflection Readable and writable XML data property.
     */
    public function getProperty(ClassReflection $classReflection, string $propertyName): PropertyReflection
    {
        return new UniversalObjectCrateProperty($propertyName, $classReflection, new MixedType(), new MixedType());
    }

    /**
     * Source annotations on models, parents, interfaces and traits take precedence over XML presence.
     *
     * @param ClassReflection $classReflection Receiver whose declaration graph is inspected.
     * @param string $kind Member documentation kind: method or property.
     * @param string $name Requested member name.
     * @return bool Whether PHPStan already has a source PHPDoc contract for this member.
     */
    public static function hasDocumentation(ClassReflection $classReflection, string $kind, string $name): bool
    {
        $pending = [$classReflection];
        $seen = [];
        while ($pending) {
            $class = array_pop($pending);
            if (isset($seen[$class->getName()])) {
                continue;
            }
            $seen[$class->getName()] = true;
            $tags = $kind === 'method' ? $class->getMethodTags() : $class->getPropertyTags();
            if (isset($tags[$name]) || ($kind === 'method' && isset(array_change_key_case($tags, CASE_LOWER)[strtolower($name)]))) {
                return true;
            }
            array_push($pending, ...array_values($class->getAncestors()), ...array_values($class->getTraits()));
        }
        return false;
    }
}
