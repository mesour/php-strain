<?php

declare(strict_types=1);

namespace Strain\Runtime;

/**
 * Stream wrapper over the `file` protocol that serves a replacement file when a mapped
 * path is opened for include, and behaves like the native wrapper for everything else.
 *
 * Every operation that resolves a path temporarily restores the native wrapper, runs
 * natively and re-registers this one. Operations on an already opened handle need no
 * switching because the native stream keeps its own operations.
 */
final class SourceInterceptor
{
    /** Engine flag (not exposed as a PHP constant) set when a stream is opened by include/require. */
    private const STREAM_OPEN_FOR_INCLUDE = 128;

    /** @var array<string, string> original absolute path => replacement path */
    private static array $map = [];

    private static bool $enabled = false;

    /** @var array<string, true> mapped paths whose replacement this wrapper served */
    private static array $served = [];

    /** The swallowing handler while it waits for its generic warning, see swallowGenericOpenFailure(). */
    private static ?\Closure $swallow = null;

    /** @var resource|null set by PHP */
    public $context;

    /** @var resource|null */
    private $handle;

    /** @var resource|null */
    private $dirHandle;

    /** @param array<string, string> $map original absolute path => replacement path */
    public static function enable(array $map): void
    {
        self::$map = $map;
        self::$served = [];
        if (self::$enabled) {
            return;
        }

        stream_wrapper_unregister('file');
        stream_wrapper_register('file', self::class);
        self::$enabled = true;
    }

    /**
     * Mapped files PHP has loaded without this wrapper serving their replacement: loaded before it
     * was enabled, or through another `file` wrapper registered over it.
     *
     * @return list<string>
     */
    public static function bypassed(): array
    {
        $bypassed = [];
        foreach (get_included_files() as $file) {
            $real = isset(self::$map[$file]) ? $file : realpath($file);
            if ($real !== false && isset(self::$map[$real]) && !isset(self::$served[$real])) {
                $bypassed[] = $real;
            }
        }

        return $bypassed;
    }

    /** @param list<string> $bypassed from bypassed() */
    public static function bypassMessage(array $bypassed): string
    {
        return sprintf(
            '%d source file(s) were loaded without their mutation variant: %s. Another stream wrapper for file://'
            . ' registered over the tool\'s (e.g. dg/bypass-finals), or a file loaded before the tool started'
            . ' (auto_prepend_file, a preloaded file), can cause this; their mutants would all look not covered.',
            count($bypassed),
            implode(', ', array_slice($bypassed, 0, 5)) . (count($bypassed) > 5 ? sprintf(' and %d more', count($bypassed) - 5) : ''),
        );
    }

    public static function disable(): void
    {
        self::$map = [];
        if (self::$enabled) {
            stream_wrapper_restore('file');
            self::$enabled = false;
        }
    }

    /**
     * Runs $operation with PHP's own `file` wrapper in place while the interceptor is enabled, which stays enabled, with
     * what it served, before and after; for code that needs PHP's wrapper, such as proc_open() of a file (see
     * FallbackRecord). Nothing of the project must be loaded meanwhile: it would get its original source.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public static function natively(callable $operation): mixed
    {
        return self::$enabled ? self::native($operation) : $operation();
    }

    /**
     * Runs $operation with the native `file` wrapper in place.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private static function native(callable $operation): mixed
    {
        self::useNative();
        try {
            return $operation();
        } finally {
            self::useInterceptor();
        }
    }

    private static function useNative(): void
    {
        stream_wrapper_restore('file');
    }

    private static function useInterceptor(): void
    {
        stream_wrapper_unregister('file');
        if (!stream_wrapper_register('file', self::class)) {
            throw new \RuntimeException('Could not re-register the source interceptor for the file protocol.');
        }
    }

    /**
     * highlight_file() and friends open the file with the same include flag, so the flag alone
     * is not enough; the engine's include/require frame sits right above stream_open().
     */
    private static function openedByIncludeConstruct(): bool
    {
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);

