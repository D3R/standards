<?php

declare(strict_types=1);

// Standalone integration fixture: no project loader, application bootstrap or database.
$package = dirname(__DIR__);
$cache = $argv[1] ?? null;
if ($cache === null) {
    fwrite(STDERR, "Usage: php tests/static-analysis-smoke.php /path/to/tool-cache\n");
    exit(2);
}
// A deterministic project directory is useful for exercising the composite action in CI.
$prepare = $argv[2] ?? '';
$fixture = str_starts_with($prepare, '--prepare=') ? substr($prepare, 10)
    : sys_get_temp_dir() . '/d3r-analysis-fixture-' . bin2hex(random_bytes(6));
if (file_exists($fixture)) {
    throw new RuntimeException('Refusing to replace an existing fixture: ' . $fixture);
}
mkdir($fixture . '/src', 0775, true);
mkdir($fixture . '/tests', 0775, true);
mkdir($fixture . '/vendor/composer', 0775, true);
file_put_contents($fixture . '/composer.json', json_encode(['name' => 'fixture/analysis',
    'autoload' => ['psr-4' => ['Fixture\\' => 'src/']],
    'autoload-dev' => ['psr-4' => ['FixtureTests\\' => 'tests/']]], JSON_PRETTY_PRINT));
$files = [
    'D3R.php' => '<?php class D3R { public static function store(): object { return new \\Fixture\\Facade(); } }',
    'Transient.php' => '<?php namespace Fixture; class Transient extends \\D3R_Model { public function transientValue(): int { return 1; } }',
    'Facade.php' => '<?php namespace Fixture; class Facade { public function value(): int { return 1; } }',
    'D3R_Model_Field_LinkSimple.php' => '<?php /** @template T of D3R_Model = D3R_Model */ class D3R_Model_Field_LinkSimple { /** @return T */ public function getLinkObject(): D3R_Model { throw new LogicException("source only"); } public function expose($args = false) { return $this; } }',
    'D3R_Model_Field_ManyToMany.php' => '<?php /**' . "\n" . ' * @template TLink of D3R_Model = D3R_Model' . "\n" . ' * @template TForeign of D3R_Model = D3R_Model' . "\n" . ' */ class D3R_Model_Field_ManyToMany { /** @return TLink */ public function getLinkObject(): D3R_Model { throw new LogicException("source only"); } /** @return TForeign */ public function getForeignObject(): D3R_Model { throw new LogicException("source only"); } public function expose($args = false) { return $this; } }',
    'Interop.php' => '<?php namespace Interop\Container; interface ContainerInterface { public function get(string $id): object; }',
    'D3R_Model.php' => '<?php abstract class D3R_Model { public static function getXmlSources(): array { return []; } public static function __callStatic($method, $args): mixed { throw new LogicException("unreviewed source"); } }',
    'D3R_Model_Field_Text.php' => '<?php class D3R_Model_Field_Text { public function getLength(): int { return 1; } public function expose($args = false) { return $this; } }',
    'D3R_Model_Field_Date.php' => '<?php class D3R_Model_Field_Date { public function getYear(): int { return 2026; } public function expose($args = false) { return \'formatted\'; } }',
    'Provider.php' => '<?php namespace Fixture; class Provider { public function getModelList() { return ["Product" => Product::class]; } public function registerServices($container) { $container->add("Facade", Facade::class); $container->add("Transient", Transient::class); } }',
    'Product.php' => '<?php namespace Fixture; file_put_contents(__DIR__ . "/EXECUTED", "bad"); /** Concrete source model. */ class Product extends \\D3R_Model { public int $display_name_and_value = 1; public function nativeValue(): int { return $this->display_name_and_value; } public function insideLabel(): int { return $this->title()->getLength(); } public function rawLabel(): mixed { return $this->title; } public function year(): int { return $this->release_date()->getYear(); } public function __get($name): mixed { return null; } public function __call($name, $args): mixed { return null; } }',
    'Control.php' => '<?php namespace Fixture; function valid(Product $product): int { return $product->title()->getLength(); }',
];
foreach ($files as $name => $contents) {
    file_put_contents($fixture . '/src/' . $name, $contents);
}
file_put_contents($fixture . '/src/Transient.xml', '<model><field><name>Quantity</name><dbname>qty</dbname><type>Text</type></field></model>');
file_put_contents($fixture . '/src/Product.xml', '<model><fieldset><field><name>Title</name><dbname>title</dbname><type>Text</type></field><field><name>Display name &amp; Value</name><type>Text</type></field><field><name>Release Date</name><type>Date</type></field></fieldset></model>');
file_put_contents($fixture . '/vendor/composer/autoload_classmap.php', '<?php return ["D3R" => $baseDir . "/src/D3R.php", "D3R_Model" => $baseDir . "/src/D3R_Model.php", "D3R_Model_Field_Text" => $baseDir . "/src/D3R_Model_Field_Text.php", "D3R_Model_Field_Date" => $baseDir . "/src/D3R_Model_Field_Date.php"];');
file_put_contents($fixture . '/vendor/composer/autoload_psr4.php', '<?php return ["Fixture\\\\" => [$baseDir . "/src"], "FixtureTests\\\\" => [$baseDir . "/tests"]];');
file_put_contents($fixture . '/vendor/composer/autoload_namespaces.php', '<?php return [];');
file_put_contents($fixture . '/vendor/composer/autoload_classmap.php', str_replace('return [', 'return ["Interop\\\\Container\\\\ContainerInterface" => $baseDir . "/src/Interop.php", ', file_get_contents($fixture . '/vendor/composer/autoload_classmap.php')));
file_put_contents($fixture . '/vendor/composer/autoload_classmap.php', str_replace('return [', 'return ["D3R_Model_Field_LinkSimple" => $baseDir . "/src/D3R_Model_Field_LinkSimple.php", "D3R_Model_Field_ManyToMany" => $baseDir . "/src/D3R_Model_Field_ManyToMany.php", ', file_get_contents($fixture . '/vendor/composer/autoload_classmap.php')));
file_put_contents($fixture . '/vendor/autoload.php', '<?php file_put_contents(__DIR__ . "/../src/EXECUTED", "autoload"); throw new \\RuntimeException("Consumer autoloader must never run");');
file_put_contents($fixture . '/vendor/d3r.php', '<?php D3R::container()->get("providers")->register(["Fixture\\\\Provider"]);');

