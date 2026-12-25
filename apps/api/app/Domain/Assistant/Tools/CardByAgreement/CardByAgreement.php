<?php

namespace App\Domain\Assistant\Tools\CardByAgreement;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Assistant\Tools\AnswerCard\Outcome\CardOutcomeWait;
use App\Domain\Assistant\Tools\AnswerCard\Outcome\OutcomeDelivery;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Proposals\Actions\AnswerCardByAgreement;
use App\Domain\Proposals\Actions\RequestSignature;
use App\Domain\Proposals\Proposal;
use App\Support\Tenancy\CompanyContext;

/**
 * Karta schválení z pokynu řemeslníka, kterou vyřídí dohoda (#1613 část C, story #1819; zakladatel 8. 12. 2026: úkony
 * termínů z pokynu řemeslníka „Vše do termínů (Doporučeno)“ a cesta „Kartu schválí dohoda (Doporučeno)“). Společný krok
 * nástrojů, které kartu zakládají (`offer_appointment`, `cancel_appointment`, karta faktury #1617): po založení karty zapíše souhlas dohodou
 * ({@see AnswerCardByAgreement}), když brána dohod úkon, který karta provede, pro jeho zákazníka povolí, a krátce počká na
 * výsledek ({@see CardOutcomeWait}, #1821) jako odpověď větou. Příkaz karty provede vykonavatel mimo tah stejně jako po
 * ťuknutí (ADR 0049 zásada 2); výsledek od systému si vezme běžící tah. Bez platné dohody karta čeká na řemeslníka
 * a výsledek nástroje je `$ready` s větou jádra o čekajícím kroku a id jako u každé čekající karty ({@see ToolOutcome::waitingCard()},
 * review #2153 S1); vlastní větu o tom, jak řemeslník odpoví, `$ready` nenese. Co karta provede a zda to dohoda povolí, zjistí akce z karty a brány;
 * nástroj jí nepředává typ akce ani zákazníka (review #1858 S1).
 */
