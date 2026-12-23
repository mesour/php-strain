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

    public function testLockedWritesAndLockProbesPassThrough(): void
    {
        $tmp = $this->dir . '/locked.txt';
        SourceInterceptor::enable([$this->orig => $this->repl]);

        // PHP asks the wrapper whether it can lock at all (stream_lock(0)) before a write with LOCK_EX.
        self::assertSame(1, file_put_contents($tmp, 'a', LOCK_EX));
        self::assertSame(1, file_put_contents($tmp, 'b', FILE_APPEND | LOCK_EX));
        self::assertSame('ab', file_get_contents($tmp));

        $first = fopen($tmp, 'c+');
        $second = fopen($tmp, 'c+');
        self::assertTrue(stream_supports_lock($first));
        self::assertTrue(flock($first, LOCK_EX));
        self::assertFalse(flock($second, LOCK_EX | LOCK_NB));
        self::assertTrue(flock($first, LOCK_UN));
        self::assertTrue(flock($second, LOCK_EX | LOCK_NB));
        fclose($first);
        fclose($second);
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

    /**
     * With no error handler (a bootstrap, a data provider), a handler that removes itself while it runs is
     * put back by PHP once it returns; PHPUnit then finds a foreign handler and does not install its own,
     * so warnings stop failing tests. So nothing may be left behind.
     */
    public function testFailedOpenWithoutAnErrorHandlerLeavesNoHandlerBehind(): void
    {
        $result = $this->inSubprocess(<<<'PHP'
            $left = [];
            foreach ([
                'fopen' => fn () => @fopen($dir . '/missing.txt', 'r'),
                'file_get_contents' => fn () => @file_get_contents($dir . '/missing.txt'),
                'include' => fn () => @include $dir . '/missing.php',
                'opendir' => fn () => @opendir($dir . '/missing-dir'),
                'parse_ini_file' => fn () => @parse_ini_file($dir . '/missing.ini'),
            ] as $name => $call) {
                $call();
                if (top() !== null) {
                    $left[] = $name;
                    restore_error_handler();
                }
            }
            return $left;
            PHP);

        self::assertSame([], $result);
    }

    /** A failed include keeps PHP's two warnings, both reach the handler below, and the stack is as before. */
    public function testFailedIncludeReachesThePreviousHandlerAndRestoresIt(): void
    {
        $result = $this->inSubprocess(<<<'PHP'
            $seen = [];
            $previous = static function (int $no, string $message) use (&$seen): bool {
                $seen[] = $message;
                return true;
            };
            set_error_handler($previous);
            $value = include $dir . '/missing.php';
            return ['value' => $value, 'seen' => $seen, 'previousOnTop' => top() === $previous];
            PHP);

        self::assertFalse($result['value']);
        self::assertTrue($result['previousOnTop']);
        self::assertCount(2, $result['seen']);
        self::assertStringContainsString('No such file or directory', $result['seen'][0]);
        self::assertStringContainsString('Failed opening', $result['seen'][1]);
    }

    /** A previous handler that returns false hands the native warning on to PHP's standard handler. */
    public function testPreviousHandlerReturningFalseLeavesTheNativeWarningToPhp(): void
    {
        $result = $this->inSubprocess(<<<'PHP'
            $calls = 0;
            $previous = static function () use (&$calls): bool {
                $calls++;
                return false;
            };
            set_error_handler($previous);
            @fopen($dir . '/missing.txt', 'r');
            return ['calls' => $calls, 'last' => error_get_last()['message'] ?? null, 'previousOnTop' => top() === $previous];
            PHP);

        self::assertSame(1, $result['calls']);
        self::assertStringContainsString('No such file or directory', (string) $result['last']);
        self::assertTrue($result['previousOnTop']);
    }

    /**
     * When PHP does not follow the failed open with its generic warning (here: the wrapper is called
     * directly), the swallowing handler must neither hide other errors from the handler below while it
     * is on top nor stay there past the next file operation.
     */
    public function testSwallowingHandlerLeftOnTopForwardsEverythingAndGoesAwayOnTheNextFileOperation(): void
    {
        $result = $this->inSubprocess(<<<'PHP'
            $seen = [];
            $previous = static function (int $no, string $message) use (&$seen): bool {
                // As real handlers do, errors silenced with @ are left alone.
                if ((error_reporting() & $no) === 0) {
                    return false;
                }
                $seen[] = $no . ' ' . $message;
                return true;
            };
            set_error_handler($previous);
            $opened = null;
            (new \Strain\Runtime\SourceInterceptor())->stream_open($dir . '/missing.txt', 'r', 0, $opened);
            trigger_error('a notice', E_USER_NOTICE);
            is_file($dir . '/missing.txt');
            return ['seen' => $seen, 'previousOnTopAfter' => top() === $previous];
            PHP);

        self::assertCount(2, $result['seen']);
        self::assertStringContainsString('No such file or directory', $result['seen'][0]);
        self::assertSame(E_USER_NOTICE . ' a notice', $result['seen'][1]);
        self::assertTrue($result['previousOnTopAfter']);
    }

    /**
     * Runs $body in a fresh PHP process with the interceptor enabled and returns what it returns.
     * The body sees $dir (this test's directory) and top(), the error handler currently installed.
     */
    private function inSubprocess(string $body): mixed
    {
        $script = $this->dir . '/script.php';
        file_put_contents($script, sprintf(
            <<<'PHP'
                <?php
                require %s;
                function top(): mixed
                {
                    $top = set_error_handler(null);
                    restore_error_handler();
                    return $top;
                }
                $dir = %s;
                \Strain\Runtime\SourceInterceptor::enable([$dir . '/orig.php' => $dir . '/repl.php']);
                $result = (static function () use ($dir) {
                %s
                })();
                \Strain\Runtime\SourceInterceptor::disable();
                echo json_encode($result, JSON_THROW_ON_ERROR);
                PHP,
            var_export(dirname(__DIR__, 2) . '/src/Runtime/SourceInterceptor.php', true),
            var_export($this->dir, true),
            $body,
        ));

        $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $out . $err);

        return json_decode($out, true, flags: JSON_THROW_ON_ERROR);
    }

    public function testMappedFilesLoadedWithoutTheReplacementAreReported(): void
    {
        $other = $this->dir . '/other.php';
        file_put_contents($other, "<?php\nreturn 'other';\n");
        $late = $this->dir . '/late.php';
        file_put_contents($late, "<?php\nreturn 'late';\n");
        // Loaded before the interceptor, as by an autoloader included first.
        include $other;
        SourceInterceptor::enable([$this->orig => $this->repl, $other => $this->repl, $late => $this->repl]);

        self::assertSame('repl', (include $this->orig)[1]);
        self::assertSame([$other], SourceInterceptor::bypassed());

        // A wrapper registered over the interceptor serves the original.
        stream_wrapper_unregister('file');
        stream_wrapper_register('file', NativeFileWrapper::class);
        try {
            self::assertSame('late', include $late);
        } finally {
            // Back to the interceptor, which tearDown() then disables.
            stream_wrapper_unregister('file');
            stream_wrapper_register('file', SourceInterceptor::class);
        }
        self::assertSame([$other, $late], SourceInterceptor::bypassed());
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

/** A minimal `file` wrapper reading through the native one, standing for another tool's wrapper. */
final class NativeFileWrapper
{
    /** @var resource|null */
    public $context;

    /** @var resource|false */
    private $handle = false;

    public function stream_open(string $path, string $mode): bool
    {
        stream_wrapper_restore('file');
        try {
            $this->handle = fopen($path, $mode);
        } finally {
            stream_wrapper_unregister('file');
            stream_wrapper_register('file', self::class);
        }

        return $this->handle !== false;
    }

    public function stream_read(int $count): string|false { return fread($this->handle, $count); }
    public function stream_eof(): bool { return feof($this->handle); }
    public function stream_stat(): array|false { return fstat($this->handle); }
    public function stream_close(): void { fclose($this->handle); }
    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool { return false; }
}
