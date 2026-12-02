<?php

declare(strict_types=1);

namespace D3R\Standards\StaticAnalysis;

use RuntimeException;

/** Load generated source metadata only after checking every input hash. */
final class MetadataInventory
{
    /**
     * Validate the metadata content and source files before extension use.
     *
     * @param string $path Generated inventory filename.
     * @param string $hash Expected inventory hash, also used as a result-cache key.
     * @return array Source-derived contracts and provenance.
     */
    public static function read(string $path, string $hash): array
    {
        if (hash_file('sha256', $path) !== $hash) {
            throw new RuntimeException('D3R metadata changed; regenerate before analysis.');
        }
        $inventory = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        foreach ($inventory['inputs'] as $file => $expected) {
            if ($expected === null ? is_file($file) : (!is_file($file) || hash_file('sha256', $file) !== $expected)) {
                throw new RuntimeException('D3R metadata is stale; regenerate before analysis: ' . $file);
            }
        }
        return $inventory;
    }
}
