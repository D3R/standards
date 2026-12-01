<?php

declare(strict_types=1);

use D3R\Standards\StaticAnalysis\MetadataInventory;
use D3R\Standards\StaticAnalysis\ReviewedPhpDocContracts;
use D3R\Standards\StaticAnalysis\Toolchain;

$package = dirname(__DIR__);
$cache = $argv[1] ?? null;
if ($cache === null) {
    fwrite(STDERR, "Usage: php tests/phpdoc-contracts.php /path/to/tool-cache\n");
    exit(2);
}
require $package . '/src/StaticAnalysis/ReviewedPhpDocContracts.php';
require $package . '/src/StaticAnalysis/MetadataInventory.php';
require $package . '/src/StaticAnalysis/Toolchain.php';
$toolchain = new Toolchain($package, $cache);
$fixture = sys_get_temp_dir() . '/d3r-phpdoc-fixture-' . bin2hex(random_bytes(6));
mkdir($fixture . '/vendor/d3r/product-feeds/src', 0777, true);
mkdir($fixture . '/vendor/d3r/indexable/src/Indexer', 0777, true);
$sources = [
    'd3r/product-feeds/src/SyncableInterface.php' => '<?php namespace D3R\ProductFeeds; file_put_contents(__DIR__ . "/EXECUTED", "bad"); interface SyncableInterface { /** @return \\Countable */ public function getSyncableItems(); }',
    'd3r/indexable/src/Indexer/Multi.php' => '<?php namespace D3R\Indexable\Indexer; file_put_contents(__DIR__ . "/EXECUTED", "bad"); abstract class AbstractIndexer {} class Multi { /** @param D3R_Db_Select|null $select */ public function addIndexer(AbstractIndexer $indexer, $select = null, $numPerPage = 250, $maxDocuments = 1000) {} }',
    'soho/locale/src/CountriesControllerAdmin.php' => '<?php namespace Soho\Locale; file_put_contents(__DIR__ . "/EXECUTED", "bad"); class CountriesControllerAdmin { /** @var bool */ protected $_inlineFields = ["currency", "locale"]; }',
    'd3r/flagmaps/src/Field/Asset.php' => '<?php namespace D3R\FlagMaps\Field; file_put_contents(__DIR__ . "/EXECUTED", "bad"); class Asset { /** @param D3R_Model $model */ protected function setup($model, \SimpleXMLElement $field): void {} }',
    'd3r/indexable/src/Result.php' => '<?php namespace D3R\Indexable; file_put_contents(__DIR__ . "/EXECUTED", "bad"); class ResultSet {} class Result { /** @var ResultSet */ protected $resultSet; public function setResultSet(ResultSet $resultSet): void { $this->resultSet = $resultSet; } }',
];
$contracts = json_decode(file_get_contents($package . '/resources/phpstan/framework-contracts.json'), true, 512, JSON_THROW_ON_ERROR)['phpDocContracts'];
foreach ($sources as $relative => $source) {
    Toolchain::directory(dirname($fixture . '/vendor/' . $relative));
    file_put_contents($fixture . '/vendor/' . $relative, $source);
}
foreach ($contracts as &$contract) {
    $contract['sha256'] = hash_file('sha256', $fixture . '/vendor/' . $contract['source']);
}
unset($contract);
file_put_contents($fixture . '/Select.php', '<?php class D3R_Db_Select {}');
file_put_contents($fixture . '/Builder.php', '<?php namespace D3R\Security\ContentSecurityPolicy; interface BuilderInterface {}');
file_put_contents($fixture . '/Control.php', <<<'SOURCE'
<?php
namespace Fixture;
final class ArrayFeed implements \D3R\ProductFeeds\SyncableInterface {
    /** @return int[] */
    public function getSyncableItems(): array { return [1]; }
}
function valid(\D3R\Indexable\Indexer\Multi $multi, \D3R\Indexable\Indexer\AbstractIndexer $indexer, \D3R_Db_Select $select): void {
    $multi->addIndexer($indexer, $select);
}
function invalid(\D3R\Indexable\Indexer\Multi $multi, \D3R\Indexable\Indexer\AbstractIndexer $indexer): void {
    $multi->addIndexer($indexer, new \stdClass());
}
final class CountryAdmin extends \Soho\Locale\CountriesControllerAdmin {
    public function addField(): void { $this->_inlineFields[] = 'global_e'; }
}
final class Asset extends \D3R\FlagMaps\Field\Asset {
    /** @param string $model */
    protected function setup($model, \SimpleXMLElement $field): void { parent::setup($model, $field); }
}
function acceptBuilder(\D3R\Security\ContentSecurityPolicy\BuilderInterface $builder): void {}
function invalidPolicy(): void { acceptBuilder(null); }
final class Result extends \D3R\Indexable\Result {
    public function hasResultSet(): bool { return $this->resultSet !== null; }
}
function invalidResult(\D3R\Indexable\Result $result): void { $result->setResultSet(null); }

SOURCE);
$inventory = ['inputs' => []];
$patches = ReviewedPhpDocContracts::apply($package, $fixture . '/vendor', $contracts, $inventory);
if (count($patches) !== count($contracts) || count($inventory['inputs']) !== count($contracts)) {
    throw new RuntimeException('Matching source did not select all reviewed contracts.');
}
$run = static function (array $stubs) use ($fixture, $toolchain, $sources, $package): array {
    $config = "parameters:\n    level: 5\n    paths:\n        - " . json_encode($fixture . '/Control.php') . "\n    scanFiles:\n";
    foreach (array_merge([$fixture . '/Select.php', $fixture . '/Builder.php'], array_map(static fn (string $relative): string => $fixture . '/vendor/' . $relative, array_keys($sources))) as $file) {
        $config .= '        - ' . json_encode($file) . "\n";
    }
    $config .= "    stubFiles:\n";
    foreach ($stubs as $stub) {
        $config .= '        - ' . json_encode($stub) . "\n";
    }
    if ($stubs === []) {
        $config = str_replace("    stubFiles:\n", '', $config);
    }
    $config .= "services:\n    -\n        class: D3R\\Standards\\StaticAnalysis\\PhpStanLegacyPhpDoc\n        tags: [phpstan.phpDoc.typeNodeResolverExtension]\n";
    file_put_contents($fixture . '/phpstan.neon', $config);
    $process = proc_open([PHP_BINARY, $toolchain->binary(), 'analyse', '--autoload-file=' . $package . '/tools/phpstan-autoload.php', '--configuration=' . $fixture . '/phpstan.neon', '--no-progress', '--error-format=json'], [0 => STDIN, 1 => ['pipe', 'w'], 2 => STDERR], $pipes, $toolchain->toolProject());
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exit = proc_close($process);
    $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    if ($exit !== 1 || $report['errors'] !== []) {
        throw new RuntimeException('Unexpected fixture tooling status: ' . $output);
    }
    return $report;
};
$corrected = $run($patches);
$messages = array_merge(...array_map(static fn (array $file): array => $file['messages'], array_values($corrected['files'])));
if (count($messages) !== 3 || array_unique(array_column($messages, 'identifier')) !== ['argument.type']) {
    throw new RuntimeException('Corrections masked a real error or left false positives: ' . json_encode($corrected));
}
$native = $run([]);
if ($native['totals']['file_errors'] <= $corrected['totals']['file_errors']) {
    throw new RuntimeException('The negative control did not expose the native PHPDoc errors.');
}
$inventoryFile = $fixture . '/inventory.json';
file_put_contents($inventoryFile, json_encode($inventory, JSON_THROW_ON_ERROR));
$inventoryHash = hash_file('sha256', $inventoryFile);
MetadataInventory::read($inventoryFile, $inventoryHash);
$changed = $fixture . '/vendor/d3r/product-feeds/src/SyncableInterface.php';
file_put_contents($changed, "\n// changed source\n", FILE_APPEND);
$changedInventory = ['inputs' => []];
if (count(ReviewedPhpDocContracts::apply($package, $fixture . '/vendor', $contracts, $changedInventory)) !== count($contracts) - 1) {
    throw new RuntimeException('Changed source retained its reviewed PHPDoc patch.');
}
try {
    MetadataInventory::read($inventoryFile, $inventoryHash);
    throw new RuntimeException('Stale PHPDoc metadata was accepted.');
} catch (RuntimeException $error) {
    if (!str_contains($error->getMessage(), 'metadata is stale')) {
        throw $error;
    }
}
foreach (array_keys($sources) as $relative) {
    if (is_file(dirname($fixture . '/vendor/' . $relative) . '/EXECUTED')) {
        throw new RuntimeException('Dependency source was executed.');
    }
}
echo "PHPDoc contract fixtures passed: valid feed/select/field/result contracts, three real invalid arguments, native negative control, changed-source fallback, stale-input rejection, no source execution.\n";
echo $fixture . "\n";
