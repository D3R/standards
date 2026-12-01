<?php

declare(strict_types=1);

namespace D3R\Standards\StaticAnalysis;

/** Apply vendor PHPDoc corrections only to reviewed source revisions. */
final class ReviewedPhpDocContracts
{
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
