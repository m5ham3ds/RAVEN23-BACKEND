<?php

namespace App\Services\Storage;

use App\Contracts\Storage\PrivateObjectStorage;
use Illuminate\Filesystem\FilesystemAdapter;
use InvalidArgumentException;
use RuntimeException;

final class FilesystemPrivateObjectStorage implements PrivateObjectStorage
{
    public function __construct(private readonly FilesystemAdapter $filesystem) {}

    public function put(string $key, string $contents): void
    {
        $stream = fopen('php://temp', 'w+b');

        if (! is_resource($stream)) {
            throw new RuntimeException('A temporary stream could not be opened.');
        }

        try {
            $written = fwrite($stream, $contents);
            if ($written !== strlen($contents)) {
                throw new RuntimeException('The private object could not be staged for upload.');
            }

            rewind($stream);
            $this->putStream($key, $stream, strlen($contents));
        } finally {
            fclose($stream);
        }
    }

    public function putStream(string $key, $stream, ?int $sizeBytes = null): void
    {
        $this->assertValidKey($key);

        if (! is_resource($stream)) {
            throw new InvalidArgumentException('A readable object stream is required.');
        }

        if ($sizeBytes !== null && $sizeBytes < 0) {
            throw new InvalidArgumentException('The object size cannot be negative.');
        }

        if (! $this->filesystem->writeStream($key, $stream, ['visibility' => 'private'])) {
            throw new RuntimeException('The private object could not be stored.');
        }
    }

    public function get(string $key): ?string
    {
        $stream = $this->getStream($key);

        if ($stream === null) {
            return null;
        }

        try {
            $contents = stream_get_contents($stream);

            if (! is_string($contents)) {
                throw new RuntimeException('The private object could not be read.');
            }

            return $contents;
        } finally {
            fclose($stream);
        }
    }

    public function getStream(string $key): mixed
    {
        $this->assertValidKey($key);

        if (! $this->filesystem->exists($key)) {
            return null;
        }

        $stream = $this->filesystem->readStream($key);

        if (! is_resource($stream)) {
            throw new RuntimeException('The private object stream could not be opened.');
        }

        return $stream;
    }

    public function exists(string $key): bool
    {
        $this->assertValidKey($key);

        return $this->filesystem->exists($key);
    }

    public function delete(string $key): void
    {
        $this->assertValidKey($key);

        if ($this->filesystem->exists($key) && ! $this->filesystem->delete($key)) {
            throw new RuntimeException('The private object could not be deleted.');
        }
    }

    /**
     * Stream object metadata under a prefix without buffering the full store.
     *
     * @return iterable<array{key: string, last_modified: int}>
     */
    public function listObjects(string $prefix): iterable
    {
        $prefix = rtrim($prefix, '/');
        $this->assertValidKey($prefix);

        foreach ($this->filesystem->getDriver()->listContents($prefix, true) as $attributes) {
            if (! $attributes->isFile()) {
                continue;
            }

            $key = $attributes->path();
            $this->assertValidKey($key);

            yield [
                'key' => $key,
                'last_modified' => (int) ($attributes->lastModified() ?? 0),
            ];
        }
    }

    private function assertValidKey(string $key): void
    {
        $segments = explode('/', $key);

        if (
            $key === ''
            || str_contains($key, '\\')
            || preg_match('/[^A-Za-z0-9._\/-]/', $key) === 1
            || in_array('', $segments, true)
            || in_array('.', $segments, true)
            || in_array('..', $segments, true)
        ) {
            throw new InvalidArgumentException('The private object key is invalid.');
        }
    }
}
