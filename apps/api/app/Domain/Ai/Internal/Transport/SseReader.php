<?php

namespace App\Domain\Ai\Internal\Transport;

use App\Domain\Ai\Internal\JsonObject;
use Generator;
use Psr\Http\Message\StreamInterface;

/**
 * Čte Server-Sent Events z těla HTTP odpovědi po kouscích, jak přicházejí. Komentáře
 * a neznámá pole přeskočí; událost bez dat nevydá. Událost, kterou konec těla uťal uprostřed dat,
 * zahodí: stream pak skončí jako useknutý, ne chybou neplatného JSON.
 */
final class SseReader
{
    private const int CHUNK = 8192;

    /**
     * @return Generator<int, SseEvent>
     */
    public static function read(StreamInterface $body, ?Deadline $deadline = null): Generator
    {
        $buffer = '';
        $event = null;
        $data = [];
        $eof = false;

        while (! $eof) {
            $deadline?->remaining();
            $chunk = $body->read(self::CHUNK);
            $deadline?->remaining();
            $eof = $body->eof();
            // Na konci streamu se dočte i poslední řádek a událost bez prázdného řádku za ní.
            $buffer .= $eof ? $chunk."\n\n" : $chunk;

            while (($end = strpos($buffer, "\n")) !== false) {
                $deadline?->remaining();
                $line = rtrim(substr($buffer, 0, $end), "\r");
                $buffer = substr($buffer, $end + 1);

                if ($line === '') {
                    // Prázdný řádek doplněný na konci těla: ukončí jen událost, jejíž data došla celá.
                    $cut = $eof && $buffer === '' && ! JsonObject::isComplete(implode("\n", $data));
                    if ($data !== [] && ! $cut) {
                        yield new SseEvent($event ?? 'message', implode("\n", $data));
                    }
                    [$event, $data] = [null, []];
                } elseif (! str_starts_with($line, ':')) {
                    [$field, $value] = array_pad(explode(':', $line, 2), 2, '');
                    $value = str_starts_with($value, ' ') ? substr($value, 1) : $value;

                    if ($field === 'event') {
                        $event = $value;
                    } elseif ($field === 'data') {
                        $data[] = $value;
                    }
                }
            }
        }
    }
}
