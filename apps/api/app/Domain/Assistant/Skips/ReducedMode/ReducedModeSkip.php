<?php

namespace App\Domain\Assistant\Skips\ReducedMode;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Modes\Customer\CustomerMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\SpendingCap\SpendingCap;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\SpendingCap\SpendingCapState;
use App\Domain\Assistant\Replies\ReceiptConfirmationTemplate;
use App\Domain\Assistant\Skips\TurnSkip;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;

/**
 * Úsporný režim a tvrdý strop útraty (CONTEXT: Úsporný režim, návrh §1.6; #1121): parťák zákazníkům jen potvrzuje
 * příjem a model nevolá. Tah zákazníka skončí zálohou bez modelu a řemeslník dostane předání, takže zpráva
 * zákazníka se neztratí. Potvrzení příjmu ({@see ReceiptConfirmationTemplate}) dostane zákazník jednou za den firmy
 * (zakladatel 17. 11. 2026: „Jednou za den (Recommended)“): první tah dne skončí {@see FallbackReason::ReducedMode},
 * další tahy téhož dne {@see FallbackReason::OverReducedMode} bez zprávy zákazníkovi.
 *
 * Platí pro úsporný režim s jakýmkoli důvodem (`hard_cap`, `trial_end`, `payment_failed`; zakladatel 17. 11. 2026:
 * „U všech tří (Recommended)“). A platí i pro útratu nad tvrdým stropem, dokud ji přepínač ještě nepřevedl do
 * úsporného režimu ({@see SpendingCap}, `Hard`). Neznámá útrata (chybí kurz) je `Soft`, zákazník tedy odpověď
 * dostane (rozhodnutí manažera v review #1129).
 *
 * Týká se tahů `customer` a `phone`, i navazujících: ani ty model nezavolají, zákazník od nich nic nedostane
 * (zdroj šablonu při záloze nepouští) a předání řekne řemeslníkovi, že na jeho slova zákazník odpověď nemá.
 * Tahy `watcher` hlídají stráže podnětů, `tradesman` (zakladatel 17. 11. 2026: „Ano, řemeslníkovi dál“) a ostatní
 * se pojistky netýkají.
 *
 * Jestli zákazník dnes potvrzení dostal, rozhoduje, co v místnosti opravdu odešlo v den firmy, do kterého patří
 * začátek tahu; potvrzení tohoto tahu (klíč zálohy) se nepočítá, takže převzatý tah dopadne jako první pokus.
 * Stažené ani nedoručené potvrzení se nepočítá: zákazník ho nemá. Úsporný režim čte při každém pokusu: tah
 * převzatý po pádu, mezitím co se firma vrátila, model zavolá; zákazník i tak dostane nejvýš jednu zprávu tahu
 * (invariant §1.3, {@see CustomerMode::notifiesCustomer()}).
 */
final readonly class ReducedModeSkip implements TurnSkip
{
    /** Režimy, ve kterých parťák mluví se zákazníkem. */
    private const array MODES = [AssistantMode::Customer, AssistantMode::Phone];

    public function __construct(private SpendingCap $cap) {}

    public function name(): string
    {
        return 'reduced_mode';
    }

    public function reason(AssistantTurn $turn): ?FallbackReason
    {
        if (! in_array($turn->mode, self::MODES, true)) {
            return null;
        }

        return CompanyContext::run($turn->companyId, function () use ($turn): ?FallbackReason {
            $company = Company::current();
            if ($company->mode !== CompanyMode::Reduced && $this->cap->state($turn->companyId) !== SpendingCapState::Hard) {
                return null;
            }

            return $this->receiptToday($company, $turn) ? FallbackReason::OverReducedMode : FallbackReason::ReducedMode;
        });
    }

    /** Odešlo zákazníkovi v místnosti tahu potvrzení příjmu z jiného tahu v den firmy, kdy tah začal? */
    private function receiptToday(Company $company, AssistantTurn $turn): bool
    {
        $day = $company->dayOf($turn->startedAt);

        return RoomMessage::query()->where('room_id', $turn->subjectId)->where('direction', MessageDirection::Outbound)
            ->where('template', ReceiptConfirmationTemplate::NAME)->where('idempotency_key', '!=', TurnKey::final($turn->id))
            ->whereNotIn('status', [OutboundStatus::Withdrawn, OutboundStatus::Failed])
            ->where('created_at', '>=', $day->start->format('Y-m-d H:i:s.uP'))
            ->where('created_at', '<', $day->end->format('Y-m-d H:i:s.uP'))
            ->exists();
    }
}
