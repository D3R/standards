<?php

declare(strict_types=1);

// Source-only PHPDoc compatibility controls; never loads a consumer autoloader.
$cache = $argv[1] ?? throw new RuntimeException('Pass the analysis tool cache directory.');
$package = dirname(__DIR__);
require $package . '/tools/phpstan-autoload.php';
$toolchain = new D3R\Standards\StaticAnalysis\Toolchain($package, $cache);
$toolchain->setup();
$directory = sys_get_temp_dir() . '/d3r-phpdoc-names-' . bin2hex(random_bytes(6));
mkdir($directory, 0700, true);
file_put_contents($directory . '/fixture.php', <<<'PHP'
<?php
namespace {
    file_put_contents(__DIR__ . '/EXECUTED', 'bad');
    class D3R_Db_Select {}
}
namespace Library {
    class Token {}
    /** @template T */
    class Box { /** @param T $value */ public function accept($value): void {} }
}
namespace Other { class Token {} }
namespace Local\Library { class Token {} }
namespace Consumer {
    /** @param Library\Token $token */
    function globalToken($token): void {}
    globalToken(new \Library\Token());
    globalToken(new \stdClass());
    /** @param D3R_Db_Select $select */
    function legacySelect($select): void {}
    legacySelect(new \D3R_Db_Select());
    legacySelect(new \stdClass());
    /** @param Library\Box<int> $box */
    function generic($box): void { $box->accept('wrong'); }
    /** @param Library\MissingToken $token */
    function unknown($token): void {}
}
namespace AliasContext {
    use Other as Library;
    /** @param Library\Token $token */
    function aliased($token): void {}
    aliased(new \Other\Token());
}
namespace BrokenAlias {
    use Missing as Library;
    /** @param Library\Token $token */
    function broken($token): void {}
}
namespace Local {
    /** @param Library\Token $token */
    function localToken($token): void {}
    localToken(new \Local\Library\Token());
    localToken(new \Library\Token());
}
namespace NativeContext {
    function nativeName(Library\Token $token): void {}
}
PHP);
foreach ([true, false] as $enabled) {
    $configuration = "parameters:\n    level: 5\n    treatPhpDocTypesAsCertain: false\n    paths: [" . json_encode($directory . '/fixture.php') . "]\n";
    $configuration .= '    tmpDir: ' . json_encode($directory . '/cache-' . (int) $enabled) . "\n";
    if ($enabled) {
        $configuration .= "services:\n    -\n        class: D3R\\Standards\\StaticAnalysis\\PhpStanLegacyPhpDoc\n        tags: [phpstan.phpDoc.typeNodeResolverExtension]\n";
    }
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
    if ($exit !== 1 || $result['errors']) {
        throw new RuntimeException('PHPDoc convention fixture failed: ' . $output . $error);
    }
    $counts = array_count_values(array_column($messages, 'identifier'));
    if ($enabled && $counts !== ['argument.type' => 4, 'class.notFound' => 3]) {
        throw new RuntimeException('A type error was lost or a valid name was rejected: ' . $output);
    }
    if (!$enabled && count($messages) <= 7) {
        throw new RuntimeException('The negative control did not expose the legacy namespace mismatch.');
    }
}
if (is_file($directory . '/EXECUTED')) {
    throw new RuntimeException('The source-only fixture was executed.');
}
echo "PHPDoc convention controls passed: full namespaces preserved; aliases/local classes win; typo, native-name and generic errors retained; no source execution.\n";
