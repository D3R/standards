<?php

declare(strict_types=1);

// Generic consumer-owned contract groups; no application or dependency PHP is loaded.
$package = dirname(__DIR__);
$cache = $argv[1] ?? throw new RuntimeException('Pass the analysis tool cache directory.');
require $package . '/tools/phpstan-autoload.php';
$toolchain = new D3R\Standards\StaticAnalysis\Toolchain($package, $cache);
$toolchain->setup();
$fixture = sys_get_temp_dir() . '/d3r-contract-groups-' . bin2hex(random_bytes(6));
mkdir($fixture, 0700, true);
file_put_contents($fixture . '/Source.php', <<<'SOURCE'
<?php
namespace Fixture;
file_put_contents(__DIR__ . '/EXECUTED', 'bad');
class NativeValue {}
class Box { /** @return NativeValue */ public function value() { return new NativeValue(); } }
class Value { public function name(int $id): string { return 'value'; } }
function valid(Box $box): string { return $box->value()->name(1); }
function invalid(Box $box): string { return $box->value()->name('wrong'); }
SOURCE);
file_put_contents($fixture . '/first.stub', '<?php namespace Fixture; class Box { /** @return Value */ public function value() {} } class Value {}');
file_put_contents($fixture . '/Optional.php', '<?php namespace Optional; class Item {}');
file_put_contents($fixture . '/second.stub', '<?php namespace Optional; class Item {}');
$contracts = ['first' => ['sources' => ['Source.php' => hash_file('sha256', $fixture . '/Source.php')], 'stubs' => ['first.stub']],
    'optional' => ['sources' => ['Optional.php' => hash_file('sha256', $fixture . '/Optional.php')], 'stubs' => ['second.stub']]];
$manifest = $fixture . '/contracts.json';
file_put_contents($manifest, json_encode($contracts, JSON_THROW_ON_ERROR));
$inventory = ['inputs' => []];
$patches = D3R\Standards\StaticAnalysis\ReviewedPhpDocContracts::apply($fixture, 'contracts.json', $inventory);
if (count($patches) !== 2 || $inventory['phpDocContracts'] !== ['first', 'optional']) {
    throw new RuntimeException('Configured independent groups were not selected.');
}
$run = static function (array $stubs) use ($fixture, $toolchain): array {
    $configuration = "parameters:\n    level: 5\n    tmpDir: " . json_encode($fixture . '/cache-' . count($stubs))
        . "\n    paths: [" . json_encode($fixture . '/Source.php') . "]\n    stubFiles: " . json_encode($stubs) . "\n";
    file_put_contents($fixture . '/phpstan.neon', $configuration);
    $process = proc_open(
        [PHP_BINARY, $toolchain->binary(), 'analyse', '--configuration=' . $fixture . '/phpstan.neon', '--no-progress', '--error-format=json'],
        [0 => STDIN, 1 => ['pipe', 'w'], 2 => STDERR],
        $pipes,
        $toolchain->toolProject()
    );
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exit = proc_close($process);
    $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    if ($exit !== 1 || $result['errors'] !== []) {
        throw new RuntimeException('Fixture tooling failed: ' . $output);
    }
    return $result;
};
$result = $run([$patches[0]]);
$messages = $result['files'][$fixture . '/Source.php']['messages'];
if (count($messages) !== 1 || $messages[0]['identifier'] !== 'argument.type') {
    throw new RuntimeException('A contract hid a genuine error or rejected the valid call.');
}
$native = $run([]);
if ($native['totals']['file_errors'] !== 2) {
    throw new RuntimeException('Native fallback was not retained.');
}
$inventoryFile = $fixture . '/inventory.json';
file_put_contents($inventoryFile, json_encode($inventory, JSON_THROW_ON_ERROR));
$hash = hash_file('sha256', $inventoryFile);
D3R\Standards\StaticAnalysis\MetadataInventory::read($inventoryFile, $hash);
unlink($fixture . '/Optional.php');
$missing = ['inputs' => []];
$remaining = D3R\Standards\StaticAnalysis\ReviewedPhpDocContracts::apply($fixture, 'contracts.json', $missing);
if ($remaining !== [$patches[0]] || $missing['phpDocContractFallbacks'] !== ['optional']) {
    throw new RuntimeException('An absent optional source disabled an unrelated group.');
}
try {
    D3R\Standards\StaticAnalysis\MetadataInventory::read($inventoryFile, $hash);
    throw new RuntimeException('Stale source was accepted.');
} catch (RuntimeException $error) {
    if (!str_contains($error->getMessage(), 'metadata is stale')) {
        throw $error;
    }
}
foreach (['../outside.json', '/absolute.json', 'missing.json'] as $invalid) {
    try {
        D3R\Standards\StaticAnalysis\ReviewedPhpDocContracts::apply($fixture, $invalid, $missing);
        throw new RuntimeException('Invalid manifest path was accepted.');
    } catch (RuntimeException $error) {
        if ($error->getMessage() === 'Invalid manifest path was accepted.') {
            throw $error;
        }
    }
}
if (is_file($fixture . '/EXECUTED')) {
    throw new RuntimeException('Consumer source was executed.');
}
// A separate ordinary Composer package needs neither an application registry nor D3R.
$plain = $fixture . '/plain';
mkdir($plain . '/vendor/composer', 0700, true);
mkdir($plain . '/src');
file_put_contents($plain . '/composer.json', json_encode(['autoload' => ['classmap' => ['src/']]], JSON_THROW_ON_ERROR));
foreach (['autoload_classmap.php', 'autoload_psr4.php', 'autoload_namespaces.php'] as $map) {
    file_put_contents($plain . '/vendor/composer/' . $map, '<?php return [];');
}
file_put_contents($plain . '/vendor/autoload.php', '<?php file_put_contents(__DIR__ . "/EXECUTED", "bad");');
file_put_contents($plain . '/src/Example.php', '<?php namespace Plain; class NativeValue {} class Value { public function name(int $id): string { return "name"; } } class Box { /** @return NativeValue */ public function value() { return new NativeValue(); } } function valid(Box $box): string { return $box->value()->name(1); }');
file_put_contents($plain . '/models.stub', '<?php namespace Plain; class Box { /** @return Value */ public function value() {} } class Value {}');
file_put_contents($plain . '/d3r-analysis.json', json_encode(['modelStub' => 'models.stub'], JSON_THROW_ON_ERROR));
ob_start();
$plainExit = (new D3R\Standards\StaticAnalysis\AnalysisCommand($package))->run(['check', '--project=' . $plain, '--cache-dir=' . $cache]);
$plainResult = json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
if ($plainExit !== 0 || $plainResult['diagnostics'] !== 0 || $plainResult['metadataModels'] !== 0 || is_file($plain . '/vendor/EXECUTED')) {
    throw new RuntimeException('A standalone consumer stub required application or pilot scaffolding.');
}
echo "Contract groups passed: consumer-owned stubs, independent optional groups, genuine argument error, native fallback, stale-source rejection, contained paths, standalone package analysis with an independent model stub and no source execution.\n";