/**
 * Run a complete CLI process and check its real exit status.
 *
 * @param string $package Package input for this operation.
 * @param string $fixture Fixture input for this operation.
 * @param string $cache Cache input for this operation.
 * @param int $expected Expected input for this operation.
 * @return array Result of the documented operation.
 */
$runCheck = static function (string $package, string $fixture, string $cache, int $expected, bool $focused = true, string $path = 'src/Control.php'): array {
    $command = [PHP_BINARY, $package . '/bin/d3r-analysis', 'check', '--project=' . $fixture,
        '--cache-dir=' . $cache, '--report-dir=' . $fixture . '/reports', '--github'];
    if ($focused) {
        $command[] = '--path=' . $path;
    }
    $environment = getenv();
    $environment['GITHUB_SERVER_URL'] = 'https://github.com';
    $environment['GITHUB_REPOSITORY'] = 'D3R/report-fixture';
    $environment['GITHUB_SHA'] = str_repeat('b', 40);
    $environment['D3R_ANALYSIS_SOURCE_REVISION'] = str_repeat('a', 40);
    $environment['GITHUB_STEP_SUMMARY'] = $fixture . '/summary.md';
    $environment['GITHUB_OUTPUT'] = $fixture . '/outputs';
    file_put_contents($environment['GITHUB_STEP_SUMMARY'], '');
    file_put_contents($environment['GITHUB_OUTPUT'], '');
    $process = proc_open($command, [0 => STDIN, 1 => ['pipe', 'w'], 2 => STDERR], $pipes, null, $environment);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exit = proc_close($process);
    if ($exit !== $expected || file_exists($fixture . '/src/EXECUTED')) {
        throw new RuntimeException('Unexpected CLI result or executed source: ' . $stdout);
    }
    $result = json_decode(file_get_contents($fixture . '/reports/result.json'), true, 512, JSON_THROW_ON_ERROR);
    $summary = file_get_contents($environment['GITHUB_STEP_SUMMARY']);
    $outputs = file_get_contents($environment['GITHUB_OUTPUT']);
    if (!str_contains($summary, $result['status']) || !str_contains($outputs, 'reason=')) {
        throw new RuntimeException('Inline status or action failure reason is missing.');
    }
    if ($result['status'] === 'incomplete-discovery' && !str_contains($summary, 'getModelList')) {
        throw new RuntimeException('Discovery failure has no inline explanation.');
    }
    if (str_contains($summary, 'Download the report artifact')) {
        throw new RuntimeException('Failure explanation still requires an artifact.');
    }
    if (!empty($result['diagnostics']) && !str_contains($summary, 'https://github.com/D3R/report-fixture/blob/' . str_repeat('a', 40) . '/')) {
        throw new RuntimeException('Diagnostic summary has no commit-pinned source links.');
    }
    return $result;
};

file_put_contents($fixture . '/tests/Double.php', '<?php namespace FixtureTests; class Double {} class_alias(Double::class, \'Fixture\\\\Product\');');

if ($prepare !== '') {
    echo 'Prepared source-only test project: ' . $fixture . "\n";
    exit(0);
}

$valid = $runCheck($package, $fixture, $cache, 0);
if ($valid['finderCollectionContracts'] !== 'native-source-fallback') {
    throw new RuntimeException('An unreviewed framework source received finder patches.');
}
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function unreviewedFinder(): mixed { return Product::findFirstByTitle("x"); }');
$runCheck($package, $fixture, $cache, 1);
file_put_contents($fixture . '/src/Control.php', $files['Control.php']);
// Keep paths/config location unchanged while testing PHPStan's retained result cache.
$cached = $runCheck($package, $fixture, $cache, 0);
$originalXml = file_get_contents($fixture . '/src/Product.xml');
file_put_contents($fixture . '/src/Product.xml', str_replace('<dbname>title</dbname>', '<dbname>renamed_title</dbname>', $originalXml));
$matches = glob($cache . '/tools/phpstan-*/vendor/phpstan/phpstan/phpstan');
if (count($matches) !== 1) {
    throw new RuntimeException('Stale-inventory fixture needs exactly one pinned PHPStan toolchain.');
}
$staleCommand = [PHP_BINARY, $matches[0], 'analyse', '--configuration=' . $fixture . '/reports/phpstan.neon',
    '--autoload-file=' . $package . '/tools/phpstan-autoload.php', '--no-progress', '--error-format=json'];
