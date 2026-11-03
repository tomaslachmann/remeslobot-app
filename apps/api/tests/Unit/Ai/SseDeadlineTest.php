<?php

use App\Domain\Ai\Internal\Transport\Deadline;
use App\Domain\Ai\Internal\Transport\DeadlineStreamFactory;
use App\Domain\Ai\Internal\Transport\SseReader;
use App\Domain\Ai\Internal\Transport\TransportFailed;
use GuzzleHttp\Psr7\PumpStream;

it('ukončí průběžný stream po celkovém termínu, i když nepřestává posílat data', function () {
    $reads = 0;
    $body = new PumpStream(function () use (&$reads) {
        usleep(60_000);
        $reads++;

        return str_pad("event: ping\ndata: {}\n\n", 8192, "\n");
    });
    $started = hrtime(true);
    $events = 0;
    try {
        foreach (SseReader::read($body, new Deadline(0.50)) as $event) {
            $events++;
        }
        test()->fail('Stream se měl zastavit.');
    } catch (TransportFailed $e) {
        expect($e->getMessage())->toContain('Celkový timeout')
            ->and($events)->toBeGreaterThan(0)
            ->and($reads)->toBeGreaterThan(1)
            ->and((hrtime(true) - $started) / 1e9)->toBeGreaterThanOrEqual(0.5)->toBeLessThan(3.5);
    }
});

it('ukončí čtení i když socket přestane posílat data před vypršením limitu ticha', function () {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    expect($pair)->not->toBeFalse();
    [$reader, $writer] = $pair;
    $started = hrtime(true);
    $deadline = new Deadline(0.50);
    $stream = (new DeadlineStreamFactory($deadline, 10))->createStreamFromResource($reader);
    try {
        expect(fn () => iterator_to_array(SseReader::read($stream, $deadline)))
            ->toThrow(TransportFailed::class, 'Celkový timeout');
        expect((hrtime(true) - $started) / 1e9)->toBeGreaterThanOrEqual(0.5)->toBeLessThan(3.5);
    } finally {
        $stream->close();
        fclose($writer);
    }
});

it('dál dodržuje kratší timeout ticha ve streamu', function () {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    expect($pair)->not->toBeFalse();
    [$reader, $writer] = $pair;
    $deadline = new Deadline(2);
    $stream = (new DeadlineStreamFactory($deadline, 0.1))->createStreamFromResource($reader);
    try {
        expect(fn () => iterator_to_array(SseReader::read($stream, $deadline)))
            ->toThrow(TransportFailed::class, 'timeout čtení');
    } finally {
        $stream->close();
        fclose($writer);
    }
});
