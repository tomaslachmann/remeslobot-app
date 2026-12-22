<?php

namespace App\Domain\Ai\Internal\Transport;

use Throwable;

/**
 * Tělo odpovědi jednoho pokusu skončilo: přerušeným spojením, nebo koncem bez chyby. Jestli je odpověď celá, ví
 * jen ten, kdo stream čte. Request se pošle znovu, jen když nabídku přijme ({@see accept()}) a čte dál; události
 * pak patří novému pokusu od začátku. Kdo nabídku nechá být a čte dál, další request nezaplatí: stream skončí,
 * po přerušení chybou `$cause`.
 */
final class RetryOffer
{
    private bool $accepted = false;

    /**
     * @param  Throwable|null  $cause  chyba, která čtení přerušila; `null` = tělo skončilo bez chyby
     * @param  bool  $available  zbývá transportu pokus?
     */
    public function __construct(public readonly ?Throwable $cause, public readonly bool $available) {}

    public function accept(): void
    {
        $this->accepted = $this->available;
    }

    public function accepted(): bool
    {
        return $this->accepted;
    }
}
