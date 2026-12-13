<?php

namespace App\Domain\CustomerPortal\Page;

use App\Domain\Company\Company;
use App\Domain\HandoverProtocols\HandoverProtocol;
use App\Support\Time\SpokenTime;
use LogicException;

/**
 * Podepsaný předávací protokol na stránce portálu (#1579): den podpisu, předaná práce a výhrady, jak je zákazník
 * podepsal, a PDF ke stažení, až je vyrenderované (`pdfReady`); do té doby stránka řekne, že se připravuje. Fotky
 * a podpis jsou v PDF. Texty jsou v `lang/cs/portal.php` pod `portal.handover.`.
 */
final readonly class PortalHandover
{
    /** @param  string  $signedOn  den podpisu v pásmu firmy („12. prosince“) */
    public function __construct(
        public string $protocolId,
        public string $signedOn,
        public string $work,
        public ?string $reservations,
        public bool $pdfReady,
    ) {}

    /** @throws LogicException protokol není podepsaný (stránka ukazuje jen podepsané) */
    public static function of(HandoverProtocol $protocol, Company $company, bool $pdfReady): self
    {
        $signedAt = $protocol->signed_at ?? throw new LogicException('Portál ukazuje jen podepsaný předávací protokol.');

        return new self($protocol->id, SpokenTime::date($company->timezone->localDate($signedAt)), $protocol->work, $protocol->reservations, $pdfReady);
    }
}
