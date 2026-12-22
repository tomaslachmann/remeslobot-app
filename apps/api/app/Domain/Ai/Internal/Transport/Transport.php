<?php

namespace App\Domain\Ai\Internal\Transport;

use App\Domain\Ai\Internal\Provider\ProviderRequest;

/**
 * Jak se request dostane k poskytovateli: adresa, autentizace, HTTP, opakování a rámování
 * streamu (SSE). Tvar API nezná; ten skládá a čte překladač. Proto opakování po konci těla jen
 * nabízí ({@see RetryOffer}): jestli je odpověď celá, pozná až ten, kdo stream čte.
 */
interface Transport
{
    /**
     * Pošle request a vrátí události streamu, jak přicházejí. Request se odešle až s první
     * událostí, kterou volající čte. Po přijaté {@see RetryOffer} následují události nového pokusu,
     * bez přijetí stream skončí.
     *
     * @return iterable<int, SseEvent|RetryOffer>
     *
     * @throws TransportFailed když poskytovatel request odmítne
     */
    public function stream(ProviderRequest $request): iterable;
}
