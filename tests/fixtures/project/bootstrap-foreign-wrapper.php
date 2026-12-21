<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

/**
 * A `file` wrapper in the style of dg/bypass-finals: it puts the native wrapper back for each
 * operation and registers itself again afterwards, replacing whatever wrapper was there before.
 */
final class FixtureForeignWrapper
{
    /** @var resource|null */
    public $context;

    /** @var resource|false|null */
    private $handle;

    public static function register(): void
    {
        stream_wrapper_unregister('file');
        stream_wrapper_register('file', self::class);
    }

    private static function native(callable $operation): mixed
    {
        stream_wrapper_restore('file');
        try {
            return $operation();
        } finally {
            self::register();
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->handle = self::native(static fn () => fopen($path, $mode, (bool) ($options & STREAM_USE_PATH)));

        return $this->handle !== false;
    }

    public function stream_read(int $count): string|false { return fread($this->handle, $count); }
    public function stream_write(string $data): int { return (int) fwrite($this->handle, $data); }
    public function stream_eof(): bool { return feof($this->handle); }
    public function stream_tell(): int { return (int) ftell($this->handle); }
    public function stream_seek(int $offset, int $whence): bool { return fseek($this->handle, $offset, $whence) === 0; }
    public function stream_flush(): bool { return fflush($this->handle); }
    public function stream_close(): void { fclose($this->handle); }
    public function stream_stat(): array|false { return fstat($this->handle); }
    public function stream_lock(int $operation): bool { return flock($this->handle, $operation); }
    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool { return false; }

    public function stream_metadata(string $path, int $option, mixed $value): bool
    {
        return self::native(static fn () => $option === STREAM_META_TOUCH ? touch($path) : false);
    }

    public function url_stat(string $path, int $flags): array|false
    {
        return self::native(static fn () => ($flags & STREAM_URL_STAT_LINK) !== 0 ? @lstat($path) : @stat($path));
    }

    public function unlink(string $path): bool { return self::native(static fn () => unlink($path)); }
    public function rename(string $from, string $to): bool { return self::native(static fn () => rename($from, $to)); }
    public function mkdir(string $path, int $mode, int $options): bool { return self::native(static fn () => mkdir($path, $mode, ($options & STREAM_MKDIR_RECURSIVE) !== 0)); }
    public function rmdir(string $path, int $options): bool { return self::native(static fn () => rmdir($path)); }

    public function dir_opendir(string $path, int $options): bool
    {
        $this->handle = self::native(static fn () => opendir($path));

        return $this->handle !== false;
    }

    public function dir_readdir(): string|false { return readdir($this->handle); }
    public function dir_rewinddir(): bool { rewinddir($this->handle); return true; }
    public function dir_closedir(): bool { closedir($this->handle); return true; }
}

FixtureForeignWrapper::register();
