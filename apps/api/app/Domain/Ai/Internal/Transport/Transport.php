<?php

namespace App\Domain\Ai\Internal\Transport;

use App\Domain\Ai\Internal\Provider\ProviderRequest;

/**
 * Jak se request dostane k poskytovateli: adresa, autentizace, HTTP, opakování a rámování
 * streamu (SSE). Tvar API nezná; ten skládá a čte překladač.
 */
interface Transport
{
    /**
     * Pošle request a vrátí události streamu, jak přicházejí. Request se odešle až s první
     * událostí, kterou volající čte.
     *
     * @return iterable<int, SseEvent>
     *
     * @throws TransportFailed když poskytovatel request odmítne
     */
    public function stream(ProviderRequest $request): iterable;
}
