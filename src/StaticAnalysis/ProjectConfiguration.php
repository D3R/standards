<?php

declare(strict_types=1);

namespace D3R\Standards\StaticAnalysis;

use RuntimeException;

/** Read explicit project facade types as data, without evaluating application configuration. */
final class ProjectConfiguration
{
    /**
     * Validate optional project contracts against source declarations and track their freshness.
     *
     * @param string $project Consuming project root.
     * @param ProjectDiscovery $discovery Source-only declaration reader.
     * @param array $inventory Generated metadata and input hashes to extend.
     * @param array $coverage Source provider order and binding declarations for validation.
     * @return void
     */
    public static function apply(string $project, ProjectDiscovery $discovery, array &$inventory, array $coverage): void
    {
        $path = $project . '/d3r-analysis.json';
        $inventory['inputs'][$path] = is_file($path) ? hash_file('sha256', $path) : null;
        if (!is_file($path)) {
            return;
        }
        $configuration = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($configuration) || array_diff(array_keys($configuration), ['facades', 'services', 'treatPhpDocTypesAsCertain', 'modelStub', 'parameterTypes', 'stubContracts'])) {
            throw new RuntimeException('d3r-analysis.json supports only facades, services, treatPhpDocTypesAsCertain, modelStub, parameterTypes and stubContracts.');
        }
        $inventory['phpDocContracts'] = [];
        $inventory['stubFiles'] = isset($configuration['stubContracts'])
            ? ReviewedPhpDocContracts::apply($project, $configuration['stubContracts'], $inventory) : [];
        self::parameterTypes($configuration['parameterTypes'] ?? [], $project, $discovery, $inventory);
        if (array_key_exists('modelStub', $configuration)) {
            $relative = $configuration['modelStub'];
            $stub = is_string($relative) ? realpath($project . '/' . $relative) : false;
            if (
                $stub === false || !is_file($stub) || !str_ends_with($stub, '.stub')
                || !str_starts_with($stub, realpath($project) . '/')
            ) {
                throw new RuntimeException('modelStub must name an existing .stub file inside the project.');
            }
            $inventory['modelStub'] = $stub;
            $inventory['inputs'][$stub] = hash_file('sha256', $stub);
        }
        if (array_key_exists('treatPhpDocTypesAsCertain', $configuration)) {
            if (!is_bool($configuration['treatPhpDocTypesAsCertain'])) {
                throw new RuntimeException('treatPhpDocTypesAsCertain must be a boolean.');
            }
            $inventory['treatPhpDocTypesAsCertain'] = $configuration['treatPhpDocTypesAsCertain'];
        }
        $facades = $configuration['facades'] ?? [];
        if (!is_array($facades)) {
            throw new RuntimeException('facades must map D3R method names to concrete class names.');
        }
        $services = $configuration['services'] ?? [];
        if (!is_array($services)) {
            throw new RuntimeException('services must map container aliases to concrete class names.');
        }
        $candidates = [];
        foreach ($coverage['providers'] as $provider) {
            $name = $provider['class'];
            foreach ($coverage['aliasCandidates'] as $alias => $candidate) {
                if ($candidate['provider'] === $name) {
                    $candidates[$alias] = $candidate['class'];
                }
            }
            foreach ($coverage['literalBindings'][$name] ?? [] as $binding) {
                $candidates[$binding['alias']] = $binding['class'];
            }
        }
        foreach ($services as $alias => $class) {
            if (!is_string($alias) || !is_string($class) || ($candidates[$alias] ?? null) !== $class) {
                throw new RuntimeException('Service must match its source-declared project binding: ' . (string) $alias);
            }
            $discovery->declaration($class);
        }
        $inventory['services'] = $services;
        $inventory['inputs'] += $discovery->inputHashes();
        foreach ($facades as $method => $class) {
            if (!is_string($method) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $method) || !is_string($class)) {
                throw new RuntimeException('Invalid facade declaration in d3r-analysis.json.');
            }
            $parts = explode('\\', $class);
            foreach ($parts as $part) {
                if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $part)) {
                    throw new RuntimeException('Invalid facade class name.');
                }
            }
            $declaration = $discovery->member('D3R', 'method', $method);
            if ($declaration === null || !$declaration[0]->isStatic()) {
                throw new RuntimeException('Facade must name an existing static D3R method: ' . $method);
            }
            $discovery->declaration($class);
        }
        $inventory['facades'] = $facades;
        $inventory['inputs'] += $discovery->inputHashes();
    }

    /**
     * Validate method-local analysis types without changing public interface contracts.
     *
     * @param mixed $contracts Project method names mapped to parameter type declarations.
     * @param string $project Source root owning the affected methods.
     * @param ProjectDiscovery $discovery Parsed declarations and inheritance graph.
     * @param array $inventory Validated contracts and source freshness inputs.
     * @return void
     */
    private static function parameterTypes(mixed $contracts, string $project, ProjectDiscovery $discovery, array &$inventory): void
    {
        if (!is_array($contracts)) {
            throw new RuntimeException('parameterTypes must map project methods to parameter types.');
        }
        $inventory['parameterTypes'] = [];
        foreach ($contracts as $method => $types) {
            if (!is_string($method) || !is_array($types) || $types === [] || substr_count($method, '::') !== 1) {
                throw new RuntimeException('Invalid parameterTypes method declaration.');
            }
            [$class, $name] = explode('::', $method);
            $member = $discovery->member($class, 'method', $name);
            if ($member === null || $member[1] !== $class || !str_starts_with(realpath($member[2]), realpath($project) . '/')) {
                throw new RuntimeException('parameterTypes must name a method declared inside the project: ' . $method);
            }
            $parameters = [];
            foreach ($member[0]->params as $parameter) {
                $parameters[$parameter->var->name] = $parameter;
            }
            foreach ($types as $parameterName => $type) {
                $parameter = $parameters[$parameterName] ?? null;
                $nullable = $parameter?->type instanceof \PhpParser\Node\NullableType;
                $native = $nullable ? $parameter->type->type : $parameter?->type;
                if (!is_string($type) || $parameter === null || $parameter->variadic || !$native instanceof \PhpParser\Node\Name) {
                    throw new RuntimeException('parameterTypes requires an existing, nonvariadic interface parameter: ' . $method);
                }
                $parts = explode('|', $type);
                $target = ltrim($parts[0], '\\');
                if (
                    count($parts) > 2 || (isset($parts[1]) && ($parts[1] !== 'null' || !$nullable))
                    || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D', $target)
                ) {
                    throw new RuntimeException('parameterTypes supports a class name with an optional native nullable branch.');
                }
                $interface = $native->toString();
                if (
                    !$discovery->declaration($interface)['node'] instanceof \PhpParser\Node\Stmt\Interface_
                    || !$discovery->declaration($target)['node'] instanceof \PhpParser\Node\Stmt\Class_
                    || !$discovery->isA($target, $interface)
                ) {
                    throw new RuntimeException('parameterTypes class must implement the native parameter interface: ' . $method);
                }
                if (!preg_match('/@param[ \t]+[^\s]+[ \t]+\$' . preg_quote($parameterName, '/') . '\\b/', $member[0]->getDocComment()?->getText() ?? '')) {
                    throw new RuntimeException('parameterTypes requires an existing parameter PHPDoc: ' . $method);
                }
                $inventory['parameterTypes'][strtolower($class . '::' . $name)][$parameterName] = '\\' . $target . ($nullable ? '|null' : '');
            }
        }
        $inventory['inputs'] += $discovery->inputHashes();
    }
}
