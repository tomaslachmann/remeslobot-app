<?php

namespace App\Domain\Assistant\Skips\ReducedMode;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\SpendingCap\SpendingCap;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\SpendingCap\SpendingCapState;
use App\Domain\Assistant\Replies\ReceiptConfirmationTemplate;
use App\Domain\Assistant\Skips\DailyTurnCap\DailyTurnCap;
use App\Domain\Assistant\Skips\TurnSkip;
use App\Domain\Assistant\Sources\TurnSources;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyMode;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;

/**
 * Úsporný režim a tvrdý strop útraty (CONTEXT: Úsporný režim, návrh §1.6; #1121): parťák zákazníkům jen potvrzuje
 * příjem a model nevolá. Tah zákazníka skončí zálohou bez modelu a řemeslník dostane předání, takže zpráva
 * zákazníka se neztratí. Potvrzení příjmu ({@see ReceiptConfirmationTemplate}) dostane zákazník jednou za den firmy
 * (zakladatel 17. 11. 2026: „Jednou za den (Recommended)“): první tah dne skončí {@see FallbackReason::ReducedMode},
 * další tahy téhož dne {@see FallbackReason::OverReducedMode} bez zprávy zákazníkovi. V registru stojí před
 * {@see DailyTurnCap}: nad denním stropem by ten zákazníkovi poslal ještě šablonu předání, úsporný režim posílá
 * nejvýš jednu zprávu dne, takže smyčku, kterou denní strop hlídá, nemá.
 *
 * Platí pro úsporný režim s jakýmkoli důvodem (`hard_cap`, `trial_end`, `payment_failed`; zakladatel 17. 11. 2026:
 * „U všech tří (Recommended)“). A platí i pro útratu nad tvrdým stropem, dokud ji přepínač ještě nepřevedl do
 * úsporného režimu ({@see SpendingCap}, `Hard`). Neznámá útrata (chybí kurz) je `Soft`, zákazník tedy odpověď
 * dostane (rozhodnutí manažera v review #1129).
 *
 * TODO(#1119): port stropu útraty ({@see SpendingCap}) čte i tah zákazníka a bude ho číst degradace nad měkkým
 * stropem; patří do `App\Domain\SpendingCap` (vzniká v PR #1133), ne do stráží podnětů Hlídače.
 *
 * Týká se tahů `customer` a `phone`, které spustil zákazník. Navazující tah ({@see TurnSources::followingUp()})
 * nese slova řemeslníka k zákazníkovi a spustil ho řemeslník, proto ho pojistka pustí s modelem jako
 * {@see DailyTurnCap} (rozhodnutí orchestrátora 17. 11. 2026 v review #1132, navazuje na rozhodnutí zakladatele
 * „řemeslníkovi dál“). Tahy `watcher` hlídají stráže podnětů, `tradesman` a ostatní se pojistky netýkají.
 *
 * Jestli zákazník dnes potvrzení dostal, rozhoduje, co v místnosti opravdu zůstalo ({@see RoomMessage::keptTemplate()})
 * v den firmy, do kterého patří začátek tahu. Zákazník je místnost, stejně jako u {@see DailyTurnCap}: potvrzení
 * v jiné místnosti se nepočítá. Potvrzení tohoto tahu (klíč zálohy) se nepočítá, takže převzatý tah dopadne jako
 * první pokus. Zálohy z úklidu tahu (`retries_exhausted`, `not_started`) posílají šablonu předání, ne potvrzení,
 * a do „jednou za den“ se nepočítají: vzácný okraj, zákazník pak dostane za den dvě zprávy bez modelu.
 *
 * Úsporný režim a útratu čte při každém pokusu, takže tah převzatý po pádu může rozhodnout jinak než první pokus
 * ({@see TurnSkip::reason()}). Druhou zprávu tahu zákazníkovi i tak blokuje klíč zálohy: šablona pod ním se
 * nepošle podruhé a {@see ReplyCustomerTool} odpověď pod obsazeným klíčem odmítne.
 *
 * Karanténa příchozí zprávy (mail, SMS, sdílení) volá model ještě před tahem, i v úsporném režimu: `TODO(#16)`
 * v `Rooms\Inbox::extraction()`.
 *
 * TODO(#1047): začátek hovoru v úsporném režimu má rozhodnout bez mozku už při `/calls` (obdoba
 * `DailyTurnCap::reached()`) a hovor potřebuje vlastní text potvrzení („Děkuji za zprávu“ na hovor nesedí).
 */
final readonly class ReducedModeSkip implements TurnSkip
{
    /** Režimy, ve kterých parťák mluví se zákazníkem. */
    private const array MODES = [AssistantMode::Customer, AssistantMode::Phone];

    public function __construct(private SpendingCap $cap, private TurnSources $sources) {}

    public function name(): string
    {
        return 'reduced_mode';
    }

    public function reason(AssistantTurn $turn): ?FallbackReason
    {
        if (! in_array($turn->mode, self::MODES, true) || in_array($turn->trigger, $this->sources->followingUp(), true)) {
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

    /** Zůstalo zákazníkovi v místnosti tahu potvrzení příjmu z jiného tahu v den firmy, kdy tah začal? */
    private function receiptToday(Company $company, AssistantTurn $turn): bool
    {
        $day = $company->dayOf($turn->startedAt);

        return RoomMessage::keptTemplate(ReceiptConfirmationTemplate::NAME)->where('room_id', $turn->subjectId)
            ->where('idempotency_key', '!=', TurnKey::final($turn->id))
            ->where('created_at', '>=', $day->start->format('Y-m-d H:i:s.uP'))
            ->where('created_at', '<', $day->end->format('Y-m-d H:i:s.uP'))
            ->exists();
    }
}
