<?php

namespace App\Domain\Assistant\Tools\CardByAgreement;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Assistant\Tools\AnswerCard\Outcome\CardOutcomeWait;
use App\Domain\Assistant\Tools\AnswerCard\Outcome\OutcomeDelivery;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Proposals\Actions\AnswerCardByAgreement;
use App\Domain\Proposals\Types\Approval\ApprovalType;

/**
 * Karta schválení z pokynu řemeslníka, kterou vyřídí dohoda (#1613 část C, story #1819; zakladatel 8. 12. 2026: úkony
 * termínů z pokynu řemeslníka „Vše do termínů (Doporučeno)“ a cesta „Kartu schválí dohoda (Doporučeno)“). Společný krok
 * nástrojů, které kartu zakládají (`offer_appointment`, `cancel_appointment`): po založení karty zapíše souhlas dohodou
 * ({@see AnswerCardByAgreement}), když brána dohod úkon karty (`$grantedType`) pro zákazníka povolí, a krátce počká na
 * výsledek ({@see CardOutcomeWait}, #1821) jako odpověď větou. Příkaz karty provede vykonavatel mimo tah stejně jako po
 * ťuknutí (ADR 0049 zásada 2); výsledek od systému si vezme běžící tah. Bez platné dohody karta čeká na řemeslníka
 * a výsledek nástroje je beze změny (`$ready`). Zda platí dohoda, rozhoduje jen brána; tady se jen ptá akce.
 */
final readonly class CardByAgreement
{
    /** Klíč odpovědi dohodou odvozený z klíče volání: obnovený tah ji nezapíše podruhé. */
    private const string KEY = ':agreement';

    /** Výsledek je v rozhovoru: tah si ho vezme hned po tomhle kole nástrojů. */
    public const string REPORTED = 'Kartu jsi podle dohody o termínech schválila sama, on ji neschvaloval a ťukat na ni nemusí. Jestli se to povedlo, nebo proč ne, dostaneš jako nový vstup k téhle kartě: řekni mu to jednou a po pravdě podle něj, nic nepřidávej.';

    /** Výsledek do stropu čekání nepřišel: tah ho nezná a dostane ho až další tah. */
    public const string PENDING = 'Kartu jsi podle dohody o termínech schválila sama, on ji neschvaloval a ťukat na ni nemusí. Jak to dopadlo, zatím nevíš: ještě to probíhá a může se to nepovést. Řekni mu, že to podle dohody vyřizuješ, a netvrď, že se to provedlo. Výsledek dostaneš jako nový vstup, až přijde.';

    /** Výsledek té karty do rozhovoru jako vstup tahu nepřijde: nic dokončeného netvrdí. */
    public const string UNREPORTED = 'Kartu jsi podle dohody o termínech schválila sama, on ji neschvaloval a ťukat na ni nemusí. Co z ní plyne, proběhne stejně jako po schválení a může se to nepovést; výsledek tady nedostaneš. Řekni mu, že to podle dohody vyřizuješ, a netvrď, že se to provedlo.';

    public function __construct(private Actions $actions, private CardOutcomeWait $outcomes) {}

    /**
     * Výsledek nástroje po založení karty `$raised`: s platnou dohodou karta vyřízená dohodou a co tah o výsledku ví,
     * jinak karta čekající na řemeslníka (`$ready`), nebo chyba založení (`$failed`).
     *
     * @param  class-string  $grantedType  typ akce, kterou příkaz karty provede
     * @param  string|null  $personId  zákazník, kterého se karta týká (z režimu tahu, ne z argumentu modelu)
     */
    public function outcome(ToolRun $run, Result $raised, string $grantedType, ?string $personId, string $ready, string $failed): ToolOutcome
    {
        $waiting = ToolOutcome::ofProposal($raised, $ready, $failed);
        $card = $waiting->proposalId;
        if ($card === null) {
            return $waiting;
        }
        $key = $run->idempotencyKey.self::KEY;
        $answered = $this->actions->completed($run->actor(), AnswerCardByAgreement::class, $key)
            ?? $this->actions->run($run->actor(), new AnswerCardByAgreement($card, ['decision' => ApprovalType::APPROVE], $grantedType, $personId, awaitedInTurn: true), $key);
        if (! $answered->ok()) {
            return $waiting;
        }
        $text = match ($this->outcomes->await($run->turn, $card)) {
            OutcomeDelivery::Reported => self::REPORTED,
            OutcomeDelivery::Pending => self::PENDING,
            OutcomeDelivery::Unreported => self::UNREPORTED,
        };

        return new ToolOutcome($text, actionInvocationId: $raised->invocationId, proposalId: $card);
    }
}
