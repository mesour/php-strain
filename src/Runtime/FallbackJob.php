<?php

declare(strict_types=1);

namespace Strain\Runtime;

/**
 * One fallback run: the project's own PHPUnit, in a new process, over the compiled sources, for the selected tests.
 * The worker writes it to a file the run's prepend file (fallback-prepend.php) reads in every PHP process of the run.
 */
final class FallbackJob
{
    /**
     * The auto_prepend_file of the PHP that created the job ('' = none). The run's ini directory replaces it with the
     * tool's prepend file, which requires it after its own work.
     */
    public readonly string $prependFile;

    /**
     * @param 'record'|'mutate' $mode the variant of the compiled sources the run loads
     * @param int $mutant the active mutant, 0 = none
     * @param string $mapFile the manifest of the compiled sources (<cacheDir>/manifest.json), as the worker reads it
     * @param string $outDir an empty directory of the run's own: markers, hit files and the JUnit log go there
     * @param array<string, list<string>|null> $tests test class => its selected test ids (a test id of a method selects
     *                                                each of its data sets), null = the whole class
     * @param string|null $prependFile null = this PHP's auto_prepend_file
     * @param int $alarm in mutate mode, the seconds after which every PHP process of the run ends itself by SIGALRM,
     *                   counted from when the prepend file runs in it (pcntl_alarm(), where pcntl is loaded); 0 = never.
     *                   It bounds a run whose worker is gone, which can no longer kill it (FallbackRunner::start()).
     */
    public function __construct(
        public readonly string $mode,
        public readonly int $mutant,
        public readonly string $mapFile,
        public readonly string $outDir,
        public readonly string $projectDir,
        public readonly string $phpunitXml,
        public readonly array $tests,
        ?string $prependFile = null,
        public readonly int $alarm = 0,
    ) {
        $this->prependFile = $prependFile ?? (string) ini_get('auto_prepend_file');
    }

    public function toFile(string $path): void
    {
        $json = json_encode(get_object_vars($this), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $tmp = $path . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, $json) !== strlen($json) || !@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException("Cannot write the fallback job $path.");
        }
    }

    /** @throws \RuntimeException when the file cannot be read or does not hold a job */
    public static function fromFile(string $path): self
    {
        $json = @file_get_contents($path);
        $data = is_string($json) ? json_decode($json, true) : null;
        $valid = is_array($data)
            && in_array($data['mode'] ?? null, ['record', 'mutate'], true)
            && is_int($data['mutant'] ?? null)
            && is_array($data['tests'] ?? null)
            && is_int($data['alarm'] ?? null) && $data['alarm'] >= 0;
        foreach (['mapFile', 'outDir', 'projectDir', 'phpunitXml', 'prependFile'] as $key) {
            $valid = $valid && is_string($data[$key] ?? null);
        }
        foreach ($valid ? $data['tests'] : [] as $class => $ids) {
            $valid = $valid && is_string($class) && ($ids === null || (is_array($ids) && array_is_list($ids) && $ids === array_filter($ids, 'is_string')));
        }
        if (!$valid) {
            throw new \RuntimeException("Cannot read the fallback job $path.");
        }

        return new self(
            $data['mode'],
            $data['mutant'],
            $data['mapFile'],
            $data['outDir'],
            $data['projectDir'],
            $data['phpunitXml'],
            $data['tests'],
            $data['prependFile'],
            $data['alarm'],
        );
    }
}
