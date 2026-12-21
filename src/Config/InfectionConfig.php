<?php

declare(strict_types=1);

namespace Strain\Config;

use ColinODell\Json5\Json5Decoder;
use InvalidArgumentException;

/**
 * The subset of Infection's configuration file that php-strain understands.
 * Relative paths are resolved against the directory of the configuration file, which is the project directory.
 */
final class InfectionConfig
{
    private const FILE_NAMES = ['infection.json5', 'infection.json5.dist', 'infection.json', 'infection.json.dist'];

    private const KNOWN = [
        '$schema' => true, 'source' => ['directories', 'excludes'], 'phpUnit' => ['configDir'], 'mutators' => true,
        'tmpDir' => true, 'timeout' => true, 'threads' => true, 'minMsi' => true, 'minCoveredMsi' => true,
        'logs' => ['json'], 'testFramework' => true,
    ];

    /**
     * @param list<string> $sourceFiles
     * @param array<string, mixed> $mutators
     * @param list<string> $warnings
     */
    private function __construct(
        public readonly string $projectDir,
        public readonly array $sourceFiles,
        public readonly array $mutators,
        public readonly string $phpunitXml,
        public readonly string $tmpDir,
        public readonly float $timeout,
        public readonly int|string $threads,
        public readonly ?float $minMsi,
        public readonly ?float $minCoveredMsi,
        public readonly ?string $jsonLogPath,
        public readonly array $warnings,
    ) {
    }

    /**
     * @param string $projectDir where to look for the default file names
     * @param string|null $explicitPath a configuration file; its directory becomes the project directory
     * @throws InvalidArgumentException when no file is found or its content is invalid
     */
    public static function load(string $projectDir, ?string $explicitPath): self
    {
        if ($explicitPath !== null) {
            $file = is_file($explicitPath) ? $explicitPath : null;
            $tried = [$explicitPath];
        } else {
            $tried = array_map(static fn (string $name): string => rtrim($projectDir, '/') . '/' . $name, self::FILE_NAMES);
            $file = null;
            foreach ($tried as $candidate) {
                if (is_file($candidate)) {
                    $file = $candidate;
                    break;
                }
            }
        }
        if ($file === null) {
            throw new InvalidArgumentException('No configuration file found; tried: ' . implode(', ', $tried));
        }

        try {
            $data = Json5Decoder::decode((string) file_get_contents($file), true);
        } catch (\Throwable $e) {
            throw new InvalidArgumentException("Invalid configuration file $file: " . $e->getMessage(), 0, $e);
        }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new InvalidArgumentException("Invalid configuration file $file: expected an object");
        }

        $base = (string) realpath(dirname($file));
        $warnings = self::unknownKeys($data);

        $source = self::section($data, 'source', $file);
        $directories = $source['directories'] ?? [];
        $excludes = $source['excludes'] ?? [];
        if (!is_array($directories) || !is_array($excludes)) {
            throw new InvalidArgumentException("Invalid configuration file $file: source.directories and source.excludes must be lists");
        }
        $sourceFiles = [];
        foreach ($directories as $directory) {
            $path = self::absolute($base, (string) $directory);
            if (!is_dir($path)) {
                $warnings[] = "Source directory $directory does not exist";
                continue;
            }
            array_push($sourceFiles, ...self::phpFiles($path, array_map('strval', $excludes)));
        }
        $sourceFiles = array_values(array_unique($sourceFiles));
        sort($sourceFiles);

        $phpUnit = self::section($data, 'phpUnit', $file);
        $configDir = self::absolute($base, (string) ($phpUnit['configDir'] ?? '.'));
        $phpunitXml = $configDir . '/phpunit.xml';
        if (!is_file($phpunitXml) && is_file($configDir . '/phpunit.xml.dist')) {
            $phpunitXml .= '.dist';
        }

        $mutators = $data['mutators'] ?? ['@default' => true];
        if (!is_array($mutators)) {
            throw new InvalidArgumentException("Invalid configuration file $file: mutators must be an object");
        }

        $threads = $data['threads'] ?? 1;
        if ($threads !== 'max') {
            $threads = filter_var($threads, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($threads === false) {
                throw new InvalidArgumentException("Invalid configuration file $file: threads must be a positive integer or \"max\"");
            }
        }

        $logs = self::section($data, 'logs', $file);
        $json = isset($logs['json']) ? self::absolute($base, (string) $logs['json']) : null;

        return new self(
            $base,
            $sourceFiles,
            $mutators,
            $phpunitXml,
            isset($data['tmpDir']) ? self::absolute($base, (string) $data['tmpDir']) : sys_get_temp_dir() . '/strain/' . sha1($base),
            (float) ($data['timeout'] ?? 10.0),
            $threads,
            isset($data['minMsi']) ? (float) $data['minMsi'] : null,
            isset($data['minCoveredMsi']) ? (float) $data['minCoveredMsi'] : null,
            $json,
            $warnings,
        );
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function section(array $data, string $key, string $file): array
    {
        $value = $data[$key] ?? [];
        if (!is_array($value)) {
            throw new InvalidArgumentException("Invalid configuration file $file: $key must be an object");
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private static function unknownKeys(array $data): array
    {
        $warnings = [];
        foreach ($data as $key => $value) {
            $known = self::KNOWN[$key] ?? null;
            if ($known === null) {
                $warnings[] = "Unsupported configuration key \"$key\" is ignored";
            } elseif (is_array($known) && is_array($value)) {
                foreach (array_diff(array_keys($value), $known) as $sub) {
                    $warnings[] = "Unsupported configuration key \"$key.$sub\" is ignored";
                }
            }
        }

        return $warnings;
    }

    private static function absolute(string $base, string $path): string
    {
        $path = preg_replace('~(/\.)+(?=/|$)~', '', str_starts_with($path, '/') ? $path : $base . '/' . $path);

        return rtrim((string) $path, '/');
    }

    /**
     * @param list<string> $excludes paths or globs relative to the directory, or a name of any of its subdirectories
     * @return list<string>
     */
    private static function phpFiles(string $directory, array $excludes): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::FOLLOW_SYMLINKS));
        foreach ($iterator as $entry) {
            if ($entry->getExtension() !== 'php') {
                continue;
            }
            $relative = substr($entry->getPathname(), strlen($directory) + 1);
            foreach ($excludes as $exclude) {
                $exclude = trim($exclude, '/');
                if ($exclude === '') {
                    continue;
                }
                if (
                    $relative === $exclude || str_starts_with($relative, $exclude . '/') || fnmatch($exclude, $relative)
                    || in_array($exclude, explode('/', $relative), true)
                ) {
                    continue 2;
                }
            }
            $files[] = (string) realpath($entry->getPathname());
        }

        return $files;
    }
}