final readonly class CardByAgreement
{
    /** Klíč odpovědi dohodou odvozený z klíče volání: obnovený tah ji nezapíše podruhé. */
    private const string KEY = ':agreement';

    /** Klíč žádosti o podpis karty, kterou dohoda nechala čekat. */
    private const string SIGNATURE = ':signature';

    /** Výsledek je v rozhovoru: tah si ho vezme hned po tomhle kole nástrojů. */
    public const string REPORTED = 'Kartu jsi podle vaší dohody schválila sama, on ji neschvaloval a ťukat na ni nemusí. Jestli se to povedlo, nebo proč ne, dostaneš jako nový vstup k téhle kartě: řekni mu to jednou a po pravdě podle něj, nic nepřidávej.';

    /** Výsledek do stropu čekání nepřišel: tah ho nezná a dostane ho až další tah. */
    public const string PENDING = 'Kartu jsi podle vaší dohody schválila sama, on ji neschvaloval a ťukat na ni nemusí. Jak to dopadlo, zatím nevíš: ještě to probíhá a může se to nepovést. Řekni mu, že to podle dohody vyřizuješ, a netvrď, že se to provedlo. Výsledek dostaneš jako nový vstup, až přijde.';

    /** Výsledek té karty do rozhovoru jako vstup tahu nepřijde: nic dokončeného netvrdí. */
    public const string UNREPORTED = 'Kartu jsi podle vaší dohody schválila sama, on ji neschvaloval a ťukat na ni nemusí. Co z ní plyne, proběhne stejně jako po schválení a může se to nepovést; výsledek tady nedostaneš. Řekni mu, že to podle dohody vyřizuješ, a netvrď, že se to provedlo.';

    public function __construct(private Actions $actions, private CardOutcomeWait $outcomes) {}

    /**
     * Výsledek nástroje po založení karty `$raised`: s platnou dohodou karta vyřízená dohodou a co tah o výsledku ví,
     * jinak karta čekající na řemeslníka (`$ready`), nebo chyba založení (`$failed`).
     */
    public function outcome(ToolRun $run, Result $raised, string $ready, string $failed): ToolOutcome
    {
        $waiting = ToolOutcome::ofProposal($raised, $ready, $failed)->waitingCard();
        $card = $waiting->proposalId;

        return ($card === null ? null : $this->decided($run, $card, $raised->invocationId)) ?? $waiting;
    }

    /**
     * Kartu `$card`, kterou volání založilo nebo už čekala, vyřídí platná dohoda: co tah o výsledku ví, nebo `null`, když
     * ji dohoda nepovolí a karta čeká na řemeslníka.
     */
    public function decided(ToolRun $run, string $card, ?string $invocationId): ?ToolOutcome
    {
        return $this->answered($run, $card) ? $this->told($run, $card, $invocationId) : null;
    }

    /**
     * Zapíše na kartu `$card` souhlas dohodou, na jehož výsledek tah počká ({@see self::await()}); `false`, když ji dohoda
     * nepovolí a karta čeká na řemeslníka. Obnovené volání odpověď nezapíše podruhé.
     */
    public function answered(ToolRun $run, string $card): bool
    {
        $key = $run->idempotencyKey.self::KEY;

        return ($this->actions->completed($run->actor(), AnswerCardByAgreement::class, $key)
            ?? $this->actions->run($run->actor(), new AnswerCardByAgreement($card, awaitedInTurn: true), $key))->ok();
    }

    /** Krátce počká na výsledek karty `$card`, kterou vyřídila dohoda ({@see CardOutcomeWait}). Mimo transakci. */
    public function await(ToolRun $run, string $card): OutcomeDelivery
    {
        return $this->outcomes->await($run->turn, $card);
    }

    /** Kartu, kterou volání `$run` už nechalo vyřídit dohodu, obnovený tah nezakládá ani neřeší znovu; jinak `null`. */
    public function resumed(ToolRun $run): ?ToolOutcome
    {
        $card = $this->actions->completed($run->actor(), AnswerCardByAgreement::class, $run->idempotencyKey.self::KEY)?->data['proposal_id'] ?? null;

        return is_string($card) ? $this->told($run, $card, null) : null;
    }

    /** Pustila by kartu `$card` dohoda, kdyby se na ni nástroj zeptal? Jen čte. */
    public function wouldDecide(ToolRun $run, string $card): bool
    {
        return CompanyContext::run($run->turn->companyId, function () use ($run, $card): bool {
            try {
                return AnswerCardByAgreement::consent($run->actor(), Proposal::query()->findOrFail($card)) !== null;
            } catch (Rejection) {
                return false;
            }
        });
    }

    /**
     * Karta, o které měla rozhodnout dohoda ({@see Deferral::$agreementFirst}), zůstala čekat na řemeslníka: chce-li podpis
     * a telefon mu ho ještě nenabídl, nabídne ho teď ({@see RequestSignature}, #1810). Karta se žádostí ji podruhé nedostane.
     */
    public function leftWaiting(ToolRun $run, string $card): void
    {
        $unasked = CompanyContext::run($run->turn->companyId, function () use ($card): bool {
            $proposal = Proposal::query()->find($card);

            return $proposal !== null && $proposal->requires_signature && $proposal->signatureRequest() === null;
        });
        if ($unasked) {
            $this->actions->run($run->actor(), new RequestSignature($card), $run->idempotencyKey.self::SIGNATURE);
        }
    }

    /** Co tah ví o výsledku karty `$card`, kterou schválila dohoda. */
    private function told(ToolRun $run, string $card, ?string $invocationId): ToolOutcome
    {
        $text = match ($this->await($run, $card)) {
            OutcomeDelivery::Reported => self::REPORTED,
            OutcomeDelivery::Pending => self::PENDING,
            OutcomeDelivery::Unreported => self::UNREPORTED,
        };

        return new ToolOutcome($text, actionInvocationId: $invocationId, proposalId: $card);
    }
}
