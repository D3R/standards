<?php

declare(strict_types=1);

namespace D3R\Standards\StaticAnalysis;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPStan\Analyser\Error;
use PHPStan\Analyser\IgnoreErrorExtension;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ExtendedParametersAcceptor;
use PHPStan\Type\MixedType;
use PHPStan\Type\VoidType;

/** Preserve the legacy `return $this->forward(...)` control-flow convention. */
final class PhpStanControllerReturns implements IgnoreErrorExtension
{
    /** @var array<string, array<int, bool>> Returned expression offsets by source file. */
    private array $returns = [];

    /**
     * Ignore only an untyped controller returning forward(), with no value contract.
     *
     * Assignments, arguments, typed returns and other void methods remain checked.
     *
     * @param Error $error Current diagnostic.
     * @param Node $node Node that produced the diagnostic.
     * @param Scope $scope Source class and function context.
     * @return bool Whether this is the established controller termination idiom.
     */
    public function shouldIgnore(Error $error, Node $node, Scope $scope): bool
    {
        if (!in_array($error->getIdentifier(), ['method.void', 'return.void'], true)) {
            return false;
        }
        $call = $node instanceof Return_ ? $node->expr : $node;
        if (
            !$call instanceof MethodCall || !$call->var instanceof Variable || $call->var->name !== 'this'
            || !$call->name instanceof Node\Identifier || strtolower($call->name->toString()) !== 'forward'
        ) {
            return false;
        }
        $class = $scope->getClassReflection();
        $function = $scope->getFunction();
        if ($class === null || !isset($class->getAncestors()['D3R_Controller_Action_Abstract']) || $function === null) {
            return false;
        }
        $variant = $function->getVariants()[0];
        if (
            !$variant instanceof ExtendedParametersAcceptor || !$variant->getNativeReturnType() instanceof MixedType
            || (!$variant->getReturnType() instanceof VoidType && !$variant->getReturnType() instanceof MixedType)
        ) {
            return false;
        }
        $file = $scope->getFile();
        if (!isset($this->returns[$file])) {
            $nodes = (new ParserFactory())->createForHostVersion()->parse(file_get_contents($file)) ?? [];
            $this->returns[$file] = [];
            foreach ((new NodeFinder())->findInstanceOf($nodes, Return_::class) as $return) {
                if ($return->expr !== null) {
                    $this->returns[$file][$return->expr->getStartFilePos()] = true;
                }
            }
        }
        return isset($this->returns[$file][$call->getStartFilePos()]);
    }
}