$staleProcess = proc_open(
    $staleCommand,
    [0 => STDIN, 1 => ['file', $fixture . '/stale.stdout', 'w'], 2 => ['file', $fixture . '/stale.stderr', 'w']],
    $stalePipes,
    dirname($matches[0], 4)
);
if (!is_resource($staleProcess)) {
    throw new RuntimeException('Cannot start the stale metadata check.');
}
$staleExit = proc_close($staleProcess);
$staleMessage = file_get_contents($fixture . '/stale.stdout') . file_get_contents($fixture . '/stale.stderr');
if ($staleExit === 0 || !str_contains($staleMessage, 'metadata is stale')) {
    throw new RuntimeException('PHPStan reused stale XML metadata.');
}

$xmlRename = $runCheck($package, $fixture, $cache, 1);
file_put_contents($fixture . '/src/Product.xml', $originalXml);
$xmlRestored = $runCheck($package, $fixture, $cache, 0);
$controlSource = file_get_contents($fixture . '/src/Control.php');
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function serviceModel(Transient $model): int { return $model->qty()->getLength(); }');
$runCheck($package, $fixture, $cache, 0);
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function serviceModelTypo(Transient $model): mixed { return $model->qyt(); }');
$runCheck($package, $fixture, $cache, 1);
file_put_contents($fixture . '/src/Control.php', $controlSource);

$sourceModel = file_get_contents($fixture . '/src/Product.php');
file_put_contents($fixture . '/src/FacadeContract.php', '<?php namespace Fixture; interface FacadeContract { public function value(): int; }');
$documentedModel = str_replace('namespace Fixture;', 'namespace Fixture; use Fixture\FacadeContract as DeclaredType;', $sourceModel);
$documentedModel = str_replace('/** Concrete source model. */', '/** @method DeclaredType declaredExtra()' . "\n" . ' * @property int $title' . "\n" . ' */', $documentedModel);
file_put_contents($fixture . '/src/Product.php', $documentedModel);
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function sourceDoc(Product $product): int { return $product->declaredExtra()->value() + $product->title; }');
$runCheck($package, $fixture, $cache, 0);
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function sourceDocReturnTypo(Product $product): mixed { return $product->declaredExtra()->vlaue(); }');
$runCheck($package, $fixture, $cache, 1);
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function sourcePropertyType(Product $product): void { $product->title = "wrong"; }');
$runCheck($package, $fixture, $cache, 1);
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function sourceDocTypo(Product $product): mixed { return $product->declaredExtrra(); }');
$runCheck($package, $fixture, $cache, 1);
file_put_contents($fixture . '/src/Product.php', $sourceModel);
file_put_contents($fixture . '/d3r-analysis.json', json_encode(['facades' => ['store' => 'Fixture\\Facade']]));
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function facade(): int { return \\D3R::store()->value(); }');
$runCheck($package, $fixture, $cache, 0);
// Facade return refinement must preserve generic arguments on the source helper.
file_put_contents($fixture . '/src/GenericHelper.php', '<?php namespace Fixture; /** @template T */ class GenericHelper { /**' . "\n" . ' * @param T $value' . "\n" . ' * @return T' . "\n" . ' */ public function echoValue($value) { return $value; } }');
$facadeSource = file_get_contents($fixture . '/src/Facade.php');
file_put_contents($fixture . '/src/Facade.php', str_replace('class Facade {', '/** @extends GenericHelper<int> */ class Facade extends GenericHelper {', $facadeSource));
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function facadeGeneric(): int { return \\D3R::store()->echoValue(1); }');
$runCheck($package, $fixture, $cache, 0);
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function facadeGenericWrong(): mixed { return \\D3R::store()->echoValue("wrong"); }');
$runCheck($package, $fixture, $cache, 1);
file_put_contents($fixture . '/src/Facade.php', $facadeSource);
unlink($fixture . '/src/GenericHelper.php');
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function facadeTypo(): mixed { return \\D3R::store()->vlaue(); }');
$runCheck($package, $fixture, $cache, 1);
file_put_contents($fixture . '/d3r-analysis.json', json_encode(['services' => ['Facade' => 'Fixture\\Facade']]));
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function service(\Interop\Container\ContainerInterface $container): int { return $container->get("Facade")->value(); }');
$runCheck($package, $fixture, $cache, 0);
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function serviceTypo(\Interop\Container\ContainerInterface $container): mixed { return $container->get("Facade")->vlaue(); }');
$runCheck($package, $fixture, $cache, 1);
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function unknownService(\Interop\Container\ContainerInterface $container): mixed { return $container->get("Unknown")->value(); }');
$runCheck($package, $fixture, $cache, 1);
file_put_contents($fixture . '/d3r-analysis.json', json_encode(['services' => ['Facade' => 'Fixture\\Product']]));
$runCheck($package, $fixture, $cache, 2);
file_put_contents($fixture . '/d3r-analysis.json', json_encode(['ignoreErrors' => ['.*']]));
$runCheck($package, $fixture, $cache, 2);
unlink($fixture . '/d3r-analysis.json');
file_put_contents($fixture . '/src/Control.php', $controlSource);

