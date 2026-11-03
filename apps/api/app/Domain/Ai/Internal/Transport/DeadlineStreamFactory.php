<?php

namespace App\Domain\Ai\Internal\Transport;

use GuzzleHttp\Psr7\HttpFactory;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;

/** Zpřístupní termín i čtení síťového socketu pod HTTP dekodéry. */
final readonly class DeadlineStreamFactory implements StreamFactoryInterface
{
    public function __construct(private Deadline $deadline, private float $readTimeout) {}

    public function createStream(string $content = ''): StreamInterface
    {
        return (new HttpFactory)->createStream($content);
    }

    public function createStreamFromFile(string $filename, string $mode = 'r'): StreamInterface
    {
        return (new HttpFactory)->createStreamFromFile($filename, $mode);
    }

    public function createStreamFromResource($resource): StreamInterface
    {
        if (! stream_set_blocking($resource, false)) {
            throw new \RuntimeException('Síťový stream nelze nastavit jako neblokující.');
        }

        return new DeadlineStream((new HttpFactory)->createStreamFromResource($resource), $this->deadline, $this->readTimeout);
    }
}
