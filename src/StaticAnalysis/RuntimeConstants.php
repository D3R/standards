<?php

declare(strict_types=1);

namespace D3R\Standards\StaticAnalysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use RuntimeException;

/** Describe a reviewed bootstrap constant without executing framework initialisation. */
final class RuntimeConstants
{
    /**
     * Emit SITE_ROOT only for D3R's source-defined default pointing at this project.
     *
     * @param string $project Actual consuming project root.
     * @param ProjectDiscovery $discovery Source-only framework declaration reader.
     * @param array $inventory Source hashes used to reject stale metadata.
     * @param string $directory Analysis output directory.
     * @param array $contracts Reviewed initializer fingerprint for conditional framework setup.
     * @return ?string Declaration file to scan, never to require or bootstrap.
     */
    public static function generate(string $project, ProjectDiscovery $discovery, array &$inventory, string $directory, array $contracts): ?string
    {
        $initialise = $discovery->member('D3R', 'method', 'initialise');
        $inventory['inputs'] += $discovery->inputHashes();
        if ($initialise === null) {
            return null;
        }
        $contents = file_get_contents($initialise[2]);
        $methodSource = substr($contents, $initialise[0]->getStartFilePos(), $initialise[0]->getEndFilePos() - $initialise[0]->getStartFilePos() + 1);
        $reviewed = hash('sha256', $methodSource) === ($contracts['initialiseMethodSourceSha256'] ?? null);
        $statements = $initialise[0]->stmts ?? [];
        $calls = (new NodeFinder())->findInstanceOf($initialise[0]->stmts ?? [], Expr\FuncCall::class);
        foreach ($calls as $call) {
            $direct = count($statements) === 1 && $statements[0] instanceof Stmt\Expression
                && $statements[0]->expr === $call;
            if (!$reviewed && !$direct) {
                continue;
            }
            if (
                !$call->name instanceof Node\Name || strtolower($call->name->toString()) !== 'define'
                || count($call->args) !== 2 || !$call->args[0]->value instanceof Scalar\String_
                || $call->args[0]->value->value !== 'SITE_ROOT'
            ) {
                continue;
            }
            $value = $call->args[1]->value;
            if (
                !$value instanceof Expr\FuncCall || !$value->name instanceof Node\Name
                || strtolower($value->name->toString()) !== 'realpath' || count($value->args) !== 1
            ) {
                continue;
            }
            $path = $value->args[0]->value;
            if (
                !$path instanceof Expr\BinaryOp\Concat || !$path->left instanceof Scalar\MagicConst\Dir
                || !$path->right instanceof Scalar\String_ || $path->right->value !== '/../../../../..'
                || realpath(dirname($initialise[2]) . $path->right->value) !== $project
            ) {
                continue;
            }
            $file = $directory . '/runtime-constants.php';
            $source = "<?php\n\n// Analysis declaration only. Never bootstrap or require.\nconst SITE_ROOT = "
                . var_export($project, true) . ";\n";
            if (file_put_contents($file, $source) === false) {
                throw new RuntimeException('Cannot write runtime constant declarations.');
            }
            $inventory['runtimeConstants']['SITE_ROOT'] = ['source' => $initialise[2], 'value' => $project];
            return $file;
        }
        return null;
    }
}
