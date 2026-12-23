<?php

namespace App\Domain\Ai\Internal\Transport;

use RuntimeException;
use Throwable;

/**
 * Poskytovatel request odmítl (HTTP mimo 2xx i po opakování; nese stav a zprávu z těla chyby
 * `error.message`, kterou mají oba podporované formáty), nebo neodpověděl streamem.
 *
 * `$outage` říká, že jde o výpadek (#83): poskytovatel nebo síť teď neodpovídá a stejné volání později projít může
 * (spojení, timeout, stav, který se i opakuje). Odmítnutý request (klíč, tvar, neznámý model) výpadek není.
 */
final class TransportFailed extends RuntimeException
{
    public function __construct(string $message, public readonly bool $outage = false, ?Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }

    public static function timeout(): self
    {
        return new self('Celkový timeout volání modelu vypršel.', outage: true);
    }

    public static function readTimeout(): self
    {
        return new self('Stream modelu překročil timeout čtení.', outage: true);
    }

    /** Spojení se nenavázalo, nebo spadlo uprostřed těla, a pokusy došly; zpráva příčiny zůstává. */
    public static function disconnected(Throwable $cause): self
    {
        return new self($cause->getMessage(), outage: true, previous: $cause);
    }

    public static function nonBlockingUnavailable(): self
    {
        return new self('Síťový stream nelze nastavit jako neblokující.');
    }

    public static function rejected(int $status, string $body, bool $outage = false): self
    {
        $error = json_decode($body, true);
        $message = is_array($error) && is_array($error['error'] ?? null) ? $error['error']['message'] ?? null : null;

        return new self(sprintf('HTTP %d: %s', $status, is_string($message) ? $message : mb_substr($body, 0, 200)), $outage);
    }

    /**
     * Poskytovatel odpověděl úspěšně, ale ne streamem.
     */
    public static function notStream(string $contentType): self
    {
        return new self(sprintf('odpověď není stream (Content-Type `%s`, čekán `text/event-stream`).', $contentType === '' ? 'chybí' : $contentType));
    }
}
