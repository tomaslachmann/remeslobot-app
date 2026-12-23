<?php

namespace App\Domain\Ai\Internal\Transport\Http;

use App\Domain\Ai\Internal\Provider\ProviderRequest;
use App\Domain\Ai\Internal\Transport\Deadline;
use App\Domain\Ai\Internal\Transport\DeadlineStreamFactory;
use App\Domain\Ai\Internal\Transport\RetryOffer;
use App\Domain\Ai\Internal\Transport\SseEvent;
use App\Domain\Ai\Internal\Transport\SseReader;
use App\Domain\Ai\Internal\Transport\Transport;
use App\Domain\Ai\Internal\Transport\TransportFailed;
use App\Support\Logging\SafeLog;
use Generator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Psr\Http\Message\StreamInterface;
use Throwable;

/**
 * HTTP transport streamu s vyměnitelným ověřením. HTTP jde přes Laravel
 * klienta, takže na něj platí `Http::fake` a `preventStrayRequests`.
 *
 * Opakování má jeden počet pokusů a jeden časový rozpočet pro celé volání. Odmítnutý request se
 * opakuje sám (408, 409, 429, 5xx a výpadek spojení), s rostoucí pauzou nebo podle `retry-after`.
 * Rozběhnutý stream, jehož tělo skončilo, se opakuje, jen když ten, kdo ho čte, nabídku přijme ({@see RetryOffer});
 * timeout se neopakuje nikdy.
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
     * @return Generator<int, SseEvent|RetryOffer>
     */
    public function stream(ProviderRequest $request): Generator
    {
        // Jeden rozpočet zahrnuje i připojení, čekání před opakováním a všechny pokusy.
        $deadline = new Deadline($this->timeout);
        $retries = 0;

        while (true) {
            $body = $this->open($request, $deadline, $retries);
            $cause = null;

            try {
                yield from SseReader::read($body, $deadline);
            } catch (TransportFailed $e) {
                throw $e;
            } catch (Throwable $e) {
                // Spojení se přerušilo uprostřed těla; bez přijatého opakování je to chyba volání.
                $cause = $e;
            }

            $offer = new RetryOffer($cause, $retries < $this->maxRetries);
            yield $offer;

            if (! $offer->accepted()) {
                if ($cause !== null) {
                    throw TransportFailed::disconnected($cause);
                }

                return;
            }

            $retries++;
            SafeLog::warning('Přerušený stream modelu se opakuje.', ['retry' => $retries, 'cause' => $cause?->getMessage() ?? 'tělo skončilo bez chyby']);
            Sleep::usleep($this->pause($retries, $cause, $deadline) * 1000);
        }
    }

    /**
     * Pošle request a vrátí tělo streamu. Odmítnutý request opakuje, dokud zbývají pokusy.
     *
     * @param  int  $retries  opakování spotřebovaná v tomto volání, včetně přerušených streamů
     */
    private function open(ProviderRequest $request, Deadline $deadline, int &$retries): StreamInterface
    {
        $used = $retries;
        try {
            $response = retry($this->maxRetries - $used + 1, function (int $attempt) use ($request, $deadline, $used, &$retries) {
                $retries = $used + $attempt - 1;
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
                if ($failure !== null && $retries < $this->maxRetries && self::retryable($failure)) {
                    $response->throw();
                }

                return $response;
            }, fn (int $attempt, Throwable $error) => $this->pause($used + $attempt, $error, $deadline), self::retryable(...));
        } catch (Throwable $e) {
            // Pokud doběhl termín při spojování, vrať jednotnou chybu celkového timeoutu.
            $deadline->remaining();
            throw $e instanceof ConnectionException ? TransportFailed::disconnected($e) : $e;
        }

        if (! $response->successful()) {
            throw TransportFailed::rejected($response->status(), $response->body(), self::retryableStatus($response->status()));
        }

        // Bez streamu (např. JSON z proxy nebo jiného endpointu) by čtení SSE skončilo bez důvodu zastavení.
        if (! str_starts_with(strtolower($response->header('Content-Type')), 'text/event-stream')) {
            throw TransportFailed::notStream($response->header('Content-Type'));
        }

        return $response->toPsrResponse()->getBody();
    }

    /**
     * Pauza před opakováním v milisekundách; nikdy delší než zbytek časového rozpočtu.
     */
    private function pause(int $retry, ?Throwable $error, Deadline $deadline): int
    {
        return min(self::delay($retry, $error), (int) ceil($deadline->remaining() * 1000));
    }

    private static function retryable(Throwable $e): bool
    {
        if ($e instanceof ConnectionException) {
            return true;
        }

        return self::retryableStatus($e instanceof RequestException ? $e->response->status() : 0);
    }

    /** Stav, po kterém stejný request později projít může; po vyčerpání pokusů je to výpadek ({@see TransportFailed::$outage}). */
    private static function retryableStatus(int $status): bool
    {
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
