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
        if (self::$enabled) {
            return;
        }

        stream_wrapper_unregister('file');
        stream_wrapper_register('file', self::class);
        self::$enabled = true;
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
     * Runs $operation with the native `file` wrapper in place.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private static function native(callable $operation): mixed
    {
        stream_wrapper_restore('file');
        try {
            return $operation();
        } finally {
            stream_wrapper_unregister('file');
            stream_wrapper_register('file', self::class);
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

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $target = $path;
        if (($options & self::STREAM_OPEN_FOR_INCLUDE) !== 0 && self::openedByIncludeConstruct()) {
            $key = str_starts_with($path, 'file://') ? substr($path, 7) : $path;
            $target = self::$map[$key] ?? $path;
        }

        $handle = self::native(fn() => $this->context !== null
            ? @fopen($target, $mode, false, $this->context)
            : @fopen($target, $mode));
        if ($handle === false) {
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
        return flock($this->handle, $operation);
    }

    public function stream_truncate(int $size): bool
    {
        return ftruncate($this->handle, $size);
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
        return self::native(static function () use ($path, $flags) {
            if (($flags & STREAM_URL_STAT_LINK) !== 0) {
                return ($flags & STREAM_URL_STAT_QUIET) !== 0 ? @lstat($path) : lstat($path);
            }

            return ($flags & STREAM_URL_STAT_QUIET) !== 0 ? @stat($path) : stat($path);
        });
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
        $handle = self::native(fn() => $this->context !== null ? @opendir($path, $this->context) : @opendir($path));
        if ($handle === false) {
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
