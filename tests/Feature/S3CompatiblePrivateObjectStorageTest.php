<?php

namespace Tests\Feature;

use App\Services\Storage\S3CompatiblePrivateObjectStorage;
use Aws\Result;
use Aws\S3\S3ClientInterface;
use Mockery;
use Tests\TestCase;

class S3CompatiblePrivateObjectStorageTest extends TestCase
{
    public function test_private_s3_upload_never_sends_object_acl(): void
    {
        $client = Mockery::mock(S3ClientInterface::class);
        $client->shouldReceive('putObject')
            ->once()
            ->with(Mockery::on(function (array $arguments): bool {
                $this->assertSame('raven23-private-test', $arguments['Bucket'] ?? null);
                $this->assertSame('users/42/media/private.txt', $arguments['Key'] ?? null);
                $this->assertArrayNotHasKey('ACL', $arguments);
                $this->assertSame(13, $arguments['ContentLength'] ?? null);
                $this->assertIsResource($arguments['Body'] ?? null);

                return true;
            }))
            ->andReturn(new Result([]));

        $storage = new S3CompatiblePrivateObjectStorage($client, 'raven23-private-test');
        $stream = fopen('php://temp', 'w+b');

        try {
            fwrite($stream, 'private-bytes');
            rewind($stream);
            $storage->putStream('users/42/media/private.txt', $stream, 13);
        } finally {
            fclose($stream);
        }
    }
}
