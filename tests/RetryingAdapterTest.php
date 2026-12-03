<?php

namespace Kraenkvisuell\StatamicBunnyAssets\Tests;

use Illuminate\Support\Facades\Storage;
use Kraenkvisuell\StatamicBunnyAssets\Filesystem\RetryingAdapter;
use League\Flysystem\Config;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToWriteFile;

class RetryingAdapterTest extends TestCase
{
    public function test_a_failed_read_is_retried(): void
    {
        $flaky = new class extends InMemoryFilesystemAdapter
        {
            public int $failures = 2;

            public function read(string $path): string
            {
                if ($this->failures-- > 0) {
                    throw UnableToReadFile::fromLocation($path, 'replica out of step');
                }

                return parent::read($path);
            }
        };
        $flaky->write('a.txt', 'hello', new Config);

        $this->assertSame('hello', (new RetryingAdapter($flaky, retries: 3, delay: 1))->read('a.txt'));
        $this->assertSame(-1, $flaky->failures);
    }

    public function test_reads_give_up_after_the_last_retry(): void
    {
        $this->expectException(UnableToReadFile::class);

        (new RetryingAdapter(new InMemoryFilesystemAdapter, retries: 2, delay: 1))->read('missing.txt');
    }

    public function test_a_failed_write_is_retried(): void
    {
        $flaky = $this->flakyWrites(failures: 2);

        (new RetryingAdapter($flaky, retries: 3, delay: 1))->write('a.txt', 'hello', new Config);

        $this->assertSame('hello', $flaky->read('a.txt'));
        $this->assertSame(3, $flaky->attempts);
    }

    public function test_writes_give_up_after_the_last_retry(): void
    {
        $flaky = $this->flakyWrites(failures: 5);

        try {
            (new RetryingAdapter($flaky, retries: 2, delay: 1))->write('a.txt', 'hello', new Config);
            $this->fail('The write should have failed.');
        } catch (UnableToWriteFile) {
            $this->assertSame(3, $flaky->attempts);
        }
    }

    public function test_a_failed_stream_write_starts_the_stream_again(): void
    {
        $flaky = $this->flakyWrites(failures: 1);
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, 'hello');
        rewind($stream);

        (new RetryingAdapter($flaky, retries: 3, delay: 1))->writeStream('a.txt', $stream, new Config);

        $this->assertSame('hello', $flaky->read('a.txt'));
        $this->assertSame(2, $flaky->attempts);
    }

    public function test_a_stream_that_cant_be_rewound_is_not_retried(): void
    {
        $flaky = $this->flakyWrites(failures: 1);
        $stream = popen('echo hello', 'r');

        try {
            (new RetryingAdapter($flaky, retries: 3, delay: 1))->writeStream('a.txt', $stream, new Config);
            $this->fail('The write should have failed.');
        } catch (UnableToWriteFile) {
            $this->assertSame(1, $flaky->attempts);
        } finally {
            pclose($stream);
        }
    }

    // Bunny's S3 API now and then answers a PUT with `404 NoSuchBucket`; the first $failures writes fail like that
    protected function flakyWrites(int $failures): InMemoryFilesystemAdapter
    {
        return new class($failures) extends InMemoryFilesystemAdapter
        {
            public int $attempts = 0;

            public function __construct(public int $failures)
            {
                parent::__construct();
            }

            public function write(string $path, string $contents, Config $config): void
            {
                $this->attempts++;

                if ($this->failures-- > 0) {
                    throw UnableToWriteFile::atLocation($path, 'NoSuchBucket');
                }

                parent::write($path, $contents, $config);
            }

            public function writeStream(string $path, $contents, Config $config): void
            {
                $this->attempts++;

                if ($this->failures-- > 0) {
                    stream_get_contents($contents); // the failed upload read the stream
                    throw UnableToWriteFile::atLocation($path, 'NoSuchBucket');
                }

                parent::write($path, stream_get_contents($contents), $config);
            }
        };
    }

    public function test_bunny_disks_are_s3_disks_with_retries(): void
    {
        config(['filesystems.disks.cdn' => [
            'driver' => 'bunny',
            'key' => 'key',
            'secret' => 'secret',
            'region' => 'de',
            'bucket' => 'zone',
            'endpoint' => 'https://storage.example.com',
            'url' => 'https://cdn.example.com',
        ]]);

        $disk = Storage::disk('cdn');

        $this->assertSame('https://cdn.example.com/a.jpg', $disk->url('a.jpg'));
        $this->assertInstanceOf(RetryingAdapter::class, (fn () => $this->adapter)->call($disk->getDriver()));
    }
}
