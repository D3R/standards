<?php

declare(strict_types=1);

namespace D3R\Standards\StaticAnalysis;

use RuntimeException;

/** Load consumer-owned analysis stubs only for their explicitly reviewed sources. */
final class ReviewedPhpDocContracts
{
    /**
     * Validate independent contract groups and track matching and missing source inputs.
     *
     * @param string $project Consumer root containing the manifest and stubs.
     * @param string $manifest Project-relative JSON manifest filename.
     * @param array $inventory Freshness inputs and applied-contract provenance.
     * @return array Matching stub filenames; mismatched groups retain native analysis.
     */
    public static function apply(string $project, string $manifest, array &$inventory): array
    {
        $file = self::projectFile($project, $manifest, '.json');
        $inventory['inputs'][$file] = hash_file('sha256', $file);
        $contracts = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($contracts)) {
            throw new RuntimeException('stubContracts must contain a map of named contract groups.');
        }
        $patches = [];
        foreach ($contracts as $name => $contract) {
            if (
                !is_string($name) || !is_array($contract) || array_diff(array_keys($contract), ['sources', 'stubs'])
                || empty($contract['sources']) || !is_array($contract['sources'])
                || empty($contract['stubs']) || !is_array($contract['stubs'])
            ) {
                throw new RuntimeException('Each stub contract requires source fingerprints and stub filenames.');
            }
            $matches = true;
            foreach ($contract['sources'] as $relative => $expected) {
                if (!is_string($relative) || !is_string($expected) || !preg_match('/^[a-f0-9]{64}$/D', $expected)) {
                    throw new RuntimeException('Stub contract source fingerprints must be SHA-256 hashes.');
                }
                self::relativePath($relative);
                $source = $project . '/' . $relative;
                if (is_file($source) && !str_starts_with(realpath($source), realpath($project) . '/')) {
                    throw new RuntimeException('Stub contract sources must remain inside the project.');
                }
                $actual = is_file($source) ? hash_file('sha256', $source) : null;
                $inventory['inputs'][$source] = $actual;
                if ($actual !== $expected) {
                    $matches = false;
                }
            }
            $stubs = [];
            foreach ($contract['stubs'] as $stub) {
                $path = self::projectFile($project, $stub, '.stub');
                $inventory['inputs'][$path] = hash_file('sha256', $path);
                $stubs[] = $path;
            }
            if ($matches) {
                $patches = array_merge($patches, $stubs);
                $inventory['phpDocContracts'][] = $name;
            } else {
                $inventory['phpDocContractFallbacks'][] = $name;
            }
        }

        return array_values(array_unique($patches));
    }

    /** @param string $path Relative source filename. @return void */
    private static function relativePath(string $path): void
    {
        if (str_contains($path, '\\') || array_intersect(explode('/', $path), ['', '.', '..'])) {
            throw new RuntimeException('Stub contract paths must be project-relative without traversal.');
        }
    }

    /**
     * Resolve a configured manifest or stub without escaping the consumer root.
     *
     * @param string $project Consumer source root.
     * @param mixed $relative Configured filename.
     * @param string $extension Required filename extension.
     * @return string Existing project-owned filename.
     */
    private static function projectFile(string $project, mixed $relative, string $extension): string
    {
        if (!is_string($relative)) {
            throw new RuntimeException('Stub contract filenames must be strings.');
        }
        self::relativePath($relative);
        $path = realpath($project . '/' . $relative);
        if ($path === false || !is_file($path) || !str_ends_with($path, $extension) || !str_starts_with($path, realpath($project) . '/')) {
            throw new RuntimeException('Stub contract files must exist inside the project with extension ' . $extension);
        }

        return $path;
    }
}
