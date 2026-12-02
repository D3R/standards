<?php

declare(strict_types=1);

namespace D3R\Standards\StaticAnalysis;

use PhpParser\Node;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\Constant\ConstantStringType;

/**
 * Magic finders consume numeric argument positions, rather than PHP named arguments.
 *
 * @implements Rule<Expr>
 */
final class PhpStanModelFinderArguments implements Rule
{
    /**
     * Reuse the source guard and existing class declarations without loading project PHP.
     *
     * @param PhpStanModelFinders $finders Reviewed source/field dispatch contracts.
     * @param ReflectionProvider $reflectionProvider PHPStan's source reflection provider.
     */
    public function __construct(private PhpStanModelFinders $finders, private ReflectionProvider $reflectionProvider)
    {
    }

    /** @return string Inspect call expressions before checking their magic dispatch. */
    public function getNodeType(): string
    {
        return Expr::class;
    }

    /**
     * Reject named arguments only on the reviewed synthetic finder signatures.
     *
     * @param Expr $node Source call, never executed.
     * @param Scope $scope Static class/method name information.
     * @return array A diagnostic for invalid named arguments, or no additional errors.
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node instanceof StaticCall && !$node instanceof MethodCall && !$node instanceof NullsafeMethodCall) {
            return [];
        }
        $named = false;
        foreach ($node->getArgs() as $argument) {
            $named = $named || $argument->name !== null;
        }
        if (!$named) {
            return [];
        }
        if ($node instanceof StaticCall) {
            if ($node->class instanceof Name) {
                $classes = [$scope->resolveName($node->class)];
            } else {
                $receiver = $scope->getType($node->class);
                $classes = $receiver->isObject()->yes() ? $receiver->getObjectClassNames()
                    : $receiver->getClassStringObjectType()->getObjectClassNames();
            }
        } else {
            $classes = $scope->getType($node->var)->getObjectClassNames();
        }
        $methods = $node->name instanceof Identifier ? [$node->name->toString()]
            : array_map(static fn(ConstantStringType $type): string => $type->getValue(), $scope->getType($node->name)->getConstantStrings());
        foreach ($classes as $class) {
            if (!$this->reflectionProvider->hasClass($class)) {
                continue;
            }
            $reflection = $this->reflectionProvider->getClass($class);
            foreach ($methods as $method) {
                if ($this->finders->requiresPositionalArguments($reflection, $method)) {
                    return [RuleErrorBuilder::message('D3R magic finders require positional arguments; __callStatic() does not read named values.')
                        ->identifier('d3r.finderNamedArguments')->build()];
                }
            }
        }
        return [];
    }
}
