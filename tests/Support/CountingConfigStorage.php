<?php

declare(strict_types=1);

namespace PhrameCms\Admin\Tests\Support;

use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Config\Storage\InMemoryConfigStorage;

final class CountingConfigStorage implements ConfigStorageInterface
{
    /** @var array<string, int> */
    private array $readCounts = [];

    public function __construct(
        private readonly InMemoryConfigStorage $inner = new InMemoryConfigStorage(),
    ) {}

    public function readCount(string $name): int
    {
        return $this->readCounts[$name] ?? 0;
    }

    public function exists(string $name): bool
    {
        return $this->inner->exists($name);
    }

    public function read(string $name): ?array
    {
        $this->readCounts[$name] = ($this->readCounts[$name] ?? 0) + 1;

        return $this->inner->read($name);
    }

    public function write(string $name, array $data): void
    {
        $this->inner->write($name, $data);
    }

    public function delete(string $name): void
    {
        $this->inner->delete($name);
    }

    public function listAll(string $prefix = ''): array
    {
        return $this->inner->listAll($prefix);
    }

    public function readAll(string $prefix = ''): array
    {
        return $this->inner->readAll($prefix);
    }
}
