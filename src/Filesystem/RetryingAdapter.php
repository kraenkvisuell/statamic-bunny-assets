<?php

namespace Kraenkvisuell\StatamicBunnyAssets\Filesystem;

use League\Flysystem\Config;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\FilesystemException;

/**
 * Retries failed operations of a disk (Bunny Storage). Its replicas are sometimes out of step, so a
 * file that was just written – or has been there for years – answers 404 or an error for a few
 * seconds, and its S3 API now and then rejects a PUT with `404 NoSuchBucket` although the zone
 * exists. Without retries one such answer aborts a Glide render or a re-sync, fails a CP upload or
 * loses an asset's meta (a generated alt text). Writes are retried too: on S3 every one of them
 * (PUT, copy, delete) can be repeated without harm. Only failures are retried, so a working disk
 * costs nothing.
 */
class RetryingAdapter implements FilesystemAdapter
{
    /** @param int $delay milliseconds before the first retry, doubled for every further one */
    public function __construct(
        protected FilesystemAdapter $adapter,
        protected int $retries = 3,
        protected int $delay = 500,
    ) {}

    /**
     * @template T
     *
     * @param  callable(): T  $operation
     * @param  (callable(): bool)|null  $canRetry  asked after a failure; false gives up at once
     * @return T
     */
    protected function retry(callable $operation, ?callable $canRetry = null): mixed
    {
        for ($attempt = 0; ; $attempt++) {
            try {
                return $operation();
            } catch (FilesystemException $e) {
                if ($attempt >= $this->retries || ($canRetry && ! $canRetry())) {
                    throw $e;
                }

                usleep($this->delay * (2 ** $attempt) * 1000);
            }
        }
    }

    public function fileExists(string $path): bool
    {
        return $this->retry(fn () => $this->adapter->fileExists($path));
    }

    public function directoryExists(string $path): bool
    {
        return $this->retry(fn () => $this->adapter->directoryExists($path));
    }

    public function read(string $path): string
    {
        return $this->retry(fn () => $this->adapter->read($path));
    }

    public function readStream(string $path)
    {
        return $this->retry(fn () => $this->adapter->readStream($path));
    }

    public function visibility(string $path): FileAttributes
    {
        return $this->retry(fn () => $this->adapter->visibility($path));
    }

    public function mimeType(string $path): FileAttributes
    {
        return $this->retry(fn () => $this->adapter->mimeType($path));
    }

    public function lastModified(string $path): FileAttributes
    {
        return $this->retry(fn () => $this->adapter->lastModified($path));
    }

    public function fileSize(string $path): FileAttributes
    {
        return $this->retry(fn () => $this->adapter->fileSize($path));
    }

    public function listContents(string $path, bool $deep): iterable
    {
        return $this->adapter->listContents($path, $deep);
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $this->retry(fn () => $this->adapter->write($path, $contents, $config));
    }

    // A failed attempt may have consumed part of the stream: rewind it, and give up when that's impossible.
    public function writeStream(string $path, $contents, Config $config): void
    {
        $this->retry(
            fn () => $this->adapter->writeStream($path, $contents, $config),
            fn () => stream_get_meta_data($contents)['seekable'] && rewind($contents),
        );
    }

    public function delete(string $path): void
    {
        $this->retry(fn () => $this->adapter->delete($path));
    }

    public function deleteDirectory(string $path): void
    {
        $this->retry(fn () => $this->adapter->deleteDirectory($path));
    }

    public function createDirectory(string $path, Config $config): void
    {
        $this->retry(fn () => $this->adapter->createDirectory($path, $config));
    }

    public function setVisibility(string $path, string $visibility): void
    {
        $this->retry(fn () => $this->adapter->setVisibility($path, $visibility));
    }

    public function move(string $source, string $destination, Config $config): void
    {
        $this->retry(fn () => $this->adapter->move($source, $destination, $config));
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        $this->retry(fn () => $this->adapter->copy($source, $destination, $config));
    }
}
