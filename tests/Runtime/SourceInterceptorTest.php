<?php

declare(strict_types=1);

namespace Strain\Tests\Runtime;

use PHPUnit\Framework\TestCase;
use Strain\Runtime\SourceInterceptor;

final class SourceInterceptorTest extends TestCase
{
    private string $dir;
    private string $orig;
    private string $repl;

    protected function setUp(): void
    {
        $this->dir = realpath(sys_get_temp_dir()) . '/strain-si-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->orig = $this->dir . '/orig.php';
        $this->repl = $this->dir . '/repl.php';
        file_put_contents($this->orig, "<?php\nreturn [__FILE__, 'orig'];\n");
        file_put_contents($this->repl, "<?php\nreturn [__FILE__, 'repl'];\n");
    }

    protected function tearDown(): void
    {
        SourceInterceptor::disable();
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    public function testIncludeGetsReplacementButKeepsOriginalPath(): void
    {
        SourceInterceptor::enable([$this->orig => $this->repl]);

        self::assertSame([$this->orig, 'repl'], include $this->orig);
    }

    public function testFileUriPrefixIsMatchedToo(): void
    {
        SourceInterceptor::enable([$this->orig => $this->repl]);

        self::assertSame('repl', (include 'file://' . $this->orig)[1]);
    }

    public function testNonIncludeReadsGetOriginalContent(): void
    {
        $expected = "<?php\nreturn [__FILE__, 'orig'];\n";
        SourceInterceptor::enable([$this->orig => $this->repl]);

        self::assertSame($expected, file_get_contents($this->orig));

        $h = fopen($this->orig, 'rb');
        self::assertSame($expected, fread($h, 1000));
        fclose($h);

        self::assertSame(explode("\n", $expected)[0] . "\n", file($this->orig)[0]);

        $html = highlight_file($this->orig, true);
        self::assertStringContainsString('orig', $html);
        self::assertStringNotContainsString('repl', $html);
    }

    public function testUnmappedFilesAndOtherOperationsPassThrough(): void
    {
        $other = $this->dir . '/other.php';
        file_put_contents($other, "<?php\nreturn 'other';\n");
        SourceInterceptor::enable([$this->orig => $this->repl]);

        self::assertSame('other', include $other);
        self::assertTrue(is_file($other));
        self::assertFalse(is_file($this->dir . '/missing.php'));
        self::assertGreaterThan(0, filemtime($other));

        self::assertTrue(mkdir($this->dir . '/sub/deep', 0777, true));
        self::assertTrue(is_dir($this->dir . '/sub/deep'));
        self::assertTrue(rename($other, $this->dir . '/sub/moved.php'));
        self::assertTrue(is_file($this->dir . '/sub/moved.php'));

        $entries = [];
        $d = opendir($this->dir . '/sub');
        while (($e = readdir($d)) !== false) {
            $entries[] = $e;
        }
        closedir($d);
        sort($entries);
        self::assertSame(['.', '..', 'deep', 'moved.php'], $entries);
        self::assertSame(['.', '..', 'deep', 'moved.php'], scandir($this->dir . '/sub'));

        self::assertTrue(unlink($this->dir . '/sub/moved.php'));
        self::assertTrue(rmdir($this->dir . '/sub/deep'));
        self::assertTrue(rmdir($this->dir . '/sub'));

        self::assertTrue(touch($this->dir . '/t.txt'));
        file_put_contents($this->dir . '/t.txt', 'abc');
        self::assertSame('abc', file_get_contents($this->dir . '/t.txt'));
    }

    public function testDisableRestoresNativeWrapper(): void
    {
        SourceInterceptor::enable([$this->orig => $this->repl]);
        SourceInterceptor::disable();

        self::assertSame([$this->orig, 'orig'], include $this->orig);
        self::assertContains('file', stream_get_wrappers());
    }

    public function testEnableTwiceReplacesTheMap(): void
    {
        SourceInterceptor::enable([$this->orig => $this->repl]);
        SourceInterceptor::enable([]);

        self::assertSame('orig', (include $this->orig)[1]);
    }

    public function testSuppressedOpenFailureKeepsNativeMessage(): void
    {
        SourceInterceptor::enable([$this->orig => $this->repl]);

        self::assertFalse(@file_get_contents($this->dir . '/missing.txt'));
        self::assertStringContainsString('No such file or directory', error_get_last()['message']);
    }

    public function testOpenFailureRaisesExactlyOneNativeWarning(): void
    {
        SourceInterceptor::enable([$this->orig => $this->repl]);

        $warnings = [];
        set_error_handler(static function (int $no, string $msg) use (&$warnings): bool {
            $warnings[] = $msg;

            return true;
        });
        try {
            self::assertFalse(fopen($this->dir . '/missing.txt', 'r'));
            self::assertFalse(opendir($this->dir . '/missing-dir'));
        } finally {
            restore_error_handler();
        }

        self::assertCount(2, $warnings);
        self::assertStringContainsString('No such file or directory', $warnings[0]);
        self::assertStringContainsString('No such file or directory', $warnings[1]);
        self::assertStringNotContainsString('call failed', implode("\n", $warnings));
    }

    public function testOpenedFileCanBeHandedToProcessAndSelect(): void
    {
        file_put_contents($this->dir . '/data.txt', 'payload');
        SourceInterceptor::enable([]);

        $in = fopen($this->dir . '/data.txt', 'rb');
        $proc = proc_open(['cat'], [0 => $in, 1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        self::assertSame('payload', stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        proc_close($proc);
        fclose($in);

        $r = [fopen($this->dir . '/data.txt', 'rb')];
        $w = $e = null;
        self::assertSame(1, stream_select($r, $w, $e, 0));
        fclose($r[0]);
    }
}
