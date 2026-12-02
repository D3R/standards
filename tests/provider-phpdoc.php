<?php

declare(strict_types=1);

// Source-only controls; no consumer autoloader or application initialisation.
$cache = $argv[1] ?? throw new RuntimeException('Pass the analysis tool cache directory.');
$package = dirname(__DIR__);
require $package . '/tools/phpstan-autoload.php';
$toolchain = new D3R\Standards\StaticAnalysis\Toolchain($package, $cache);
$toolchain->setup();
$fixture = sys_get_temp_dir() . '/d3r-provider-phpdoc-' . bin2hex(random_bytes(6));
mkdir($fixture, 0700, true);
$source = $fixture . '/Provider.php';
file_put_contents($source, <<<'SOURCE'
<?php
namespace Interop\Container {
    interface ContainerInterface { public function get($alias); }
}
namespace D3R\Container {
    class Container implements \Interop\Container\ContainerInterface {
        public function get($alias, array $args = []): object { return new \stdClass(); }
        public function add(string $alias): void {}
    }
}
namespace {
    interface D3R_Provider_ContainerInterface {
        public function registerServices(\Interop\Container\ContainerInterface $container): void;
    }
}
namespace Fixture {
    use Interop\Container\ContainerInterface;
    file_put_contents(__DIR__ . '/EXECUTED', 'bad');
    function readOnly(): ContainerInterface { return new class implements ContainerInterface { public function get($alias): object { return new \stdClass(); } }; }
    class Provider implements \D3R_Provider_ContainerInterface {
        /** @param ContainerInterface $container */
        public function registerServices(ContainerInterface $container): void {
            /** @var ContainerInterface $other */
            $other = readOnly();
            $other->add('must-remain-invalid');
            $container->add('valid');
            $container->get('valid', []);
            $container->get('wrong', 'not-an-array');
            $container->misspelled();
        }
        /** @param ContainerInterface $container */
        public function unrelated(ContainerInterface $container): void { $container->add('outside-registration'); }
    }
    class Unregistered implements \D3R_Provider_ContainerInterface {
        /** @param ContainerInterface $container */
        public function registerServices(ContainerInterface $container): void { $container->add('not-registered'); }
    }
    /** @param ContainerInterface $container */
    function ordinaryScope(ContainerInterface $container): void { $container->add('ordinary'); }
}
namespace AliasScope {
    interface ReadingContract extends \Interop\Container\ContainerInterface {}
    use AliasScope\ReadingContract as ContainerInterface;
    class Provider implements \D3R_Provider_ContainerInterface {
        /** @param ContainerInterface $container */
        public function registerServices(\Interop\Container\ContainerInterface $container): void { $container->add('wrong-alias'); }
    }
    class QualifiedProvider implements \D3R_Provider_ContainerInterface {
        /** @param \Interop\Container\ContainerInterface $container */
        public function registerServices(\Interop\Container\ContainerInterface $container): void { $container->add('valid-qualified'); }
    }
}
SOURCE);
$run = static function (array $providers) use ($fixture, $source, $package, $toolchain): array {
    $inventory = ['inputs' => [$source => hash_file('sha256', $source)], 'containerProviders' => $providers];
    $path = $fixture . '/inventory.json';
    file_put_contents($path, json_encode($inventory, JSON_THROW_ON_ERROR));
    $configuration = "parameters:\n    level: 5\n    paths: [" . json_encode($source) . "]\n";
    $configuration .= "services:\n    -\n        class: D3R\\Standards\\StaticAnalysis\\PhpStanProviderPhpDoc\n        arguments: ["
        . json_encode($path) . ', ' . json_encode(hash_file('sha256', $path)) . "]\n        tags: [phpstan.parser.richParserNodeVisitor]\n";
    file_put_contents($fixture . '/phpstan.neon', $configuration);
    $process = proc_open([PHP_BINARY, $toolchain->binary(), 'analyse', '--configuration=' . $fixture . '/phpstan.neon', '--autoload-file=' . $package . '/tools/phpstan-autoload.php', '--no-progress', '--error-format=json'], [0 => STDIN, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $toolchain->toolProject());
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    if ($exit !== 1 || $result['errors'] !== []) {
        throw new RuntimeException('Provider PHPDoc tooling failed: ' . $output . $error);
    }
    return $result;
};
$corrected = $run(['Fixture\\Provider', 'AliasScope\\Provider', 'AliasScope\\QualifiedProvider']);
$messages = $corrected['files'][$source]['messages'] ?? [];
$identifiers = array_count_values(array_column($messages, 'identifier'));
if (count($messages) !== 7 || ($identifiers['argument.type'] ?? 0) !== 1 || ($identifiers['method.notFound'] ?? 0) !== 6) {
    throw new RuntimeException('Provider refinement escaped its scope or masked native errors: ' . json_encode($corrected));
}
$native = $run([]);
if ($native['totals']['file_errors'] <= $corrected['totals']['file_errors']) {
    throw new RuntimeException('The native fallback did not expose the read-only interface mismatch.');
}
$path = $fixture . '/inventory.json';
$hash = hash_file('sha256', $path);
file_put_contents($source, "\n// changed source\n", FILE_APPEND);
try {
    D3R\Standards\StaticAnalysis\MetadataInventory::read($path, $hash);
    throw new RuntimeException('Stale provider metadata was accepted.');
} catch (RuntimeException $exception) {
    if (!str_contains($exception->getMessage(), 'metadata is stale')) {
        throw $exception;
    }
}
if (is_file($fixture . '/EXECUTED')) {
    throw new RuntimeException('The provider fixture source was executed.');
}
echo "Provider PHPDoc controls passed: original interface annotations, mutable registration, native bad arguments, typos, unrelated methods/functions, unregistered providers, explicit aliases, native fallback and stale-source rejection.\n";
