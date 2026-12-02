<?php

declare(strict_types=1);

namespace D3R\Standards\StaticAnalysis;

/** Apply vendor PHPDoc corrections only to reviewed source revisions. */
final class ReviewedPhpDocContracts
{
    /**
     * Keep model-family PHPDocs in the analyser, guarded as one reviewed source set.
     *
     * @param string $package Standards package root.
     * @param string $vendor Consumer dependency directory.
     * @param array $sources Dependency paths mapped to reviewed SHA-256 hashes.
     * @param array $inventory Source inputs and applied-contract provenance.
     * @return array Matching analysis-only stub paths, or an empty native fallback.
     */
    public static function applyModels(string $package, string $vendor, array $sources, array &$inventory): array
    {
        $matches = $sources !== [];
        foreach ($sources as $relative => $expected) {
            $source = $vendor . '/' . $relative;
            $actual = is_file($source) ? hash_file('sha256', $source) : null;
            $inventory['inputs'][$source] = $actual;
            if ($actual !== $expected) {
                $matches = false;
            }
        }
        if (!$matches) {
            return [];
        }
        $inventory['phpDocContracts'][] = 'model-family-source-set';

        return [$package . '/resources/static-analysis/model-contracts.stub'];
    }

    /**
     * Select analysis-only stubs without loading or modifying dependency source.
     *
     * @param string $package Standards package root.
     * @param string $vendor Consumer dependency directory.
     * @param array $contracts Package-owned source fingerprints and stub paths.
     * @param array $inventory Source inputs and applied-contract provenance.
     * @return array Stub paths for matching, reviewed dependency source.
     */
    public static function apply(string $package, string $vendor, array $contracts, array &$inventory): array
    {
        $patches = [];
        $inventory['phpDocContracts'] = [];
        foreach ($contracts as $name => $contract) {
            $source = $vendor . '/' . $contract['source'];
            if (!is_file($source) || hash_file('sha256', $source) !== $contract['sha256']) {
                continue;
            }
            $patches[] = $package . '/' . $contract['stub'];
            $inventory['inputs'][$source] = $contract['sha256'];
            $inventory['phpDocContracts'][] = $name;
        }

        return $patches;
    }
}
