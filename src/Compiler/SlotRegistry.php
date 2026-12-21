<?php

declare(strict_types=1);

namespace Strain\Compiler;

use RuntimeException;

/**
 * Assigns every source file a slot (the high part of its mutant ids) and
 * remembers it in <cache>/slots.json. A slot is never handed out twice.
 */
final class SlotRegistry
{
    private readonly string $path;

    /** @var array<string, int> */
    private array $slots = [];

    public function __construct(string $cacheDir)
    {
        $this->path = $cacheDir . '/slots.json';

        if (is_file($this->path)) {
            $data = json_decode((string) file_get_contents($this->path), true);
            $this->slots = is_array($data) ? $data : [];
        }
    }

    public function slotFor(string $absPath): int
    {
        if (isset($this->slots[$absPath])) {
            return $this->slots[$absPath];
        }

        $slot = $this->slots === [] ? 1 : max($this->slots) + 1;
        $this->slots[$absPath] = $slot;
        $this->save();

        return $slot;
    }

    private function save(): void
    {
        if (!is_dir(dirname($this->path)) && !mkdir(dirname($this->path), 0777, true) && !is_dir(dirname($this->path))) {
            throw new RuntimeException('Cannot create ' . dirname($this->path));
        }

        $tmp = $this->path . '.' . getmypid() . '.tmp';
        file_put_contents($tmp, json_encode($this->slots, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        rename($tmp, $this->path);
    }
}
