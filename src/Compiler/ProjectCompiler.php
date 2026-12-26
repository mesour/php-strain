<?php

declare(strict_types=1);

namespace Strain\Compiler;

use Closure;
use PhpParser\Error as ParseError;
use RuntimeException;

/**
 * Compiles a list of source files into switch-carrying variants inside the
 * cache directory and writes <cache>/manifest.json. Nothing is ever written
 * next to the sources.
 */
final class ProjectCompiler
{
    /** Part of every cache key: bump when the rewriter output changes. */
    private const VERSION = 'strain-10';

    private readonly string $settingsJson;

    private readonly SlotRegistry $slots;

    private ?InfectionMutations $mutations = null;

    /** @var Closure(string, string, list<MutationSite>, int): RewriteResult */
    private readonly Closure $rewrite;

    /** Gives the diffs the ignore regexes are matched against. */
    private readonly SchemataRewriter $differ;

    /**
     * @param array<string, mixed> $mutatorSettings content of the "mutators" key of infection.json5
     * @param (Closure(string, string, list<MutationSite>, int): RewriteResult)|null $rewrite replaces the rewriter (tests)
     */
    public function __construct(
        private readonly string $cacheDir,
        private readonly array $mutatorSettings,
        ?Closure $rewrite = null,
    ) {
        $this->settingsJson = json_encode($mutatorSettings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->slots = new SlotRegistry($cacheDir);
        $this->rewrite = $rewrite ?? (new SchemataRewriter())->rewrite(...);
        $this->differ = new SchemataRewriter();
    }

    /**
     * Mutants Infection would ignore by `ignoreSourceCodeByRegex` are not generated; `ignored` counts them.
     *
     * @param list<string> $sourceFiles absolute paths
     * @return array{files: array<string, array{record: string, mutate: string}>, mutants: list<MutantRecord>, skippedFiles: array<string, string>, ignored: int}
     */
    public function compile(array $sourceFiles): array
    {
        $files = [];
        $mutants = [];
        $skipped = [];
        $ignored = 0;

        foreach ($sourceFiles as $path) {
            $code = @file_get_contents($path);
            if ($code === false) {
                $skipped[$path] = 'cannot read the file';
                continue;
            }

            $slot = $this->slots->slotFor($path);
            $dir = $this->cacheDir . '/variants/' . $slot;
            $key = hash('sha256', $code . $this->settingsJson . self::VERSION . $slot);

            $entry = $this->readCache($dir, $key) ?? $this->build($path, $code, $slot, $dir, $key, $skipped);
            if ($entry === null) {
                continue;
            }

            array_push($mutants, ...$entry['mutants']);
            $ignored += $entry['ignored'];
            if ($entry['ok']) {
                $files[$path] = ['record' => $dir . '/record.php', 'mutate' => $dir . '/mutate.php'];
            }
        }

        $this->writeAtomically($this->cacheDir . '/manifest.json', json_encode(
            ['files' => $files, 'mutants' => $mutants, 'skippedFiles' => $skipped, 'ignored' => $ignored],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT,
        ));

        return ['files' => $files, 'mutants' => $mutants, 'skippedFiles' => $skipped, 'ignored' => $ignored];
    }

    /**
     * @return array{ok: bool, mutants: list<MutantRecord>, ignored: int}|null
     */
    private function readCache(string $dir, string $key): ?array
    {
        $meta = is_file($dir . '/meta.json') ? json_decode((string) file_get_contents($dir . '/meta.json'), true) : null;
        if (!is_array($meta) || ($meta['key'] ?? null) !== $key) {
            return null;
        }
        if ($meta['ok'] && (!is_file($dir . '/record.php') || !is_file($dir . '/mutate.php'))) {
            return null;
        }

        return ['ok' => $meta['ok'], 'mutants' => array_map(MutantRecord::fromArray(...), $meta['mutants']), 'ignored' => (int) ($meta['ignored'] ?? 0)];
    }

    /**
     * @param array<string, string> $skipped
     * @return array{ok: bool, mutants: list<MutantRecord>, ignored: int}|null null when the file is skipped
     */
    private function build(string $path, string $code, int $slot, string $dir, string $key, array &$skipped): ?array
    {
        try {
            $this->mutations ??= new InfectionMutations($this->mutatorSettings);
            $sites = [];
            $ignored = 0;
            foreach ($this->mutations->forFile($path, $code) as $site) {
                if ($this->mutations->ignoresSourceCode($site->mutatorName, $this->differ->diff($code, $site))) {
                    $ignored++;
                } else {
                    $sites[] = $site;
                }
            }
            $result = ($this->rewrite)($path, $code, $sites, $slot);
        } catch (ParseError $e) {
            $skipped[$path] = 'cannot parse: ' . $e->getMessage();

            return null;
        } catch (\OverflowException $e) {
            $skipped[$path] = $e->getMessage();

            return null;
        }

        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create ' . $dir);
        }
        // Whatever was cached before is stale from here on.
        @unlink($dir . '/meta.json');

        $ok = $this->writeVariant($dir . '/record.php', $result->recordCode)
            && $this->writeVariant($dir . '/mutate.php', $result->mutateCode);

        $mutants = $ok
            ? $result->mutants
            : array_map(fn (MutantRecord $m) => $m->asUnsupported('rewrite-failed'), $result->mutants);
        if (!$ok) {
            @unlink($dir . '/record.php');
            @unlink($dir . '/mutate.php');
        }

        $this->writeAtomically($dir . '/meta.json', json_encode(
            ['key' => $key, 'ok' => $ok, 'mutants' => $mutants, 'ignored' => $ignored],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ));

        return ['ok' => $ok, 'mutants' => $mutants, 'ignored' => $ignored];
    }

    /**
     * Writes the variant only when it passes "php -l".
     */
    private function writeVariant(string $path, string $code): bool
    {
        $tmp = $path . '.' . getmypid() . '.tmp';
        self::write($tmp, $code);

        if (!$this->lints($tmp)) {
            unlink($tmp);

            return false;
        }

        self::move($tmp, $path);

        return true;
    }

    private function lints(string $file): bool
    {
        $process = proc_open(
            [PHP_BINARY, '-n', '-l', $file],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            return false;
        }
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($process) === 0;
    }

    private function writeAtomically(string $path, string $content): void
    {
        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0777, true) && !is_dir(dirname($path))) {
            throw new RuntimeException('Cannot create ' . dirname($path));
        }

        $tmp = $path . '.' . getmypid() . '.tmp';
        self::write($tmp, $content);
        self::move($tmp, $path);
    }

    private static function write(string $path, string $content): void
    {
        if (@file_put_contents($path, $content) !== strlen($content)) {
            throw new RuntimeException('Cannot write ' . $path);
        }
    }

    private static function move(string $from, string $to): void
    {
        if (!@rename($from, $to)) {
            @unlink($from);
            throw new RuntimeException(sprintf('Cannot move %s to %s', $from, $to));
        }
    }
}
