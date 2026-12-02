<?php

declare(strict_types=1);

// Isolated extension fixture. No consuming-project code or autoloader is loaded.
$cache = $argv[1] ?? throw new RuntimeException('Pass the analysis tool cache directory.');
$package = dirname(__DIR__);
require $package . '/tools/phpstan-autoload.php';
$toolchain = new D3R\Standards\StaticAnalysis\Toolchain($package, $cache);
$toolchain->setup();
$directory = sys_get_temp_dir() . '/d3r-page-facade-' . bin2hex(random_bytes(6));
mkdir($directory, 0700, true);
$source = <<<'PHP'
<?php
class D3R_Page {}
class D3R_Page_Html extends D3R_Page {
    public function renderPartial(string $template): string { return $template; }
    private function hidden(): void {}
    public function invokeHidden(): void { $this->hidden(); }
}
class D3R_Page_Rest extends D3R_Page {
    public function setApiError(string $message): void {}
}
function page(): D3R_Page { return new D3R_Page_Html(); }
function valid(): string { return page()->renderPartial('template'); }
page()->setApiError('error');
page()->renderPartial(123);
page()->renderPartial();
page()->unknown();
page()->hidden();
(new D3R_Page_Rest())->renderPartial('template');
PHP;
$pageLines = substr_count($source, "\n") + 1;
$source .= <<<'PHP'

abstract class D3R_Controller_Action_Abstract {
    /**
     * @param string $action
     * @return void
     */
    final public function forward($action) {}
}
final class Controller extends D3R_Controller_Action_Abstract {
    /** @return void */
    public function allowed() { return $this->forward('index'); }
    public function actualVoid(): void {}
    public function assigned(): void { $value = $this->actualVoid(); }
    public function typed(): string { return $this->actualVoid(); }
    public function badArgument() { return $this->forward(new stdClass()); }
}
final class Lookalike {
    public function forward(): void {}
    public function rejected() { return $this->forward(); }
}
PHP;
file_put_contents($directory . '/fixture.php', $source);
foreach ([true => 5, false => 7] as $enabled => $expectedCount) {
    $inventory = json_encode(['inputs' => [], 'legacyPageFactory' => (bool) $enabled], JSON_THROW_ON_ERROR);
    file_put_contents($directory . '/inventory.json', $inventory);
    $configuration = "parameters:\n    level: 5\n    treatPhpDocTypesAsCertain: false\n    paths: [" . json_encode($directory . '/fixture.php') . "]\n";
    $configuration .= "    tmpDir: " . json_encode($directory . '/cache-' . $enabled) . "\n";
    $configuration .= "services:\n    -\n        class: D3R\\Standards\\StaticAnalysis\\PhpStanPage\n";
    $configuration .= '        arguments: [' . json_encode($directory . '/inventory.json') . ', ' . json_encode(hash('sha256', $inventory)) . "]\n";
    $configuration .= "        tags: [phpstan.broker.methodsClassReflectionExtension]\n";
    $configuration .= "    -\n        class: D3R\\Standards\\StaticAnalysis\\PhpStanControllerReturns\n        tags: [phpstan.ignoreErrorExtension]\n";
    file_put_contents($directory . '/phpstan.neon', $configuration);
    $command = [PHP_BINARY, $toolchain->binary(), 'analyse', '--configuration=' . $directory . '/phpstan.neon',
        '--autoload-file=' . $package . '/tools/phpstan-autoload.php', '--no-progress', '--error-format=json'];
    $process = proc_open($command, [0 => STDIN, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $toolchain->toolProject());
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    $messages = $result['files'][$directory . '/fixture.php']['messages'] ?? [];
    $pageMessages = array_filter($messages, static fn (array $message): bool => $message['line'] <= $pageLines);
    if ($exit !== 1 || $result['errors'] || count($pageMessages) !== $expectedCount) {
        throw new RuntimeException('Page extension controls failed: ' . $output . $error);
    }
    $identifiers = array_column($pageMessages, 'identifier');
    if ($enabled && (!in_array('argument.type', $identifiers, true) || !in_array('arguments.count', $identifiers, true))) {
        throw new RuntimeException('Native page argument checks were lost.');
    }
    foreach (
        ['allowed' => [], 'assigned' => ['method.void'], 'typed' => ['method.void', 'return.type'],
        'badArgument' => ['argument.type'], 'rejected' => ['method.void']] as $method => $expected
    ) {
        $lines = array_keys(array_filter(explode("\n", $source), static fn (string $line): bool => str_contains($line, 'function ' . $method . '(')));
        $line = $lines[0] + 1;
        $actual = array_column(array_filter($messages, static fn (array $message): bool => $message['line'] === $line), 'identifier');
        sort($actual);
        sort($expected);
        if ($actual !== $expected) {
            throw new RuntimeException('Controller return control failed for ' . $method . ': ' . json_encode($actual));
        }
    }
}
echo "Page/controller controls passed: native signatures retained, wrong-page calls rejected, disabled contract falls back, only legacy forward returns accepted.\n";
