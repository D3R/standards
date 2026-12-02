<?php

declare(strict_types=1);

// Parse fixture sources with isolated tools; never load a consumer autoloader.
$cache = $argv[1] ?? throw new RuntimeException('Pass the analysis tool cache directory.');
$package = dirname(__DIR__);
require $package . '/tools/phpstan-autoload.php';
$toolchain = new D3R\Standards\StaticAnalysis\Toolchain($package, $cache);
$toolchain->setup();
require $toolchain->toolProject() . '/vendor/autoload.php';
$fixture = sys_get_temp_dir() . '/d3r-model-contracts-' . bin2hex(random_bytes(6));
mkdir($fixture . '/vendor/library', 0700, true);
$source = $fixture . '/vendor/library/Models.php';
file_put_contents($source, <<<'SOURCE'
<?php
file_put_contents(__DIR__ . '/EXECUTED', 'bad');
trait Getter {
    /** @return object */
    public function value() { return new stdClass(); }
    protected function hidden(): object { return new stdClass(); }
}
class Box { use Getter; }
class Product { public function title(int $id): string { return (string) $id; } }
class SiteBox extends Box {}
function valid(SiteBox $box): string { return $box->value()->title(1); }
function invalidType(SiteBox $box): string { return $box->value()->title('wrong'); }
function invalidCount(SiteBox $box): void { $box->value(1); }
function invalidVisibility(SiteBox $box): object { return $box->hidden(); }
function invalidMethod(SiteBox $box): void { $box->value()->missing(); }
function invalidNull(?Product $product): void { $product->title(1); }
/** @param Product|false $product */
function invalidFalse($product): void { $product->title(1); }
SOURCE);
file_put_contents($fixture . '/models.stub', <<<'STUB'
<?php
/** @template T of object */
trait Getter {
    /** @return T */
    public function value() {}
}
/** @template T of object */
class Box {
    /** @use Getter<T> */
    use Getter;
}
/** @extends Box<Product> */
class SiteBox extends Box {
    /** @return Product */
    public function hidden() {}
}
class Product {}
STUB);
$configuration = "parameters:\n    level: 5\n    checkNullables: true\n    checkUnionTypes: true\n    paths: [" . json_encode($source) . "]\n    stubFiles: [" . json_encode($fixture . '/models.stub') . "]\n";
file_put_contents($fixture . '/phpstan.neon', $configuration);
$process = proc_open([PHP_BINARY, $toolchain->binary(), 'analyse', '--configuration=' . $fixture . '/phpstan.neon', '--no-progress', '--error-format=json'], [0 => STDIN, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $toolchain->toolProject());
$output = stream_get_contents($pipes[1]);
$error = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$exit = proc_close($process);
$result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
$messages = $result['files'][$source]['messages'] ?? [];
$identifiers = array_count_values(array_column($messages, 'identifier'));
if (
    $exit !== 1 || $result['errors'] !== [] || count($messages) !== 6
    || ($identifiers['argument.type'] ?? 0) !== 1
    || ($identifiers['arguments.count'] ?? 0) !== 1
    || ($identifiers['method.protected'] ?? 0) !== 1
    || ($identifiers['method.notFound'] ?? 0) !== 1
    || ($identifiers['method.nonObject'] ?? 0) !== 2
) {
    throw new RuntimeException('A model contract masked a real error or rejected the valid call: ' . $output . $error);
}
$inventory = ['inputs' => [], 'phpDocContracts' => []];
$hashes = ['vendor/library/Models.php' => hash_file('sha256', $source)];
file_put_contents($fixture . '/contracts.json', json_encode(['model-family-source-set' => [
    'sources' => $hashes, 'stubs' => ['models.stub']]], JSON_THROW_ON_ERROR));
$patches = D3R\Standards\StaticAnalysis\ReviewedPhpDocContracts::apply($fixture, 'contracts.json', $inventory);
if (count($patches) !== 1 || $inventory['phpDocContracts'] !== ['model-family-source-set']) {
    throw new RuntimeException('Reviewed model contracts were not selected.');
}
$inventoryFile = $fixture . '/inventory.json';
file_put_contents($inventoryFile, json_encode($inventory, JSON_THROW_ON_ERROR));
$inventoryHash = hash_file('sha256', $inventoryFile);
D3R\Standards\StaticAnalysis\MetadataInventory::read($inventoryFile, $inventoryHash);
file_put_contents($source, "\n// changed implementation\n", FILE_APPEND);
$changed = ['inputs' => [], 'phpDocContracts' => []];
if (D3R\Standards\StaticAnalysis\ReviewedPhpDocContracts::apply($fixture, 'contracts.json', $changed) !== []) {
    throw new RuntimeException('Unreviewed source retained the model overlay.');
}
try {
    D3R\Standards\StaticAnalysis\MetadataInventory::read($inventoryFile, $inventoryHash);
    throw new RuntimeException('Stale model contracts were accepted.');
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'metadata is stale')) {
        throw $exception;
    }
}
if (is_file(dirname($source) . '/EXECUTED')) {
    throw new RuntimeException('The fixture source was executed.');
}
mkdir($fixture . '/vendor/composer');
file_put_contents($fixture . '/composer.json', '{}');
foreach (['autoload_classmap.php', 'autoload_psr4.php', 'autoload_namespaces.php'] as $map) {
    file_put_contents($fixture . '/vendor/composer/' . $map, '<?php return [];');
}
$coverage = ['providers' => [], 'aliasCandidates' => [], 'literalBindings' => []];
$discovery = new D3R\Standards\StaticAnalysis\ProjectDiscovery($fixture, $fixture . '/vendor');
file_put_contents($fixture . '/d3r-analysis.json', json_encode(['modelStub' => 'models.stub']));
$configured = ['inputs' => []];
D3R\Standards\StaticAnalysis\ProjectConfiguration::apply($fixture, $discovery, $configured, $coverage);
$stubPath = realpath($fixture . '/models.stub');
if (
    $configured['modelStub'] !== $stubPath
    || $configured['inputs'][$stubPath] !== hash_file('sha256', $stubPath)
) {
    throw new RuntimeException('Project model stub was not tracked.');
}
$outside = $fixture . '-outside.stub';
file_put_contents($outside, '<?php');
symlink($outside, $fixture . '/outside.stub');
foreach (['missing.stub', 'outside.stub', '../' . basename($outside), 123, 'composer.json'] as $invalid) {
    file_put_contents($fixture . '/d3r-analysis.json', json_encode(['modelStub' => $invalid]));
    try {
        $rejected = ['inputs' => []];
        D3R\Standards\StaticAnalysis\ProjectConfiguration::apply($fixture, $discovery, $rejected, $coverage);
        throw new RuntimeException('Invalid model stub was accepted.');
    } catch (RuntimeException $exception) {
        if (!str_contains($exception->getMessage(), 'modelStub must name')) {
            throw $exception;
        }
    }
}
echo "Model stub controls passed: concrete returns; native argument, visibility, missing-method, null and false errors retained; changed-source fallback; stale-input rejection; no source execution.\n";
