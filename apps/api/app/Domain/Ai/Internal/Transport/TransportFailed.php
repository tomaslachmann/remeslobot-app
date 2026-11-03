<?php

namespace App\Domain\Ai\Internal\Transport;

use RuntimeException;

/**
 * Poskytovatel request odmítl (HTTP mimo 2xx i po opakování; nese stav a zprávu z těla chyby
 * `error.message`, kterou mají oba podporované formáty), nebo neodpověděl streamem.
 */
final class TransportFailed extends RuntimeException
{
    public static function timeout(): self
    {
        return new self('Celkový timeout volání modelu vypršel.');
    }

    public static function readTimeout(): self
    {
        return new self('Stream modelu překročil timeout čtení.');
    }

    public static function nonBlockingUnavailable(): self
    {
        return new self('Síťový stream nelze nastavit jako neblokující.');
    }

    public static function rejected(int $status, string $body): self
    {
        $error = json_decode($body, true);
        $message = is_array($error) && is_array($error['error'] ?? null) ? $error['error']['message'] ?? null : null;

        return new self(sprintf('HTTP %d: %s', $status, is_string($message) ? $message : mb_substr($body, 0, 200)));
    }

    /**
     * Poskytovatel odpověděl úspěšně, ale ne streamem.
     */
    public static function notStream(string $contentType): self
    {
        return new self(sprintf('odpověď není stream (Content-Type `%s`, čekán `text/event-stream`).', $contentType === '' ? 'chybí' : $contentType));
    }
}
