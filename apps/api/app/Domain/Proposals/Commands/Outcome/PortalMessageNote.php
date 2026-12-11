<?php

namespace App\Domain\Proposals\Commands\Outcome;

use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Rooms\Channels\Channels;
use App\Support\Time\SpokenTime;

/**
 * Doplněk věty souhlasu ({@see ReportsOutcome}) o zprávě s vystaveným dokladem, kterou karta poslala zákazníkovi
 * s odkazem do portálu ({@see PortalMessages}): kudy odkaz odchází, kdy odejde, když čeká na ráno, nebo proč neodešel.
 * Kanál je ze zařazené zprávy, důvod uložený při odeslání ({@see PortalMessages::outcome()}), ne dnešní stav zákazníka;
 * zpráva, která se vrátila nebo stáhla dřív, než odešla, je neodeslaná se svým stavem (čte se živě). Sdílí ho faktura
 * (#277) a dobropis (#1447); slova v rodu dokladu dodá příkaz ({@see PortalMessageWording}).
 */
final readonly class PortalMessageNote
{
    public function __construct(private PortalMessages $messages, private Channels $channels) {}

    /** Věta o zprávě pod klíčem `$idempotencyKey` firmy `$companyId`; prázdná, když se zpráva ještě neposílala. */
    public function of(string $companyId, string $idempotencyKey, PortalMessageWording $wording): string
    {
        $message = $this->messages->outcome($companyId, $idempotencyKey);
        if ($message === null) {
            return '';
        }
        if ($message->channel === null) {
            return $wording->unsent[$message->code ?? ''] ?? $wording->failed;
        }
        $via = $this->channels->get($message->channel)->viaWords();

        return $message->heldUntil === null
            ? sprintf($wording->sent, $via)
            : sprintf($wording->held, $via, SpokenTime::on($message->heldUntil, Company::query()->findOrFail($companyId)->timezone));
    }
}
