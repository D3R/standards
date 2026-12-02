<?php

declare(strict_types=1);

// Isolated source contracts; never load the consumer autoloader or model PHP.
$cache = $argv[1] ?? throw new RuntimeException('Pass the analysis tool cache directory.');
$package = dirname(__DIR__);
require $package . '/tools/phpstan-autoload.php';
$toolchain = new D3R\Standards\StaticAnalysis\Toolchain($package, $cache);
$toolchain->setup();
require $toolchain->toolProject() . '/vendor/autoload.php';
$fixture = sys_get_temp_dir() . '/d3r-project-parameters-' . bin2hex(random_bytes(6));
mkdir($fixture . '/vendor/composer', 0700, true);
$source = $fixture . '/Models.php';
file_put_contents($source, <<<'SOURCE'
<?php
namespace Fixture;
file_put_contents(__DIR__ . '/EXECUTED', 'bad');
interface Person {}
class Model implements \IteratorAggregate, Person {
    public function getIterator(): \Traversable { return new \ArrayIterator([]); }
    public function email(int $mode): string { return 'address'; }
}
class Other implements Person {}
class Wrong {}
/** Return an interface without refining local callers to the concrete class. */
function person(): Person { return new Model(); }
class Mailer {
    /** @param Person $person */
    public function send(Person $person): string {
        /** @var Person $other */
        $other = person();
        $other->email(1);
        $person->missing();
        return $person->email('wrong');
    }
    /** @param Person|null $person */
    public function optional(?Person $person): string { return $person?->email(1) ?? ''; }
    /** @param Person $person */
    public function untouched(Person $person): string { return $person->email(1); }
    /** @param Model $person */
    public function concrete(Model $person): void {}
    /** @param Person $person */
    public function variadic(Person ...$person): void {}
}
function valid(Mailer $mailer, Model $model): void { $mailer->send($model); $mailer->optional(null); }
function invalidCaller(Mailer $mailer, Other $other): void { $mailer->send($other); }
function ordinary(Person $person): string { return $person->email(1); }
SOURCE);
file_put_contents($fixture . '/composer.json', '{}');
$map = [];
foreach (['Person', 'Model', 'Other', 'Wrong', 'Mailer'] as $class) {
    $map['Fixture\\' . $class] = $source;
}
file_put_contents($fixture . '/vendor/composer/autoload_classmap.php', '<?php return ' . var_export($map, true) . ';');
foreach (['autoload_psr4.php', 'autoload_namespaces.php'] as $file) {
    file_put_contents($fixture . '/vendor/composer/' . $file, '<?php return [];');
}
$contracts = ['Fixture\\Mailer::send' => ['person' => 'Fixture\\Model'],
    'Fixture\\Mailer::optional' => ['person' => 'Fixture\\Model|null']];
