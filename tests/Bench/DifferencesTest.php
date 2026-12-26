<?php

declare(strict_types=1);

namespace Strain\Tests\Bench;

use PHPUnit\Framework\TestCase;

/**
 * bench/public/differences.php over comparisons as bench/compare.php prints them.
 */
final class DifferencesTest extends TestCase
{
    private const HEADER = "file\tline\tmutator\tinfection\tstrain\trepeat\n";

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->files);
    }

    public function testDifferenceThatRepeatsIsStable(): void
    {
        $first = $this->comparison('src/A.php:12 Plus escaped→killed');

        self::assertSame(
            [0, self::HEADER . "src/A.php\t12\tPlus\tescaped\tkilled\tstable\n"],
            $this->differences($first, $this->comparison('src/A.php:12 Plus escaped→killed')),
        );
    }

    public function testDifferenceThatIsGoneOrHasOtherStatesIsChanged(): void
    {
        $first = $this->comparison('src/A.php:12 Plus escaped→killed', 'src/B.php:3 Minus escaped→killed');

        self::assertSame(
            [0, self::HEADER . "src/A.php\t12\tPlus\tescaped\tkilled\tchanged\nsrc/B.php\t3\tMinus\tescaped\tkilled\tchanged\n"],
            $this->differences($first, $this->comparison('src/B.php:3 Minus timeout→killed')),
        );
    }

    public function testEqualLinesAreCountedOneByOne(): void
    {
        $line = 'src/A.php:12 Plus escaped→killed';

        self::assertSame(
            [0, self::HEADER . "src/A.php\t12\tPlus\tescaped\tkilled\tstable\nsrc/A.php\t12\tPlus\tescaped\tkilled\tchanged\n"],
            $this->differences($this->comparison($line, $line), $this->comparison($line)),
        );
    }

    public function testMutantOfOneToolIsNotRepeated(): void
    {
        $first = $this->comparison('src/A.php:12 Plus escaped→none', 'src/B.php:3 Minus none→killed', 'src/C.php:4 Minus killed→escaped');

        self::assertSame(
            [0, self::HEADER . "src/A.php\t12\tPlus\tescaped\tnone\t-\nsrc/B.php\t3\tMinus\tnone\tkilled\t-\nsrc/C.php\t4\tMinus\tkilled\tescaped\tstable\n"],
            $this->differences($first, $this->comparison('src/C.php:4 Minus killed→escaped')),
        );
        self::assertSame([0, "src/C.php\n"], $this->differences('--files', $first));
    }

    public function testFilesAreListedOnce(): void
    {
        $first = $this->comparison('src/A.php:1 Plus escaped→killed', 'src/A.php:2 Plus escaped→killed', 'src/B.php:3 Plus escaped→killed');

        self::assertSame([0, "src/A.php,src/B.php\n"], $this->differences('--files', $first));
    }

    public function testLinesOnlyInTheSecondRunAreIgnored(): void
    {
        self::assertSame(
            [0, self::HEADER],
            $this->differences($this->comparison(), $this->comparison('src/A.php:12 Plus escaped→killed')),
        );
    }

    public function testWithoutASecondRunNothingIsSaidAboutRepeating(): void
    {
        self::assertSame(
            [0, self::HEADER . "src/A.php\t12\tPlus\tescaped\tkilled\t-\n"],
            $this->differences($this->comparison('src/A.php:12 Plus escaped→killed')),
        );
    }

    public function testRefusesATruncatedComparison(): void
    {
        $truncated = $this->file("Mutants only in Infection: 0\n");

        self::assertSame([2, ''], $this->differences($truncated));
        self::assertSame([2, ''], $this->differences($this->comparison(), $truncated));
    }

    private function comparison(string ...$lines): string
    {
        return $this->file("Common mutants: 9\nDifferences:\n" . implode('', array_map(static fn (string $line): string => "  $line\n", $lines)));
    }

    private function file(string $content): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'strain-differences-');
        file_put_contents($file, $content);

        return $this->files[] = $file;
    }

    /** @return array{int, string} exit code and stdout */
    private function differences(string ...$args): array
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/bench/public/differences.php', ...$args],
            [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $out];
    }
}