// The legacy PHPDoc policy preserves defensive checks without disabling argument checks.
file_put_contents($fixture . '/d3r-analysis.json', json_encode(['treatPhpDocTypesAsCertain' => 'false']));
$runCheck($package, $fixture, $cache, 2);
file_put_contents($fixture . '/d3r-analysis.json', json_encode(['treatPhpDocTypesAsCertain' => false]));
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; /** @param Product $product */ function legacyGuard($product): void { if ($product instanceof Product) { $product->nativeValue(); } }');
$runCheck($package, $fixture, $cache, 0);
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function nativeWrongArgument(Product $product): mixed { return $product->nativeValue("wrong"); }');
$runCheck($package, $fixture, $cache, 1);
unlink($fixture . '/d3r-analysis.json');
file_put_contents($fixture . '/src/Control.php', $controlSource);

// XML-linked model prototypes require explicit, source-validated service contracts.
$linkedXml = str_replace('</fieldset>', '<field><name>Related</name><dbname>related</dbname><type>LinkSimple</type><model>Transient</model></field><field><name>Related Many</name><dbname>related_many</dbname><type>ManyToMany</type><link_model>Product</link_model><foreign_model>Transient</foreign_model></field></fieldset>', $originalXml);
file_put_contents($fixture . '/src/Product.xml', $linkedXml);
file_put_contents($fixture . '/d3r-analysis.json', json_encode(['services' => ['Transient' => 'Fixture\\Transient', 'Product' => 'Fixture\\Product']]));
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function linked(Product $p): int { return $p->related()->getLinkObject()->transientValue(); }');
$runCheck($package, $fixture, $cache, 0);
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function linkedTypo(Product $p): mixed { return $p->related()->getLinkObject()->transientVlaue(); }');
$runCheck($package, $fixture, $cache, 1);
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function linkedMany(Product $p): int { return $p->related_many()->getForeignObject()->transientValue() + $p->related_many()->getLinkObject()->nativeValue(); }');
$runCheck($package, $fixture, $cache, 0);
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function linkedForeignCallback(Product $p): int { return $p->related_many()->getForeignObject()->transientValue(); }');
file_put_contents($fixture . '/src/Product.xml', str_replace('<foreign_model>Transient</foreign_model>', '<foreign_model>Transient</foreign_model><foreign_method>factory</foreign_method>', $linkedXml));
$runCheck($package, $fixture, $cache, 1);
file_put_contents($fixture . '/src/Product.xml', str_replace('<model>Transient</model>', '<model>Transient</model><method>factory</method>', $linkedXml));
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function linkedCallback(Product $p): int { return $p->related()->getLinkObject()->transientValue(); }');
$runCheck($package, $fixture, $cache, 1);
file_put_contents($fixture . '/src/Product.xml', $linkedXml);
unlink($fixture . '/d3r-analysis.json');
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function linkedUnknownContract(Product $p): int { return $p->related()->getLinkObject()->transientValue(); }');
$runCheck($package, $fixture, $cache, 1);
file_put_contents($fixture . '/src/Product.xml', $originalXml);
file_put_contents($fixture . '/src/Control.php', $controlSource);

// Recognise the reviewed bootstrap declaration without executing the framework file.
$classmapSource = file_get_contents($fixture . '/vendor/composer/autoload_classmap.php');
$frameworkDirectory = $fixture . '/vendor/d3r/core/library/d3r_core';
mkdir($frameworkDirectory, 0775, true);
$frameworkSource = file_get_contents($fixture . '/src/D3R.php');
$frameworkSource = str_replace('class D3R {', 'class D3R { public static function initialise(): void { define("SITE_ROOT", realpath(__DIR__ . "/../../../../..")); }', $frameworkSource);
$frameworkSource = str_replace('<?php', '<?php file_put_contents(' . var_export($fixture . '/src/EXECUTED', true) . ', "bad");', $frameworkSource);
file_put_contents($frameworkDirectory . '/D3R.php', $frameworkSource);
file_put_contents($fixture . '/vendor/composer/autoload_classmap.php', str_replace('/src/D3R.php', '/vendor/d3r/core/library/d3r_core/D3R.php', $classmapSource));
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function root(): string { return \SITE_ROOT; }');
$runCheck($package, $fixture, $cache, 0);
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function rootTypo(): string { return \SITE_ROOT_TYPO; }');
$runCheck($package, $fixture, $cache, 1);
file_put_contents($frameworkDirectory . '/D3R.php', str_replace('/../../../../..', '/unreviewed', $frameworkSource));
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function root(): string { return \SITE_ROOT; }');
$runCheck($package, $fixture, $cache, 1);
// A matching expression in dead conditional code does not establish a runtime constant.
$conditionalSource = str_replace('define("SITE_ROOT", realpath(__DIR__ . "/../../../../.."));', 'if (false) { define("SITE_ROOT", realpath(__DIR__ . "/../../../../..")); }', $frameworkSource);
file_put_contents($frameworkDirectory . '/D3R.php', $conditionalSource);
$runCheck($package, $fixture, $cache, 1);
file_put_contents($fixture . '/vendor/composer/autoload_classmap.php', $classmapSource);
file_put_contents($fixture . '/src/Control.php', $controlSource);