$coverage = ['providers' => [], 'aliasCandidates' => [], 'literalBindings' => []];
$discovery = new D3R\Standards\StaticAnalysis\ProjectDiscovery($fixture, $fixture . '/vendor');
$inventory = ['inputs' => []];
$configurationFile = $fixture . '/d3r-analysis.json';
file_put_contents($configurationFile, json_encode(['parameterTypes' => $contracts], JSON_THROW_ON_ERROR));
D3R\Standards\StaticAnalysis\ProjectConfiguration::apply($fixture, $discovery, $inventory, $coverage);
if (!$discovery->isA('Fixture\\Model', 'Traversable')) {
    throw new RuntimeException('Internal interface inheritance was not preserved.');
}
$run = static function (array $data) use ($fixture, $source, $toolchain, $package): array {
    $path = $fixture . '/inventory.json';
    file_put_contents($path, json_encode($data, JSON_THROW_ON_ERROR));
    $configuration = "parameters:\n    tmpDir: " . json_encode($fixture . "/cache-" . hash("sha256", json_encode($data["parameterTypes"]))) . "\n    level: 5\n    paths: [" . json_encode($source) . "]\n";
    $configuration .= "services:\n    -\n        class: D3R\\Standards\\StaticAnalysis\\PhpStanProjectPhpDoc\n        arguments: ["
        . json_encode($path) . ', ' . json_encode(hash_file('sha256', $path)) . "]\n        tags: [phpstan.parser.richParserNodeVisitor]\n";
    file_put_contents($fixture . '/phpstan.neon', $configuration);
    $process = proc_open(
        [PHP_BINARY, $toolchain->binary(), 'analyse', '--configuration=' . $fixture . '/phpstan.neon',
        '--autoload-file=' . $package . '/tools/phpstan-autoload.php', '--no-progress', '--error-format=json'],
        [0 => STDIN, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $toolchain->toolProject()
    );
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    if ($exit !== 1 || $result['errors'] !== []) {
        throw new RuntimeException('Parameter fixture tooling failed: ' . $output . $error);
    }

    return $result;
};
$result = $run($inventory);
$messages = $result['files'][$source]['messages'];
$counts = array_count_values(array_column($messages, 'identifier'));
if (count($messages) !== 6 || ($counts['method.notFound'] ?? 0) !== 4 || ($counts['argument.type'] ?? 0) !== 2) {
    throw new RuntimeException('Parameter contracts escaped their scope or masked errors: ' . json_encode($result));
}
$fallback = $inventory;
$fallback['parameterTypes'] = [];
$native = $run($fallback);
$nativeCounts = array_count_values(array_column($native['files'][$source]['messages'], 'identifier'));
if (($nativeCounts['method.notFound'] ?? 0) !== 6 || isset($nativeCounts['argument.type'])) {
    throw new RuntimeException('The native interface fallback was not retained: ' . json_encode($native));
}
foreach (
    [['Fixture\\Mailer::missing' => ['person' => 'Fixture\\Model']],
    ['Fixture\\Mailer::send' => ['typo' => 'Fixture\\Model']],
    ['Fixture\\Mailer::send' => ['person' => 'Fixture\\Wrong']],
    ['Fixture\\Mailer::send' => ['person' => 'Fixture\\Model|null']],
    ['Fixture\\Mailer::send' => ['person' => 'Fixture\\Model|false']],
    ['Fixture\\Mailer::concrete' => ['person' => 'Fixture\\Model']],
    ['Fixture\\Mailer::variadic' => ['person' => 'Fixture\\Model']]] as $invalid
) {
    file_put_contents($configurationFile, json_encode(['parameterTypes' => $invalid], JSON_THROW_ON_ERROR));
    try {
        $rejected = ['inputs' => []];
        D3R\Standards\StaticAnalysis\ProjectConfiguration::apply($fixture, $discovery, $rejected, $coverage);
    } catch (RuntimeException $exception) {
        continue;
    }
    throw new RuntimeException('An invalid parameter contract was accepted.');
}
file_put_contents($configurationFile, json_encode(['parameterTypes' => $contracts], JSON_THROW_ON_ERROR));
$inventoryFile = $fixture . '/inventory.json';
file_put_contents($inventoryFile, json_encode($inventory, JSON_THROW_ON_ERROR));
$hash = hash_file('sha256', $inventoryFile);
D3R\Standards\StaticAnalysis\MetadataInventory::read($inventoryFile, $hash);
file_put_contents($source, "\n// changed source\n", FILE_APPEND);
try {
    D3R\Standards\StaticAnalysis\MetadataInventory::read($inventoryFile, $hash);
    throw new RuntimeException('Stale parameter metadata was accepted.');
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'metadata is stale')) {
        throw $exception;
    }
}
if (is_file($fixture . '/EXECUTED')) {
    throw new RuntimeException('Consumer fixture source was executed.');
}
echo "Project parameter controls passed: interface source preserved, six real errors retained, nullable/native fallbacks, local/unrelated scope, subtype validation and stale-source rejection.\n";
