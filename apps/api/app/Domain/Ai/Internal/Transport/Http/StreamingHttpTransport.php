<?php

namespace App\Domain\Ai\Internal\Transport\Http;

use App\Domain\Ai\Internal\Provider\ProviderRequest;
use App\Domain\Ai\Internal\Transport\Deadline;
use App\Domain\Ai\Internal\Transport\DeadlineStreamFactory;
use App\Domain\Ai\Internal\Transport\SseEvent;
use App\Domain\Ai\Internal\Transport\SseReader;
use App\Domain\Ai\Internal\Transport\Transport;
use App\Domain\Ai\Internal\Transport\TransportFailed;
use Generator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * HTTP transport streamu s vyměnitelným ověřením. HTTP jde přes Laravel
 * klienta, takže na něj platí `Http::fake` a `preventStrayRequests`.
 *
 * Odmítnutý request se opakuje jen před začátkem streamu (408, 409, 429, 5xx a výpadek spojení),
 * s rostoucí pauzou nebo podle `retry-after`; rozběhnutý stream se neopakuje.
 */
final readonly class StreamingHttpTransport implements Transport
{
    /** Nejdelší pauza před opakováním, v milisekundách. */
    private const int MAX_DELAY_MS = 8_000;

    /**
     * @param  string  $baseUrl  adresa endpointu formátu (např. `https://api.anthropic.com`)
     * @param  int  $timeout  sekundy na celé volání včetně opakování a streamu
     * @param  int  $connectTimeout  sekundy na navázání spojení
     * @param  int  $readTimeout  nejdelší ticho ve streamu, v sekundách
     */
    public function __construct(
        private string $baseUrl,
        private Authentication $authentication,
        private int $timeout,
        private int $connectTimeout,
        private int $readTimeout,
        private int $maxRetries,
    ) {}

    /**
     * @return Generator<int, SseEvent>
     */
    public function stream(ProviderRequest $request): Generator
    {
        // Jeden rozpočet zahrnuje i připojení, čekání před opakováním a všechny pokusy.
        $deadline = new Deadline($this->timeout);
        try {
            $response = retry($this->maxRetries + 1, function (int $attempt) use ($request, $deadline) {
                $remaining = $deadline->remaining();
                $response = Http::baseUrl($this->baseUrl)
                    ->withHeaders($this->authentication->headers())
                    ->accept('text/event-stream')
                    ->withHeaders($request->headers)
                    ->withBody($request->body, 'application/json')
                    ->timeout($remaining)
                    ->connectTimeout(min($this->connectTimeout, $remaining))
                    ->withOptions(['stream' => true, 'read_timeout' => $this->readTimeout,
                        'stream_factory' => new DeadlineStreamFactory($deadline, $this->readTimeout)])
                    ->post($request->path);
                $deadline->remaining();
                $failure = $response->toException();
                if ($failure !== null && $attempt <= $this->maxRetries && self::retryable($failure)) {
                    $response->throw();
                }

                return $response;
            }, fn (int $attempt, Throwable $error) => min(self::delay($attempt, $error), (int) ceil($deadline->remaining() * 1000)), self::retryable(...));
        } catch (Throwable $e) {
            // Pokud doběhl termín při spojování, vrať jednotnou chybu celkového timeoutu.
            $deadline->remaining();
            throw $e;
        }

        if (! $response->successful()) {
            throw TransportFailed::rejected($response->status(), $response->body());
        }

        // Bez streamu (např. JSON z proxy nebo jiného endpointu) by čtení SSE skončilo bez důvodu zastavení.
        if (! str_starts_with(strtolower($response->header('Content-Type')), 'text/event-stream')) {
            throw TransportFailed::notStream($response->header('Content-Type'));
        }

        yield from SseReader::read($response->toPsrResponse()->getBody(), $deadline);
    }

    private static function retryable(Throwable $e): bool
    {
        if ($e instanceof ConnectionException) {
            return true;
        }

        $status = $e instanceof RequestException ? $e->response->status() : 0;

        return in_array($status, [408, 409, 429], true) || $status >= 500;
    }

    private static function delay(int $attempt, mixed $e): int
    {
        $retryAfter = $e instanceof RequestException ? $e->response->header('retry-after') : '';

        if (is_numeric($retryAfter) && $retryAfter > 0) {
            return (int) min((float) $retryAfter * 1000, self::MAX_DELAY_MS);
        }

        return (int) min(500 * 2 ** ($attempt - 1), self::MAX_DELAY_MS);
    }
}