foreach (
    [
        'known field arguments' => ['function validArgs(Product $p): int { return $p->title("value")->getLength(); }', 0],
        'unknown field-object method' => ['function badField(Product $p): mixed { return $p->title()->getLenght(); }', 1],
        'static XML call' => ['function badStatic(): mixed { return Product::title(); }', 1],
        'ordinary return defect' => ['function badReturn(): string { return 123; }', 1],
    ] as $case => [$source, $expected]
) {
    file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; ' . $source);
    $runCheck($package, $fixture, $cache, $expected);
}
file_put_contents($fixture . '/src/Control.php', $controlSource);
file_put_contents($fixture . '/src/Product.xml', str_replace('<dbname>title</dbname><type>Text</type>', '<dbname>title</dbname><type>Date</type>', $originalXml));
$changedType = $runCheck($package, $fixture, $cache, 1);
file_put_contents($fixture . '/src/Product.xml', $originalXml);
$runCheck($package, $fixture, $cache, 0);
$modelBody = $runCheck($package, $fixture, $cache, 0, true, 'src/Product.php');
file_put_contents($fixture . '/src/Report #1.php', "<?php\nnamespace Fixture;\nfunction reportLocation(Product \$product): mixed { return \$product->titel(); }\n");
$reportLocation = $runCheck($package, $fixture, $cache, 1, true, 'src/Report #1.php');
$linkedSummary = file_get_contents($fixture . '/summary.md');
if (!str_contains($linkedSummary, '/blob/' . str_repeat('a', 40) . '/src/Report%20%231.php#L3')) {
    throw new RuntimeException('Source links lost path encoding or one-based diagnostic lines.');
}
$originalModel = file_get_contents($fixture . '/src/Product.php');
$nativeTitle = str_replace('public function nativeValue()', 'public function title(): string { return "native"; } public function nativeValue()', $originalModel);
file_put_contents($fixture . '/src/Product.php', $nativeTitle);
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function nativeContract(Product $p): string { return $p->title(); }');
$runCheck($package, $fixture, $cache, 0);
file_put_contents($fixture . '/src/Control.php', $controlSource);
$runCheck($package, $fixture, $cache, 1);
file_put_contents($fixture . '/src/Product.php', $originalModel);
file_put_contents($fixture . '/src/Product.php', str_replace('return $this->title;', 'return $this->titel;', $originalModel));
$propertyTypo = $runCheck($package, $fixture, $cache, 1, true, 'src/Product.php');
file_put_contents($fixture . '/src/Product.php', $originalModel);
$runCheck($package, $fixture, $cache, 0);
$inventory = json_decode(file_get_contents($fixture . '/reports/inventory.json'), true, 512, JSON_THROW_ON_ERROR);
if (!isset($inventory['models']['Fixture\\Product']['supported']['display_name_and_value'])) {
    throw new RuntimeException('D3R implicit field name or arbitrary XML container root was not discovered.');
}
// Provider inheritance, parent merges and pure declaration predicates.
file_put_contents($fixture . '/src/BaseProvider.php', '<?php namespace Fixture; class BaseProvider { protected $models = ["Product" => Product::class]; public function getModelList() { return $this->models; } }');
file_put_contents($fixture . '/src/EnabledInterface.php', '<?php namespace Fixture; interface EnabledInterface {}');
file_put_contents($fixture . '/src/Provider.php', '<?php namespace Fixture; class Provider extends BaseProvider { public function getModelList() { if ($this->enabled()) { $this->models["Extra"] = Product::class; } return array_merge(parent::getModelList(), ["Merged" => Product::class]); } protected function enabled() { return interface_exists(EnabledInterface::class) && class_exists(Product::class); } }');
$providers = $runCheck($package, $fixture, $cache, 0);
$discovered = json_decode(file_get_contents($fixture . '/reports/discovery.json'), true, 512, JSON_THROW_ON_ERROR);
if (!isset($discovered['aliasCandidates']['Extra'], $discovered['aliasCandidates']['Merged'])) {
    throw new RuntimeException('Declarative parent merge or installed-interface conditional was not resolved.');
}
// Parent contracts use their own XML graph; child-only fields never leak upward.
file_put_contents($fixture . '/src/BaseProduct.php', '<?php namespace Fixture; class BaseProduct extends \\D3R_Model { public function __get($name): mixed { return null; } public function __call($name, $args): mixed { return null; } }');
file_put_contents($fixture . '/src/BaseProduct.xml', '<fields><field><name>Inherited</name><type>Text</type></field></fields>');
file_put_contents($fixture . '/src/Product.php', str_replace('extends \\D3R_Model', 'extends BaseProduct', $originalModel));
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function inherited(BaseProduct $product): int { return $product->inherited()->getLength(); }');
$parentContract = $runCheck($package, $fixture, $cache, 0);
$baseModelSource = file_get_contents($fixture . '/src/BaseProduct.php');
$childModelSource = file_get_contents($fixture . '/src/Product.php');
$genericBase = str_replace('class BaseProduct', '/** @template TValue */ class BaseProduct', $baseModelSource);
$genericBase = str_replace('public function __get', '/** @param TValue $value' . "\n" . ' * @return TValue' . "\n" . ' */ public function echoValue($value) { return $value; } public function __get', $genericBase);
file_put_contents($fixture . '/src/BaseProduct.php', $genericBase);
file_put_contents($fixture . '/src/Product.php', str_replace('/** Concrete source model. */', '/** @extends BaseProduct<int> */', $childModelSource));
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function modelGeneric(Product $product): int { return $product->echoValue(1); }');
$runCheck($package, $fixture, $cache, 0);
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function invalidGeneric(Product $product): mixed { return $product->echoValue("wrong"); }');
$runCheck($package, $fixture, $cache, 1);
file_put_contents($fixture . '/src/BaseProduct.php', $baseModelSource);
file_put_contents($fixture . '/src/Product.php', $childModelSource);
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function childOnly(BaseProduct $product): mixed { return $product->title(); }');
$childOnly = $runCheck($package, $fixture, $cache, 1);
// A literal field alias with a factory is not proof of the default concrete field type.
$providerSource = file_get_contents($fixture . '/src/Provider.php');
file_put_contents($fixture . '/src/Provider.php', '<?php namespace Fixture; class Provider { public function getModelList() { return ["Product" => Product::class]; } public function registerServices($container) { $container->add("D3R_Model_Field_Text", function () { file_put_contents(__DIR__ . "/EXECUTED", "bad"); return new \\D3R_Model_Field_Text(); }); } }');
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function factoryField(Product $product): mixed { return $product->title(); }');
$factoryField = $runCheck($package, $fixture, $cache, 0);
$factoryInventory = json_decode(file_get_contents($fixture . '/reports/inventory.json'), true, 512, JSON_THROW_ON_ERROR);
if ($factoryInventory['models']['Fixture\\Product']['supported']['title']['fieldClassReliable'] !== false) {
    throw new RuntimeException('A field factory was incorrectly treated as a proven default class.');
}
file_put_contents($fixture . '/src/Provider.php', $providerSource);
// Refuse ambiguous lexical self binding instead of using the child's shadowing map.
$baseProviderSource = file_get_contents($fixture . '/src/BaseProvider.php');
file_put_contents($fixture . '/src/BaseProvider.php', '<?php namespace Fixture; class BaseProvider { protected static $models = ["Product" => Product::class]; public function getModelList() { return self::$models; } }');
file_put_contents($fixture . '/src/Provider.php', '<?php namespace Fixture; class Provider extends BaseProvider { protected static $models = []; }');
$lexical = $runCheck($package, $fixture, $cache, 2);
file_put_contents($fixture . '/src/Provider.php', $providerSource);
file_put_contents($fixture . '/src/BaseProvider.php', $baseProviderSource);
file_put_contents($fixture . '/src/Control.php', '<?php namespace Fixture; function invalid(Product $product): mixed { return $product->titel(); }');
$invalid = $runCheck($package, $fixture, $cache, 1);
$wholeSource = $runCheck($package, $fixture, $cache, 1, false);
if ($valid['diagnostics'] !== 0 || $invalid['diagnostics'] === 0) {
    throw new RuntimeException('Known XML methods or typo detection regressed.');
}
file_put_contents($fixture . '/src/Provider.php', '<?php namespace Fixture; class Provider { public function getModelList() { return unknownDynamicModels(); } }');
$partial = $runCheck($package, $fixture, $cache, 2);
if ($partial['status'] !== 'incomplete-discovery') {
    throw new RuntimeException('Partial discovery was presented as complete.');
}
file_put_contents($fixture . '/reports/phpstan.stderr', 'STALE ERROR FROM AN EARLIER RUN');
file_put_contents($fixture . '/vendor/composer/autoload_psr4.php', '<?php return INVALID;');
$toolingFailure = $runCheck($package, $fixture, $cache, 2);
if ($toolingFailure['status'] !== 'tooling-failure' || isset($toolingFailure['stderr'])) {
    throw new RuntimeException('Tooling failure was misclassified or reused stale process errors.');
}
// Exercise the real finder patch separately, without weakening the application's source-hash guard.
$finderRoot = $fixture . '/finder';
mkdir($finderRoot);
file_put_contents($finderRoot . '/Declarations.php', '<?php class D3R_Model_Field_Abstract {} class FinderTitleField extends D3R_Model_Field_Abstract { public function titleOnly(): int { return 1; } } class FinderOverrideField extends D3R_Model_Field_Abstract { public function overrideOnly(): int { return 1; } } class D3R_Model { /** @return D3R_Model_Field_Abstract|null */ public function field($name) {} public function __call($method, $args) {} public static function __callStatic($method, $args) {} public static function find($whereOrId = "all", $params = [], $limit = false) {} public static function GetStaticInstance() {} public static function findById($id) {} public static function findFirstById($id) {} public static function findFirst($whereOrId = "all", $params = []) {} public static function findFirstBySql($sql, $params = []) {} public static function findBySql($sql, $params = []) {} public static function getCollection() {} public static function createFromArray($data) {} } class D3R_Model_Collection implements ArrayAccess, IteratorAggregate, Countable { public function __construct(D3R_Model $model) {} public function getIterator(): Traversable {} public function toArray() {} public function offsetGet($key) {} public function offsetSet($key, $value): void {} public function offsetUnset($key): void {} public function offsetExists($key): bool {} public function count(): int {} public function current() {} public function firstByField($field, $value) {} } class FinderProduct extends D3R_Model { public function label(): int { return 1; } } class CustomFinderProduct extends D3R_Model { public static function __callStatic($method, $args) {} } /** @method static static|false findFirstByTitle(mixed $title) */ class DocumentedFinderProduct extends D3R_Model {} class FieldOverrideFinderProduct extends FinderProduct { public function field($name): FinderOverrideField { return new FinderOverrideField(); } }');
$runFinder = static function (string $source, int $expected) use ($finderRoot, $package, $cache): array {
    file_put_contents($finderRoot . '/Control.php', '<?php ' . $source);
    file_put_contents($finderRoot . '/phpstan.neon', "parameters:\n    level: 5\n    checkUnionTypes: true\n    checkNullables: true\n    reportMaybes: true\n    paths: [Control.php]\n    scanFiles: [Declarations.php]\n    stubFiles: ["
        . json_encode($package . '/resources/static-analysis/finders.stub.php', JSON_UNESCAPED_SLASHES) . "]\n");
    // Exercise the adapter with a tiny declared model. The package-command test above
    // separately proves that unreviewed real source cannot enable this contract.
    $finderInventory = ['finderCollectionContracts' => 'reviewed-source-pair',
        'inputs' => [$finderRoot . '/Declarations.php' => hash_file('sha256', $finderRoot . '/Declarations.php')],
        'models' => ['FinderProduct' => ['supported' => ['title' => [], 'code' => []]],
            'CustomFinderProduct' => ['supported' => ['title' => []]],
            'DocumentedFinderProduct' => ['supported' => ['title' => []]],
            'FieldOverrideFinderProduct' => ['supported' => ['title' => []]]]];
    foreach (['FinderProduct', 'FieldOverrideFinderProduct'] as $fieldModel) {
        $finderInventory['models'][$fieldModel]['supported']['title'] = ['magicMethod' => true, 'fieldClassReliable' => true,
            'fieldClass' => 'FinderTitleField', 'returnsFieldObject' => true];
    }
    file_put_contents($finderRoot . '/inventory.json', json_encode($finderInventory));
    file_put_contents($finderRoot . '/phpstan.neon', "services:\n    -\n        class: D3R\\Standards\\StaticAnalysis\\PhpStanModelFinders\n        arguments: ["
        . json_encode($finderRoot . '/inventory.json', JSON_UNESCAPED_SLASHES) . ', '
        . json_encode(hash_file('sha256', $finderRoot . '/inventory.json')) . "]\n"
        . "        tags: [phpstan.broker.methodsClassReflectionExtension, phpstan.broker.dynamicStaticMethodReturnTypeExtension, phpstan.broker.dynamicMethodReturnTypeExtension]\n"
        . "    -\n        class: D3R\\Standards\\StaticAnalysis\\PhpStanModelFinderArguments\n        tags: [phpstan.rules.rule]\n"
        . "    -\n        class: D3R\\Standards\\StaticAnalysis\\PhpStanMetadata\n        arguments: ["
        . json_encode($finderRoot . '/inventory.json', JSON_UNESCAPED_SLASHES) . ', '
        . json_encode(hash_file('sha256', $finderRoot . '/inventory.json')) . "]\n"
        . "        tags: [phpstan.broker.dynamicMethodReturnTypeExtension]\n", FILE_APPEND);

    $matches = glob($cache . '/tools/phpstan-*/vendor/phpstan/phpstan/phpstan');
    if (count($matches) !== 1) {
        throw new RuntimeException('Finder fixture needs exactly one installed pinned PHPStan binary.');
    }
    $process = proc_open([PHP_BINARY, $matches[0], 'analyse', '--configuration=' . $finderRoot . '/phpstan.neon',
        '--autoload-file=' . $package . '/tools/phpstan-autoload.php', '--no-progress', '--error-format=json'], [0 => STDIN, 1 => ['pipe', 'w'], 2 => STDERR], $pipes, dirname($matches[0], 4));
    $raw = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exit = proc_close($process);
    $report = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if ($exit !== $expected) {
        throw new RuntimeException('Unexpected finder contract result: ' . $raw);
    }
    if (!empty($report['errors'])) {
        throw new RuntimeException('Finder tooling failure: ' . $raw);
    }
    return array_merge(...array_map(static fn(array $file): array => $file['messages'], array_values($report['files'])));
};
$runFinder('function first(): int { $p = FinderProduct::findFirst(); if ($p === false) { return 0; } return $p->label(); } function sql(): int { $p = FinderProduct::findFirstBySql("sql"); if ($p === false) { return 0; } return $p->label(); } function scalar(): int { $p = FinderProduct::findFirstById(1); if ($p === false) { return 0; } return $p->label(); }', 0);
$runFinder('function broad(D3R_Model_Collection $items): void {} function passCollection(): void { broad(FinderProduct::getCollection()); } function items(): int { $items = FinderProduct::findBySql("sql"); if ($items === false) { return 0; } foreach ($items as $item) { if ($item !== false) { return $item->label(); } } return 0; } function offset(): int { $item = FinderProduct::getCollection()[0]; if ($item === false) { return 0; } return $item->label(); } function constructed(): int { $items = new D3R_Model_Collection(new FinderProduct()); $item = $items->current(); if ($item === false) { return 0; } return $item->label(); }', 0);
$runFinder('function typo(): mixed { $items = FinderProduct::getCollection(); foreach ($items as $item) { if ($item !== false) { return $item->lable(); } } return null; }', 1);
$finderIssues = $runFinder('function unsafe(): int { return FinderProduct::findFirst()->label(); } function collection(): int { $p = FinderProduct::findFirstById([1]); if ($p === false) { return 0; } return $p->label(); }', 1);
$finderCodes = array_column($finderIssues, 'identifier');
if (!in_array('method.nonObject', $finderCodes, true) || !in_array('method.notFound', $finderCodes, true)) {
    throw new RuntimeException('Finder false branch or array collection distinction was lost: ' . json_encode($finderCodes));
}
$runFinder('function byNumber(): int { $p = FinderProduct::find(12); if ($p === false) { return 0; } return $p->label(); } function byNumericString(): int { $p = FinderProduct::find("12"); if ($p === false) { return 0; } return $p->label(); } function queryRows(): int { $rows = FinderProduct::find("title = ?", ["x"]); if ($rows === false) { return 0; } return count($rows); } function namedOne(): int { $p = FinderProduct::find(whereOrId: "title = ?", params: ["x"], limit: 1); if ($p === false) { return 0; } return $p->label(); }', 0);
$runFinder('function objectStatic(FinderProduct $model): int { $found = $model::find(whereOrId: 12); if ($found === false) { return 0; } return $found->label(); }', 0);
$objectNamed = $runFinder('function objectStaticNamed(FinderProduct $model): mixed { return $model::findFirstByTitle(title: "x"); }', 1);
if (!in_array('d3r.finderNamedArguments', array_column($objectNamed, 'identifier'), true)) {
    throw new RuntimeException('Named magic finder arguments through object static dispatch were admitted.');
}
$runFinder('function nativeUnsafe(): int { return FinderProduct::find(12)->label(); } function queryWrongShape(): int { $p = FinderProduct::find("title = ?", ["x"]); if ($p === false) { return 0; } return $p->label(); }', 1);
$runFinder('function knownField(FinderProduct $model): int { return $model->field("title")->titleOnly(); } function overriddenField(FieldOverrideFinderProduct $model): int { return $model->field("title")->overrideOnly(); }', 0);
$runFinder('function unknownField(FinderProduct $model, string $name): int { return $model->field($name)->titleOnly(); } function wrongFieldMethod(FinderProduct $model): int { return $model->field("title")->missing(); } function absentField(FinderProduct $model): int { return $model->field("typo")->titleOnly(); }', 1);
$runFinder('function nativeInstance(FinderProduct $model): int { $p = $model->find(12); if ($p === false) { return 0; } return $p->label(); } function nativeInstanceRows(FinderProduct $model): int { $rows = $model->find("title = ?", ["x"]); if ($rows === false) { return 0; } return count($rows); }', 0);
$runFinder('function instanceFirst(FinderProduct $model): int { $p = $model->findFirstByTitle("x"); if ($p === false) { return 0; } return $p->label(); } function instanceRows(FinderProduct $model): int { $rows = $model->findByTitle("x"); if ($rows === false) { return 0; } return count($rows); }', 0);
$runFinder('function magicFirst(): int { $p = FinderProduct::findFirstByTitleAndCode("x", "y"); if ($p === false) { return 0; } return $p->label(); } function magicOne(): int { $p = FinderProduct::findByTitle("x", 1); if ($p === false) { return 0; } return $p->label(); } function looseOne(): int { $p = FinderProduct::findByTitle("x", "1"); if ($p === false) { return 0; } return $p->label(); }', 0);
$runFinder('function magicRows(): int { $rows = FinderProduct::findByTitle("x"); if ($rows === false) { return 0; } foreach ($rows as $p) { if ($p !== false) { return $p->label(); } } return 0; } function limitedRows(): int { $rows = FinderProduct::findByTitle("x", 2); if ($rows === false) { return 0; } return count($rows); }', 0);
$runFinder('function magicTypo(): mixed { return FinderProduct::findFirstByTtile("x"); } function magicMissing(): mixed { return FinderProduct::findFirstByTitle(); } function magicDuplicate(): mixed { return FinderProduct::findByTitleAndTitle("x", "y"); }', 1);
$runFinder('function magicUnsafe(): int { return FinderProduct::findFirstByTitle("x")->label(); } function wrongShape(): int { $p = FinderProduct::findByTitle("x", 2); if ($p === false) { return 0; } return $p->label(); } function overridden(): mixed { return CustomFinderProduct::findFirstByTitle("x"); }', 1);
$namedFinder = $runFinder('function documentedNamed(): mixed { return DocumentedFinderProduct::findFirstByTitle(title: "x"); } function invalidInstanceNamed(FinderProduct $model): mixed { return $model->findFirstByTitle(value1: "x"); } function invalidNamed(): mixed { return FinderProduct::findFirstByTitle(value1: "x"); } function invalidNamedLimit(): mixed { return FinderProduct::findByTitle("x", limit: 1); }', 1);
if (!in_array('d3r.finderNamedArguments', array_column($namedFinder, 'identifier'), true)) {
    throw new RuntimeException('Named magic finder arguments were admitted.');
}
echo "PASS: XML methods/properties, parent boundaries, finder contracts, typo findings, incomplete-discovery exit, inline reporting, and source-execution sentinel.\n";
echo 'Fixture/reports retained at ' . $fixture . "\n";
