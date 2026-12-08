<?php

namespace App\Services\Storage;

use App\Contracts\Storage\PrivateObjectStorage;
use Aws\Exception\AwsException;
use Aws\S3\S3ClientInterface;
use DateTimeInterface;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * S3-compatible private object adapter.
 *
 * It deliberately never sends object ACLs or queries object ACLs. Privacy is
 * enforced by the storage account/bucket policy and by the Backend's
 * owner-scoped API, not by provider-specific per-object ACL support.
 */
final class S3CompatiblePrivateObjectStorage implements PrivateObjectStorage
{
    private readonly string $root;

    public function __construct(
        private readonly S3ClientInterface $client,
        private readonly string $bucket,
        string $root = '',
    ) {
        if (trim($this->bucket) === '') {
            throw new InvalidArgumentException('A private object-storage bucket is required.');
        }

        $this->root = trim($root, '/');
    }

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

        $arguments = [
            'Bucket' => $this->bucket,
            'Key' => $this->storedKey($key),
            'Body' => $stream,
        ];

        if ($sizeBytes !== null) {
            if ($sizeBytes < 0) {
                throw new InvalidArgumentException('The object size cannot be negative.');
            }

            $arguments['ContentLength'] = $sizeBytes;
        }

        try {
            // Intentionally omit ACL. S3-compatible private buckets must use
            // bucket/account policy instead of per-object ACL operations.
            $this->client->putObject($arguments);
        } catch (Throwable $exception) {
            throw new RuntimeException('The private object could not be stored.', 0, $exception);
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

        try {
            $result = $this->client->getObject([
                'Bucket' => $this->bucket,
                'Key' => $this->storedKey($key),
            ]);

            $body = $result['Body'] ?? null;
            $stream = is_object($body) && method_exists($body, 'detach')
                ? $body->detach()
                : $body;

            if (! is_resource($stream)) {
                throw new RuntimeException('The private object stream is unavailable.');
            }

            return $stream;
        } catch (AwsException $exception) {
            if ($this->isNotFound($exception)) {
                return null;
            }

            throw new RuntimeException('The private object could not be read.', 0, $exception);
        } catch (Throwable $exception) {
            throw new RuntimeException('The private object could not be read.', 0, $exception);
        }
    }

    public function exists(string $key): bool
    {
        $this->assertValidKey($key);

        try {
            return $this->client->doesObjectExistV2(
                $this->bucket,
                $this->storedKey($key),
            );
        } catch (Throwable $exception) {
            throw new RuntimeException('The private object existence check failed.', 0, $exception);
        }
    }

    public function delete(string $key): void
    {
        $this->assertValidKey($key);

        try {
            $this->client->deleteObject([
                'Bucket' => $this->bucket,
                'Key' => $this->storedKey($key),
            ]);
        } catch (Throwable $exception) {
            throw new RuntimeException('The private object could not be deleted.', 0, $exception);
        }
    }

    /**
     * @return iterable<array{key: string, last_modified: int}>
     */
    public function listObjects(string $prefix): iterable
    {
        $this->assertValidKey($prefix);
        $storedPrefix = $this->storedKey(rtrim($prefix, '/')).'/';

        try {
            $pages = $this->client->getPaginator('ListObjectsV2', [
                'Bucket' => $this->bucket,
                'Prefix' => $storedPrefix,
            ]);

            foreach ($pages as $page) {
                foreach (($page['Contents'] ?? []) as $object) {
                    $storedKey = $object['Key'] ?? null;

                    if (! is_string($storedKey) || ! str_starts_with($storedKey, $this->rootPrefix())) {
                        continue;
                    }

                    $key = substr($storedKey, strlen($this->rootPrefix()));
                    $this->assertValidKey($key);

                    $modified = $object['LastModified'] ?? null;
                    $timestamp = $modified instanceof DateTimeInterface
                        ? $modified->getTimestamp()
                        : (is_object($modified) && method_exists($modified, 'getTimestamp')
                            ? (int) $modified->getTimestamp()
                            : 0);

                    yield [
                        'key' => $key,
                        'last_modified' => $timestamp,
                    ];
                }
            }
        } catch (Throwable $exception) {
            throw new RuntimeException('The private object inventory could not be listed.', 0, $exception);
        }
    }

    private function storedKey(string $key): string
    {
        return $this->root === '' ? $key : $this->root.'/'.$key;
    }

    private function rootPrefix(): string
    {
        return $this->root === '' ? '' : $this->root.'/';
    }

    private function isNotFound(AwsException $exception): bool
    {
        $status = $exception->getStatusCode();
        $code = $exception->getAwsErrorCode();

        return $status === 404 || in_array($code, ['NoSuchKey', 'NotFound'], true);
    }

    private function assertValidKey(string $key): void
    {
        $segments = explode('/', $key);

        if (
            $key === ''
            || str_starts_with($key, '/')
            || str_ends_with($key, '/')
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