        return in_array($frames[2]['function'] ?? '', ['include', 'include_once', 'require', 'require_once'], true);
    }

    /**
     * When a user-space wrapper open fails, PHP adds its own generic "call failed" warning on top of
     * the native one raised inside the wrapper. This one-shot handler swallows that generic warning so
     * callers see exactly the native one; every other error goes to the previous handler.
     *
     * A handler that removes itself while it runs is put back by PHP when no handler was below it, and
     * PHPUnit 10.5 to 12 install their own error handler only when they find none (13 installs its handler
     * on top of any and forwards each error to the one below first). So with no previous handler (a
     * bootstrap, a data provider before 13) nothing is installed and the generic warning stays: a duplicate
     * outside any test is harmless, a handler left behind would stop warnings from failing tests on 10.5
     * to 12. On 13 PHPUnit's handler is below while the suite is built and the tests run, so it is chained.
     *
     * The handler takes every error type, because one it does not take would bypass the previous
     * handler too (PHP falls back to its standard handler, not to the one below). Should PHP not raise
     * the generic warning, the handler is removed by the next file operation, see dropStaleSwallow().
     */
    private static function swallowGenericOpenFailure(): void
    {
        self::dropStaleSwallow();

        $previous = null;
        $swallow = static function (int $no, string $message, string $file = '', int $line = 0) use (&$previous, &$swallow): bool {
            if (self::$swallow === $swallow && str_contains($message, '" call failed')) {
                self::$swallow = null;
                restore_error_handler();

                return true;
            }

            return $previous !== null && $previous($no, $message, $file, $line) !== false;
        };

        $previous = set_error_handler($swallow);
        if ($previous === null) {
            restore_error_handler();

            return;
        }
        self::$swallow = $swallow;
    }

    /** Removes a swallowing handler whose generic warning never came, when it is still on top. */
    private static function dropStaleSwallow(): void
    {
        if (self::$swallow === null) {
            return;
        }

        $top = set_error_handler(null);
        restore_error_handler();
        if ($top === self::$swallow) {
            restore_error_handler();
            self::$swallow = null;
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        self::dropStaleSwallow();
        $target = $path;
        if (($options & self::STREAM_OPEN_FOR_INCLUDE) !== 0 && self::$map !== []) {
            $key = str_starts_with($path, 'file://') ? substr($path, 7) : $path;
            if (isset(self::$map[$key]) && self::openedByIncludeConstruct()) {
                $target = self::$map[$key];
                self::$served[$key] = true;
            }
        }

        // PHP strips STREAM_REPORT_ERRORS before calling user wrappers, so the native warning is always
        // raised here and the caller's `@` / error_reporting decide whether it is shown.
        self::useNative();
        try {
            $handle = $this->context !== null ? fopen($target, $mode, false, $this->context) : fopen($target, $mode);
        } finally {
            self::useInterceptor();
        }

        if ($handle === false) {
            self::swallowGenericOpenFailure();

            return false;
        }

        $this->handle = $handle;

        return true;
    }

    public function stream_read(int $count): string|false
    {
        return fread($this->handle, $count);
    }

    public function stream_write(string $data): int
    {
        return (int) fwrite($this->handle, $data);
    }

    public function stream_eof(): bool
    {
        return feof($this->handle);
    }

    public function stream_tell(): int
    {
        return (int) ftell($this->handle);
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        return fseek($this->handle, $offset, $whence) === 0;
    }

    public function stream_flush(): bool
    {
        return fflush($this->handle);
    }

    public function stream_close(): void
    {
        if ($this->handle !== null) {
            fclose($this->handle);
            $this->handle = null;
        }
    }

    /** @return array<int|string, int>|false */
    public function stream_stat(): array|false
    {
        return fstat($this->handle);
    }

    public function stream_lock(int $operation): bool
    {
        // PHP asks with 0 whether the stream can be locked at all (file_put_contents() with LOCK_EX and
        // stream_supports_lock() do); flock() rejects 0.
        if (($operation & ~LOCK_NB) === 0) {
            return stream_supports_lock($this->handle);
        }

        return flock($this->handle, $operation);
    }

    public function stream_truncate(int $size): bool
    {
        return ftruncate($this->handle, $size);
    }

    /** @return resource|false */
    public function stream_cast(int $castAs)
    {
        return $this->handle ?? false;
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return match ($option) {
            STREAM_OPTION_BLOCKING => stream_set_blocking($this->handle, (bool) $arg1),
            STREAM_OPTION_READ_TIMEOUT => stream_set_timeout($this->handle, $arg1, (int) $arg2),
            STREAM_OPTION_WRITE_BUFFER => stream_set_write_buffer($this->handle, (int) $arg2) === 0,
            default => false,
        };
    }

    /** @return array<int|string, int>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        self::dropStaleSwallow();
        // PHP itself reports "stat failed" when the caller wants that, so the wrapper stays silent.
        $link = ($flags & STREAM_URL_STAT_LINK) !== 0;

        return self::native(static fn() => $link ? @lstat($path) : @stat($path));
    }

    public function unlink(string $path): bool
    {
        return self::native(fn() => $this->context !== null ? unlink($path, $this->context) : unlink($path));
    }

    public function rename(string $from, string $to): bool
    {
        return self::native(fn() => $this->context !== null ? rename($from, $to, $this->context) : rename($from, $to));
    }

    public function mkdir(string $path, int $mode, int $options): bool
    {
        $recursive = ($options & STREAM_MKDIR_RECURSIVE) !== 0;

        return self::native(fn() => $this->context !== null
            ? mkdir($path, $mode, $recursive, $this->context)
            : mkdir($path, $mode, $recursive));
    }

    public function rmdir(string $path, int $options): bool
    {
        return self::native(fn() => $this->context !== null ? rmdir($path, $this->context) : rmdir($path));
    }

    public function dir_opendir(string $path, int $options): bool
    {
        self::dropStaleSwallow();
        self::useNative();
        try {
            $handle = $this->context !== null ? opendir($path, $this->context) : opendir($path);
        } finally {
            self::useInterceptor();
        }

        if ($handle === false) {
            self::swallowGenericOpenFailure();

            return false;
        }

        $this->dirHandle = $handle;

        return true;
    }

    public function dir_readdir(): string|false
    {
        return readdir($this->dirHandle);
    }

    public function dir_rewinddir(): bool
    {
        rewinddir($this->dirHandle);

        return true;
    }

    public function dir_closedir(): bool
    {
        closedir($this->dirHandle);
        $this->dirHandle = null;

        return true;
    }

    public function stream_metadata(string $path, int $option, mixed $value): bool
    {
        return self::native(static function () use ($path, $option, $value) {
            switch ($option) {
                case STREAM_META_TOUCH:
                    $value = (array) $value;

                    return isset($value[0]) ? touch($path, $value[0], $value[1] ?? $value[0]) : touch($path);
                case STREAM_META_OWNER_NAME:
                case STREAM_META_OWNER:
                    return chown($path, $value);
                case STREAM_META_GROUP_NAME:
                case STREAM_META_GROUP:
                    return chgrp($path, $value);
                case STREAM_META_ACCESS:
                    return chmod($path, $value);
            }

            return false;
        });
    }
}
