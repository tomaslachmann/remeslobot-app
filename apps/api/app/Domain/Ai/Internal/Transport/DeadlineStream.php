<?php

namespace App\Domain\Ai\Internal\Transport;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use Psr\Http\Message\StreamInterface;

/** Neblokující síťové čtení respektuje termín i limit ticha mezi kusy. */
final class DeadlineStream implements StreamInterface
{
    use StreamDecoratorTrait;

    private StreamInterface $stream;

    public function __construct(StreamInterface $stream, private readonly Deadline $deadline, private readonly float $idleTimeout)
    {
        $this->stream = $stream;
    }

    public function read(int $length): string
    {
        $started = hrtime(true) / 1e9;
        while (true) {
            $remaining = $this->deadline->remaining();
            $data = $this->stream->read($length);
            $this->deadline->remaining();
            if ($data !== '' || $this->stream->eof()) {
                return $data;
            }
            $idleRemaining = $this->idleTimeout - (hrtime(true) / 1e9 - $started);
            if ($this->idleTimeout > 0 && $idleRemaining <= 0) {
                throw TransportFailed::readTimeout();
            }
            // TLS může mít již dešifrovaná data v interním bufferu; stream_select by je nemusel vidět.
            $wait = min($remaining, 0.05, $this->idleTimeout > 0 ? $idleRemaining : $remaining);
            usleep(max(1, (int) ceil($wait * 1_000_000)));
        }
    }
}
