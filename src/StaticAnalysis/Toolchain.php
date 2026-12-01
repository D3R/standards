<?php

declare(strict_types=1);

namespace D3R\Standards\StaticAnalysis;

use RuntimeException;

/** Install pinned, isolated tooling without loading or changing a consumer application. */
final class Toolchain
{
    /**
     * Package and writable cache roots; neither is an application autoloader.
     *
     * @param string $package Absolute standards package root.
     * @param string $cache Writable tool-owned cache directory.
     */
    public function __construct(private string $package, private string $cache)
    {
    }

    /**
     * Resolve the PHPStan/parser environment by the checked-in toolchain lock hash.
     *
     * @return string Result of the documented operation.
     */
    public function toolProject(): string
    {
        $hash = hash_file('sha256', $this->package . '/resources/phpstan/toolchain/composer.lock');
        return $this->cache . '/tools/phpstan-' . substr($hash, 0, 16);
    }

    /** @return string Pinned PHPStan executable inside the isolated tooling project. */
    public function binary(): string
    {
        return $this->toolProject() . '/vendor/phpstan/phpstan/phpstan';
    }

    /** @return array Prerequisites without loading consumer code. */
    public function status(): array
    {
        return [
            'php' => PHP_VERSION,
            'toolingReady' => is_file($this->toolProject() . '/vendor/autoload.php'),
            'binaryReady' => is_file($this->binary()),
            'toolProject' => $this->toolProject(),
            'binary' => $this->binary(),
        ];
    }

    /**
     * Install only locked public tools, with application plugins and scripts disabled.
     *
     * @return void
     */
    public function setup(): void
    {
        $toolProject = $this->toolProject();
        self::directory($toolProject);
        $lock = fopen($this->cache . '/tools/setup.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock the toolchain cache.');
        }
        try {
            if (!is_file($toolProject . '/vendor/autoload.php') || !is_file($this->binary())) {
                foreach (['composer.json', 'composer.lock'] as $file) {
                    if (!copy($this->package . '/resources/phpstan/toolchain/' . $file, $toolProject . '/' . $file)) {
                        throw new RuntimeException('Cannot prepare isolated toolchain: ' . $file);
                    }
                }
                $exit = self::run([
                    'composer', 'install', '--working-dir=' . $toolProject, '--no-dev', '--no-plugins',
                    '--no-scripts', '--no-interaction', '--no-progress', '--prefer-dist',
                ]);
                if ($exit !== 0) {
                    throw new RuntimeException('Isolated toolchain installation failed.');
                }
            }
            $process = proc_open(
                [PHP_BINARY, $this->binary(), '--version'],
                [1 => ['pipe', 'w'], 2 => STDERR],
                $pipes,
                $toolProject
            );
            if (!is_resource($process)) {
                throw new RuntimeException('Cannot verify PHPStan version.');
            }
            $version = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            if (proc_close($process) !== 0 || !preg_match('/\\b2\\.3\\.5\\b/', $version)) {
                throw new RuntimeException('Cached PHPStan has an unexpected version.');
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Create a tool-owned output directory or stop before analysis.
     *
     * @param string $path Path input for this operation.
     * @return void
     */
    public static function directory(string $path): void
    {
        if (!is_dir($path) && !mkdir($path, 0775, true) && !is_dir($path)) {
            throw new RuntimeException('Cannot create directory: ' . $path);
        }
    }

    /**
     * Run an argument-array command without shell interpolation or application initialization.
     *
     * @param array $command Command input for this operation.
     * @return int Result of the documented operation.
     */
    public static function run(array $command): int
    {
        $process = proc_open($command, [0 => STDIN, 1 => STDERR, 2 => STDERR], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start tool process.');
        }
        return proc_close($process);
    }
}
